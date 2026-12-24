<?php

namespace App\Http\Api;

use App\Domain\Calc;
use App\Services\Buying;
use App\Services\Platform;
use App\Services\Reader;
use App\Services\Reorder;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\Request;

final class BuyApi
{
    private const SUPPLIER = ['name', 'kind', 'rep_name', 'phone', 'visit_days', 'credit_days', 'early_bp', 'early_days', 'return_before_days', 'return_after_days', 'return_bp', 'lead_days', 'licence_no', 'alert_days', 'active'];

    public function suppliers(): array
    {
        $pay = Roles::may('cost');
        $owed = $pay ? Shop::table('journal_lines')->where(['account' => '2000', 'party' => 'supplier'])->groupBy('party_id')->selectRaw('party_id, -sum(amount) as s')->pluck('s', 'party_id') : [];

        return ['suppliers' => Shop::table('suppliers')->orderByDesc('active')->orderBy('name')->get()->map(fn (object $s): array => ['visit_days' => json_decode($s->visit_days ?? 'null', true), 'alert_days' => json_decode($s->alert_days ?? 'null', true)] + ($pay ? ['owed' => (int) ($owed[$s->id] ?? 0)] : []) + array_diff_key((array) $s, ['shop_id' => 1]))->all()];
    }

    public function supplier(int $id): array
    {
        $s = Shop::get('suppliers', $id);
        $cost = Roles::may('cost');
        $purchases = Shop::table('purchases')->where('supplier_id', $id)->orderByDesc('id')->limit(100)->get(['id', 'invoice_no', 'invoice_on', 'due_on', 'total', 'returned', 'paid', 'void_at']);

        return ['visit_days' => json_decode($s->visit_days ?? 'null', true), 'alert_days' => json_decode($s->alert_days ?? 'null', true)] + (array) $s + ['purchases' => $purchases->map(fn (object $p): array => $cost ? (array) $p : array_diff_key((array) $p, ['total' => 1, 'returned' => 1, 'paid' => 1]))->all()]
            + ($cost ? ['owed' => Buying::owed($id), 'judge' => Buying::judge($id), 'payments' => Shop::table('supplier_payments')->where('supplier_id', $id)->orderByDesc('id')->limit(100)->get(['id', 'amount', 'early_discount', 'cheque_no', 'cheque_on', 'cheque_state', 'day'])->all()] : []);
    }

    public function saveSupplier(Request $r): array
    {
        $in = $r->only(self::SUPPLIER);
        $r->filled('id') || filled($in['name'] ?? null) || throw new Fail('NO_NAME', 'কোম্পানির নাম লিখুন।', 'Write the name of the company.');
        isset($in['kind']) && ! in_array($in['kind'], ['company', 'depot', 'wholesaler', 'neighbour'], true) && throw new Fail('BAD_KIND', 'ধরন বাছুন।', 'Choose the kind.');
        foreach (['credit_days', 'early_bp', 'early_days', 'return_before_days', 'return_after_days', 'return_bp', 'lead_days'] as $number) {
            isset($in[$number]) && $in[$number] = max(0, min(10000, (int) $in[$number]));
        }
        foreach (['visit_days', 'alert_days'] as $list) {
            array_key_exists($list, $in) && $in[$list] = $in[$list] === null || $in[$list] === [] ? null : json_encode(array_values(array_map('intval', (array) $in[$list])));
        }
        if ($r->filled('id')) {
            $id = (int) Shop::get('suppliers', $r->input('id'))->id;
            Shop::table('suppliers')->where('id', $id)->update($in + ['updated_at' => now()]);

            return $this->supplier($id);
        }

        return $this->supplier(Shop::insert('suppliers', $in + ['created_at' => now(), 'updated_at' => now()]));
    }

    public function toBuy(): array
    {
        return Reorder::list();
    }

    // ------------------------------------------------------------------ orders

    public function orders(): array
    {
        return ['orders' => Shop::table('orders')->join('suppliers', 'suppliers.id', '=', 'orders.supplier_id')->leftJoin('order_lines', 'order_lines.order_id', '=', 'orders.id')->where('orders.branch_id', Shop::branch())->groupBy('orders.id', 'orders.no', 'orders.state', 'orders.due_on', 'orders.created_at', 'suppliers.name', 'suppliers.id')
            ->selectRaw('orders.id, orders.no, orders.state, orders.due_on, orders.created_at, suppliers.name as supplier, suppliers.id as supplier_id, count(order_lines.id) as items')->orderByRaw("orders.state in ('full', 'paid', 'void')")->orderByDesc('orders.id')->limit(200)->get()->all()];
    }

    public function order(int $id): array
    {
        return Buying::showOrder($id);
    }

    public function saveOrder(Request $r): array
    {
        return Buying::showOrder(Buying::order($r->all()));
    }

    public function orderStep(Request $r, int $id): array
    {
        Buying::orderStep($id, (string) $r->input('to'));

        return Buying::showOrder($id);
    }

    /** One page for the representative, without a login. It shows names and quantities, never prices. */
    public function orderLink(int $id): array
    {
        Shop::get('orders', $id);

        return ['url' => Platform::link('order', $id, 14)];
    }

    // ------------------------------------------------------------------ deliveries

    public function look(Request $r): array
    {
        $seen = Buying::look($r->all());

        return ['warnings' => $seen['warnings'], 'total' => $seen['total'], 'lines' => array_map(fn (array $l): array => ['line' => $l['line'], 'qty' => $l['qty'], 'total' => $l['total'], 'per_piece' => Calc::perPiece($l['total'], $l['qty'])], $seen['lines'])];
    }

    /** Lines out of an Excel file or a picture. They fill the sheet on the screen, where a person goes through each. */
    public function read(Request $r): array
    {
        $file = $r->file('file') ?? throw new Fail('BAD_FILE', 'একটি ফাইল বাছুন।', 'Choose a file.');
        $picture = preg_match('/^(image\/(jpeg|png|webp)|application\/pdf)$/', (string) $file->getMimeType()) === 1;

        return ['picture' => $picture, 'lines' => $picture ? Reader::picture('invoice', (string) $file->get(), (string) $file->getMimeType()) : Reader::table($file->getRealPath(), $file->getClientOriginalName())];
    }

    public function take(Request $r): array
    {
        return Buying::take($r->all());
    }

    public function quick(Request $r): array
    {
        return Buying::quick($r->all());
    }

    /** F074: by invoice number, company, medicine or batch. */
    public function purchases(Request $r): array
    {
        $find = trim((string) $r->query('q'));
        $like = '%'.addcslashes($find, '%_\\').'%';
        $cost = Roles::may('cost');
        $rows = Shop::table('purchases')->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')->where('purchases.branch_id', Shop::branch())
            ->when($find !== '', fn ($q) => $q->where(fn ($w) => $w->where('invoice_no', 'like', $like)->orWhere('suppliers.name', 'like', $like)->orWhereIn('purchases.id', Shop::table('purchase_lines')->join('batches', 'batches.id', '=', 'purchase_lines.batch_id')->join('products', 'products.id', '=', 'purchase_lines.product_id')->where(fn ($x) => $x->where('batches.batch_no', $find)->orWhere('products.name', 'like', $like))->select('purchase_lines.purchase_id'))))
            ->orderByDesc('purchases.id')->limit(200)->get(['purchases.id', 'purchases.invoice_no', 'purchases.invoice_on', 'purchases.due_on', 'purchases.day', 'purchases.total', 'purchases.returned', 'purchases.paid', 'suppliers.name as supplier']);

        return ['purchases' => $rows->map(fn (object $p): array => $cost ? (array) $p : array_diff_key((array) $p, ['total' => 1, 'returned' => 1, 'paid' => 1]))->all()];
    }

    public function purchase(int $id): array
    {
        return Buying::show($id);
    }

    public function back(Request $r): array
    {
        return Buying::back((int) $r->input('line'), (int) $r->input('qty'), (string) $r->input('reason'));
    }

    public function offers(Request $r): array
    {
        Roles::need('cost');

        return ['offers' => Buying::offers((int) $r->input('product_id'), array_slice(array_values((array) $r->input('offers')), 0, 10))];
    }

    // ------------------------------------------------------------------ debts

    public function debts(): array
    {
        $rows = Buying::debts();
        $week = Calc::addDays(Shop::day(), 7);

        return ['debts' => $rows, 'week' => array_sum(array_map(fn (array $x): int => ($x['due_on'] ?? '') <= $week ? $x['left'] : 0, $rows)), 'cheques' => Shop::table('supplier_payments')->join('suppliers', 'suppliers.id', '=', 'supplier_payments.supplier_id')->where('cheque_state', 'given')->orderBy('cheque_on')->get(['supplier_payments.id', 'supplier_payments.amount', 'supplier_payments.cheque_no', 'supplier_payments.cheque_on', 'suppliers.name'])->all()];
    }

    public function pay(Request $r): array
    {
        return Buying::pay($r->only(['supplier_id', 'amount', 'money_account_id', 'covers', 'cheque_no', 'cheque_on', 'early_discount']));
    }

    public function cheque(Request $r, int $id): array
    {
        Buying::cheque($id, (string) $r->input('to'));

        return ['ok' => true];
    }
}
