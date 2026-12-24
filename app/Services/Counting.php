<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;

/**
 * F056. A shelf is counted while the shop sells. What the books say is written down at the moment a batch is counted, so what
 * is sold before or after it does not disturb the difference. The person who counts never sees the figure of the books.
 */
final class Counting
{
    /** @return array<string, mixed> */
    public static function start(?int $shelf, string $kind = 'shelf', ?array $products = null): array
    {
        return Books::tx(function () use ($shelf, $kind, $products): array {
            if ($kind === 'controlled') {
                $products = Shop::table('products')->where('schedule', 'controlled')->pluck('id')->all();
            } elseif ($shelf !== null) {
                $products = Shop::table('product_shelves')->where('shelf_id', Shop::get('shelves', $shelf)->id)->pluck('product_id')->all();
            }
            $open = Shop::table('counts')->where(['branch_id' => Shop::branch(), 'state' => 'open', 'kind' => $kind])->when($shelf, fn ($q) => $q->where('shelf_id', $shelf), fn ($q) => $q->whereNull('shelf_id'))->first();
            if ($open !== null && $products === null) {
                return self::show((int) $open->id);
            }
            $id = $open->id ?? Shop::insert('counts', ['branch_id' => Shop::branch(), 'shelf_id' => $shelf, 'kind' => $kind, 'state' => 'open', 'staff_id' => Shop::staff()->id, 'at' => now()]);
            foreach (Shop::table('stock')->where(['branch_id' => Shop::branch(), 'place' => 'shelf'])->where('qty', '>', 0)->whereIn('product_id', $products ?? [])->pluck('batch_id') as $batch) {
                Shop::insertOnce('count_lines', ['count_id' => $id, 'batch_id' => $batch]);
            }

            return self::show((int) $id);
        });
    }

    /** @return array<string, mixed> without what the books say, unless the count is over or the person may approve */
    public static function show(int $id): array
    {
        $c = Shop::get('counts', $id);
        $see = $c->state !== 'open' && Roles::may('stock.approve');
        $lines = Shop::table('count_lines')->join('batches', 'batches.id', '=', 'count_lines.batch_id')->join('products', 'products.id', '=', 'batches.product_id')->leftJoin('staff', 'staff.id', '=', 'count_lines.staff_id')->where('count_id', $id)->orderBy('products.name')->orderBy('batches.exp')
            ->get(['count_lines.batch_id', 'count_lines.counted', 'count_lines.expected', 'count_lines.difference', 'count_lines.at', 'staff.name as by', 'products.id as product_id', 'products.name', 'products.strength', 'products.form', 'products.schedule', 'products.cold', 'batches.strip_size', 'batches.box_size', 'batches.batch_no', 'batches.exp', 'batches.cost_total', 'batches.cost_qty'])
            ->map(function (object $l) use ($see): array {
                $value = $l->difference === null ? 0 : ($l->difference < 0 ? -1 : 1) * Calc::worth(abs($l->difference), $l->cost_total, $l->cost_qty);
                $out = array_diff_key((array) $l, ['cost_total' => 1, 'cost_qty' => 1, 'expected' => 1, 'difference' => 1]);

                return $see ? $out + ['expected' => $l->expected, 'difference' => $l->difference, 'value' => $value] : $out;
            })->all();

        return ['id' => $c->id, 'kind' => $c->kind, 'state' => $c->state, 'shelf_id' => $c->shelf_id, 'shelf' => $c->shelf_id ? Shop::get('shelves', $c->shelf_id)->name : null, 'at' => $c->at, 'lines' => $lines];
    }

    public static function put(int $id, int $batch, int $counted): void
    {
        $counted >= 0 || throw new Fail('BAD_QTY', 'কয়টি গুনলেন লিখুন।', 'Write how many you counted.');
        Books::tx(function () use ($id, $batch, $counted): void {
            $c = Shop::get('counts', $id, true);
            $c->state === 'open' || throw Fail::flow($c->state, 'open');
            Shop::get('batches', $batch);
            // The row of the stock is locked, so no sale slips in between reading and writing.
            $expected = (int) Shop::table('stock')->where(['branch_id' => $c->branch_id, 'batch_id' => $batch, 'place' => 'shelf'])->lockForUpdate()->value('qty');
            $row = ['counted' => $counted, 'expected' => $expected, 'difference' => $counted - $expected, 'staff_id' => Shop::staff()->id, 'at' => now()];
            $have = Shop::table('count_lines')->where(['count_id' => $id, 'batch_id' => $batch])->first();
            $have === null ? Shop::insert('count_lines', $row + ['count_id' => $id, 'batch_id' => $batch]) : Shop::table('count_lines')->where('id', $have->id)->update($row);
        });
    }

    /** @return array<string, mixed> */
    public static function finish(int $id): array
    {
        return Books::tx(function () use ($id): array {
            $c = Shop::get('counts', $id, true);
            $c->state === 'open' || throw Fail::flow($c->state, 'done');
            $lines = Shop::table('count_lines')->join('batches', 'batches.id', '=', 'count_lines.batch_id')->join('products', 'products.id', '=', 'batches.product_id')->where('count_id', $id)->whereNotNull('counted')->get(['count_lines.*', 'batches.cost_total', 'batches.cost_qty', 'products.name', 'products.schedule']);
            $lines->isNotEmpty() || throw new Fail('EMPTY', 'এখনো কিছু গোনা হয়নি।', 'Nothing has been counted yet.');
            $off = $lines->filter(fn (object $l): bool => (int) $l->difference !== 0);
            $value = $off->sum(fn (object $l): int => Calc::worth(abs($l->difference), $l->cost_total, $l->cost_qty));
            // F080: a difference in controlled medicine is told to the owner at once.
            if ($off->contains(fn (object $l): bool => $l->schedule === 'controlled')) {
                Notices::add("controlled:$id", 1, 'নিয়ন্ত্রিত ওষুধের গণনা মেলেনি: '.$off->where('schedule', 'controlled')->pluck('name')->unique()->implode(', '), 'A count of controlled medicine does not match.', 'stock/count', $value, ['owner', 'pharmacist']);
            }
            if ($off->isEmpty()) {
                Shop::table('counts')->where('id', $id)->update(['state' => 'done', 'done_at' => now()]);

                return ['ok' => true, 'differences' => 0];
            }
            $ask = Shop::insert('approvals', ['branch_id' => Shop::branch(), 'kind' => 'count', 'payload' => ['count' => $id], 'summary' => 'গণনার পার্থক্য: '.$off->map(fn (object $l): string => $l->name.' '.($l->difference > 0 ? '+' : '').$l->difference)->take(6)->implode(', '), 'amount' => $value, 'asked_by' => Shop::staff()->id, 'at' => now()]);
            Shop::table('counts')->where('id', $id)->update(['state' => 'wait', 'done_at' => now()]);
            Notices::add("approval:$ask", 2, 'গণনায় '.$off->count().'টি ব্যাচে পার্থক্য, অনুমোদন দরকার।', 'A count found '.$off->count().' differences that need approval.', 'owner/approvals', $value, ['owner', 'manager']);

            return ['ok' => true, 'differences' => $off->count(), 'waiting' => $ask];
        });
    }

    /** After the approval: only the difference is moved, never the figure set, so sales since then stay right. @return array<string, mixed> */
    public static function apply(int $id): array
    {
        $c = Shop::get('counts', $id, true);
        $c->state === 'wait' || throw Fail::flow($c->state, 'done');
        $sum = 0;
        foreach (Shop::table('count_lines')->where('count_id', $id)->whereNotNull('difference')->where('difference', '!=', 0)->get() as $l) {
            $left = (int) Shop::table('stock')->where(['branch_id' => $c->branch_id, 'batch_id' => $l->batch_id, 'place' => 'shelf'])->lockForUpdate()->value('qty');
            $move = max((int) $l->difference, -$left);
            $value = Stock::move((int) $l->batch_id, $move, 'count', 'shelf', ['type' => 'count', 'id' => $id, 'branch' => (int) $c->branch_id]);
            $sum += $move < 0 ? $value : -$value;
        }
        Books::post('count', [['5110', $sum], ['1200', -$sum]], 'count', $id);
        Shop::table('counts')->where('id', $id)->update(['state' => 'done']);
        Audit::add('count.apply', 'counts', $id, null, ['value' => $sum]);
        Notices::done("controlled:$id");

        return ['ok' => true];
    }
}
