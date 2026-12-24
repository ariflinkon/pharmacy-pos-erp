<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;

/** Orders, goods that come in, what goes back, and what is paid for them. */
final class Buying
{
    private const FREE = '/(physician.?s?\s*sample|sample|not\s*for\s*sale|govt|government|চিকিৎসক.*নমুনা|বিক্রয়ের\s*জন্য\s*নহে|সরকারি)/iu';

    // ------------------------------------------------------------------ orders (F069)

    /** @param array{supplier_id: int, lines: list<array{product_id: int, packs: int, per_pack?: int, price?: int, why?: string}>, note?: string, due_on?: ?string, id?: int} $in */
    public static function order(array $in): int
    {
        return Books::tx(function () use ($in): int {
            $supplier = Shop::get('suppliers', $in['supplier_id'] ?? 0);
            $lines = array_values(array_filter((array) ($in['lines'] ?? []), fn (array $l): bool => (int) ($l['packs'] ?? 0) > 0));
            $lines !== [] || throw new Fail('EMPTY', 'অর্ডারে কোনো ওষুধ নেই।', 'There is nothing on the order.');
            if (! empty($in['id'])) {
                $old = Shop::get('orders', $in['id'], true);
                $old->state === 'draft' || throw Fail::flow($old->state, 'draft');
                Shop::table('order_lines')->where('order_id', $old->id)->delete();
                Shop::table('orders')->where('id', $old->id)->update(['supplier_id' => $supplier->id, 'note' => $in['note'] ?? null, 'due_on' => $in['due_on'] ?? null, 'updated_at' => now()]);
                $id = (int) $old->id;
            } else {
                $id = Shop::insert('orders', ['branch_id' => Shop::branch(), 'supplier_id' => $supplier->id, 'no' => 'PO-'.str_pad((string) (1 + Shop::table('orders')->count()), 4, '0', STR_PAD_LEFT), 'note' => $in['note'] ?? null, 'staff_id' => Shop::staff()->id, 'due_on' => $in['due_on'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($lines as $l) {
                $p = Shop::get('products', $l['product_id']);
                Shop::insert('order_lines', ['order_id' => $id, 'product_id' => $p->id, 'packs' => (int) $l['packs'], 'per_pack' => max(1, (int) ($l['per_pack'] ?? $p->box_size)), 'price' => max(0, (int) ($l['price'] ?? 0)), 'why' => isset($l['why']) ? mb_substr($l['why'], 0, 200) : null]);
            }

            return $id;
        });
    }

    public static function orderStep(int $id, string $to): void
    {
        Books::tx(function () use ($id, $to): void {
            $o = Shop::get('orders', $id, true);
            in_array($to, ['draft' => ['sent', 'void'], 'sent' => ['void', 'full'], 'part' => ['full']][$o->state] ?? [], true) || throw Fail::flow($o->state, $to);
            Shop::table('orders')->where('id', $id)->update(['state' => $to, 'updated_at' => now()]);
            if ($to === 'sent') {
                Shop::table('wants')->where('branch_id', $o->branch_id)->where('state', 'open')->whereIn('product_id', Shop::table('order_lines')->where('order_id', $id)->select('product_id'))->update(['state' => 'ordered']);
            }
            Audit::add("order.$to", 'orders', $id);
        });
    }

    /** @return array<string, mixed> */
    public static function showOrder(int $id): array
    {
        $o = Shop::get('orders', $id);
        $s = Shop::get('suppliers', $o->supplier_id);

        return (array) $o + ['supplier' => $s->name, 'rep_name' => $s->rep_name, 'phone' => $s->phone,
            'lines' => Shop::table('order_lines')->join('products', 'products.id', '=', 'order_lines.product_id')->where('order_id', $id)->get(['order_lines.id', 'order_lines.product_id', 'products.name', 'products.strength', 'products.form', 'products.schedule', 'products.cold', 'products.strip_size', 'products.box_size', 'products.mrp', 'order_lines.packs', 'order_lines.per_pack', 'order_lines.got', 'order_lines.price', 'order_lines.why'])->map(fn (object $l): array => Roles::may('cost') ? (array) $l : array_diff_key((array) $l, ['price' => 1]))->all()];
    }

    // ------------------------------------------------------------------ goods that come in (F070, F071)

    /**
     * Looks at a delivery before it is taken in. Nothing is written.
     *
     * @param  array<string, mixed>  $in
     * @return array{warnings: list<array{code: string, line: ?int, bn: string, en: string}>, total: int, lines: list<array<string, mixed>>}
     */
    public static function look(array $in): array
    {
        $supplier = Shop::get('suppliers', $in['supplier_id'] ?? 0);
        $warn = [];
        $say = function (string $code, ?int $line, string $bn, string $en) use (&$warn): void {
            $warn[] = ['code' => $code, 'line' => $line, 'bn' => Say::counts($bn), 'en' => $en];
        };
        $invoice = trim((string) ($in['invoice_no'] ?? ''));
        if ($invoice !== '' && ($same = Shop::table('purchases')->where(['supplier_id' => $supplier->id, 'invoice_no' => $invoice])->whereNull('void_at')->first()) !== null) {
            $say('SAME_INVOICE', null, "এই কোম্পানির $invoice নম্বর চালান ".Say::date($same->day).' তারিখে একবার তোলা হয়েছে।', "Invoice $invoice of this company was taken in on ".Say::date($same->day, 'en').'.');
        }
        $lines = [];
        $gross = [];
        $today = Shop::today();
        foreach (array_values((array) ($in['lines'] ?? [])) as $n => $l) {
            $p = empty($l['product_id']) ? Catalog::ensure((int) ($l['medicine_id'] ?? 0)) : Shop::get('products', $l['product_id']);
            $text = $p->name.' '.($l['note'] ?? '').' '.($l['batch_no'] ?? '');
            // F067: refused with the reason, whoever asks.
            if (! empty($l['sample']) || preg_match(self::FREE, $text)) {
                throw new Fail('SAMPLE', "{$p->name}: সরকারি ওষুধ বা চিকিৎসকের নমুনা মজুদে তোলা যাবে না। এগুলো বিক্রি করা ওষুধ ও কসমেটিকস আইন ২০২৩-এ অপরাধ।", "{$p->name}: government medicine and physicians' samples cannot be taken into stock. Selling them is an offence under the Drugs and Cosmetics Act 2023.", 422, ['line' => $n]);
            }
            [$packs, $free, $per, $price] = [(int) ($l['packs'] ?? 0), max(0, (int) ($l['free'] ?? 0)), max(1, (int) ($l['per_pack'] ?? $p->box_size)), max(0, (int) ($l['price'] ?? 0))];
            $packs + $free > 0 && $packs >= 0 || throw new Fail('BAD_QTY', "{$p->name}: কয় প্যাক এলো লিখুন।", "{$p->name}: write how many packs came.", 422, ['line' => $n]);
            $medicine = in_array($p->kind, ['allopathic', 'unani', 'ayurvedic', 'herbal', 'homeopathic', 'food'], true);
            $exp = filled($l['exp'] ?? null) ? Calc::expiryDay((string) $l['exp']) : null;
            if ($exp === null && ($medicine || filled($l['exp'] ?? null))) {
                throw new Fail('BAD_DATE', "{$p->name}: মেয়াদ লিখুন, যেমন 06/27।", "{$p->name}: write the expiry, such as 06/27.", 422, ['line' => $n]);
            }
            if ($exp !== null && $exp < $today) {
                throw new Fail('EXPIRED', "{$p->name}: মেয়াদ শেষ হয়ে গেছে, এই মাল নেওয়া যাবে না।", "{$p->name} has already expired and cannot be taken in.", 422, ['line' => $n]);
            }
            $batchNo = trim((string) ($l['batch_no'] ?? '')) ?: ($medicine ? throw new Fail('NO_BATCH', "{$p->name}: ব্যাচ নম্বর লিখুন।", "{$p->name}: write the batch number.", 422, ['line' => $n]) : '-');
            $mrpPack = max(1, (int) ($l['mrp_pack'] ?? $p->strip_size));
            $mrp = (int) ($l['mrp'] ?? 0);
            $mrp > 0 || throw new Fail('NO_MRP', "{$p->name}: প্যাকেটের MRP লিখুন।", "{$p->name}: write the MRP on the pack.", 422, ['line' => $n]);
            $cost = Calc::buyCost(['packs' => $packs, 'free' => $free, 'perPack' => $per, 'price' => $price, 'discountBp' => (int) ($l['discount_bp'] ?? 0), 'discount' => (int) ($l['discount'] ?? 0), 'vat' => (int) ($l['vat'] ?? 0)]);
            $cost['total'] >= 0 || throw new Fail('BAD_AMOUNT', "{$p->name}: ছাড় দামের চেয়ে বেশি।", "{$p->name}: the discount is more than the price.", 422, ['line' => $n]);
            $lines[] = compact('p', 'packs', 'free', 'per', 'price', 'exp', 'batchNo', 'mrp', 'mrpPack') + ['discount_bp' => (int) ($l['discount_bp'] ?? 0), 'vat' => (int) ($l['vat'] ?? 0), 'total' => $cost['total'], 'qty' => $cost['qty'], 'line' => $n];
            $gross[] = $cost['total'];
            if ($exp !== null && Calc::daysBetween($today, $exp) < 183) {
                $say('SHORT_EXPIRY', $n, "{$p->name}: মেয়াদ ৬ মাসের কম, ".Say::month($exp).'।', "{$p->name}: expires in less than 6 months, ".Say::month($exp, 'en').'.');
            }
            // Per piece, on one scale: price of the pack against the MRP of the pack.
            if ($cost['total'] * $mrpPack > $mrp * $cost['qty']) {
                $say('ABOVE_MRP', $n, "{$p->name}: কেনা দাম MRP-র চেয়ে বেশি।", "{$p->name}: the cost is above the MRP.");
            }
            $last = Shop::table('batches')->where('product_id', $p->id)->where('cost_total', '>', 0)->orderByDesc('id')->first();
            if ($last !== null && $cost['total'] * $last->cost_qty > $last->cost_total * $cost['qty']) {
                $say('DEARER', $n, "{$p->name}: পিসপ্রতি কেনা দাম আগের চেয়ে বেশি, ".Say::taka(Calc::perPiece($last->cost_total, $last->cost_qty)).' থেকে '.Say::taka(Calc::perPiece($cost['total'], $cost['qty'])).'।', "{$p->name}: dearer than the last time.");
            }
            if ($last !== null && $mrp * $last->pack !== $last->mrp * $mrpPack) {
                $say('NEW_MRP', $n, "{$p->name}: MRP বদলেছে। পুরোনো ব্যাচ তার গায়ের দামেই বিক্রি হবে।", "{$p->name}: the MRP has changed. Old batches still sell at the price on them.");
            }
            $speed = Speed::of((int) Shop::branch(), [(int) $p->id])[$p->id]['per_day'] ?? 0;
            if ($exp !== null && $speed > 0 && Calc::willRemain($cost['qty'], $speed, Calc::daysBetween($today, $exp)) > 0) {
                $say('TOO_MUCH', $n, "{$p->name}: এই গতিতে মেয়াদের আগে সব বিক্রি হবে না।", "{$p->name}: at this speed it will not all sell before it expires.");
            }
        }
        $lines !== [] || throw new Fail('EMPTY', 'চালানে কোনো ওষুধ নেই।', 'There is nothing on the invoice.');
        if (! empty($in['order_id'])) {
            $order = Shop::get('orders', $in['order_id']);
            foreach (Shop::table('order_lines')->join('products', 'products.id', '=', 'order_lines.product_id')->where('order_id', $order->id)->get(['order_lines.*', 'products.name']) as $o) {
                $came = array_sum(array_map(fn (array $l): int => (int) $l['p']->id === (int) $o->product_id ? $l['packs'] * $l['per'] : 0, $lines));
                $want = $o->packs * $o->per_pack - $o->got;
                $came === $want || $say($came < $want ? 'LESS' : 'MORE', null, "{$o->name}: অর্ডার বাকি ছিল {$want}টি, এলো {$came}টি।", "{$o->name}: {$want} were on order, {$came} came.");
            }
        }
        // A discount on the whole invoice makes every line a little cheaper.
        $off = max(0, min(array_sum($gross), (int) ($in['discount'] ?? 0)));
        foreach (Calc::shareOut($off, $gross) as $i => $share) {
            $lines[$i]['total'] -= $share;
        }

        return ['warnings' => $warn, 'total' => array_sum($gross) - $off, 'discount' => $off, 'lines' => $lines];
    }

    /**
     * @param  array<string, mixed>  $in  docs/API.md, "A delivery"
     * @return array<string, mixed>
     */
    public static function take(array $in): array
    {
        return Once::run($in['uuid'] ?? null, 'purchase', function () use ($in): array {
            $supplier = Shop::get('suppliers', $in['supplier_id'] ?? 0, true);
            $seen = self::look($in);
            $new = array_values(array_filter($seen['warnings'], fn (array $w): bool => ! in_array($w['code'], (array) ($in['seen'] ?? []), true)));
            if ($new !== []) {
                throw new Fail('LOOK', 'মাল তোলার আগে এগুলো দেখুন।', 'Look at these before taking the goods in.', 422, ['warnings' => $seen['warnings']]);
            }
            $day = Shop::day();
            $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['invoice_on'] ?? '')) ? $in['invoice_on'] : $day;
            $id = Shop::insert('purchases', ['branch_id' => Shop::branch(), 'supplier_id' => $supplier->id, 'order_id' => empty($in['order_id']) ? null : Shop::get('orders', $in['order_id'])->id, 'invoice_no' => mb_substr(trim((string) ($in['invoice_no'] ?? '')) ?: '-', 0, 60), 'invoice_on' => $on,
                'due_on' => Calc::addDays($on, (int) $supplier->credit_days), 'total' => $seen['total'], 'discount' => $seen['discount'], 'warnings' => $seen['warnings'], 'staff_id' => Shop::staff()->id, 'day' => $day, 'at' => now()]);
            $value = 0;
            foreach ($seen['lines'] as $l) {
                $p = $l['p'];
                $batch = Stock::makeBatch($p, ['batch_no' => mb_substr($l['batchNo'], 0, 60), 'exp' => $l['exp'], 'mrp' => $l['mrp'], 'pack' => $l['mrpPack'], 'cost_total' => $l['total'], 'cost_qty' => $l['qty'], 'supplier_id' => (int) $supplier->id, 'purchase_id' => $id]);
                // A batch that was recalled stays stopped, also when more of it arrives.
                if (($recall = Shop::table('recalls')->where(['product_id' => $p->id, 'batch_no' => $l['batchNo']])->first()) !== null) {
                    throw new Fail('RECALLED', "{$p->name}, ব্যাচ {$l['batchNo']} প্রত্যাহার করা হয়েছে, নেওয়া যাবে না।", "{$p->name}, batch {$l['batchNo']} is recalled and cannot be taken in.", 422, ['recall' => $recall->id]);
                }
                $value += Stock::move($batch, $l['qty'], 'purchase', 'shelf', ['type' => 'purchase', 'id' => $id, 'extra' => ['supplier' => $supplier->name, 'invoice' => $in['invoice_no'] ?? null]]);
                Shop::insert('purchase_lines', ['purchase_id' => $id, 'product_id' => $p->id, 'batch_id' => $batch, 'packs' => $l['packs'], 'free' => $l['free'], 'per_pack' => $l['per'], 'price' => $l['price'], 'discount_bp' => $l['discount_bp'], 'vat' => $l['vat'], 'mrp' => $l['mrp'], 'qty' => $l['qty'], 'cost' => $l['total']]);
                if ($p->schedule === 'antibiotic') {
                    Stock::register('antibiotic', $l['qty'], Stock::batch($batch), ['type' => 'purchase', 'id' => $id, 'reason' => 'purchase', 'extra' => ['supplier' => $supplier->name, 'invoice' => $in['invoice_no'] ?? null]]);
                }
                Shop::table('products')->where('id', $p->id)->update(['mrp' => intdiv($l['mrp'] * $p->strip_size, $l['mrpPack']), 'changed_at' => now()]);
                Wants::arrived((int) $p->id);
                if (! empty($in['order_id'])) {
                    Shop::table('order_lines')->where(['order_id' => $in['order_id'], 'product_id' => $p->id])->limit(1)->increment('got', $l['packs'] * $l['per']);
                }
            }
            Books::post('purchase', [['1200', $value], ['2000', -$value, 'party' => 'supplier', 'id' => $supplier->id]], 'purchase', $id);
            if (! empty($in['order_id'])) {
                $left = Shop::table('order_lines')->where('order_id', $in['order_id'])->whereRaw('got < packs * per_pack')->exists();
                Shop::table('orders')->where('id', $in['order_id'])->update(['state' => $left ? 'part' : 'full', 'updated_at' => now()]);
            }
            if ((int) ($in['pay'] ?? 0) > 0) {
                self::pay(['supplier_id' => $supplier->id, 'amount' => min((int) $in['pay'], $seen['total']), 'money_account_id' => $in['money_account_id'] ?? null, 'covers' => [$id]]);
            }
            Audit::add('purchase.take', 'purchases', $id, null, ['total' => $seen['total'], 'warnings' => array_column($seen['warnings'], 'code')]);

            return ['id' => $id, 'total' => $seen['total']];
        });
    }

    /** @return array<string, mixed> */
    public static function show(int $id): array
    {
        $x = Shop::get('purchases', $id);
        $cost = Roles::may('cost');
        $lines = Shop::table('purchase_lines')->join('products', 'products.id', '=', 'purchase_lines.product_id')->join('batches', 'batches.id', '=', 'purchase_lines.batch_id')->where('purchase_lines.purchase_id', $id)
            ->get(['purchase_lines.*', 'products.name', 'products.strength', 'products.form', 'batches.batch_no', 'batches.exp', 'batches.strip_size', 'batches.pack'])->map(fn (object $l): array => array_diff_key((array) $l, ['shop_id' => 1] + ($cost ? [] : ['price' => 1, 'cost' => 1, 'discount_bp' => 1, 'vat' => 1])))->all();
        $out = (array) $x + ['supplier' => Shop::get('suppliers', $x->supplier_id)->name, 'lines' => $lines, 'files' => Files::of('purchase', $id)];
        $out['warnings'] = json_decode($x->warnings ?? '[]', true);

        return $cost ? $out : array_diff_key($out, ['total' => 1, 'discount' => 1, 'paid' => 1]);
    }

    /** F078: a strip from the shop next door, in one step. @param array<string, mixed> $in @return array<string, mixed> */
    public static function quick(array $in): array
    {
        $name = trim((string) ($in['from'] ?? '')) ?: throw new Fail('NO_NAME', 'কোন দোকান থেকে আনলেন লিখুন।', 'Write which shop it came from.');
        $supplier = Shop::table('suppliers')->where(['kind' => 'neighbour', 'name' => $name])->value('id') ?? Shop::insert('suppliers', ['name' => mb_substr($name, 0, 200), 'kind' => 'neighbour', 'return_bp' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $p = Shop::get('products', $in['product_id'] ?? 0);
        // The price is for all pieces together, so they are one pack.
        $line = ['product_id' => $p->id, 'batch_no' => $in['batch_no'] ?? '', 'exp' => $in['exp'] ?? '', 'packs' => 1, 'per_pack' => max(1, (int) ($in['qty'] ?? 0)), 'price' => max(0, (int) ($in['paid'] ?? 0)), 'mrp' => (int) ($in['mrp'] ?? 0)];
        (int) ($in['qty'] ?? 0) > 0 || throw new Fail('BAD_QTY', 'কয়টি আনলেন লিখুন।', 'Write how many came.');

        return self::take(['uuid' => $in['uuid'] ?? null, 'supplier_id' => $supplier, 'invoice_no' => 'জরুরি '.Shop::day(), 'lines' => [$line], 'seen' => ['SAME_INVOICE', 'SHORT_EXPIRY', 'DEARER', 'NEW_MRP', 'TOO_MUCH', 'ABOVE_MRP'], 'pay' => empty($in['later']) ? (int) ($in['paid'] ?? 0) : 0]);
    }

    // ------------------------------------------------------------------ back for another reason than the expiry (F075)

    /** @return array<string, mixed> */
    public static function back(int $line, int $qty, string $reason): array
    {
        return Books::tx(function () use ($line, $qty, $reason): array {
            $l = Shop::get('purchase_lines', $line, true);
            $x = Shop::get('purchases', $l->purchase_id, true);
            trim($reason) !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
            $qty > 0 && $qty <= $l->qty - $l->returned || throw new Fail('TOO_MANY', 'এই লাইন থেকে ফেরত দেওয়া যাবে সর্বোচ্চ '.($l->qty - $l->returned).'টি।', 'At most '.($l->qty - $l->returned).' can go back from this line.');
            $value = Stock::move((int) $l->batch_id, -$qty, 'purchase_return', 'shelf', ['type' => 'purchase', 'id' => (int) $x->id, 'note' => $reason]);
            $id = Shop::insert('purchase_returns', ['purchase_line_id' => $line, 'supplier_id' => $x->supplier_id, 'qty' => $qty, 'amount' => $value, 'reason' => mb_substr($reason, 0, 300), 'staff_id' => Shop::staff()->id, 'at' => now()]);
            Shop::table('purchase_lines')->where('id', $line)->update(['returned' => $l->returned + $qty]);
            Shop::table('purchases')->where('id', $x->id)->update(['returned' => $x->returned + $value]);
            $batch = Stock::batch((int) $l->batch_id);
            $batch->schedule === 'antibiotic' && Stock::register('antibiotic', -$qty, $batch, ['type' => 'purchase', 'id' => (int) $x->id, 'reason' => 'purchase_return']);
            Books::post('purchase_return', [['2000', $value, 'party' => 'supplier', 'id' => $x->supplier_id], ['1200', -$value]], 'purchase', (int) $x->id, $reason);
            Audit::add('purchase.return', 'purchases', (int) $x->id, null, ['qty' => $qty, 'amount' => $value], $reason);

            return ['id' => $id, 'amount' => $value];
        });
    }

    // ------------------------------------------------------------------ paying (F076)

    /** @param array{supplier_id: int, amount: int, money_account_id?: ?int, covers?: list<int>, cheque_no?: ?string, cheque_on?: ?string, early_discount?: int} $in @return array<string, mixed> */
    public static function pay(array $in): array
    {
        return Books::tx(function () use ($in): array {
            $supplier = Shop::get('suppliers', $in['supplier_id'] ?? 0, true);
            $amount = (int) ($in['amount'] ?? 0);
            $early = max(0, (int) ($in['early_discount'] ?? 0));
            $owed = self::owed((int) $supplier->id);
            $amount > 0 || throw new Fail('BAD_AMOUNT', 'কত টাকা দিলেন লিখুন।', 'Write how much was paid.');
            $amount + $early <= $owed || throw new Fail('TOO_MUCH', 'এই কোম্পানির পাওনা '.Say::taka($owed).'। এর বেশি দেওয়া যাবে না।', 'This company is owed '.Say::taka($owed, 'en').'. No more can be paid.', 422, ['owed' => $owed]);
            $cheque = trim((string) ($in['cheque_no'] ?? ''));
            $account = Shop::get('money_accounts', $in['money_account_id'] ?? ($cheque !== '' ? Shop::table('money_accounts')->where('kind', 'bank')->value('id') : Books::moneyFor('cash')));
            $left = $amount + $early;
            $open = Shop::table('purchases')->where('supplier_id', $supplier->id)->whereNull('void_at')->whereRaw('total - returned - paid > 0')->orderByRaw($in['covers'] ?? [] ? 'id in ('.implode(',', array_map('intval', $in['covers'])).') desc' : '1')->orderBy('invoice_on')->orderBy('id')->lockForUpdate()->get();
            $covers = [];
            foreach ($open as $x) {
                $take = min($left, $x->total - $x->returned - $x->paid);
                if ($take > 0) {
                    Shop::table('purchases')->where('id', $x->id)->update(['paid' => $x->paid + $take]);
                    $covers[] = ['id' => $x->id, 'amount' => $take];
                    $left -= $take;
                }
            }
            $id = Shop::insert('supplier_payments', ['supplier_id' => $supplier->id, 'money_account_id' => $account->id, 'amount' => $amount, 'early_discount' => $early, 'covers' => $covers, 'cheque_no' => $cheque ?: null, 'cheque_on' => $in['cheque_on'] ?? null, 'cheque_state' => $cheque !== '' ? 'given' : null, 'staff_id' => Shop::staff()->id, 'day' => Shop::day(), 'at' => now()]);
            // A cheque is not money that has left yet.
            Books::post('supplier', [['2000', $amount + $early, 'party' => 'supplier', 'id' => $supplier->id], $cheque !== '' ? ['2050', -$amount] : ['1000', -$amount, 'money' => $account->id], ['4300', -$early]], 'supplier_payment', $id);
            Audit::add('supplier.pay', 'supplier_payments', $id, null, ['amount' => $amount, 'early' => $early, 'cheque' => $cheque]);

            return ['id' => $id, 'owed' => self::owed((int) $supplier->id)];
        });
    }

    public static function cheque(int $id, string $to): void
    {
        Books::tx(function () use ($id, $to): void {
            $p = Shop::get('supplier_payments', $id, true);
            $p->cheque_state === 'given' && in_array($to, ['passed', 'bounced'], true) || throw Fail::flow((string) $p->cheque_state, $to);
            if ($to === 'passed') {
                Books::post('supplier', [['2050', $p->amount], ['1000', -$p->amount, 'money' => $p->money_account_id]], 'supplier_payment', $id, "চেক {$p->cheque_no} পাস");
            } else {
                Books::post('supplier', [['2050', $p->amount], ['4300', $p->early_discount], ['2000', -$p->amount - $p->early_discount, 'party' => 'supplier', 'id' => $p->supplier_id]], 'supplier_payment', $id, "চেক {$p->cheque_no} ফেরত");
                foreach (json_decode($p->covers ?? '[]', true) as $one) {
                    Shop::table('purchases')->where('id', $one['id'])->decrement('paid', $one['amount']);
                }
                Notices::add("cheque:$id", 1, "চেক {$p->cheque_no} ফেরত এসেছে, দেনা আবার বাকি।", "Cheque {$p->cheque_no} bounced. The debt is open again.", 'buy/suppliers', (int) $p->amount, ['owner', 'accountant']);
            }
            Shop::table('supplier_payments')->where('id', $id)->update(['cheque_state' => $to]);
            Audit::add("cheque.$to", 'supplier_payments', $id);
        });
    }

    public static function owed(int $supplier): int
    {
        return -(int) Shop::table('journal_lines')->where(['account' => '2000', 'party' => 'supplier', 'party_id' => $supplier])->sum('amount');
    }

    /** What must be paid when, the oldest first. @return list<array<string, mixed>> */
    public static function debts(): array
    {
        $today = Shop::day();

        return Shop::table('purchases')->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')->whereNull('void_at')->whereRaw('purchases.total - purchases.returned - purchases.paid > 0')->orderBy('due_on')
            ->get(['purchases.id', 'purchases.supplier_id', 'suppliers.name', 'suppliers.early_bp', 'suppliers.early_days', 'purchases.invoice_no', 'purchases.invoice_on', 'purchases.due_on', 'purchases.total', 'purchases.returned', 'purchases.paid'])
            ->map(fn (object $x): array => (array) $x + ['left' => $x->total - $x->returned - $x->paid, 'late' => max(0, Calc::daysBetween($x->due_on ?? $today, $today)),
                'early' => $x->early_bp > 0 && Calc::daysBetween($x->invoice_on, $today) <= $x->early_days ? Calc::percent($x->total - $x->returned - $x->paid, (int) $x->early_bp) : 0])->all();
    }

    /** F077: how a company really behaves, from its own deliveries. @return array<string, mixed> */
    public static function judge(int $supplier): array
    {
        $orders = Shop::table('orders')->where('supplier_id', $supplier)->whereIn('state', ['part', 'full', 'paid'])->get();
        $first = Shop::table('purchases')->whereIn('order_id', $orders->pluck('id'))->groupBy('order_id')->selectRaw('order_id, min(day) as d')->pluck('d', 'order_id');
        $days = $orders->filter(fn (object $o): bool => isset($first[$o->id]))->map(fn (object $o): int => Calc::daysBetween(Calc::day(strtotime($o->created_at.' UTC')), $first[$o->id]));
        $lines = Shop::table('order_lines')->whereIn('order_id', $orders->pluck('id'))->selectRaw('sum(packs * per_pack) as want, sum(least(got, packs * per_pack)) as got')->first();
        $claims = Shop::table('claims')->where('supplier_id', $supplier)->whereIn('state', ['granted', 'settled', 'refused'])->selectRaw('sum(amount) as amount, sum(received) as received')->first();
        $sold = Shop::table('bill_lines')->join('batches', 'batches.id', '=', 'bill_lines.batch_id')->where('batches.supplier_id', $supplier)->selectRaw('sum(net) as net, sum(cost) as cost')->first();
        $bp = fn ($part, $of): ?int => (int) $of === 0 ? null : (int) round($part * 10000 / $of);

        return ['orders' => $orders->count(), 'days' => $days->isEmpty() ? null : round($days->avg(), 1), 'full_bp' => $bp($lines->got ?? 0, $lines->want ?? 0), 'claims_bp' => $bp($claims->received ?? 0, $claims->amount ?? 0), 'profit' => (int) (($sold->net ?? 0) - ($sold->cost ?? 0)), 'margin_bp' => $bp(($sold->net ?? 0) - ($sold->cost ?? 0), $sold->net ?? 0)];
    }

    /**
     * F072: several offers for the same need, by what a piece really costs and what is left over.
     *
     * @param  list<array{name?: string, packs: int, free: int, per_pack: int, price: int, discount_bp?: int}>  $offers
     * @return list<array<string, mixed>>
     */
    public static function offers(int $product, array $offers): array
    {
        $p = Shop::get('products', $product);
        $speed = Speed::of((int) Shop::branch(), [$product])[$product]['per_day'] ?? 0.0;
        $have = array_sum(array_column(Stock::sellable($product), 'qty'));

        return collect($offers)->map(function (array $o) use ($p, $speed, $have): array {
            $c = Calc::buyCost(['packs' => (int) $o['packs'], 'free' => (int) ($o['free'] ?? 0), 'perPack' => max(1, (int) $o['per_pack']), 'price' => (int) $o['price'], 'discountBp' => (int) ($o['discount_bp'] ?? 0)]);
            $mrp = $p->mrp === null ? null : Calc::linePrice($c['qty'], (int) $p->mrp, (int) $p->strip_size);

            return $o + ['total' => $c['total'], 'qty' => $c['qty'], 'per_piece' => Calc::perPiece($c['total'], $c['qty']), 'profit' => $mrp === null ? null : $mrp - $c['total'], 'days' => $speed > 0 ? (int) ceil(($have + $c['qty']) / $speed) : null];
        })->sortBy(fn (array $o): float => $o['qty'] ? $o['total'] / $o['qty'] : INF)->values()->all();
    }

    // ------------------------------------------------------------------ prices (F062)

    /** Medicines that lie on the shelf with more than one MRP. @return list<array<string, mixed>> */
    public static function prices(): array
    {
        $rows = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where(['stock.branch_id' => Shop::branch(), 'stock.place' => 'shelf'])->where('stock.qty', '>', 0)->orderBy('batches.id')
            ->get(['products.id', 'products.name', 'products.strength', 'products.form', 'products.strip_size', 'products.company', 'products.mrp', 'batches.batch_no', 'batches.exp', 'batches.mrp as batch_mrp', 'batches.pack', 'stock.qty'])->groupBy('id');

        return $rows->filter(fn ($list): bool => $list->map(fn (object $b): string => (string) ($b->batch_mrp / $b->pack))->unique()->count() > 1)->map(fn ($list): array => ['id' => $list[0]->id, 'name' => $list[0]->name, 'strength' => $list[0]->strength, 'form' => $list[0]->form, 'strip_size' => $list[0]->strip_size, 'company' => $list[0]->company, 'mrp' => $list[0]->mrp,
            'batches' => $list->map(fn (object $b): array => ['batch_no' => $b->batch_no, 'exp' => $b->exp, 'mrp' => $b->batch_mrp, 'pack' => $b->pack, 'qty' => $b->qty])->all()])->values()->all();
    }

    /**
     * New prices for a whole company: shown first, written only when asked. A batch keeps the price that is printed on it.
     *
     * @return list<array<string, mixed>>
     */
    public static function reprice(string $company, int $bp, bool $write): array
    {
        abs($bp) <= 5000 && $bp !== 0 || throw new Fail('BAD_AMOUNT', 'কত শতাংশ বাড়ল বা কমল লিখুন।', 'Write by how many percent.');

        return Books::tx(function () use ($company, $bp, $write): array {
            $out = [];
            foreach (Shop::table('products')->where('company', $company)->whereNotNull('mrp')->where('active', true)->orderBy('name')->get() as $p) {
                $new = (int) $p->mrp + Calc::percent(abs((int) $p->mrp), abs($bp)) * ($bp < 0 ? -1 : 1);
                $out[] = ['id' => $p->id, 'name' => $p->name, 'strength' => $p->strength, 'old' => (int) $p->mrp, 'new' => $new];
                $write && Shop::table('products')->where('id', $p->id)->update(['mrp' => $new, 'changed_at' => now()]);
            }
            $write && Audit::add('price.company', null, null, null, ['company' => $company, 'bp' => $bp, 'count' => count($out)]);

            return $out;
        });
    }
}
