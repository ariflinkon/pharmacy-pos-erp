<?php

namespace App\Http\Api;

use App\Services\Audit;
use App\Services\Bills;
use App\Services\Dues;
use App\Services\Notices;
use App\Services\Selling;
use App\Services\Shifts;
use App\Services\Stock;
use App\Services\Wants;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\Request;

final class SaleApi
{
    public function sell(Request $r): array
    {
        return Selling::sell(['offline' => false] + $r->all());
    }

    /** The cash desk adds the money to what the seller made, and changes nothing else. */
    public function pay(Request $r): array
    {
        $bill = Shop::table('bills')->where('uuid', (string) $r->input('uuid'))->first() ?? throw Fail::missing('bills');

        return Selling::sell(['offline' => false, 'uuid' => $bill->uuid] + $r->only(['payments', 'memo_no', 'total', 'approvals']) + Bills::draft($bill));
    }

    /** The warnings for a bill in the making. */
    public function check(Request $r): array
    {
        $products = Shop::table('products')->whereIn('id', array_column((array) $r->input('lines'), 'product_id'))->get()->keyBy('id');
        $lines = array_values(array_filter((array) $r->input('lines'), fn ($l): bool => isset($products[$l['product_id'] ?? 0])));
        $patient = $r->input('patient_id') ? Shop::get('patients', $r->input('patient_id')) : null;

        return ['state' => \App\Services\SafetyData::state(), 'alerts' => Selling::alerts($products, $lines, $patient)];
    }

    public function token(Request $r): array
    {
        return Bills::token($r->all());
    }

    /** Bills that wait for the cash desk, or for the medicine to be handed over. */
    public function waiting(): array
    {
        $rows = Shop::table('bills')->where('branch_id', Shop::branch())->where(fn ($q) => $q->whereIn('state', ['open', 'held'])->orWhere('state', 'paid'))->where('day', '>=', \App\Domain\Calc::addDays(Shop::day(), -1))->orderBy('id')->get(['id', 'uuid', 'token', 'state', 'total', 'seller', 'memo_no', 'at']);

        return ['bills' => $rows->map(fn (object $b): array => ['seller' => json_decode($b->seller ?? '{}', true)['staff'] ?? ''] + (array) $b)->all()];
    }

    public function draft(string $uuid): array
    {
        $bill = Shop::table('bills')->where('uuid', $uuid)->whereIn('state', ['open', 'held'])->first() ?? throw Fail::missing('bills');

        return ['uuid' => $bill->uuid, 'token' => $bill->token, 'draft' => Bills::draft($bill)];
    }

    public function dropDraft(string $uuid): array
    {
        $bill = Shop::table('bills')->where('uuid', $uuid)->whereIn('state', ['open', 'held'])->first() ?? throw Fail::missing('bills');
        Shop::table('bills')->where('id', $bill->id)->update(['state' => 'void', 'void_reason' => 'টাকা নেওয়ার আগে বাদ', 'flags' => '{}']);
        Audit::add('bill.drop', 'bills', $bill->id, null, ['total' => $bill->total]);

        return ['ok' => true];
    }

    public function bills(Request $r): array
    {
        $find = trim((string) $r->query('q'));
        $rows = Shop::table('bills')->where('branch_id', Shop::branch())->whereNotIn('state', ['open', 'held'])->whereNotNull('memo_no')
            ->when($find !== '', function ($q) use ($find): void {
                $phone = Vault::phone($find);
                $customer = preg_match('/^01\d{9}$/', $phone) ? Shop::table('customers')->where('phone_hash', Vault::phoneHash($phone))->value('id') : null;
                $batches = Shop::table('batches')->where('batch_no', $find)->pluck('id');
                $q->where(fn ($w) => $w->where('memo_no', 'like', '%'.addcslashes(strtoupper($find), '%_\\').'%')->when($customer, fn ($x) => $x->orWhere('customer_id', $customer))
                    ->when($batches->isNotEmpty(), fn ($x) => $x->orWhereIn('id', Shop::table('bill_lines')->whereIn('batch_id', $batches)->select('bill_id'))));
            }, fn ($q) => $q->where('day', $r->query('day') ?: Shop::day()))
            ->when($r->query('customer'), fn ($q) => $q->where('customer_id', (int) $r->query('customer')))->orderByDesc('id')->limit(200)->get(['id', 'memo_no', 'state', 'total', 'refunded', 'customer_name', 'seller', 'at', 'device_at', 'day', 'offline']);

        return ['bills' => $rows->map(fn (object $b): array => ['customer_name' => Vault::open($b->customer_name), 'seller' => json_decode($b->seller ?? '{}', true), 'at' => $b->device_at ?? $b->at] + (array) $b)->all()];
    }

    public function show(int $id): array
    {
        return Bills::show($id);
    }

    /** F022: the same things again, with the batches and prices of today. */
    public function again(int $id): array
    {
        $bill = Shop::get('bills', $id);
        $lines = [];
        foreach (Shop::table('bill_lines')->where('bill_id', $id)->orderBy('no')->get()->groupBy('product_id') as $product => $same) {
            $p = Shop::get('products', $product);
            $have = array_sum(array_column(array_filter(Stock::sellable((int) $product), fn (array $b): bool => $b['exp'] === null || $b['exp'] >= Shop::today()), 'qty'));
            $lines[] = ['product_id' => $product, 'name' => $p->name, 'strength' => $p->strength, 'qty' => $same->sum('qty'), 'have' => $have, 'stopped' => $p->state !== 'active' && $p->state !== 'off_market', 'dose' => json_decode($same->first()->dose ?? 'null', true)];
        }

        return ['lines' => $lines, 'customer_id' => $bill->customer_id, 'patient_id' => $bill->patient_id];
    }

    public function give(int $id): array
    {
        \App\Services\Books::tx(fn () => Bills::handOver($id));

        return ['ok' => true];
    }

    public function printed(int $id): array
    {
        Shop::get('bills', $id);
        Shop::table('bills')->where('id', $id)->increment('printed');

        return ['ok' => true];
    }

    public function back(Request $r): array
    {
        return Bills::back($r->all());
    }

    public function due(Request $r): array
    {
        return Dues::take($r->all());
    }

    // ------------------------------------------------------------------ shift

    public function shift(): array
    {
        $now = Shifts::current();
        $drawer = Shop::counterId() === null ? null : Shop::table('money_accounts')->where('counter_id', Shop::counterId())->value('balance');

        return ['shift' => $now === null ? null : Shifts::show((int) $now->id), 'last_cash' => $now === null ? $drawer : null];
    }

    public function openShift(Request $r): array
    {
        return Shifts::open((int) $r->input('cash'), $r->input('uuid'));
    }

    public function closeShift(Request $r, int $id): array
    {
        return Shifts::close($id, (int) $r->input('counted'), array_map('intval', (array) $r->input('other', [])), $r->input('reason'), $r->input('hand_to') === null ? null : (int) $r->input('hand_to'));
    }

    /** Opening the drawer without a sale is written down (F102). */
    public function drawer(Request $r): array
    {
        $reason = trim((string) $r->input('reason'));
        $reason !== '' || throw new Fail('REASON', 'কেন খুললেন লিখুন।', 'Write why it was opened.');
        Audit::add('drawer.open', 'counters', Shop::counterId(), null, null, $reason);

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ approvals

    public function ask(Request $r): array
    {
        $kind = (string) $r->input('kind');
        in_array($kind, ['discount', 'below_cost', 'credit', 'void', 'return', 'adjust', 'destroy', 'count', 'transfer'], true) || throw Fail::missing('approvals');
        $id = Shop::insert('approvals', ['branch_id' => Shop::branch(), 'kind' => $kind, 'payload' => (array) $r->input('payload', []), 'summary' => mb_substr((string) $r->input('summary'), 0, 500), 'amount' => (int) $r->input('amount'), 'asked_by' => Shop::staff()->id, 'reason' => mb_substr((string) $r->input('reason'), 0, 500), 'at' => now()]);
        Notices::add("approval:$id", 1, Shop::staff()->name.' অনুমতি চেয়েছেন: '.$r->input('summary'), Shop::staff()->name.' asks for approval.', 'owner/approvals', (int) $r->input('amount'), ['owner', 'manager']);

        return ['id' => $id];
    }

    public function approval(int $id): array
    {
        $a = Shop::get('approvals', $id);
        (int) $a->asked_by === (int) Shop::staff()->id || Roles::may('approve') || throw Fail::denied();

        return ['id' => $a->id, 'state' => $a->state];
    }

    public function approvals(): array
    {
        return ['approvals' => Shop::table('approvals')->join('staff', 'staff.id', '=', 'approvals.asked_by')->whereIn('approvals.state', ['open', 'yes', 'no', 'used'])->orderByRaw("approvals.state = 'open' desc")->orderByDesc('approvals.id')->limit(100)
            ->get(['approvals.id', 'approvals.kind', 'approvals.summary', 'approvals.amount', 'approvals.reason', 'approvals.state', 'approvals.at', 'staff.name as by'])->all()];
    }

    public function decide(Request $r, int $id): array
    {
        return \App\Services\Books::tx(function () use ($r, $id): array {
            $a = Shop::get('approvals', $id, true);
            $a->state === 'open' || throw Fail::flow($a->state, 'yes');
            $yes = (bool) $r->input('yes');
            Shop::table('approvals')->where('id', $id)->update(['state' => $yes ? 'yes' : 'no', 'decided_by' => Shop::staff()->id, 'decided_at' => now()]);
            Audit::add($yes ? 'approval.yes' : 'approval.no', 'approvals', $id, null, ['kind' => $a->kind, 'amount' => $a->amount], null, (int) $a->asked_by === (int) Shop::staff()->id);
            Notices::done("approval:$id");

            // Work that only waited for this is done now.
            return ['ok' => true, 'did' => $yes ? \App\Services\Care::afterApproval($a) : null];
        });
    }

    // ------------------------------------------------------------------ asked for and not there

    public function want(Request $r): array
    {
        return Wants::add($r->all());
    }

    public function wants(): array
    {
        return ['wants' => Wants::list()];
    }

    public function wantState(Request $r): array
    {
        $to = (string) $r->input('state');
        in_array($to, ['ordered', 'arrived', 'told', 'dropped'], true) || throw Fail::flow('open', $to);
        Shop::table('wants')->where('branch_id', Shop::branch())->where('name', (string) $r->input('name'))->whereIn('state', ['open', 'ordered', 'arrived'])->update(['state' => $to]);

        return ['ok' => true];
    }

    /** Who waits for a medicine that has come. */
    public function wantPeople(Request $r): array
    {
        $rows = Shop::table('wants')->join('customers', 'customers.id', '=', 'wants.customer_id')->where('wants.name', (string) $r->query('name'))->whereIn('wants.state', ['open', 'ordered', 'arrived'])->get(['wants.id', 'wants.qty', 'wants.day', 'customers.name', 'customers.phone']);

        return ['people' => $rows->map(fn (object $w): array => ['id' => $w->id, 'qty' => $w->qty, 'day' => $w->day, 'name' => Vault::open($w->name), 'phone' => Vault::open($w->phone)])->all()];
    }

    // ------------------------------------------------------------------ sold without being in the books

    public function shortages(): array
    {
        return ['shortages' => Shop::table('shortages')->join('products', 'products.id', '=', 'shortages.product_id')->join('batches', 'batches.id', '=', 'shortages.batch_id')->join('bill_lines', 'bill_lines.id', '=', 'shortages.bill_line_id')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')
            ->where('shortages.branch_id', Shop::branch())->whereColumn('shortages.settled', '<', 'shortages.qty')->orderBy('shortages.id')
            ->get(['shortages.id', 'shortages.product_id', 'products.name', 'products.strength', 'products.strip_size', 'batches.batch_no', 'shortages.qty', 'shortages.settled', 'bills.memo_no', 'shortages.at'])->all()];
    }

    public function settleShortage(Request $r, int $id): array
    {
        return \App\Services\Care::settleShortage($id, (string) $r->input('how'), $r->input('batch_id') === null ? null : (int) $r->input('batch_id'), (string) $r->input('note'));
    }
}
