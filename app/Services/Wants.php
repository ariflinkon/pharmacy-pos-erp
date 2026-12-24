<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;

/** F023: asked for and not there. */
final class Wants
{
    /** @param array<string, mixed> $in @return array<string, mixed> */
    public static function add(array $in): array
    {
        return Once::run($in['uuid'] ?? null, 'want', function () use ($in): array {
            $product = ! empty($in['product_id']) ? Shop::get('products', $in['product_id']) : (! empty($in['medicine_id']) ? Catalog::ensure((int) $in['medicine_id']) : null);
            $name = $product !== null ? trim($product->name.' '.$product->strength) : trim((string) ($in['name'] ?? ''));
            $name !== '' || throw new Fail('NO_NAME', 'কোন ওষুধ চেয়েছিলেন লিখুন।', 'Write what was asked for.');
            $qty = max(1, (int) ($in['qty'] ?? 1));
            $value = $product?->mrp === null ? 0 : \App\Domain\Calc::linePrice($qty, (int) $product->mrp, (int) $product->strip_size);
            $customer = empty($in['customer']) ? null : People::customer((array) $in['customer'])->id;
            $id = Shop::insert('wants', ['branch_id' => Shop::branch(), 'product_id' => $product->id ?? null, 'name' => mb_substr($name, 0, 200), 'qty' => $qty, 'value' => $value, 'customer_id' => $customer, 'staff_id' => Shop::staff()->id, 'day' => Shop::day(), 'at' => now()]);

            return ['id' => $id];
        });
    }

    /** What to bring first: the most asked for, with the money that was missed. @return list<array<string, mixed>> */
    public static function list(): array
    {
        return Shop::table('wants')->where('branch_id', Shop::branch())->whereIn('state', ['open', 'ordered', 'arrived'])->groupBy('name', 'product_id', 'state')
            ->selectRaw('name, product_id, state, count(*) as times, sum(qty) as qty, sum(value) as value, max(day) as last, sum(customer_id is not null) as waiting')->orderByDesc('value')->orderByDesc('times')->limit(300)->get()
            ->map(fn (object $w): array => ['times' => (int) $w->times, 'qty' => (int) $w->qty, 'value' => (int) $w->value, 'waiting' => (int) $w->waiting] + (array) $w)->all();
    }

    /** Called when goods come in: customers who asked can be told. */
    public static function arrived(int $product): void
    {
        Shop::table('wants')->where('product_id', $product)->whereIn('state', ['open', 'ordered'])->update(['state' => 'arrived']);
    }
}
