<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Roles;
use App\Support\Shop;

/** F051, F052: what expires when, how much money is in it, and what will not be sold in time. */
final class Rack
{
    /** @return array<string, mixed> */
    public static function show(int $months = 12): array
    {
        $today = Shop::today();
        $end = date('Y-m-t', strtotime(substr($today, 0, 8).'01 +'.($months - 1).' months'));
        $cost = Roles::may('cost');
        $rows = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->leftJoin('suppliers', 'suppliers.id', '=', 'batches.supplier_id')
            ->where(['stock.branch_id' => Shop::branch()])->whereIn('stock.place', ['shelf', 'held'])->where('stock.qty', '>', 0)->whereNotNull('batches.exp')->where('batches.exp', '<=', $end)->orderBy('batches.exp')
            ->get(['batches.id', 'batches.product_id', 'products.name', 'products.strength', 'products.form', 'products.schedule', 'products.cold', 'products.company', 'batches.batch_no', 'batches.exp', 'batches.mrp', 'batches.pack', 'batches.strip_size', 'batches.cost_total', 'batches.cost_qty', 'stock.qty', 'stock.place', 'batches.state', 'batches.supplier_id',
                'suppliers.name as supplier', 'suppliers.return_before_days', 'suppliers.return_after_days', 'suppliers.return_bp', 'suppliers.alert_days']);
        $speed = Speed::of(Shop::branch(), $rows->pluck('product_id')->unique()->values()->all());
        $before = [];                                                   // pieces of the same medicine that go out earlier
        $out = [];
        foreach ($rows as $b) {
            $left = Calc::daysBetween($today, $b->exp);
            $perDay = $speed[$b->product_id]['per_day'] ?? 0.0;
            $first = $before[$b->product_id] ?? 0;
            $remain = $b->exp < $today || $b->place === 'held' ? $b->qty : max(0, min($b->qty, Calc::willRemain($first + $b->qty, $perDay, $left + 1)));
            $b->exp >= $today && $b->place === 'shelf' && $before[$b->product_id] = $first + $b->qty;
            // The company takes it back from so many days before the expiry until so many days after it.
            $takes = $b->supplier_id !== null && $b->return_bp > 0 && $left <= $b->return_before_days && $left >= -$b->return_after_days;
            $levels = json_decode($b->alert_days ?? 'null', true) ?: (array) Shop::setting('alert_days');
            $value = $cost ? Calc::worth($b->qty, $b->cost_total, $b->cost_qty) : Calc::linePrice($b->qty, $b->mrp, $b->pack);
            $out[] = ['id' => $b->id, 'product_id' => $b->product_id, 'name' => $b->name, 'strength' => $b->strength, 'form' => $b->form, 'schedule' => $b->schedule, 'cold' => $b->cold, 'company' => $b->company, 'batch_no' => $b->batch_no, 'exp' => $b->exp, 'qty' => $b->qty, 'strip_size' => $b->strip_size, 'place' => $b->place,
                'value' => $value, 'days' => $left, 'remain' => $remain, 'supplier_id' => $b->supplier_id, 'supplier' => $b->supplier, 'takes_back' => $takes, 'return_from' => $b->supplier_id === null ? null : Calc::addDays($b->exp, -$b->return_before_days), 'return_until' => $b->supplier_id === null ? null : Calc::addDays($b->exp, $b->return_after_days),
                'alert' => collect($levels)->filter(fn (int $d): bool => $left <= $d)->min(),
                // Which of the three ways fits: back to the company, to a branch that sells it, or sell it first.
                'advice' => match (true) { $remain === 0 => null, $takes => 'claim', $left < 0 => 'destroy', default => 'first' }];
        }

        return ['today' => $today, 'by_cost' => $cost, 'batches' => $out, 'first' => array_map('intval', Shop::table('batches')->whereNotNull('sell_first_at')->pluck('id')->all())];
    }
}
