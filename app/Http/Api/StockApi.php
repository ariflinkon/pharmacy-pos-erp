<?php

namespace App\Http\Api;

use App\Domain\Calc;
use App\Services\Audit;
use App\Services\Books;
use App\Services\Buying;
use App\Services\Care;
use App\Services\Claims;
use App\Services\Counting;
use App\Services\Files;
use App\Services\Notices;
use App\Services\Rack;
use App\Services\Reorder;
use App\Services\Stock;
use App\Services\Transfers;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** The shelves, what expires, counting, the fridge, recalls and other branches. */
final class StockApi
{
    public function expiry(): array
    {
        return Rack::show();
    }

    public function first(Request $r): array
    {
        Care::sellFirst(array_map('intval', (array) $r->input('batches')), (bool) $r->input('on', true));

        return ['ok' => true];
    }

    /** The whole life of a medicine in this shop, the newest first (F050). */
    public function moves(Request $r, int $id): array
    {
        Shop::get('products', $id);
        $cost = Roles::may('cost');
        $rows = Shop::table('stock_moves')->join('batches', 'batches.id', '=', 'stock_moves.batch_id')->join('branches', 'branches.id', '=', 'stock_moves.branch_id')->leftJoin('staff', 'staff.id', '=', 'stock_moves.staff_id')->where('stock_moves.product_id', $id)
            ->when($r->query('batch'), fn ($q) => $q->where('stock_moves.batch_id', (int) $r->query('batch')))->when($r->query('before'), fn ($q) => $q->where('stock_moves.id', '<', (int) $r->query('before')))->orderByDesc('stock_moves.id')->limit(100)
            ->get(['stock_moves.id', 'stock_moves.at', 'stock_moves.reason', 'stock_moves.place', 'stock_moves.qty', 'stock_moves.after', 'stock_moves.value', 'stock_moves.note', 'stock_moves.ref_type', 'stock_moves.ref_id', 'batches.batch_no', 'batches.exp', 'batches.strip_size', 'branches.name as branch', 'staff.name as by']);

        return ['moves' => $rows->map(fn (object $m): array => $cost ? (array) $m : array_diff_key((array) $m, ['value' => 1]))->all()];
    }

    public function adjust(Request $r): array
    {
        return Care::adjust($r->only(['batch_id', 'qty', 'why', 'note', 'place']) + ['batch_id' => 0, 'qty' => 0, 'why' => '']);
    }

    /** Takes a batch off sale, or puts it back. */
    public function hold(Request $r, int $id): array
    {
        return Books::tx(function () use ($r, $id): array {
            $batch = Stock::batch($id);
            $reason = trim((string) $r->input('reason'));
            $on = (bool) $r->input('on');
            $reason !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
            $from = $on ? 'shelf' : 'held';
            if (! $on) {
                // Back on sale only by somebody who answers for it, and never what has expired or was recalled.
                Roles::need('stock.approve');
                $batch->state !== 'recalled' && Calc::isSellable($batch->exp, Shop::now()) || throw new Fail('EXPIRED', 'মেয়াদ শেষ বা প্রত্যাহার করা ব্যাচ বিক্রিতে ফেরে না।', 'An expired or recalled batch does not go back on sale.');
            }
            $qty = (int) (Shop::table('stock')->where(['branch_id' => Shop::branch(), 'batch_id' => $id, 'place' => $from])->value('qty') ?? 0);
            $take = $r->filled('qty') ? min($qty, (int) $r->input('qty')) : $qty;
            $take > 0 || throw new Fail('BAD_QTY', 'সরানোর মতো কিছু নেই।', 'There is nothing to move.');
            Stock::shift($id, $take, $from, $on ? 'held' : 'shelf', 'held', ['note' => $reason]);
            Audit::add($on ? 'batch.hold' : 'batch.release', 'batches', $id, null, ['qty' => $take], $reason);

            return ['ok' => true];
        });
    }

    public function held(): array
    {
        return ['held' => Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where(['stock.branch_id' => Shop::branch(), 'stock.place' => 'held'])->where('stock.qty', '>', 0)->orderBy('batches.exp')
            ->get(['batches.id', 'products.name', 'products.strength', 'products.form', 'batches.strip_size', 'batches.batch_no', 'batches.exp', 'batches.state', 'batches.supplier_id', 'stock.qty'])->all()];
    }

    // ------------------------------------------------------------------ claims, destroying

    public function claims(): array
    {
        return ['claims' => Shop::table('claims')->join('suppliers', 'suppliers.id', '=', 'claims.supplier_id')->where('claims.branch_id', Shop::branch())->orderByRaw("claims.state in ('settled', 'refused', 'void')")->orderByDesc('claims.id')->limit(200)
            ->get(['claims.id', 'claims.no', 'claims.state', 'claims.amount', 'claims.due', 'claims.received', 'claims.loss', 'claims.created_at', 'claims.updated_at', 'suppliers.name as supplier'])->map(fn (object $c): array => Roles::may('cost') ? (array) $c : array_diff_key((array) $c, ['amount' => 1, 'due' => 1, 'received' => 1, 'loss' => 1]))->all()];
    }

    public function claim(int $id): array
    {
        $claim = Claims::show($id) + ['files' => Files::of('claim', $id)];
        if (! Roles::may('cost')) {
            $claim = array_diff_key($claim, ['amount' => 1, 'due' => 1, 'received' => 1, 'loss' => 1]);
            $claim['lines'] = array_map(fn (object $l): array => array_diff_key((array) $l, ['value' => 1]), $claim['lines']);
        }

        return $claim;
    }

    public function makeClaim(Request $r): array
    {
        return ['ids' => Claims::make($r->all())];
    }

    public function claimStep(Request $r, int $id): array
    {
        $to = (string) $r->input('to');
        // Money and what the company allows is not for the store.
        in_array($to, ['granted', 'settled'], true) && ! Roles::may('approve') && Roles::need('books');
        Claims::step($id, $to, $r->all());

        return $this->claim($id);
    }

    public function destroy(Request $r): array
    {
        return Care::destroy($r->only(['method', 'witness', 'lines']) + ['method' => '', 'witness' => '', 'lines' => []]);
    }

    public function destroyed(): array
    {
        return ['destructions' => Shop::table('destructions')->where('branch_id', Shop::branch())->orderByDesc('id')->limit(200)->get()->map(function (object $d): array {
            $lines = array_map(fn (array $l): array => Roles::may('cost') ? $l : array_diff_key($l, ['value' => 1]), json_decode($d->lines, true));

            return ['id' => $d->id, 'day' => $d->day, 'method' => $d->method, 'witness' => $d->witness, 'lines' => $lines, 'files' => Files::of('destruction', (int) $d->id)] + (Roles::may('cost') ? ['value' => $d->value] : []);
        })->all()];
    }

    // ------------------------------------------------------------------ counting

    public function counts(): array
    {
        return ['counts' => Shop::table('counts')->leftJoin('shelves', 'shelves.id', '=', 'counts.shelf_id')->join('staff', 'staff.id', '=', 'counts.staff_id')->where('counts.branch_id', Shop::branch())->orderByRaw("counts.state in ('open', 'wait') desc")->orderByDesc('counts.id')->limit(60)->get(['counts.id', 'counts.kind', 'counts.state', 'counts.at', 'counts.done_at', 'counts.shelf_id', 'shelves.name as shelf', 'staff.name as by'])->all(),
            // The shelf that was counted longest ago comes first, so a little every day goes round the whole shop.
            'shelves' => Shop::table('shelves')->where('shelves.branch_id', Shop::branch())->leftJoin('counts', fn ($j) => $j->on('counts.shelf_id', '=', 'shelves.id')->where('counts.state', 'done'))->groupBy('shelves.id', 'shelves.name', 'shelves.kind')->selectRaw('shelves.id, shelves.name, shelves.kind, max(counts.done_at) as last')->orderBy('last')->get()->all()];
    }

    public function startCount(Request $r): array
    {
        $kind = in_array($r->input('kind'), ['shelf', 'opening', 'controlled'], true) ? $r->input('kind') : 'shelf';

        return Counting::start($r->input('shelf') ? (int) $r->input('shelf') : null, $kind, $r->has('products') ? array_map('intval', (array) $r->input('products')) : null);
    }

    public function count(int $id): array
    {
        return Counting::show($id);
    }

    public function putCount(Request $r, int $id): array
    {
        Counting::put($id, (int) $r->input('batch_id'), (int) $r->input('counted', -1));

        return ['ok' => true];
    }

    public function finishCount(int $id): array
    {
        return Counting::finish($id);
    }

    // ------------------------------------------------------------------ fridge, room and power

    public function cold(): array
    {
        $since = now()->subDays(31);

        return ['places' => Shop::table('shelves')->where(['branch_id' => Shop::branch(), 'kind' => 'fridge'])->get(['id', 'name'])->all(), 'limits' => ['min' => Shop::setting('fridge_min'), 'max' => Shop::setting('fridge_max'), 'room' => Shop::setting('room_max')],
            'readings' => Shop::table('temperatures')->leftJoin('staff', 'staff.id', '=', 'temperatures.staff_id')->leftJoin('staff as d', 'd.id', '=', 'temperatures.decided_by')->where('temperatures.branch_id', Shop::branch())->where('temperatures.at', '>', $since)->orderByDesc('temperatures.at')->limit(400)
                ->get(['temperatures.id', 'temperatures.shelf_id', 'temperatures.tenths', 'temperatures.outside', 'temperatures.source', 'temperatures.decision', 'temperatures.at', 'staff.name as by', 'd.name as decided_by'])->all(),
            'outages' => Shop::table('outages')->leftJoin('staff', 'staff.id', '=', 'outages.staff_id')->where('outages.branch_id', Shop::branch())->orderByDesc('outages.id')->limit(60)->get(['outages.id', 'outages.from_at', 'outages.to_at', 'outages.note', 'outages.decision', 'staff.name as by'])->all(),
            'risk' => array_map(fn (array $b): array => Roles::may('cost') ? $b : array_diff_key($b, ['value' => 1]), Care::atRisk())];
    }

    public function temperature(Request $r): array
    {
        return Care::temperature($r->input('shelf') ? (int) $r->input('shelf') : null, (int) $r->input('tenths', -999));
    }

    /** F064: the power went, and later it came back. */
    public function outage(Request $r): array
    {
        if ($r->filled('id')) {
            $o = Shop::get('outages', $r->input('id'));
            $o->to_at === null || throw Fail::flow('closed', 'closed');
            Shop::table('outages')->where('id', $o->id)->update(['to_at' => now(), 'note' => mb_substr((string) ($r->input('note') ?? $o->note), 0, 300)]);
            $minutes = (int) \Illuminate\Support\Carbon::parse($o->from_at)->diffInMinutes(now());
            if ($minutes >= 60 && ($risk = Care::atRisk()) !== []) {
                Notices::add("outage:$o->id", 1, 'ফ্রিজ '.intdiv($minutes, 60).' ঘণ্টা '.($minutes % 60).' মিনিট বন্ধ ছিল। '.count($risk).'টি ব্যাচের সিদ্ধান্ত লিখুন।', 'The fridge was off for '.intdiv($minutes, 60).' h '.($minutes % 60).' min. Decide about '.count($risk).' batches.', 'stock/fridge', array_sum(array_column($risk, 'value')), ['owner', 'manager', 'pharmacist']);
            }

            return ['id' => $o->id, 'minutes' => $minutes];
        }
        $ago = max(0, min(2880, (int) $r->input('minutes_ago', 0)));

        return ['id' => Shop::insert('outages', ['branch_id' => Shop::branch(), 'from_at' => now()->subMinutes($ago), 'note' => $r->input('note'), 'staff_id' => Shop::staff()->id])];
    }

    public function coldDecision(Request $r): array
    {
        Care::decideRisk($r->input('kind') === 'outage' ? 'outages' : 'temperatures', (int) $r->input('id'), (string) $r->input('decision'), array_map('intval', (array) $r->input('hold')));

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ recalls, branches, prices, what does not move

    public function recalls(): array
    {
        return ['recalls' => Shop::table('recalls')->join('products', 'products.id', '=', 'recalls.product_id')->orderByDesc('recalls.id')->limit(200)->get(['recalls.id', 'recalls.batch_no', 'recalls.reason', 'recalls.source', 'recalls.at', 'products.name', 'products.strength', 'products.form'])->all()];
    }

    public function recall(Request $r): array
    {
        return Care::recall((int) $r->input('product_id'), (string) $r->input('batch_no'), (string) $r->input('reason'), $r->input('source'));
    }

    public function recalled(int $id): array
    {
        return Care::recalled($id);
    }

    public function transfers(): array
    {
        $here = Shop::branch();

        return ['here' => $here, 'transfers' => Shop::table('transfers')->join('branches as f', 'f.id', '=', 'transfers.from_branch')->join('branches as t', 't.id', '=', 'transfers.to_branch')->where(fn ($q) => $q->where('from_branch', $here)->orWhere('to_branch', $here))->orderByRaw("transfers.state in ('got', 'refused')")->orderByDesc('transfers.id')->limit(200)
            ->get(['transfers.id', 'transfers.no', 'transfers.state', 'transfers.from_branch', 'transfers.to_branch', 'f.name as from', 't.name as to', 'transfers.note', 'transfers.created_at'])->all()];
    }

    public function transfer(int $id): array
    {
        return Transfers::show($id);
    }

    public function makeTransfer(Request $r): array
    {
        return ['id' => Transfers::make($r->all())];
    }

    public function transferStep(Request $r, int $id): array
    {
        return Transfers::step($id, (string) $r->input('to'), array_map('intval', (array) $r->input('figures', [])), $r->input('note'));
    }

    public function slow(Request $r): array
    {
        return ['by_cost' => Roles::may('cost'), 'products' => Reorder::slow(max(7, min(720, (int) $r->query('days', 60))))];
    }

    public function prices(): array
    {
        $news = DB::table('announcements')->join('medicines', 'medicines.id', '=', 'announcements.medicine_id')->where('announcements.kind', 'price')->where('ends_at', '>', now())->whereIn('medicine_id', Shop::table('products')->whereNotNull('medicine_id')->select('medicine_id'))->orderByDesc('announcements.id')->limit(100)->get(['text_bn as bn', 'text_en as en', 'announcements.mrp', 'announcements.source', 'starts_at', 'medicine_id'])->all();

        return ['news' => $news, 'products' => Buying::prices(), 'companies' => Shop::table('products')->whereNotNull('company')->where('active', true)->distinct()->orderBy('company')->pluck('company')->all()];
    }

    public function reprice(Request $r): array
    {
        $r->boolean('write') && Roles::need('approve');

        return ['products' => Buying::reprice((string) $r->input('company'), (int) $r->input('bp'), $r->boolean('write'))];
    }

    // ------------------------------------------------------------------ files

    /** Which right a file of each kind needs, and whether it is about a patient. */
    private const FILES = ['purchase' => ['buy', 'purchases', false], 'claim' => ['stock', 'claims', false], 'destruction' => ['stock', 'destructions', false], 'expense' => ['spend', 'expenses', false], 'paper' => ['papers', 'papers', false], 'prescription' => ['rx', 'prescriptions', true]];

    public function keepFile(Request $r, string $subject, int $id): array
    {
        [$right, $table, $private] = self::FILES[$subject] ?? throw Fail::missing('files');
        Roles::need($right);
        Shop::get($table, $id);
        $file = $r->file('file') ?? throw new Fail('BAD_FILE', 'একটি ছবি বা PDF বাছুন।', 'Choose a picture or a PDF.');
        $months = ['prescription' => (int) Shop::setting('rx_photo_months'), 'purchase' => (int) Shop::setting('invoice_months')][$subject] ?? null;

        return ['id' => Files::keep($subject, $id, $file->getClientOriginalName(), (string) $file->get(), $private, $months ?: null)];
    }

    public function file(int $id): Response
    {
        $file = Shop::get('files', $id);
        [$right, , $private] = self::FILES[$file->subject] ?? throw Fail::missing('files');
        Roles::need($right);
        if ($private) {
            Roles::need('rx.check');
            $patient = Shop::table('prescriptions')->where('id', $file->subject_id)->value('patient_id');
            $patient === null || \App\Services\People::seen((int) $patient, 'prescription');
        }

        return response(Files::read($file), 200, ['Content-Type' => $file->mime, 'Content-Disposition' => 'inline; filename="file.'.pathinfo(str_replace('.enc', '', $file->path), PATHINFO_EXTENSION).'"', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'", 'X-Content-Type-Options' => 'nosniff']);
    }

    public function dropFile(int $id): array
    {
        $file = Shop::get('files', $id);
        Roles::need('approve');
        Files::delete($file);
        Audit::add('file.drop', $file->subject, (int) $file->subject_id, ['name' => $file->name]);

        return ['ok' => true];
    }
}
