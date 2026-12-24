<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;

/** Medicine that goes back to the company (F054): listed, sent, taken by the representative, granted in part, and settled. */
final class Claims
{
    public const FLOW = ['list' => ['sent', 'void'], 'sent' => ['taken', 'refused'], 'taken' => ['granted', 'refused'], 'granted' => ['settled'], 'refused' => [], 'settled' => [], 'void' => []];

    /**
     * Makes one claim for each company. The goods leave the shelf at once.
     *
     * @param  array{supplier_id?: ?int, lines: list<array{batch_id: int, qty: int, place?: string}>}  $in
     * @return list<int>
     */
    public static function make(array $in): array
    {
        return Books::tx(function () use ($in): array {
            $groups = [];
            foreach ((array) ($in['lines'] ?? []) as $line) {
                $batch = Shop::get('batches', $line['batch_id'] ?? 0);
                $to = $batch->supplier_id ?? ($in['supplier_id'] ?? null) ?? throw new Fail('NO_SUPPLIER', "ব্যাচ {$batch->batch_no}: কোন কোম্পানিতে ফেরত যাবে বাছুন।", "Batch {$batch->batch_no}: choose the company it goes back to.", 422, ['batch_id' => $batch->id]);
                $groups[(int) $to][] = [$batch, (int) $line['qty'], in_array($line['place'] ?? '', ['held', 'shelf'], true) ? $line['place'] : 'shelf'];
            }
            $groups !== [] || throw new Fail('EMPTY', 'কোন ব্যাচ ফেরত যাবে বাছুন।', 'Choose the batches.');
            $made = [];
            foreach ($groups as $supplier => $lines) {
                Shop::get('suppliers', $supplier);
                $id = Shop::insert('claims', ['branch_id' => Shop::branch(), 'supplier_id' => $supplier, 'no' => 'CL-'.str_pad((string) (1 + Shop::table('claims')->count()), 4, '0', STR_PAD_LEFT), 'staff_id' => Shop::staff()->id, 'created_at' => now(), 'updated_at' => now()]);
                $total = 0;
                foreach ($lines as [$batch, $qty, $place]) {
                    $qty > 0 || throw new Fail('BAD_QTY', 'পরিমাণ লিখুন।', 'Write the quantity.');
                    Stock::shift((int) $batch->id, $qty, $place, 'claim', 'claim', ['type' => 'claim', 'id' => $id]);
                    $value = Calc::worth($qty, $batch->cost_total, $batch->cost_qty);
                    Shop::insert('claim_lines', ['claim_id' => $id, 'batch_id' => $batch->id, 'qty' => $qty, 'value' => $value]);
                    $total += $value;
                }
                Shop::table('claims')->where('id', $id)->update(['amount' => $total]);
                Audit::add('claim.make', 'claims', $id, null, ['amount' => $total]);
                $made[] = $id;
            }

            return $made;
        });
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public static function step(int $id, string $to, array $in = []): array
    {
        Books::tx(function () use ($id, $to, $in): void {
            $c = Shop::get('claims', $id, true);
            in_array($to, self::FLOW[$c->state], true) || throw Fail::flow($c->state, $to);
            $lines = Shop::table('claim_lines')->where('claim_id', $id)->get();
            $set = ['state' => $to, 'updated_at' => now(), 'note' => isset($in['note']) ? mb_substr((string) $in['note'], 0, 500) : $c->note];
            $ref = ['type' => 'claim', 'id' => $id, 'branch' => (int) $c->branch_id];
            if ($to === 'void' || ($to === 'refused' && $c->state === 'sent')) {
                // It never left the shop, so it goes to "kept apart", not back on sale.
                foreach ($lines as $l) {
                    Stock::shift((int) $l->batch_id, (int) $l->qty, 'claim', 'held', 'claim_back', $ref);
                }
            }
            if ($to === 'taken') {
                $set['taken_by'] = mb_substr(trim((string) ($in['taken_by'] ?? '')), 0, 120) ?: throw new Fail('NO_NAME', 'কে মাল নিয়ে গেলেন তাঁর নাম লিখুন।', 'Write who took the goods.');
                $value = 0;
                foreach ($lines as $l) {
                    $value += Stock::move((int) $l->batch_id, -$l->qty, 'claim_taken', 'claim', $ref);
                }
                $set['amount'] = $value;
                Books::post('claim', [['1300', $value, 'party' => 'supplier', 'id' => $c->supplier_id], ['1200', -$value]], 'claim', $id);
            }
            if ($to === 'granted') {
                $bp = max(0, min(10000, (int) ($in['bp'] ?? 0)));
                $sum = Calc::claim((int) $c->amount, $bp);
                $set += ['granted_bp' => $bp, 'due' => $sum['due'], 'loss' => $sum['loss']];
                Books::post('claim_loss', [['5200', $sum['loss']], ['1300', -$sum['loss'], 'party' => 'supplier', 'id' => $c->supplier_id]], 'claim', $id, 'কোম্পানি যে অংশ দেবে না');
            }
            if ($to === 'refused' && $c->state === 'taken') {
                $set += ['loss' => $c->amount];
                Books::post('claim_loss', [['5200', $c->amount], ['1300', -$c->amount, 'party' => 'supplier', 'id' => $c->supplier_id]], 'claim', $id, 'কোম্পানি ফেরত নেয়নি');
            }
            if ($to === 'settled') {
                $set += self::settle($c, $in);
            }
            Shop::table('claims')->where('id', $id)->update($set);
            Audit::add("claim.$to", 'claims', $id, ['state' => $c->state], array_intersect_key($set, ['due' => 1, 'loss' => 1, 'received' => 1, 'taken_by' => 1]));
        });

        return self::show($id);
    }

    /** As money, as other goods, or taken off what the shop owes. What does not come is a loss. @param array<string, mixed> $in @return array<string, int> */
    private static function settle(object $c, array $in): array
    {
        $got = max(0, min((int) $c->due, (int) ($in['received'] ?? $c->due)));
        $lines = match ($in['how'] ?? '') {
            'money' => [['1000', $got, 'money' => Shop::get('money_accounts', $in['money_account_id'] ?? Books::moneyFor('cash'))->id]],
            'debt' => [['2000', $got, 'party' => 'supplier', 'id' => $c->supplier_id]],
            'goods' => [],
            default => throw new Fail('BAD_KIND', 'টাকা, মাল বদল না দেনা থেকে বাদ, বাছুন।', 'Choose money, goods or off the debt.'),
        };
        if (($in['how'] ?? '') === 'goods') {
            $new = (array) ($in['batch'] ?? []);
            $product = Shop::get('products', $new['product_id'] ?? 0);
            $qty = (int) ($new['qty'] ?? 0);
            $qty > 0 && filled($new['batch_no'] ?? null) && (int) ($new['mrp'] ?? 0) > 0 || throw new Fail('BAD_QTY', 'বদলে আসা মালের ব্যাচ, মেয়াদ, দাম ও পরিমাণ লিখুন।', 'Write the batch, expiry, price and quantity of the goods that came.');
            $exp = Calc::expiryDay((string) ($new['exp'] ?? '')) ?? throw new Fail('BAD_DATE', 'মেয়াদ লিখুন, যেমন 06/27।', 'Write the expiry, such as 06/27.');
            $batch = Stock::makeBatch($product, ['batch_no' => trim((string) $new['batch_no']), 'exp' => $exp, 'mrp' => (int) $new['mrp'], 'pack' => $product->strip_size, 'cost_total' => $got, 'cost_qty' => $qty, 'supplier_id' => (int) $c->supplier_id]);
            $value = Stock::move($batch, $qty, 'claim_goods', 'shelf', ['type' => 'claim', 'id' => (int) $c->id, 'branch' => (int) $c->branch_id]);
            $product->schedule === 'antibiotic' && Stock::register('antibiotic', $qty, Stock::batch($batch), ['type' => 'claim', 'id' => (int) $c->id, 'reason' => 'purchase', 'extra' => ['supplier' => Shop::get('suppliers', $c->supplier_id)->name]]);
            $lines = [['1200', $value]];
            $got = $value;
        }
        $lost = $c->due - $got;
        Books::post('claim_settled', [...$lines, ['5200', $lost], ['1300', -$c->due, 'party' => 'supplier', 'id' => $c->supplier_id]], 'claim', (int) $c->id);

        return ['received' => $got, 'loss' => $c->loss + $lost];
    }

    /** @return array<string, mixed> */
    public static function show(int $id): array
    {
        $c = Shop::get('claims', $id);

        return (array) $c + ['supplier' => Shop::get('suppliers', $c->supplier_id)->name, 'next' => self::FLOW[$c->state],
            'lines' => Shop::table('claim_lines')->join('batches', 'batches.id', '=', 'claim_lines.batch_id')->join('products', 'products.id', '=', 'batches.product_id')->where('claim_id', $id)->get(['claim_lines.id', 'claim_lines.qty', 'claim_lines.value', 'batches.batch_no', 'batches.exp', 'products.id as product_id', 'products.name', 'products.strength', 'products.form', 'products.strip_size'])->all()];
    }
}
