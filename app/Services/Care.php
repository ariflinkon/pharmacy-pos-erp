<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;

/** Care of the stock between buying and selling: adjustments, expiry, counting, returns to the company, recalls, transfers. */
final class Care
{
    /** Settles pieces that went out without being in the books. */
    public static function settleShortage(int $id, string $how, ?int $batchId, string $note): array
    {
        return Books::tx(function () use ($id, $how, $batchId, $note): array {
            $s = Shop::get('shortages', $id, true);
            $left = $s->qty - $s->settled;
            $left > 0 || throw Fail::flow('settled', 'settled');
            if ($how === 'batch') {
                // The strip came from another batch that is still in the books.
                $batch = Shop::get('batches', $batchId ?? 0);
                (int) $batch->product_id === (int) $s->product_id || throw Fail::missing('batches');
                $value = Stock::move((int) $batch->id, -$left, 'shortage', 'shelf', ['type' => 'shortage', 'id' => $id, 'note' => $note]);
                Books::post('shortage', [['1250', $s->value], ['1200', -$value], ['5000', $value - $s->value]], 'shortage', $id, $note);
            } elseif ($how === 'found') {
                // There was more on the shelf than in the books, so nothing is missing: it comes in and goes out at once.
                trim($note) !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
                Roles::need('stock.approve');
                Stock::move((int) $s->batch_id, $left, 'found', 'shelf', ['type' => 'shortage', 'id' => $id, 'note' => $note]);
                Stock::move((int) $s->batch_id, -$left, 'shortage', 'shelf', ['type' => 'shortage', 'id' => $id, 'note' => $note]);
                Books::post('shortage', [['1250', $s->value], ['5110', -$s->value]], 'shortage', $id, $note);
            } else {
                throw new Fail('BAD_KIND', 'কীভাবে মিলল বাছুন।', 'Choose how it was settled.');
            }
            Shop::table('shortages')->where('id', $id)->update(['settled' => $s->qty, 'settled_at' => now()]);
            Audit::add('shortage.settle', 'shortages', $id, null, ['how' => $how], $note);

            return ['ok' => true];
        });
    }

    public static function afterApproval(object $approval): ?array
    {
        $payload = json_decode($approval->payload, true) ?: [];

        return match ($approval->kind) {
            'adjust' => self::adjust($payload, true),
            'destroy' => self::destroy($payload, true),
            'count' => Counting::apply((int) $payload['count']),
            default => null,
        };
    }

    /**
     * Broken, lost, used in the shop, given away, or found (F057).
     *
     * @param  array{batch_id: int, qty: int, why: string, note?: string, place?: string}  $in  qty is negative when it goes out
     * @return array<string, mixed>
     */
    public static function adjust(array $in, bool $approved = false): array
    {
        return Books::tx(function () use ($in, $approved): array {
            $batch = Stock::batch((int) $in['batch_id']);
            $qty = (int) $in['qty'];
            $why = (string) $in['why'];
            in_array($why, ['broken', 'lost', 'own_use', 'gift', 'found'], true) && $qty !== 0 && ($qty > 0) === ($why === 'found') || throw new Fail('BAD_KIND', 'কারণ ও পরিমাণ ঠিক করুন।', 'Correct the reason and the quantity.');
            $note = trim((string) ($in['note'] ?? ''));
            $value = Calc::worth(abs($qty), $batch->cost_total, $batch->cost_qty);
            if (! $approved) {
                if (! Roles::may('stock.approve')) {
                    $id = Shop::insert('approvals', ['branch_id' => Shop::branch(), 'kind' => 'adjust', 'payload' => $in, 'summary' => "{$batch->name} {$batch->strength}, ব্যাচ {$batch->batch_no}: ".abs($qty).'টি '.['broken' => 'ভাঙা', 'lost' => 'হারানো', 'own_use' => 'নিজে ব্যবহার', 'gift' => 'দান', 'found' => 'পাওয়া গেছে'][$why], 'amount' => $value, 'asked_by' => Shop::staff()->id, 'reason' => $note, 'at' => now()]);
                    Notices::add("approval:$id", 1, Shop::staff()->name.' মজুদ সমন্বয়ের অনুমতি চেয়েছেন।', Shop::staff()->name.' asks to adjust stock.', 'owner/approvals', $value, ['owner', 'manager']);

                    return ['waiting' => $id];
                }
            }
            $cost = Stock::move((int) $batch->id, $qty, $why, (string) ($in['place'] ?? 'shelf'), ['type' => 'adjust', 'note' => $note]);
            $sign = $qty < 0 ? 1 : -1;
            Books::post('adjust', [[$why === 'own_use' ? '3100' : '5110', $sign * $cost], ['1200', -$sign * $cost]], 'batch', (int) $batch->id, $note);
            Audit::add('stock.adjust', 'batches', (int) $batch->id, null, ['qty' => $qty, 'why' => $why, 'value' => $cost], $note, ! $approved);

            return ['ok' => true];
        });
    }

    // ------------------------------------------------------------------ expiry

    /** Expired strips leave the shelf by themselves (F053). */
    public static function holdExpired(): int
    {
        $rows = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where('stock.place', 'shelf')->where('stock.qty', '>', 0)->where('batches.exp', '<', Shop::today())->get(['stock.batch_id', 'stock.branch_id', 'stock.qty']);
        foreach ($rows->groupBy('branch_id') as $branch => $list) {
            Shop::within(Shop::id(), fn () => Books::tx(function () use ($list): void {
                foreach ($list as $row) {
                    Stock::shift((int) $row->batch_id, (int) $row->qty, 'shelf', 'held', 'expired', ['note' => 'মেয়াদ শেষ']);
                }
                Notices::add('expired:'.Shop::branch().':'.Shop::today(), 2, count($list).'টি ব্যাচের মেয়াদ শেষ, তাক থেকে সরিয়ে আলাদা রাখুন।', count($list).' batches have expired. Take them off the shelf.', 'stock', 0, ['owner', 'manager', 'pharmacist', 'store']);
            }), (int) $branch);
        }

        return $rows->count();
    }

    /** @param list<int> $batches */
    public static function sellFirst(array $batches, bool $on): void
    {
        foreach ($batches as $id) {
            Shop::get('batches', $id);
        }
        Shop::table('batches')->whereIn('id', $batches)->update(['sell_first_at' => $on ? now() : null, 'changed_at' => now()]);
    }

    /**
     * F055. Nothing leaves the stock without how, who saw it and a yes from the owner or manager.
     *
     * @param  array{method: string, witness: string, lines: list<array{batch_id: int, qty: int, place?: string}>}  $in
     * @return array<string, mixed>
     */
    public static function destroy(array $in, bool $approved = false): array
    {
        return Books::tx(function () use ($in, $approved): array {
            $method = trim((string) ($in['method'] ?? ''));
            $witness = trim((string) ($in['witness'] ?? ''));
            $method !== '' && $witness !== '' || throw new Fail('REASON', 'কীভাবে ধ্বংস হলো ও সাক্ষীর নাম লিখুন।', 'Write how it was destroyed and who saw it.');
            $lines = [];
            $total = 0;
            foreach ((array) ($in['lines'] ?? []) as $line) {
                $batch = Stock::batch((int) $line['batch_id']);
                $qty = (int) $line['qty'];
                $qty > 0 || throw new Fail('BAD_QTY', 'পরিমাণ লিখুন।', 'Write the quantity.');
                $value = Calc::worth($qty, $batch->cost_total, $batch->cost_qty);
                $lines[] = ['batch_id' => (int) $batch->id, 'product_id' => (int) $batch->product_id, 'name' => trim("$batch->name $batch->strength"), 'batch' => $batch->batch_no, 'exp' => $batch->exp, 'qty' => $qty, 'place' => in_array($line['place'] ?? 'held', ['shelf', 'held', 'claim'], true) ? ($line['place'] ?? 'held') : 'held', 'value' => $value, 'strip' => $batch->strip_size];
                $total += $value;
            }
            $lines !== [] || throw new Fail('EMPTY', 'কোন ব্যাচ ধ্বংস হলো বাছুন।', 'Choose the batches.');
            if (! $approved && ! Roles::may('stock.approve')) {
                $id = Shop::insert('approvals', ['branch_id' => Shop::branch(), 'kind' => 'destroy', 'payload' => $in, 'summary' => 'ধ্বংস: '.implode(', ', array_slice(array_column($lines, 'name'), 0, 5)), 'amount' => $total, 'asked_by' => Shop::staff()->id, 'reason' => $method, 'at' => now()]);
                Notices::add("approval:$id", 1, Shop::staff()->name.' ওষুধ ধ্বংসের অনুমতি চেয়েছেন।', Shop::staff()->name.' asks to destroy medicine.', 'owner/approvals', $total, ['owner', 'manager']);

                return ['waiting' => $id];
            }
            $id = Shop::insert('destructions', ['branch_id' => Shop::branch(), 'method' => mb_substr($method, 0, 200), 'witness' => mb_substr($witness, 0, 200), 'lines' => $lines, 'value' => $total, 'staff_id' => Shop::staff()->id, 'day' => Shop::day(), 'at' => now()]);
            [$expired, $other] = [0, 0];
            foreach ($lines as $line) {
                $value = Stock::move($line['batch_id'], -$line['qty'], 'destroyed', $line['place'], ['type' => 'destruction', 'id' => $id, 'note' => $method]);
                $line['exp'] !== null && $line['exp'] < Shop::today() ? $expired += $value : $other += $value;
            }
            Books::post('destroy', [['5100', $expired], ['5110', $other], ['1200', -$expired - $other]], 'destruction', $id, $method);
            Audit::add('stock.destroy', 'destructions', $id, null, ['value' => $total], $method, ! $approved);

            return ['id' => $id];
        });
    }

    // ------------------------------------------------------------------ fridge, room and power (F063, F064)

    /** @return array<string, mixed> */
    public static function temperature(?int $shelf, int $tenths, string $source = 'hand', bool $known = false): array
    {
        $tenths > -500 && $tenths < 700 || throw new Fail('BAD_DEGREES', 'তাপমাত্রা ঠিক করে লিখুন, যেমন ৪.৫।', 'Correct the temperature, such as 4.5.');
        $place = $shelf === null ? null : Shop::get('shelves', $shelf);
        $fridge = $place?->kind === 'fridge';
        $outside = self::outside($shelf, $tenths);
        $id = Shop::insert('temperatures', ['branch_id' => Shop::branch(), 'shelf_id' => $shelf, 'tenths' => $tenths, 'outside' => $outside, 'source' => $source, 'staff_id' => Shop::staffId(), 'at' => now()]);
        if ($outside && ! $known) {
            $risk = $fridge ? self::atRisk() : [];
            Notices::add("temp:$id", 1, ($place->name ?? 'ঘর').': তাপমাত্রা '.Say::bn(number_format($tenths / 10, 1)).'°। '.($fridge ? count($risk).'টি ব্যাচ ঝুঁকিতে, ফার্মাসিস্টের সিদ্ধান্ত লিখুন।' : 'সীমার বাইরে।'), ($place->name ?? 'Room').': '.number_format($tenths / 10, 1).'°, outside the limit.', 'stock/fridge', array_sum(array_column($risk, 'value')), ['owner', 'manager', 'pharmacist']);
        }

        return ['id' => $id, 'outside' => $outside];
    }

    public static function outside(?int $shelf, int $tenths): bool
    {
        return $shelf !== null && Shop::get('shelves', $shelf)->kind === 'fridge'
            ? $tenths < (int) Shop::setting('fridge_min') || $tenths > (int) Shop::setting('fridge_max') : $tenths > (int) Shop::setting('room_max');
    }

    /** Cold medicine in this branch now. @return list<array<string, mixed>> */
    public static function atRisk(): array
    {
        return Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where(['stock.branch_id' => Shop::branch(), 'products.cold' => true])->where('stock.qty', '>', 0)->whereIn('stock.place', ['shelf', 'held'])
            ->get(['batches.id', 'products.name', 'products.strength', 'products.form', 'products.strip_size', 'batches.batch_no', 'batches.exp', 'stock.qty', 'stock.place', 'batches.mrp', 'batches.pack', 'batches.cost_total', 'batches.cost_qty'])
            ->map(fn (object $b): array => ['id' => $b->id, 'name' => $b->name, 'strength' => $b->strength, 'form' => $b->form, 'strip_size' => $b->strip_size, 'batch_no' => $b->batch_no, 'exp' => $b->exp, 'qty' => $b->qty, 'place' => $b->place, 'value' => Calc::worth($b->qty, $b->cost_total, $b->cost_qty)])->all();
    }

    /** What the pharmacist decided about the batches: keep selling, keep apart, or destroy. */
    public static function decideRisk(string $table, int $id, string $decision, array $hold): void
    {
        Roles::need('rx.check');
        trim($decision) !== '' || throw new Fail('REASON', 'সিদ্ধান্ত লিখুন।', 'Write the decision.');
        Books::tx(function () use ($table, $id, $decision, $hold): void {
            Shop::get($table, $id, true);
            Shop::table($table)->where('id', $id)->update($table === 'temperatures' ? ['decision' => mb_substr($decision, 0, 500), 'decided_by' => Shop::staff()->id] : ['decision' => mb_substr($decision, 0, 500)]);
            foreach ($hold as $batch) {
                $row = Shop::table('stock')->where(['branch_id' => Shop::branch(), 'batch_id' => Shop::get('batches', $batch)->id, 'place' => 'shelf'])->first();
                if ($row !== null && $row->qty > 0) {
                    Stock::shift((int) $batch, (int) $row->qty, 'shelf', 'held', 'held', ['type' => $table === 'temperatures' ? 'temperature' : 'outage', 'id' => $id, 'note' => $decision]);
                }
            }
            Audit::add('cold.decision', $table, $id, null, ['held' => $hold], $decision);
            Notices::done($table === 'temperatures' ? "temp:$id" : "outage:$id");
        });
    }

    // ------------------------------------------------------------------ recall (F065)

    /** Stops a batch in every branch at once. @return array<string, mixed> */
    public static function recall(int $product, string $batchNo, string $reason, ?string $source = null): array
    {
        $batchNo = trim($batchNo);
        $batchNo !== '' && trim($reason) !== '' || throw new Fail('REASON', 'ব্যাচ নম্বর ও কারণ লিখুন।', 'Write the batch number and the reason.');

        return Books::tx(function () use ($product, $batchNo, $reason, $source): array {
            Shop::get('products', $product);
            $id = Shop::insert('recalls', ['product_id' => $product, 'batch_no' => mb_substr($batchNo, 0, 60), 'reason' => mb_substr($reason, 0, 500), 'source' => $source, 'staff_id' => Shop::staffId(), 'at' => now()]);
            Shop::table('batches')->where(['product_id' => $product, 'batch_no' => $batchNo])->update(['state' => 'recalled', 'state_reason' => mb_substr($reason, 0, 300), 'changed_at' => now()]);
            Audit::add('batch.recall', 'recalls', $id, null, ['product' => $product, 'batch' => $batchNo], $reason);

            return self::recalled($id);
        });
    }

    /** One page: how many are left, where, and who has them at home. @return array<string, mixed> */
    public static function recalled(int $id): array
    {
        $r = Shop::get('recalls', $id);
        $p = Shop::get('products', $r->product_id);
        $batches = Shop::table('batches')->where(['product_id' => $r->product_id, 'batch_no' => $r->batch_no])->pluck('id')->all();
        $left = Shop::table('stock')->join('branches', 'branches.id', '=', 'stock.branch_id')->whereIn('batch_id', $batches)->where('qty', '>', 0)->get(['branches.name as branch', 'stock.branch_id', 'stock.place', 'stock.qty'])->all();
        $sold = Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->leftJoin('customers', 'customers.id', '=', 'bills.customer_id')->join('branches', 'branches.id', '=', 'bills.branch_id')->whereIn('bill_lines.batch_id', $batches)->whereColumn('bill_lines.qty', '>', 'bill_lines.returned')->where('bills.state', '!=', 'void')->orderByDesc('bills.id')->limit(1000)
            ->get(['bills.id', 'bills.memo_no', 'bills.day', 'bill_lines.qty', 'bill_lines.returned', 'bills.customer_name', 'customers.phone', 'branches.name as branch'])
            ->map(fn (object $s): array => ['bill_id' => $s->id, 'memo_no' => $s->memo_no, 'day' => $s->day, 'qty' => $s->qty - $s->returned, 'name' => \App\Support\Vault::open($s->customer_name), 'phone' => \App\Support\Vault::open($s->phone), 'branch' => $s->branch])->all();

        return ['id' => $r->id, 'product' => ['id' => $p->id, 'name' => $p->name, 'strength' => $p->strength, 'form' => $p->form, 'strip_size' => $p->strip_size], 'batch_no' => $r->batch_no, 'reason' => $r->reason, 'source' => $r->source, 'at' => $r->at, 'left' => $left, 'sold' => $sold, 'sold_qty' => array_sum(array_column($sold, 'qty')), 'left_qty' => array_sum(array_map(fn (object $l): int => (int) $l->qty, $left))];
    }
}
