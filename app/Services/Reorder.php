<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Shop;

/** F058 to F061: what to buy, how urgent it is, what the season asks for and what does not move. */
final class Reorder
{
    /** @return array{groups: list<array<string, mixed>>, seasonal: bool} */
    public static function list(): array
    {
        $branch = (int) Shop::branch();
        $speed = Speed::of($branch);
        $wants = Shop::table('wants')->where(['branch_id' => $branch, 'state' => 'open'])->whereNotNull('product_id')->groupBy('product_id')->selectRaw('product_id, count(*) as times, sum(qty) as qty')->get()->keyBy('product_id');
        $have = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.branch_id' => $branch, 'stock.place' => 'shelf', 'batches.state' => 'active'])->where(fn ($q) => $q->whereNull('batches.exp')->orWhere('batches.exp', '>=', Shop::today()))->groupBy('stock.product_id')->selectRaw('stock.product_id, sum(stock.qty) as q')->pluck('q', 'product_id');
        $coming = Shop::table('order_lines')->join('orders', 'orders.id', '=', 'order_lines.order_id')->where('orders.branch_id', $branch)->whereIn('orders.state', ['sent', 'part'])->groupBy('product_id')->selectRaw('product_id, sum(greatest(packs * per_pack - got, 0)) as q')->pluck('q', 'product_id');
        $last = Shop::table('batches')->whereNotNull('supplier_id')->groupBy('product_id')->selectRaw('product_id, max(id) as b')->pluck('b', 'product_id');
        $from = Shop::table('batches')->join('suppliers', 'suppliers.id', '=', 'batches.supplier_id')->whereIn('batches.id', $last->values())->get(['batches.product_id', 'batches.cost_total', 'batches.cost_qty', 'suppliers.id', 'suppliers.name', 'suppliers.lead_days', 'suppliers.visit_days', 'suppliers.phone'])->keyBy('product_id');
        $season = self::season($branch);
        $abc = self::abc($branch);
        $defaults = ['lead' => (int) Shop::setting('lead_days'), 'cover' => (int) Shop::setting('cover_days'), 'safety' => (int) Shop::setting('safety_days')];
        $rows = [];
        foreach (Shop::table('products')->where('active', true)->whereIn('state', ['active'])->where('kind', '!=', 'service')->whereIn('id', [...array_keys($speed), ...$wants->keys()])->get() as $p) {
            $s = $speed[$p->id] ?? ['sold' => 0, 'days' => 1, 'out' => 0, 'per_day' => 0.0];
            $supplier = $from[$p->id] ?? null;
            $stock = (int) ($have[$p->id] ?? 0);
            $on = (int) ($coming[$p->id] ?? 0);
            $factor = $season[$p->id] ?? 100;
            $in = ['sold' => $factor > 100 ? intdiv($s['sold'] * $factor, 100) : $s['sold'], 'days' => $s['days'], 'outDays' => $s['out'], 'lead' => (int) ($p->lead_days ?? $supplier->lead_days ?? $defaults['lead']), 'cover' => (int) ($p->cover_days ?? $defaults['cover']), 'safety' => (int) ($p->safety_days ?? $defaults['safety']), 'stock' => $stock + $on, 'pack' => (int) $p->box_size];
            $r = Calc::reorder($in);
            $want = $wants[$p->id] ?? null;
            if ($r['packs'] === 0 && $want !== null && $stock + $on < $want->qty) {
                $r = ['perDay' => $r['perDay'], 'need' => (int) $want->qty - $stock - $on, 'packs' => (int) ceil(((int) $want->qty - $stock - $on) / $p->box_size)];
            }
            if ($r['packs'] === 0) {
                continue;
            }
            $lasts = $s['per_day'] > 0 ? (int) floor($stock / $s['per_day']) : null;
            $rows[] = ['product_id' => $p->id, 'name' => $p->name, 'strength' => $p->strength, 'form' => $p->form, 'schedule' => $p->schedule, 'cold' => $p->cold, 'strip_size' => $p->strip_size, 'box_size' => $p->box_size, 'ved' => $p->ved, 'abc' => $abc[$p->id] ?? 'C', 'stock' => $stock, 'coming' => $on, 'per_day' => round($s['per_day'], 1), 'out_days' => $s['out'], 'lasts' => $lasts,
                'need' => $r['need'], 'packs' => $r['packs'], 'wanted' => (int) ($want->times ?? 0), 'season' => $factor > 100 ? $factor : null, 'price' => $supplier === null ? 0 : Calc::linePrice((int) $p->box_size, (int) $supplier->cost_total, max(1, (int) $supplier->cost_qty)),
                'supplier_id' => $supplier->id ?? null, 'supplier' => $supplier->name ?? null, 'visit_days' => json_decode($supplier->visit_days ?? 'null', true), 'lead' => $in['lead'],
                // Vital medicine that has run out stands above everything else (F059).
                'rank' => ($stock === 0 ? 0 : 10) + (['V' => 0, 'E' => 1, 'D' => 3][$p->ved] ?? 2) + (['A' => 0, 'B' => 1][$abc[$p->id] ?? 'C'] ?? 2)];
        }
        usort($rows, fn (array $a, array $b): int => [$a['rank'], $a['lasts'] ?? 0] <=> [$b['rank'], $b['lasts'] ?? 0]);
        $cost = \App\Support\Roles::may('cost');
        $groups = collect($rows)->map(fn (array $r): array => $cost ? $r : array_diff_key($r, ['price' => 1]))->groupBy(fn (array $r): int => (int) $r['supplier_id'])->map(fn ($list, $id): array => ['supplier_id' => $id ?: null, 'supplier' => $list[0]['supplier'], 'visit_days' => $list[0]['visit_days'], 'rank' => $list->min('rank'), 'lines' => $list->all()])->sortBy('rank')->values()->all();

        return ['groups' => $groups, 'seasonal' => $season !== []];
    }

    /** F060: the same 30 days of last year against the 30 days before them, in percent. Only what clearly rose. @return array<int, int> */
    public static function season(int $branch): array
    {
        $year = Calc::addDays(Shop::today(), -365);
        $sum = fn (string $from, string $to): array => Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->where('bills.branch_id', $branch)->whereBetween('bill_lines.day', [$from, $to])->groupBy('bill_lines.product_id')->selectRaw('bill_lines.product_id, sum(bill_lines.qty - bill_lines.returned) as q')->pluck('q', 'product_id')->map(fn ($q): int => (int) $q)->all();
        $next = $sum($year, Calc::addDays($year, 29));
        $before = $sum(Calc::addDays($year, -30), Calc::addDays($year, -1));
        $out = [];
        foreach ($next as $product => $q) {
            $was = $before[$product] ?? 0;
            if ($was >= 10 && $q * 100 >= $was * 130) {
                $out[$product] = min(300, intdiv($q * 100, $was));
            }
        }

        return $out;
    }

    /** By the money of the last 90 days: A is the first 80%, B up to 95%. @return array<int, string> */
    public static function abc(int $branch): array
    {
        $rows = Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->where('bills.branch_id', $branch)->where('bill_lines.day', '>=', Calc::addDays(Shop::today(), -90))->groupBy('bill_lines.product_id')->selectRaw('bill_lines.product_id, sum(bill_lines.net) as v')->orderByDesc('v')->pluck('v', 'product_id');
        $all = (int) $rows->sum();
        $run = 0;
        $out = [];
        foreach ($rows as $product => $v) {
            $out[(int) $product] = $run * 100 < $all * 80 ? 'A' : ($run * 100 < $all * 95 ? 'B' : 'C');
            $run += (int) $v;
        }

        return $out;
    }

    /** F061: money that lies still, and stock for longer than half a year. @return list<array<string, mixed>> */
    public static function slow(int $days = 60): array
    {
        $branch = (int) Shop::branch();
        $speed = Speed::of($branch);
        $last = Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->where('bills.branch_id', $branch)->groupBy('bill_lines.product_id')->selectRaw('bill_lines.product_id, max(bill_lines.day) as d')->pluck('d', 'product_id');
        $rows = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where(['stock.branch_id' => $branch, 'stock.place' => 'shelf'])->where('stock.qty', '>', 0)->get(['products.id', 'products.name', 'products.strength', 'products.form', 'products.strip_size', 'products.company', 'stock.qty', 'batches.created_at', 'batches.cost_total', 'batches.cost_qty', 'batches.mrp', 'batches.pack']);
        $cost = \App\Support\Roles::may('cost');

        return $rows->groupBy('id')->map(function ($list, $id) use ($speed, $last, $cost): array {
            $qty = (int) $list->sum('qty');
            $since = $last[$id] ?? substr((string) $list->min('created_at'), 0, 10);
            $perDay = $speed[$id]['per_day'] ?? 0.0;

            return ['id' => $id, 'name' => $list[0]->name, 'strength' => $list[0]->strength, 'form' => $list[0]->form, 'strip_size' => $list[0]->strip_size, 'company' => $list[0]->company, 'qty' => $qty, 'value' => $list->sum(fn (object $b): int => $cost ? Calc::worth($b->qty, $b->cost_total, $b->cost_qty) : Calc::linePrice($b->qty, $b->mrp, $b->pack)),
                'still' => Calc::daysBetween($since, Shop::today()), 'sold_before' => isset($last[$id]), 'lasts' => $perDay > 0 ? (int) floor($qty / $perDay) : null];
        })->filter(fn (array $r): bool => $r['still'] >= $days || ($r['lasts'] !== null && $r['lasts'] > 180))->sortByDesc('value')->values()->all();
    }
}
