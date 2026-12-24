<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** How fast a medicine goes. Days without any stock are left out, since nobody could buy it then (F058). */
final class Speed
{
    public const DAYS = 90;

    /**
     * @param  list<int>|null  $only
     * @return array<int, array{sold: int, days: int, out: int, per_day: float}> by product, only those that sold or were moved
     */
    public static function of(int $branch, ?array $only = null, int $days = self::DAYS, ?string $to = null): array
    {
        $to ??= Shop::today();
        $from = Calc::addDays($to, -$days + 1);
        $have = Shop::table('stock')->where(['branch_id' => $branch, 'place' => 'shelf'])->when($only !== null, fn ($q) => $q->whereIn('product_id', $only))->groupBy('product_id')->selectRaw('product_id, sum(qty) as q')->pluck('q', 'product_id')->map(fn ($q): int => (int) $q)->all();
        $moves = Shop::table('stock_moves')->where(['branch_id' => $branch, 'place' => 'shelf'])->where('day', '>=', $from)->when($only !== null, fn ($q) => $q->whereIn('product_id', $only))
            ->groupBy('product_id', 'day')->orderByDesc('day')->get(['product_id', 'day', DB::raw('sum(qty) as net'), DB::raw("sum(if(reason in ('sale', 'return', 'void', 'shortage'), -qty, 0)) as sold")]);
        $first = Shop::table('stock_moves')->where(['branch_id' => $branch, 'place' => 'shelf'])->when($only !== null, fn ($q) => $q->whereIn('product_id', $only))->groupBy('product_id')->selectRaw('product_id, min(day) as d')->pluck('d', 'product_id');
        $out = [];
        foreach ($moves->groupBy('product_id') as $product => $rows) {
            $after = $have[$product] ?? 0;                              // what was there at the end of the day, going back in time
            $begin = max($from, (string) $first[$product]);
            $until = $to;
            $empty = 0;
            $sold = 0;
            foreach ($rows as $row) {
                if ($row->day > $to) {
                    $after -= (int) $row->net;

                    continue;
                }
                $after <= 0 && $empty += max(0, Calc::daysBetween($row->day, $until));
                $sold += (int) $row->sold;
                $after -= (int) $row->net;
                // A day that began and ended empty and sold nothing was a day without stock.
                if ($after <= 0 && (int) $row->sold === 0 && (int) $row->net === 0) {
                    $empty++;
                }
                $until = Calc::addDays($row->day, -1);
            }
            $after <= 0 && $until >= $begin && $empty += Calc::daysBetween($begin, $until) + 1;
            $span = Calc::daysBetween($begin, $to) + 1;
            $empty = min($empty, $span - 1);
            $out[(int) $product] = ['sold' => max(0, $sold), 'days' => $span, 'out' => max(0, $empty), 'per_day' => max(0, $sold) / max(1, $span - max(0, $empty))];
        }

        return $out;
    }
}
