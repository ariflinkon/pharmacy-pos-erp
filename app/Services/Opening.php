<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;

/** Stock that was there before the software: entered shelf by shelf, or at the moment the first strip is sold (F115, F116). */
final class Opening
{
    /**
     * @param  array{uuid?: string, batch_no?: string, exp?: ?string, mrp?: int, pack?: int, qty?: int, cost?: ?int}  $in  cost is for one pack; without it the usual trade price is not guessed, it stays 0 and is marked
     * @return int the batch
     */
    public static function batch(object $product, array $in): int
    {
        return (int) Once::run($in['uuid'] ?? null, 'opening', function () use ($product, $in): array {
            $mrp = (int) ($in['mrp'] ?? 0);
            $qty = (int) ($in['qty'] ?? 0);
            $mrp > 0 || throw new Fail('NO_MRP', "{$product->name}: প্যাকেটের দাম (MRP) লিখুন।", "{$product->name}: write the MRP on the pack.");
            $qty > 0 || throw new Fail('BAD_QTY', "{$product->name}: এখন কয়টি আছে লিখুন।", "{$product->name}: write how many there are now.");
            $exp = self::expiry($product, $in['exp'] ?? null);
            $pack = max(1, (int) ($in['pack'] ?? $product->strip_size));
            $cost = max(0, (int) ($in['cost'] ?? 0));
            $total = intdiv($cost * $qty, $pack);
            $id = Stock::makeBatch($product, ['batch_no' => trim((string) ($in['batch_no'] ?? '')) ?: '-', 'exp' => $exp, 'mrp' => $mrp, 'pack' => $pack, 'cost_total' => $total, 'cost_qty' => $qty]);
            $value = Stock::move($id, $qty, 'opening', 'shelf', ['type' => 'opening', 'id' => $id]);
            Books::post('opening', [['1200', $value], ['3200', -$value]], 'opening', $id);
            Shop::table('products')->where('id', $product->id)->update(['mrp' => $mrp, 'changed_at' => now()]);

            return ['batch_id' => $id];
        })['batch_id'];
    }

    public static function expiry(object $product, ?string $text): ?string
    {
        if (blank($text)) {
            in_array($product->kind, ['device', 'surgical', 'sanitary', 'cosmetic', 'food'], true) || throw new Fail('NO_EXPIRY', "{$product->name}: মেয়াদ লিখুন, যেমন 01/2028।", "{$product->name}: write the expiry, such as 01/2028.");

            return null;
        }

        return Calc::expiryDay((string) $text) ?? throw new Fail('BAD_EXPIRY', "{$product->name}: মেয়াদ বোঝা যায়নি। 01/2028 ধাঁচে লিখুন।", "{$product->name}: the expiry cannot be read. Write it like 01/2028.");
    }
}
