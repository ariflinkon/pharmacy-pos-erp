<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the owner reads: today, what looks unusual, and the reports (F101 to F107).
 *
 * Money counts what is left of a sale after returns. A report never names a doctor, and nothing here goes to a company.
 */
final class Reports
{
    /** What is left of a line after returns. */
    private const NET = 'round(bill_lines.net * (bill_lines.qty - bill_lines.returned) / bill_lines.qty)';

    private const COST = 'round(bill_lines.cost * (bill_lines.qty - bill_lines.returned) / bill_lines.qty)';

    /** key => [Bangla, English, needs the cost, takes a period] */
    public const LIST = [
        'sales_day' => ['দিনের বিক্রি', 'Sales by day', false], 'sales_hour' => ['ঘণ্টার বিক্রি', 'Sales by hour', false], 'sales_staff' => ['কর্মীর বিক্রি', 'Sales by staff', false], 'sales_company' => ['কোম্পানি ও লাভ', 'Companies and profit', false], 'sales_generic' => ['জেনেরিক অনুযায়ী', 'Sales by generic', false], 'sales_product' => ['ওষুধ অনুযায়ী', 'Sales by medicine', false],
        'stock_value' => ['মজুদের মূল্য', 'Stock value', false], 'stock_expiry' => ['মেয়াদ', 'Expiry', false], 'stock_speed' => ['বিক্রির গতি', 'Speed of sale', false], 'lost_sales' => ['হারানো বিক্রি', 'Lost sales', false], 'stock_differences' => ['গণনার পার্থক্য', 'Count differences', false],
        'antibiotics' => ['অ্যান্টিবায়োটিক ব্যবহার', 'Antibiotic use', false], 'vat' => ['ভ্যাট', 'VAT', false], 'branches' => ['শাখার তুলনা', 'Branches compared', false],
    ];

    private static function lines(string $from, string $to, bool $all = false): Builder
    {
        return Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->join('products', 'products.id', '=', 'bill_lines.product_id')->whereBetween('bill_lines.day', [$from, $to])->whereNotIn('bills.state', ['void', 'open', 'held'])->where('bill_lines.qty', '>', 0)
            ->when(! $all, fn (Builder $q) => $q->where('bills.branch_id', Shop::branch()));
    }

    /** @return array<string, mixed> a sheet */
    public static function make(string $key, string $from, string $to): array
    {
        [$bn, $en] = self::LIST[$key] ?? throw Fail::missing('reports');
        $cost = Roles::may('cost');
        $period = Say::date($from).' থেকে '.Say::date($to);
        $money = [['net', 'বিক্রি', 'Sales', 'money'], ...($cost ? [['cost', 'আসল খরচ', 'Cost', 'money'], ['profit', 'লাভ', 'Profit', 'money']] : [])];
        $sum = $cost ? ['net', 'cost', 'profit'] : ['net'];
        $by = function (string $select, string $group, array $first, bool $all = false, string $order = 'net desc', array $more = [], int $most = 2000) use ($from, $to, $bn, $en, $money, $sum, $period): array {
            $rows = self::lines($from, $to, $all)->selectRaw("$select, count(distinct bill_lines.bill_id) as bills, sum(bill_lines.qty - bill_lines.returned) as qty, sum(".self::NET.') as net, sum('.self::COST.') as cost, sum('.self::NET.') - sum('.self::COST.') as profit')->groupByRaw($group)->orderByRaw($order)->limit($most)->get();

            return Paper::sheet($bn, $en, [...$first, ['bills', 'বিল', 'Bills', 'number'], ...$more, ...$money], $rows, $sum, $period);
        };

        return match ($key) {
            'sales_day' => $by('bill_lines.day', 'bill_lines.day', [['day', 'তারিখ', 'Date', 'date']], order: 'bill_lines.day'),
            'sales_hour' => $by("date_format(date_add(coalesce(bills.device_at, bills.at), interval 6 hour), '%H') as hour", 'hour', [['hour', 'ঘণ্টা', 'Hour', 'number']], order: 'hour'),
            'sales_staff' => $by("json_unquote(json_extract(bills.seller, '$.staff')) as who", 'who', [['who', 'কর্মী', 'Staff']]),
            'sales_generic' => $by('products.generic', 'products.generic', [['generic', 'জেনেরিক', 'Generic']], more: [['qty', 'পিস', 'Pieces', 'qty']]),
            'sales_product' => $by('products.id, products.name, products.strength, products.company', 'products.id, products.name, products.strength, products.company', [['name', 'ওষুধ', 'Medicine'], ['strength', 'শক্তি', 'Strength'], ['company', 'কোম্পানি', 'Company']], more: [['qty', 'পিস', 'Pieces', 'qty']]),
            'sales_company' => self::companies($from, $to, $cost, $period),
            'stock_value' => self::value($cost), 'stock_expiry' => self::expiry(), 'stock_speed' => self::speed(),
            'lost_sales' => Paper::sheet($bn, $en, [['name', 'কী চেয়েছিল', 'What was asked for'], ['times', 'কতবার', 'Times', 'number'], ['qty', 'কয়টি', 'Pieces', 'qty'], ['value', 'হারানো বিক্রি', 'Lost', 'money']], Shop::table('wants')->where('branch_id', Shop::branch())->whereBetween('day', [$from, $to])->groupBy('name')->selectRaw('name, count(*) as times, sum(qty) as qty, sum(value) as value')->orderByDesc('value')->get(), ['value'], $period),
            'stock_differences' => self::differences($from, $to, $cost, $period),
            'antibiotics' => self::antibiotics($from, $to, $period),
            'vat' => Paper::sheet($bn, $en, [['day', 'তারিখ', 'Date', 'date'], ['rate', 'হার', 'Rate', 'percent'], ['net', 'বিক্রি, ভ্যাটসহ', 'Sales with VAT', 'money'], ['vat', 'ভ্যাট', 'VAT', 'money']], self::lines($from, $to)->selectRaw('bill_lines.day, bill_lines.vat_bp as rate, sum('.self::NET.') as net, sum(round(bill_lines.vat * (bill_lines.qty - bill_lines.returned) / bill_lines.qty)) as vat')->groupBy('bill_lines.day', 'bill_lines.vat_bp')->orderBy('bill_lines.day')->get(), ['net', 'vat'], $period.'। হার হিসাবরক্ষককে দিয়ে মিলিয়ে নিন।'),
            'branches' => $by('branches.name', 'branches.id, branches.name', [['name', 'শাখা', 'Branch']], true) ,
        };
    }

    /** F105: what is bound up in each company, what it earned and what was lost to expiry. @return array<string, mixed> */
    private static function companies(string $from, string $to, bool $cost, string $period): array
    {
        $sold = self::lines($from, $to)->groupBy('products.company')->selectRaw('products.company, sum('.self::NET.') as net, sum('.self::COST.') as cost')->get()->keyBy(fn (object $r): string => (string) $r->company);
        $held = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where('stock.branch_id', Shop::branch())->where('stock.qty', '>', 0)->groupBy('products.company')->selectRaw('products.company, sum(round(stock.qty * '.($cost ? 'batches.cost_total / batches.cost_qty' : 'batches.mrp / batches.pack').')) as v')->pluck('v', 'company');
        $lost = Shop::table('stock_moves')->join('products', 'products.id', '=', 'stock_moves.product_id')->join('batches', 'batches.id', '=', 'stock_moves.batch_id')->where(['stock_moves.branch_id' => Shop::branch(), 'stock_moves.reason' => 'destroyed'])->whereColumn('batches.exp', '<', 'stock_moves.day')->whereBetween('stock_moves.day', [$from, $to])->groupBy('products.company')->selectRaw('products.company, -sum(stock_moves.value) as v')->pluck('v', 'company');
        $rows = [];
        foreach (collect([...$sold->keys(), ...$held->keys(), ...$lost->keys()])->unique() as $name) {
            $s = $sold[$name] ?? null;
            $rows[] = ['company' => $name === '' ? 'কোম্পানি লেখা নেই' : $name, 'held' => (int) ($held[$name] ?? 0), 'net' => (int) ($s->net ?? 0), 'profit' => (int) (($s->net ?? 0) - ($s->cost ?? 0)), 'lost' => (int) ($lost[$name] ?? 0)];
        }
        usort($rows, fn (array $a, array $b): int => $b['net'] <=> $a['net']);

        return Paper::sheet('কোম্পানি ও লাভ', 'Companies and profit', [['company', 'কোম্পানি', 'Company'], ['held', $cost ? 'মজুদে আটকে' : 'মজুদ, MRP-তে', 'In stock', 'money'], ['net', 'বিক্রি', 'Sales', 'money'], ...($cost ? [['profit', 'লাভ', 'Profit', 'money'], ['lost', 'মেয়াদে নষ্ট', 'Lost to expiry', 'money']] : [])], $rows, $cost ? ['held', 'net', 'profit', 'lost'] : ['held', 'net'], $period);
    }

    private static function value(bool $cost): array
    {
        $rows = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where('stock.branch_id', Shop::branch())->where('stock.qty', '>', 0)->groupBy('products.id', 'products.name', 'products.strength', 'products.company')
            ->selectRaw('products.name, products.strength, products.company, sum(stock.qty) as qty, sum(round(stock.qty * batches.mrp / batches.pack)) as mrp, sum(round(stock.qty * batches.cost_total / batches.cost_qty)) as cost')->orderByDesc('mrp')->get();

        return Paper::sheet('মজুদের মূল্য', 'Stock value', [['name', 'ওষুধ', 'Medicine'], ['strength', 'শক্তি', 'Strength'], ['company', 'কোম্পানি', 'Company'], ['qty', 'পিস', 'Pieces', 'qty'], ['mrp', 'MRP-তে', 'At MRP', 'money'], ...($cost ? [['cost', 'কেনা দামে', 'At cost', 'money']] : [])], $rows, $cost ? ['mrp', 'cost'] : ['mrp'], Say::date(Shop::today()));
    }

    private static function expiry(): array
    {
        $r = Rack::show(12);

        return Paper::sheet('মেয়াদ', 'Expiry', [['name', 'ওষুধ', 'Medicine'], ['strength', 'শক্তি', 'Strength'], ['batch_no', 'ব্যাচ', 'Batch'], ['exp', 'মেয়াদ', 'Expiry', 'date'], ['qty', 'আছে', 'In stock', 'qty'], ['remain', 'থেকে যাবে', 'Will remain', 'qty'], ['value', 'মূল্য', 'Value', 'money'], ['supplier', 'সরবরাহকারী', 'Supplier']], $r['batches'], ['value']);
    }

    private static function speed(): array
    {
        $names = Shop::table('products')->get(['id', 'name', 'strength'])->keyBy('id');
        $abc = Reorder::abc((int) Shop::branch());
        $rows = [];
        foreach (Speed::of((int) Shop::branch()) as $id => $s) {
            $rows[] = ['name' => $names[$id]->name, 'strength' => $names[$id]->strength, 'sold' => $s['sold'], 'out' => $s['out'], 'per_day' => number_format($s['per_day'], 1), 'abc' => $abc[$id] ?? 'C'];
        }
        usort($rows, fn (array $a, array $b): int => $b['sold'] <=> $a['sold']);

        return Paper::sheet('বিক্রির গতি', 'Speed of sale', [['name', 'ওষুধ', 'Medicine'], ['strength', 'শক্তি', 'Strength'], ['sold', 'বিক্রি', 'Sold', 'qty'], ['out', 'মাল ছিল না, দিন', 'Days without stock', 'number'], ['per_day', 'দিনে', 'Per day', 'number'], ['abc', 'ABC', 'ABC']], $rows, [], 'গত '.Say::bn(Speed::DAYS).' দিন');
    }

    private static function differences(string $from, string $to, bool $cost, string $period): array
    {
        $rows = Shop::table('stock_moves')->join('batches', 'batches.id', '=', 'stock_moves.batch_id')->join('products', 'products.id', '=', 'stock_moves.product_id')->leftJoin('staff', 'staff.id', '=', 'stock_moves.staff_id')->where('stock_moves.branch_id', Shop::branch())->whereIn('stock_moves.reason', ['count', 'broken', 'lost', 'own_use', 'gift', 'found'])->whereBetween('stock_moves.day', [$from, $to])->orderBy('stock_moves.id')
            ->get(['stock_moves.day', 'products.name', 'products.strength', 'batches.batch_no', 'stock_moves.reason', 'stock_moves.qty', 'stock_moves.value', 'staff.name as by', 'stock_moves.note'])->map(fn (object $m): array => ['reason' => Words::of(Words::REASONS, $m->reason)] + (array) $m);

        return Paper::sheet('গণনার পার্থক্য ও সমন্বয়', 'Differences and adjustments', [['day', 'তারিখ', 'Date', 'date'], ['name', 'ওষুধ', 'Medicine'], ['strength', 'শক্তি', 'Strength'], ['batch_no', 'ব্যাচ', 'Batch'], ['reason', 'কারণ', 'Reason'], ['qty', 'পিস', 'Pieces', 'qty'], ...($cost ? [['value', 'টাকা', 'Amount', 'money']] : []), ['by', 'কে', 'By'], ['note', 'বিবরণ', 'Note']], $rows, $cost ? ['value'] : [], $period);
    }

    /** F106: how much, and how often less than the written course was given. */
    private static function antibiotics(string $from, string $to, string $period): array
    {
        $sold = self::lines($from, $to)->where('bill_lines.schedule', 'antibiotic')->groupByRaw("month, products.generic")->selectRaw("concat(substr(bill_lines.day, 1, 7), '-01') as month, products.generic, count(distinct bills.id) as bills, sum(bill_lines.qty - bill_lines.returned) as qty")->orderBy('month')->orderByDesc('qty')->get();
        $short = Shop::table('prescription_lines')->join('prescriptions', 'prescriptions.id', '=', 'prescription_lines.prescription_id')->join('products', 'products.id', '=', 'prescription_lines.product_id')->where(['prescriptions.branch_id' => Shop::branch(), 'products.schedule' => 'antibiotic'])->whereBetween('prescriptions.written_on', [$from, $to])->where('prescription_lines.given', '>', 0)->whereColumn('prescription_lines.given', '<', 'prescription_lines.qty')
            ->groupByRaw("month, products.generic")->selectRaw("concat(substr(prescriptions.written_on, 1, 7), '-01') as month, products.generic, count(*) as n")->get()->keyBy(fn (object $r): string => "$r->month|$r->generic");
        $rows = $sold->map(fn (object $r): array => ['short' => (int) ($short["$r->month|$r->generic"]->n ?? 0)] + (array) $r);

        return Paper::sheet('অ্যান্টিবায়োটিক ব্যবহার', 'Antibiotic use', [['month', 'মাস', 'Month', 'month'], ['generic', 'জেনেরিক', 'Generic'], ['bills', 'বিল', 'Bills', 'number'], ['qty', 'পিস', 'Pieces', 'qty'], ['short', 'পুরো কোর্সের কম দেওয়া', 'Less than the course', 'number']], $rows, ['bills', 'qty', 'short'], $period);
    }

    // ------------------------------------------------------------------ the owner's own report (F107)

    public const SOURCES = [
        'sales' => ['বিক্রির লাইন', 'Sales lines', ['day' => ['তারিখ', 'Date', 'date', 'bill_lines.day'], 'memo' => ['মেমো', 'Memo', 'text', 'bills.memo_no'], 'name' => ['ওষুধ', 'Medicine', 'text', 'products.name'], 'strength' => ['শক্তি', 'Strength', 'text', 'products.strength'], 'generic' => ['জেনেরিক', 'Generic', 'text', 'products.generic'], 'company' => ['কোম্পানি', 'Company', 'text', 'products.company'], 'schedule' => ['শ্রেণি', 'Class', 'text', 'bill_lines.schedule'], 'qty' => ['পিস', 'Pieces', 'qty', 'bill_lines.qty - bill_lines.returned'], 'net' => ['বিক্রি', 'Sales', 'money', self::NET], 'cost' => ['আসল খরচ', 'Cost', 'money', self::COST], 'profit' => ['লাভ', 'Profit', 'money', self::NET.' - '.self::COST]]],
        'stock' => ['মজুদ', 'Stock', ['name' => ['ওষুধ', 'Medicine', 'text', 'products.name'], 'strength' => ['শক্তি', 'Strength', 'text', 'products.strength'], 'company' => ['কোম্পানি', 'Company', 'text', 'products.company'], 'batch' => ['ব্যাচ', 'Batch', 'text', 'batches.batch_no'], 'exp' => ['মেয়াদ', 'Expiry', 'date', 'batches.exp'], 'qty' => ['পিস', 'Pieces', 'qty', 'stock.qty'], 'mrp' => ['MRP-তে মূল্য', 'At MRP', 'money', 'round(stock.qty * batches.mrp / batches.pack)'], 'cost' => ['কেনা দামে', 'At cost', 'money', 'round(stock.qty * batches.cost_total / batches.cost_qty)']]],
        'purchases' => ['কেনা', 'Purchases', ['day' => ['তারিখ', 'Date', 'date', 'purchases.day'], 'supplier' => ['সরবরাহকারী', 'Supplier', 'text', 'suppliers.name'], 'invoice' => ['চালান', 'Invoice', 'text', 'purchases.invoice_no'], 'name' => ['ওষুধ', 'Medicine', 'text', 'products.name'], 'qty' => ['পিস', 'Pieces', 'qty', 'purchase_lines.qty'], 'cost' => ['খরচ', 'Cost', 'money', 'purchase_lines.cost']]],
    ];

    /** @param list<string> $columns @param array<string, mixed> $filters @return array<string, mixed> */
    public static function own(string $source, array $columns, string $from, string $to, array $filters = [], string $name = ''): array
    {
        [$bn, $en, $all] = self::SOURCES[$source] ?? throw Fail::missing('reports');
        $columns = array_values(array_intersect($columns, array_keys($all)));
        Roles::may('cost') || $columns = array_values(array_diff($columns, ['cost', 'profit']));
        $columns !== [] || throw new Fail('EMPTY', 'কমপক্ষে একটি কলাম বাছুন।', 'Choose at least one column.');
        $q = match ($source) {
            'sales' => self::lines($from, $to),
            'stock' => Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where('stock.branch_id', Shop::branch())->where('stock.qty', '>', 0),
            'purchases' => Shop::table('purchase_lines')->join('purchases', 'purchases.id', '=', 'purchase_lines.purchase_id')->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')->join('products', 'products.id', '=', 'purchase_lines.product_id')->where('purchases.branch_id', Shop::branch())->whereBetween('purchases.day', [$from, $to]),
        };
        foreach (['company', 'schedule'] as $key) {
            filled($filters[$key] ?? null) && $q->where("products.$key", (string) $filters[$key]);
        }
        $text = array_filter($columns, fn (string $c): bool => ! in_array($all[$c][2], ['qty', 'money'], true));
        // The text columns make the groups and the figures are added up, so any choice gives a table that makes sense.
        foreach ($columns as $c) {
            $q->selectRaw((in_array($c, $text, true) ? $all[$c][3] : "sum({$all[$c][3]})")." as `$c`");
        }
        foreach ($text as $c) {
            $q->groupByRaw($all[$c][3])->orderByRaw($all[$c][3]);
        }

        return Paper::sheet($name ?: $bn, $name ?: $en, array_map(fn (string $c): array => [$c, $all[$c][0], $all[$c][1], $all[$c][2]], $columns), $q->limit(20000)->get(), array_values(array_filter($columns, fn (string $c): bool => in_array($all[$c][2], ['qty', 'money'], true))), $source === 'stock' ? Say::date(Shop::today()) : Say::date($from).' থেকে '.Say::date($to));
    }

    // ------------------------------------------------------------------ unusual things (F102)

    /**
     * Counts, beside what is usual in this shop. It names what happened and never says that somebody did wrong.
     *
     * @return list<array<string, mixed>>
     */
    public static function unusual(int $days = 7): array
    {
        $from = Calc::addDays(Shop::day(), -$days + 1);
        $long = Calc::addDays(Shop::day(), -$days - 59);
        $out = [];
        $add = function (string $key, string $bn, string $en, ?string $who, int $n, float $usual, int $amount, string $to) use (&$out): void {
            $out[] = compact('key', 'bn', 'en', 'who', 'n', 'amount', 'to') + ['usual' => round($usual, 1)];
        };
        $staff = Shop::table('staff')->pluck('name', 'id');
        $people = max(1, $staff->count());
        $voids = fn (string $a, string $b) => Shop::table('bill_returns')->where(['branch_id' => Shop::branch(), 'kind' => 'void'])->whereBetween('day', [$a, $b])->groupBy('staff_id')->selectRaw('staff_id, count(*) as n, sum(amount) as s')->get()->keyBy('staff_id');
        $usual = $voids($long, Calc::addDays($from, -1))->sum('n') / 60 * $days / $people;
        foreach ($voids($from, Shop::day()) as $id => $v) {
            $v->n >= 3 && $v->n > 2 * $usual && $add('voids', 'বেশি বিল বাতিল', 'Many cancelled bills', $staff[$id] ?? null, (int) $v->n, $usual, (int) $v->s, 'counter/bills');
        }
        $sales = Shop::table('bills')->where('branch_id', Shop::branch())->whereNotNull('memo_no')->where('state', '!=', 'void');
        $rate = (clone $sales)->whereBetween('day', [$long, Calc::addDays($from, -1)])->selectRaw('sum(line_discount + bill_discount) as d, sum(gross) as g')->first();
        $normal = $rate->g > 0 ? $rate->d / $rate->g : 0;
        foreach ((clone $sales)->whereBetween('day', [$from, Shop::day()])->groupBy('staff_id')->selectRaw('staff_id, sum(line_discount + bill_discount) as d, sum(gross) as g, count(*) as n')->get() as $s) {
            $s->g > 0 && $s->d / $s->g > max(0.03, 2 * $normal) && $add('discounts', 'অন্য সময়ের চেয়ে বেশি ছাড়', 'More discount than usual', $staff[$s->staff_id] ?? null, (int) $s->n, 0, (int) $s->d, 'owner/reports');
        }
        $after = Shop::table('bill_returns')->join('bills', 'bills.id', '=', 'bill_returns.bill_id')->where(['bill_returns.branch_id' => Shop::branch(), 'bill_returns.kind' => 'void'])->where('bills.printed', '>', 0)->whereBetween('bill_returns.day', [$from, Shop::day()])->selectRaw('count(*) as n, sum(bill_returns.amount) as s')->first();
        $after->n > 0 && $add('printed', 'মেমো ছাপার পর বাতিল', 'Cancelled after the memo was printed', null, (int) $after->n, 0, (int) $after->s, 'counter/bills');
        foreach (Shop::table('audits')->where(['branch_id' => Shop::branch(), 'action' => 'drawer.open'])->where('at', '>=', now()->subDays($days))->groupBy('staff_id')->selectRaw('staff_id, count(*) as n')->get() as $d) {
            $d->n >= 3 && $add('drawer', 'বিক্রি ছাড়া ড্রয়ার খোলা', 'Drawer opened without a sale', $staff[$d->staff_id] ?? null, (int) $d->n, 0, 0, 'owner/unusual');
        }
        // Stock that was adjusted in the two days before its shelf was counted.
        $early = Shop::table('count_lines')->join('counts', 'counts.id', '=', 'count_lines.count_id')->join('stock_moves', fn ($j) => $j->on('stock_moves.batch_id', '=', 'count_lines.batch_id')->on('stock_moves.branch_id', '=', 'counts.branch_id')->whereIn('stock_moves.reason', ['lost', 'broken', 'gift', 'own_use']))
            ->where('counts.branch_id', Shop::branch())->where('counts.at', '>=', now()->subDays($days))->whereColumn('stock_moves.at', '<', 'counts.at')->whereRaw('stock_moves.at > date_sub(counts.at, interval 2 day)')->selectRaw('count(distinct stock_moves.id) as n, -sum(stock_moves.value) as s')->first();
        $early->n > 0 && $add('adjusted', 'গণনার ঠিক আগে মজুদ সমন্বয়', 'Adjusted just before a count', null, (int) $early->n, 0, (int) $early->s, 'owner/reports');
        $short = Shop::table('shifts')->where('branch_id', Shop::branch())->where('closed_at', '>=', now()->subDays($days))->where('difference', '<', 0)->groupBy('staff_id')->selectRaw('staff_id, count(*) as n, -sum(difference) as s')->get();
        foreach ($short as $s) {
            $s->n >= 2 && $add('short', 'বাক্সে বারবার কম', 'Drawer short more than once', $staff[$s->staff_id] ?? null, (int) $s->n, 0, (int) $s->s, 'accounts');
        }
        usort($out, fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        return $out;
    }

    // ------------------------------------------------------------------ today (F101)

    /** Real profit, money at hand, and the five things that cost most when they are left alone. @return array<string, mixed> */
    public static function today(?int $branch = null): array
    {
        $day = Shop::day();
        $branch ??= (int) Shop::branch();
        $cost = Roles::may('cost');
        $profit = Books::profit($day, $day, $branch);
        $sales = $profit['sales'] - $profit['discounts'] - $profit['returns'] + $profit['rounding'];
        // The same weekday of the last four weeks, up to this hour, is the fairest comparison.
        $before = [];
        for ($w = 1; $w <= 4; $w++) {
            $d = Calc::addDays($day, -7 * $w);
            $before[] = (int) Shop::table('bills')->where(['branch_id' => $branch, 'day' => $d])->whereNotNull('memo_no')->where('state', '!=', 'void')->whereRaw('time(date_add(at, interval 6 hour)) <= ?', [gmdate('H:i:s', Shop::now() + Calc::DHAKA)])->sum(DB::raw('total - refunded'));
        }
        $before = array_values(array_filter($before));
        $money = Shop::table('money_accounts')->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch))->where('active', true)->groupBy('kind')->selectRaw('kind, sum(balance) as s')->pluck('s', 'kind')->map(fn ($v): int => (int) $v);

        return ['day' => $day, 'bills' => Shop::table('bills')->where(['branch_id' => $branch, 'day' => $day])->whereNotNull('memo_no')->where('state', '!=', 'void')->count(), 'sales' => $sales, 'usual' => $before === [] ? null : (int) round(array_sum($before) / count($before)),
            'profit' => $cost ? array_diff_key($profit, ['sales' => 1]) + ['sales' => $profit['sales']] : null, 'money' => ['cash' => ($money['drawer'] ?? 0) + ($money['cash'] ?? 0), 'mfs' => $money['mfs'] ?? 0, 'bank' => ($money['bank'] ?? 0) + ($money['card'] ?? 0)],
            'due_today' => (int) Shop::table('payments')->where(['branch_id' => $branch, 'day' => $day, 'method' => 'due'])->sum('amount'), 'look' => self::look($branch, $cost)];
    }

    /** @return list<array<string, mixed>> */
    private static function look(int $branch, bool $cost): array
    {
        $list = [];
        $rack = Rack::show(3);
        $risk = array_filter($rack['batches'], fn (array $b): bool => $b['remain'] > 0);
        $loss = array_sum(array_map(fn (array $b): int => $b['qty'] > 0 ? intdiv($b['value'] * $b['remain'], $b['qty']) : 0, $risk));
        $loss > 0 && $list[] = ['key' => 'expiry', 'amount' => $loss, 'bn' => count($risk).'টি ব্যাচ মেয়াদের আগে সব বিক্রি হবে না', 'en' => count($risk).' batches will not sell out before they expire', 'to' => 'stock'];
        $out = [];
        $have = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.branch_id' => $branch, 'stock.place' => 'shelf', 'batches.state' => 'active'])->groupBy('stock.product_id')->selectRaw('stock.product_id, sum(stock.qty) as q')->pluck('q', 'product_id');
        $products = Shop::table('products')->where('active', true)->whereNotNull('mrp')->get(['id', 'name', 'mrp', 'strip_size', 'ved'])->keyBy('id');
        foreach (Speed::of($branch) as $id => $s) {
            if (($have[$id] ?? 0) <= 0 && $s['per_day'] > 0 && isset($products[$id])) {
                $out[$id] = Calc::linePrice((int) ceil($s['per_day']), (int) $products[$id]->mrp, (int) $products[$id]->strip_size);
            }
        }
        arsort($out);
        $vital = collect(array_keys($out))->first(fn (int $id): bool => $products[$id]->ved === 'V');
        $out !== [] && $list[] = ['key' => 'out', 'amount' => (int) array_sum($out), 'bn' => ($vital !== null ? "জরুরি ওষুধ {$products[$vital]->name}সহ " : '').count($out).'টি ওষুধ শেষ, দিনে এত বিক্রি হারাচ্ছে', 'en' => count($out).' medicines are out of stock, losing this much a day', 'to' => 'buy', 'urgent' => $vital !== null];
        $late = Shop::table('customers')->where('balance', '>', 0)->pluck('id')->sum(fn (int $id): int => Dues::ages(Books::openDues('customer', $id))['older']);
        $late > 0 && $list[] = ['key' => 'dues', 'amount' => $late, 'bn' => '৩০ দিনের বেশি পুরোনো বাকি আদায় হয়নি', 'en' => 'Dues older than 30 days', 'to' => 'accounts/dues'];
        if ($cost) {
            $week = Calc::addDays(Shop::day(), 7);
            $pay = array_filter(Buying::debts(), fn (array $d): bool => $d['due_on'] !== null && $d['due_on'] <= $week);
            $pay !== [] && $list[] = ['key' => 'pay', 'amount' => array_sum(array_column($pay, 'left')), 'bn' => 'এই সপ্তাহে '.Say::bn(count(array_unique(array_column($pay, 'supplier_id')))).'টি কোম্পানিকে দিতে হবে', 'en' => 'To be paid to companies this week', 'to' => 'buy/suppliers'];
        }
        foreach (Notices::mine(60) as $n) {
            $n['level'] === 1 && $list[] = ['key' => $n['key'], 'amount' => $n['amount'], 'bn' => $n['bn'], 'en' => $n['en'], 'to' => $n['to'], 'urgent' => true];
        }
        usort($list, fn (array $a, array $b): int => [(int) ($b['urgent'] ?? false), $b['amount']] <=> [(int) ($a['urgent'] ?? false), $a['amount']]);

        return array_map(fn (array $x): array => ['bn' => Say::counts($x['bn'])] + $x, array_slice($list, 0, 5));
    }
}
