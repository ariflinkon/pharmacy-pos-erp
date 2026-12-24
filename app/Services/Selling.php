<?php

namespace App\Services;

use App\Domain\Calc;
use App\Domain\Safety;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Makes a bill. The counter has already shown the same figures; this is where they count. */
final class Selling
{
    /**
     * @param  array<string, mixed>  $in  docs/API.md, "A sale"
     * @return array<string, mixed>
     */
    public static function sell(array $in): array
    {
        $deviceAt = isset($in['device_at']) ? (int) $in['device_at'] : null;
        $offline = (bool) ($in['offline'] ?? false);
        // The counter keeps its own clock from going back (Calc::trustedNow). Here a bill can never come from the future.
        $at = $offline && $deviceAt !== null ? min(Shop::now(), $deviceAt) : Shop::now();

        return Once::run($in['uuid'] ?? null, 'sale', fn (): array => self::make($in, $at, $offline, $deviceAt), $deviceAt);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function make(array $in, int $at, bool $offline, ?int $deviceAt): array
    {
        Package::needSale($offline ? $deviceAt : null);
        $day = Shop::day($at);
        $wholesale = ($in['kind'] ?? 'retail') === 'wholesale';
        $wholesale && Package::need('wholesale');
        $asked = array_values((array) ($in['lines'] ?? []));
        $asked !== [] || throw new Fail('EMPTY', 'বিলে কোনো ওষুধ নেই।', 'There is nothing on the bill.');
        count($asked) <= 200 || throw new Fail('TOO_LONG', 'এক বিলে ২০০ লাইনের বেশি নয়।', 'A bill has 200 lines at most.');

        $customer = empty($in['customer']) ? null : People::customer((array) $in['customer']);
        $patient = empty($in['patient_id']) ? null : Shop::get('patients', $in['patient_id']);
        $group = $customer?->group_id === null ? null : Shop::table('groups')->where(['id' => $customer->group_id, 'active' => true])->first();

        $uuid = strtolower((string) ($in['uuid'] ?? Str::uuid()));
        $draft = Shop::table('bills')->where('uuid', $uuid)->lockForUpdate()->first();
        if ($draft !== null) {
            in_array($draft->state, ['open', 'held'], true) || throw Fail::flow($draft->state, 'paid');
        }
        // At a separate cash desk the discount and the warnings are those of the seller who made the bill.
        $seller = $draft === null ? Shop::staff() : Shop::get('staff', $draft->staff_id);

        [$parts, $products] = self::parts($asked, $at, $offline);
        $rx = self::prescription($in, $parts, $products, $patient);

        // ---------------------------------------------------------------- price
        $limit = Roles::discountLimit($seller);
        $auto = [];
        foreach ($parts as $i => $p) {
            $auto[$i] = self::autoDiscount($products[$p['product_id']], $group, $day);
        }
        $billIn = ['lines' => array_map(fn (array $p, int $i): array => ['qty' => $p['qty'], 'packPrice' => $p['price'], 'pack' => $p['pack'], 'discountBp' => $p['discount_bp'] ?? $auto[$i], 'vatBp' => Catalog::vatBp($products[$p['product_id']]), 'noDiscount' => (bool) $products[$p['product_id']]->no_discount], $parts, array_keys($parts)),
            'discount' => max(0, (int) ($in['discount'] ?? 0)), 'discountBp' => max(0, min(10000, (int) ($in['discount_bp'] ?? 0))), 'roundStep' => (int) Shop::setting('round_step')];
        $bill = Calc::bill($billIn);
        if (isset($in['total']) && (int) $in['total'] !== $bill['total']) {
            throw new Fail('PRICE_CHANGED', 'দাম বা ব্যাচ বদলেছে। নতুন মোট দেখে আবার টাকা নিন।', 'A price or batch has changed. Look at the new total and take the payment again.', 409, ['total' => $bill['total'], 'parts' => $parts]);
        }
        $flags = array_intersect_key((array) ($in['flags'] ?? []), array_flip(['cold_pack', 'child_told', 'scanned', 'counsel_told']));
        $approvals = (array) ($in['approvals'] ?? []);
        $open = $bill['gross'] === 0 ? 0 : intdiv(($bill['lineDiscount'] + $bill['billDiscount']) * 10000, $bill['gross']);
        $given = 0;
        foreach ($bill['lines'] as $i => $l) {
            $given += max(0, $l['discount'] + $l['share'] - Calc::percent($l['gross'], $auto[$i]));
        }
        if ($given > 0 && $open > $limit) {
            if ($offline) {
                $flags['over_limit'] = $open;                           // the money is taken; the owner sees it under unusual events
            } else {
                $own = Approve::need('discount', $bill['lineDiscount'] + $bill['billDiscount'], 'ছাড় আপনার সীমার বেশি ('.round($open / 100, 1).'%)।', 'The discount is above your limit.', $approvals['discount'] ?? null);
                Audit::add('sale.discount_over', null, null, null, ['bp' => $open, 'amount' => $bill['lineDiscount'] + $bill['billDiscount']], $in['discount_reason'] ?? null, $own);
            }
        }

        // ---------------------------------------------------------------- safety
        self::safety($in, $products, $asked, $patient, $offline, $seller);
        if (! Shop::table('duties')->join('staff', 'staff.id', '=', 'duties.staff_id')->where(['duties.branch_id' => Shop::branch(), 'staff.pharmacist' => true])->whereIn('duties.kind', ['work', 'night'])->whereNull('duties.to_at')->exists()
            && ! in_array('pharmacist', Roles::of(Shop::staff()), true) && $products->contains(fn (object $p): bool => Catalog::needsRx($p))) {
            $flags['no_pharmacist'] = true;
        }

        // ---------------------------------------------------------------- the bill
        $separate = (bool) Shop::setting('cashier_separate');
        $paid = $separate ? 'paid' : 'given';
        $names = ['staff' => $seller->name, 'cashier' => Shop::staff()->name];
        $row = ['branch_id' => Shop::branch(), 'counter_id' => Shop::counterId(), 'device_id' => Shop::device()->id ?? null, 'shift_id' => self::shift($in['shift'] ?? null), 'uuid' => $uuid, 'memo_no' => self::memoNo($in['memo_no'] ?? null, $flags),
            'token' => $draft->token ?? null, 'state' => $paid, 'kind' => $wholesale ? 'wholesale' : 'retail', 'customer_id' => $customer->id ?? $patient->customer_id ?? null, 'patient_id' => $patient->id ?? null, 'prescription_id' => $rx->id ?? null,
            'customer_name' => $patient->name ?? $customer->name ?? ($rx->patient_name ?? null), 'gross' => $bill['gross'], 'line_discount' => $bill['lineDiscount'], 'bill_discount' => $bill['billDiscount'], 'vat' => $bill['vat'], 'rounding' => $bill['rounding'], 'total' => $bill['total'],
            'seller' => json_encode($names, JSON_UNESCAPED_UNICODE), 'staff_id' => $seller->id, 'cashier_id' => Shop::staff()->id, 'day' => $day, 'offline' => $offline, 'device_at' => $deviceAt === null ? null : gmdate('Y-m-d H:i:s', $deviceAt), 'at' => now(),
            'given_at' => $separate ? null : now(), 'flags' => json_encode((object) $flags)];
        if ($draft === null) {
            $id = Shop::insert('bills', $row);
        } else {
            $id = (int) $draft->id;
            Shop::table('bills')->where('id', $id)->update($row);
        }

        [$cost, $short] = self::lines($id, $parts, $products, $bill['lines'], $billIn['lines'], $offline, $day, $rx, $approvals);
        Shop::table('bills')->where('id', $id)->update(['cost' => $cost + $short]);

        $money = self::pay($id, (array) ($in['payments'] ?? []), $bill['total'], $customer, $offline, $day, $approvals);
        $billVat = $bill['vat'];
        Books::post('sale', [...$money, ['4000', -($bill['gross'] - $billVat)], ['2200', -$billVat], ['4010', $bill['lineDiscount'] + $bill['billDiscount']], ['4020', -$bill['rounding']],
            ['5000', $cost + $short], ['1200', -$cost], ['1250', -$short]], 'bill', $id, null, $day);

        self::refills($asked, $customer, $patient, $products, $day);
        foreach ((array) ($in['counsels'] ?? []) as $topic) {
            Shop::insert('counsels', ['bill_id' => $id, 'topic' => mb_substr((string) $topic, 0, 30), 'staff_id' => Shop::staff()->id, 'at' => now()]);
        }

        return Bills::show($id);
    }

    // -------------------------------------------------------------------- which batches

    /**
     * @param  list<array<string, mixed>>  $asked
     * @return array{0: list<array<string, mixed>>, 1: Collection<int, object>}
     */
    private static function parts(array &$asked, int $at, bool $offline): array
    {
        $today = Calc::day($at);
        $products = collect();
        $parts = [];
        $used = [];                                                     // the same batch on two lines of one bill
        foreach ($asked as $n => &$line) {
            $product = empty($line['product_id']) ? Catalog::ensure((int) ($line['medicine_id'] ?? 0)) : Shop::get('products', $line['product_id']);
            $line['product_id'] = $product->id;
            $products[$product->id] = $product;
            $qty = (int) ($line['qty'] ?? 0);
            $qty > 0 || throw new Fail('BAD_QTY', "{$product->name}: পরিমাণ লিখুন।", "{$product->name}: write the quantity.");
            if (in_array($product->state, ['banned', 'recalled'], true)) {
                throw new Fail('BANNED', "{$product->name} বিক্রি বন্ধ, এটি ".($product->state === 'banned' ? 'নিষিদ্ধ' : 'প্রত্যাহার করা').'। আলাদা রাখুন।', "{$product->name} may not be sold: it is {$product->state}. Keep it apart.", 422, ['product_id' => $product->id]);
            }
            $common = ['line' => $n, 'product_id' => $product->id, 'discount_bp' => isset($line['discount_bp']) ? max(0, min(10000, (int) $line['discount_bp'])) : null, 'instead_of' => empty($line['instead_of']) ? null : Shop::get('products', $line['instead_of'])->id, 'dose' => $line['dose'] ?? null, 'batch_reason' => $line['batch_reason'] ?? null];
            if ($product->kind === 'service') {
                $price = min((int) ($line['price'] ?? $product->mrp ?? 0), (int) ($product->mrp ?? 0));
                $parts[] = $common + ['batch_id' => null, 'qty' => $qty, 'price' => $price, 'pack' => 1];

                continue;
            }
            if (! $product->breakable && $qty % $product->strip_size !== 0) {
                throw new Fail('WHOLE_ONLY', "{$product->name} ভেঙে বিক্রি করা যায় না।", "{$product->name} cannot be split.");
            }
            if (! empty($line['opening'])) {
                $line['batch_id'] = Opening::batch($product, (array) $line['opening']);
                $line['parts'] = [];
            }
            // Offline the pack is already in the hand of the customer, so exactly those batches count. Online the server picks.
            $wanted = array_map(fn (array $p): array => ['id' => (int) $p['batch_id'], 'qty' => (int) $p['qty']], (array) ($line['parts'] ?? []));
            if ($offline && $wanted !== []) {
                array_sum(array_column($wanted, 'qty')) === $qty && min(array_column($wanted, 'qty')) > 0 || throw new Fail('BAD_QTY', 'ব্যাচের যোগফল মেলে না।', 'The batches do not add up.');
                $picked = ['parts' => $wanted, 'short' => 0];
            } else {
                $have = array_map(fn (array $b): array => ['qty' => $b['qty'] - ($used[$b['id']] ?? 0)] + $b, Stock::sellable($product->id));
                $first = empty($line['batch_id']) ? null : (int) $line['batch_id'];
                $picked = Calc::pickBatches($qty, $have, $today, $first);
                if ($first !== null && $picked['parts'] !== [] && Calc::pickBatches($qty, $have, $today)['parts'][0]['id'] !== $picked['parts'][0]['id'] && blank($line['batch_reason'] ?? null)) {
                    throw new Fail('BATCH_REASON', 'আগে মেয়াদ শেষ হবে এমন ব্যাচ আছে। অন্যটি দেওয়ার কারণ লিখুন।', 'Another batch expires earlier. Write why this one goes out.', 422, ['product_id' => $product->id]);
                }
                if ($picked['short'] > 0) {
                    $first !== null && self::sellableBatch($first, $product, $at);
                    $left = $qty - $picked['short'];
                    if (! $offline) {
                        $old = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.product_id' => $product->id, 'stock.branch_id' => Shop::branch(), 'place' => 'shelf'])->where('qty', '>', 0)->where('exp', '<', $today)->exists();
                        throw $old && $left === 0
                            ? new Fail('EXPIRED', "{$product->name}: মেয়াদ শেষ, বিক্রি করা যাবে না। ফেরতের তালিকায় দিন।", "{$product->name} has expired and may not be sold. Put it on the return list.", 422, ['product_id' => $product->id])
                            : new Fail('NOT_ENOUGH', "{$product->name}: মজুদে আছে {$left}টি। পরিমাণ কমান বা বিকল্প দেখুন।", "{$product->name}: only {$left} left. Take fewer or look at the alternatives.", 409, ['product_id' => $product->id, 'left' => $left, 'asked' => $qty]);
                    }
                    $last = $picked['parts'] === [] ? Shop::table('batches')->where('product_id', $product->id)->where('state', 'active')->where(fn ($q) => $q->whereNull('exp')->orWhere('exp', '>=', $today))->orderBy('exp')->value('id') : array_pop($picked['parts'])['id'];
                    $last !== null || throw new Fail('NO_BATCH', "{$product->name}: কোনো ব্যাচ নেই। আগে মজুদ বসান।", "{$product->name} has no batch. Enter its stock first.");
                    $picked['parts'][] = ['id' => (int) $last, 'qty' => $qty - array_sum(array_column($picked['parts'], 'qty'))];
                }
            }
            foreach ($picked['parts'] as $part) {
                $batch = self::sellableBatch($part['id'], $product, $at);
                $used[$batch->id] = ($used[$batch->id] ?? 0) + $part['qty'];
                $price = isset($line['price']) ? (int) $line['price'] : (int) $batch->mrp;
                if ($price > $batch->mrp || $price < 0) {
                    throw new Fail('ABOVE_MRP', "{$product->name}: প্যাকেটের দামের (MRP) বেশি নেওয়া যাবে না।", "{$product->name}: the price may not be above the MRP on the pack.", 422, ['product_id' => $product->id, 'mrp' => $batch->mrp]);
                }
                $parts[] = $common + ['batch_id' => $batch->id, 'qty' => $part['qty'], 'price' => $price, 'pack' => $batch->pack];
            }
        }

        return [$parts, $products];
    }

    /** The batch belongs to the product, is not held back and has not expired on the day of the sale. */
    private static function sellableBatch(int $id, object $product, int $at): object
    {
        $batch = Shop::get('batches', $id);
        (int) $batch->product_id === (int) $product->id || throw Fail::missing('batches');
        if (! Calc::isSellable($batch->exp, $at)) {
            throw new Fail('EXPIRED', "{$product->name}: মেয়াদ শেষ, বিক্রি করা যাবে না। ফেরতের তালিকায় দিন।", "{$product->name} has expired and may not be sold. Put it on the return list.", 422, ['product_id' => $product->id, 'batch_id' => $id]);
        }
        if ($batch->state !== 'active') {
            throw new Fail($batch->state === 'recalled' ? 'RECALLED' : 'HELD', "{$product->name}, ব্যাচ {$batch->batch_no}: ".($batch->state === 'recalled' ? 'প্রত্যাহার করা হয়েছে' : 'আলাদা রাখা আছে').', বিক্রি বন্ধ।', "{$product->name}, batch {$batch->batch_no} is {$batch->state} and may not be sold.", 422, ['product_id' => $product->id, 'batch_id' => $id]);
        }

        return $batch;
    }

    private static function autoDiscount(object $product, ?object $group, string $day): int
    {
        $rules = Shop::table('discounts')->where('active', true)->where(fn ($q) => $q->whereNull('starts')->orWhere('starts', '<=', $day))->where(fn ($q) => $q->whereNull('ends')->orWhere('ends', '>=', $day))
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('scope', 'company')->where('value', $product->company))->orWhere(fn ($w) => $w->where('scope', 'kind')->where('value', $product->kind)))->max('bp');
        // F097: no reward for buying more antibiotics or controlled medicine.
        $member = in_array($product->schedule, ['antibiotic', 'controlled'], true) ? 0 : (int) ($group->discount_bp ?? 0);

        return (int) max($product->discount_bp, (int) $rules, $member);
    }

    // -------------------------------------------------------------------- prescription

    /** @param array<string, mixed> $in @param list<array<string, mixed>> $parts @param Collection<int, object> $products */
    private static function prescription(array $in, array $parts, Collection $products, ?object $patient): ?object
    {
        $need = $products->filter(fn (object $p): bool => Catalog::needsRx($p));
        $qty = [];
        foreach ($parts as $part) {
            $qty[$part['product_id']] = ($qty[$part['product_id']] ?? 0) + $part['qty'];
        }
        if (! empty($in['prescription_id'])) {
            $rx = Shop::get('prescriptions', $in['prescription_id']);
            $on = Shop::table('prescription_lines')->where('prescription_id', $rx->id)->pluck('product_id')->filter()->all();
            // What needs no prescription may be on the same bill without being on the paper.
            $rx = Rx::give((int) $rx->id, array_filter($qty, fn (int $p): bool => isset($need[$p]) || in_array($p, $on), ARRAY_FILTER_USE_KEY), false);
        } elseif ($need->isNotEmpty()) {
            $rx = (array) ($in['rx'] ?? []);
            $name = trim((string) ($rx['patient'] ?? '')) ?: Vault::open($patient?->name);
            $controlled = $need->contains(fn (object $p): bool => $p->schedule === 'controlled');
            if (blank($rx['doctor'] ?? null) || blank($name) || blank($rx['date'] ?? null) || ($controlled && blank($rx['bmdc'] ?? null))) {
                $names = $need->pluck('name')->implode(', ');
                throw new Fail('NEEDS_RX', "$names: প্রেসক্রিপশনের তথ্য লাগবে। চিকিৎসক, রোগী ও তারিখ".($controlled ? ' এবং BMDC নম্বর' : '').' লিখুন।', "$names: a prescription is needed. Write the doctor, the patient and the date".($controlled ? ' and the BMDC number.' : '.'), 422, ['products' => $need->keys()->values()->all(), 'controlled' => $controlled]);
            }
            $lines = [];
            foreach ($need as $id => $product) {
                $written = (int) ($rx['qty'][$id] ?? $qty[$id]);
                $line = collect($parts)->firstWhere('product_id', $id);
                $lines[] = ['product_id' => $id, 'qty' => max($written, $qty[$id]), 'dose' => $line['dose']['code'] ?? null, 'days' => $line['dose']['days'] ?? null, 'meal' => $line['dose']['meal'] ?? null];
            }
            $rx = Rx::give(Rx::make(['lines' => $lines, 'patient' => $name, 'patient_id' => $patient->id ?? null] + $rx), array_intersect_key($qty, $need->all()), true);
        } else {
            return null;
        }
        $rx->person = Vault::open($rx->patient_name);

        return $rx;
    }

    // -------------------------------------------------------------------- safety

    /** @param array<string, mixed> $in @param Collection<int, object> $products @param list<array<string, mixed>> $asked */
    private static function safety(array $in, Collection $products, array $asked, ?object $patient, bool $offline, object $seller): void
    {
        $answers = collect((array) ($in['safety'] ?? []))->keyBy('rule');
        foreach (self::alerts($products, $asked, $patient) as $alert) {
            if ($alert['level'] === 3) {
                continue;
            }
            $answer = $answers[$alert['rule']] ?? null;
            $reason = trim((string) ($answer['reason'] ?? ''));
            if ($alert['level'] === 1 && ! $offline && ($reason === '' || ! Roles::may('safety.pass', $seller))) {
                throw new Fail('SAFETY_STOP', $alert['bn'].'। ফার্মাসিস্ট কারণ লিখে অনুমতি না দিলে বিক্রি হবে না।', $alert['en'].'. A pharmacist must write a reason before this can be sold.', 422, ['alert' => $alert]);
            }
            if ($alert['level'] === 2 && $answer === null && ! $offline) {
                throw new Fail('SAFETY_LOOK', $alert['bn'], $alert['en'], 422, ['alert' => $alert]);
            }
            Shop::insert('safety_events', ['rule' => $alert['rule'], 'level' => $alert['level'], 'text' => mb_substr($alert['bn'], 0, 500), 'answer' => $alert['level'] === 1 ? 'passed' : 'accepted', 'reason' => $reason ?: ($answer === null ? 'অফলাইনে, উত্তর নেই' : null), 'staff_id' => $seller->id, 'at' => now()]);
        }
    }

    /** @param Collection<int, object> $products @param list<array<string, mixed>> $asked @return list<array<string, mixed>> */
    public static function alerts(Collection $products, array $asked, ?object $patient): array
    {
        $drugs = [];
        foreach ($asked as $line) {
            $p = $products[$line['product_id']];
            $drugs[$p->id] = ['key' => $p->id, 'name' => trim($p->name.' '.$p->strength), 'ingredients' => json_decode($p->ingredients ?? '[]', true) ?: [], 'perDay' => $line['dose']['per_day'] ?? null];
        }
        if ($patient !== null) {
            foreach (Shop::table('refills')->join('products', 'products.id', '=', 'refills.product_id')->where(['refills.patient_id' => $patient->id, 'refills.active' => true])->where('refills.last', '>=', Shop::today())->get(['products.id', 'products.name', 'products.strength', 'products.ingredients']) as $now) {
                $drugs[$now->id] ??= ['key' => 'now'.$now->id, 'name' => trim($now->name.' '.$now->strength), 'ingredients' => json_decode($now->ingredients ?? '[]', true) ?: [], 'current' => true];
            }
        }

        return Safety::check(array_values($drugs), People::health($patient), SafetyData::rulesFor(array_values($drugs)));
    }

    // -------------------------------------------------------------------- lines, stock and registers

    /**
     * @param  list<array<string, mixed>>  $parts
     * @param  Collection<int, object>  $products
     * @param  list<array<string, int>>  $sums
     * @param  list<array<string, mixed>>  $calc
     * @return array{0: int, 1: int} cost from stock, cost of what was sold but not there
     */
    private static function lines(int $bill, array $parts, Collection $products, array $sums, array $calc, bool $offline, string $day, ?object $rx, array $approvals): array
    {
        [$cost, $shortCost, $below] = [0, 0, false];
        foreach ($parts as $i => $part) {
            $product = $products[$part['product_id']];
            $batch = $part['batch_id'] === null ? null : Stock::batch($part['batch_id']);
            $was = ['name' => $product->name, 'name_bn' => $product->name_bn, 'strength' => $product->strength, 'generic' => $product->generic, 'company' => $product->company, 'form' => $product->form, 'strip' => $batch->strip_size ?? 1,
                'batch' => $batch->batch_no ?? null, 'exp' => $batch->exp ?? null, 'cold' => (bool) $product->cold, 'kind' => $product->kind, 'warranty' => $product->warranty_months];
            if ($part['instead_of'] !== null) {
                $other = Shop::get('products', $part['instead_of']);
                $was['instead_of'] = trim($other->name.' '.$other->strength);
            }
            $id = Shop::insert('bill_lines', ['branch_id' => Shop::branch(), 'bill_id' => $bill, 'no' => $i + 1, 'product_id' => $product->id, 'batch_id' => $part['batch_id'], 'was' => $was, 'qty' => $part['qty'], 'pack_price' => $part['price'], 'pack' => $part['pack'],
                'gross' => $sums[$i]['gross'], 'discount' => $sums[$i]['discount'], 'share' => $sums[$i]['share'], 'net' => $sums[$i]['net'], 'vat_bp' => $calc[$i]['vatBp'], 'vat' => $sums[$i]['vat'], 'instead_of' => $part['instead_of'], 'batch_reason' => $part['batch_reason'], 'dose' => $part['dose'], 'schedule' => $product->schedule, 'day' => $day]);
            Shop::table('products')->where('id', $product->id)->increment('sold');
            if ($batch === null) {
                Shop::insert('services', ['bill_line_id' => $id, 'product_id' => $product->id, 'staff_id' => Shop::staff()->id, 'at' => now()]);

                continue;
            }
            $ref = ['type' => 'bill', 'id' => $bill, 'day' => $day, 'person' => $rx->person ?? null, 'extra' => $rx === null ? [] : ['doctor' => $rx->doctor_name, 'bmdc' => $rx->bmdc, 'rx' => $rx->id]];
            [$took, $short] = [$part['qty'], 0];
            if ($offline) {
                $left = (int) Shop::table('stock')->where(['branch_id' => Shop::branch(), 'batch_id' => $batch->id, 'place' => 'shelf'])->lockForUpdate()->value('qty');
                $took = min($left, $took);
                $short = $part['qty'] - $took;
            }
            $lineCost = $took > 0 ? Stock::move($batch->id, -$took, 'sale', 'shelf', $ref) : 0;
            $cost += $lineCost;
            if ($short > 0) {
                // No bill is lost. The store finds out later which strip really went out.
                $value = Calc::worth($short, $batch->cost_total, $batch->cost_qty);
                Shop::insert('shortages', ['branch_id' => Shop::branch(), 'bill_line_id' => $id, 'product_id' => $product->id, 'batch_id' => $batch->id, 'qty' => $short, 'value' => $value, 'at' => now()]);
                $shortCost += $value;
                $lineCost += $value;
            }
            Shop::table('bill_lines')->where('id', $id)->update(['cost' => $lineCost]);
            $below = $below || $sums[$i]['net'] < $lineCost;
            if ($product->schedule === 'antibiotic') {
                Stock::register('antibiotic', -$part['qty'], $batch, $ref + ['reason' => 'sale']);
            }
            if (Catalog::needsRx($product)) {
                Stock::register('rx', -$part['qty'], $batch, $ref + ['reason' => 'sale']);
            }
        }
        if ($below && ! $offline) {
            $own = Approve::need('below_cost', 1, 'একটি ওষুধ কেনা দামের নিচে যাচ্ছে।', 'A medicine is going below its cost.', $approvals['below_cost'] ?? null);
            Audit::add('sale.below_cost', 'bills', $bill, own: $own);
        }

        return [$cost, $shortCost];
    }

    // -------------------------------------------------------------------- money

    /** @param list<array<string, mixed>> $payments @return list<array<int|string, mixed>> */
    private static function pay(int $bill, array $payments, int $total, ?object $customer, bool $offline, string $day, array $approvals): array
    {
        $payments = array_values(array_filter($payments, fn (array $p): bool => (int) ($p['amount'] ?? 0) !== 0));
        if (array_sum(array_map(fn (array $p): int => (int) $p['amount'], $payments)) !== $total || array_filter($payments, fn (array $p): bool => (int) $p['amount'] < 0) !== []) {
            throw new Fail('NOT_PAID', 'টাকার যোগফল বিলের সমান নয়।', 'The payments do not add up to the bill.', 422, ['total' => $total]);
        }
        $lines = [];
        foreach ($payments as $p) {
            $amount = (int) $p['amount'];
            $method = (string) $p['method'];
            $row = ['branch_id' => Shop::branch(), 'bill_id' => $bill, 'customer_id' => $customer->id ?? null, 'shift_id' => Shop::table('bills')->where('id', $bill)->value('shift_id'), 'method' => $method, 'amount' => $amount, 'day' => $day, 'at' => now()];
            if (in_array($method, ['due', 'advance'], true)) {
                $customer !== null || throw new Fail('NEEDS_CUSTOMER', 'বাকি বা অগ্রিমের জন্য ক্রেতার নাম ও ফোন দিন।', 'Name the customer for a due or an advance.');
                $now = Shop::get('customers', $customer->id, true);
                if ($method === 'advance') {
                    $now->advance >= $amount || throw new Fail('NO_ADVANCE', 'ক্রেতার এত অগ্রিম জমা নেই।', 'The customer has not paid that much in advance.', 422, ['advance' => $now->advance]);
                } elseif (! $offline && $now->balance + $amount > $now->credit_limit) {
                    $own = Approve::need('credit', $amount, 'বাকির সীমা পার হচ্ছে।', 'This goes above the credit limit.', $approvals['credit'] ?? null);
                    Audit::add('sale.credit_over', 'bills', $bill, null, ['amount' => $amount, 'limit' => $now->credit_limit], own: $own);
                }
                $lines[] = [$method === 'due' ? '1100' : '2100', $amount, 'party' => 'customer', 'id' => $customer->id];
            } else {
                in_array($method, ['cash', 'bkash', 'nagad', 'rocket', 'card'], true) || throw new Fail('BAD_METHOD', 'টাকা নেওয়ার মাধ্যম বাছুন।', 'Choose how it is paid.');
                $row['money_account_id'] = Books::moneyFor($method);
                self::trx($row, $method, (string) ($p['trx_id'] ?? ''));
                $lines[] = ['1000', $amount, 'money' => $row['money_account_id']];
            }
            Shop::insert('payments', $row);
        }

        return $lines;
    }

    /** One TrxID pays for one thing only. @param array<string, mixed> $row */
    public static function trx(array &$row, string $method, string $trx): void
    {
        $trx = strtoupper((string) preg_replace('/\s+/', '', $trx));
        if (! in_array($method, ['bkash', 'nagad', 'rocket'], true)) {
            $row['trx_id'] = $trx ?: null;

            return;
        }
        preg_match('/^[A-Z0-9]{6,20}$/', $trx) || throw new Fail('TRX', 'TrxID লিখুন, মেসেজে যেমন আছে।', 'Write the TrxID as in the message.');
        $key = "$method:$trx";
        Shop::table('payments')->where('trx_key', $key)->exists() && throw new Fail('TRX_USED', 'এই TrxID আগে একবার ব্যবহার হয়েছে। মেসেজ মিলিয়ে দেখুন।', 'This TrxID has been used before. Check the message.', 409);
        $row['trx_id'] = $trx;
        $row['trx_key'] = $key;
    }

    // -------------------------------------------------------------------- small things

    public static function shift(?string $uuid): ?int
    {
        $counter = Shop::counterId();
        $id = $uuid !== null ? Shop::table('shifts')->where('uuid', $uuid)->value('id') : null;

        return $id ?? ($counter === null ? null : Shop::table('shifts')->where('counter_id', $counter)->whereNull('closed_at')->orderByDesc('id')->value('id'));
    }

    /** Numbers are given out by the counter itself (A-000001), so offline memos never meet. @param array<string, mixed> $flags */
    public static function memoNo(?string $wanted, array &$flags): string
    {
        $counter = Shop::counterId() === null ? null : Shop::get('counters', Shop::counterId(), true);
        $counter !== null || throw new Fail('NO_COUNTER', 'এই কম্পিউটার কোনো কাউন্টারে যুক্ত নয়। মালিক → যন্ত্র থেকে যুক্ত করুন।', 'This computer is not paired with a counter. Pair it under Owner, Devices.');
        if ($wanted !== null && preg_match('/^([A-Z]{1,3})-(\d{6,9})$/', $wanted, $m) && $m[1] === $counter->letter) {
            $no = (int) $m[2];
            if (! Shop::table('bills')->where('memo_no', $wanted)->exists()) {
                $no > $counter->last_memo && Shop::table('counters')->where('id', $counter->id)->update(['last_memo' => $no]);

                return $wanted;
            }
            $flags['memo_was'] = $wanted;
        }
        Shop::table('counters')->where('id', $counter->id)->update(['last_memo' => $counter->last_memo + 1]);

        return sprintf('%s-%06d', $counter->letter, $counter->last_memo + 1);
    }

    /** @param list<array<string, mixed>> $asked @param Collection<int, object> $products */
    private static function refills(array $asked, ?object $customer, ?object $patient, Collection $products, string $day): void
    {
        $customerId = $customer->id ?? $patient->customer_id ?? null;
        foreach ($asked as $line) {
            $perDay = (int) ($line['dose']['per_day'] ?? 0);
            if ($customerId === null || $perDay < 1 || empty($line['dose']['regular'])) {
                continue;
            }
            $before = (int) Shop::setting('refill_before');
            // What was left from last time is used up first.
            $old = Shop::table('refills')->where(['customer_id' => $customerId, 'patient_id' => $patient->id ?? null, 'product_id' => $line['product_id'], 'active' => true])->orderByDesc('last')->first();
            $start = $old !== null && $old->last >= $day ? Calc::addDays($old->last, 1) : $day;
            $when = Calc::refill(['qty' => (int) $line['qty'], 'perDay' => $perDay, 'start' => $start, 'before' => $before]);
            $old !== null && Shop::table('refills')->where('id', $old->id)->update(['active' => false]);
            Shop::insert('refills', ['customer_id' => $customerId, 'patient_id' => $patient->id ?? null, 'product_id' => $line['product_id'], 'per_day' => $perDay, 'qty' => $line['qty'], 'start' => $start, 'last' => $when['last'], 'before' => $before, 'remind' => $when['remind'], 'active' => true]);
        }
    }
}
