<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** Reading a bill, giving it out, taking things back and cancelling. A bill itself is never changed or deleted. */
final class Bills
{
    /** @return array<string, mixed> */
    public static function show(int $id): array
    {
        $b = Shop::get('bills', $id);
        $cost = Roles::may('cost');
        $lines = Shop::table('bill_lines')->where('bill_id', $id)->orderBy('no')->get()->map(function (object $l) use ($cost): array {
            $out = ['id' => $l->id, 'no' => $l->no, 'product_id' => $l->product_id, 'batch_id' => $l->batch_id, 'was' => json_decode($l->was, true), 'qty' => $l->qty, 'pack_price' => $l->pack_price, 'pack' => $l->pack, 'gross' => $l->gross,
                'discount' => $l->discount, 'share' => $l->share, 'net' => $l->net, 'vat' => $l->vat, 'returned' => $l->returned, 'dose' => json_decode($l->dose ?? 'null', true), 'schedule' => $l->schedule, 'batch_reason' => $l->batch_reason];

            return $cost ? $out + ['cost' => $l->cost] : $out;
        })->all();
        $out = ['id' => $b->id, 'uuid' => $b->uuid, 'memo_no' => $b->memo_no, 'token' => $b->token, 'state' => $b->state, 'kind' => $b->kind, 'branch_id' => $b->branch_id, 'customer_id' => $b->customer_id, 'patient_id' => $b->patient_id, 'prescription_id' => $b->prescription_id,
            'customer_name' => Vault::open($b->customer_name), 'gross' => $b->gross, 'line_discount' => $b->line_discount, 'bill_discount' => $b->bill_discount, 'vat' => $b->vat, 'rounding' => $b->rounding, 'total' => $b->total, 'refunded' => $b->refunded,
            'seller' => json_decode($b->seller ?? 'null', true), 'day' => $b->day, 'at' => $b->device_at ?? $b->at, 'offline' => (bool) $b->offline, 'printed' => $b->printed, 'void_reason' => $b->void_reason, 'flags' => json_decode($b->flags ?? '{}'), 'lines' => $lines,
            'payments' => Shop::table('payments')->where('bill_id', $id)->get(['method', 'amount', 'trx_id', 'at'])->map(fn (object $p): array => (array) $p)->all()];

        return $cost ? $out + ['cost' => $b->cost] : $out;
    }

    /**
     * F021: the seller makes the bill, the customer takes a token to the cash desk.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public static function token(array $in): array
    {
        Package::needSale();
        ! empty($in['lines']) || throw new Fail('EMPTY', 'বিলে কোনো ওষুধ নেই।', 'There is nothing on the bill.');

        return Books::tx(function () use ($in): array {
            $uuid = strtolower((string) $in['uuid']);
            $day = Shop::day();
            $have = Shop::table('bills')->where('uuid', $uuid)->lockForUpdate()->first();
            $have === null || in_array($have->state, ['open', 'held'], true) || throw Fail::flow($have->state, 'open');
            Shop::table('branches')->where('id', Shop::branch())->lockForUpdate()->first();
            $token = $have->token ?? (string) (1 + (int) Shop::table('bills')->where(['branch_id' => Shop::branch(), 'day' => $day])->max(\Illuminate\Support\Facades\DB::raw('cast(token as unsigned)')));
            $row = ['branch_id' => Shop::branch(), 'state' => empty($in['hold']) ? 'open' : 'held', 'token' => $token, 'staff_id' => Shop::staff()->id, 'seller' => json_encode(['staff' => Shop::staff()->name], JSON_UNESCAPED_UNICODE), 'total' => (int) ($in['total'] ?? 0), 'day' => $day, 'at' => now(),
                'flags' => json_encode(['draft' => Vault::lock(json_encode(array_diff_key($in, ['payments' => 1]), JSON_UNESCAPED_UNICODE))])];
            $have === null ? Shop::insert('bills', $row + ['uuid' => $uuid]) : Shop::table('bills')->where('id', $have->id)->update($row);

            return ['token' => $token, 'uuid' => $uuid];
        });
    }

    /** What the seller put on a waiting bill. @return array<string, mixed> */
    public static function draft(object $bill): array
    {
        return Vault::openArray(json_decode($bill->flags ?? '{}', true)['draft'] ?? null);
    }

    public static function handOver(int $id): void
    {
        $bill = Shop::get('bills', $id, true);
        $bill->state === 'paid' || throw Fail::flow($bill->state, 'given');
        Shop::table('bills')->where('id', $id)->update(['state' => 'given', 'given_at' => now()]);
        Audit::add('bill.given', 'bills', $id);
    }

    /**
     * Things come back, or the whole bill is cancelled.
     *
     * @param  array{uuid?: string, bill_id: int, kind?: string, lines?: list<array{line_id: int, qty: int, opened?: bool}>, reason?: string, method?: string, trx_id?: string, never_left?: bool, approval?: int, device_at?: int, offline?: bool}  $in
     * @return array<string, mixed>
     */
    public static function back(array $in): array
    {
        return Once::run($in['uuid'] ?? null, 'return', fn (): array => self::makeBack($in), isset($in['device_at']) ? (int) $in['device_at'] : null);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function makeBack(array $in): array
    {
        $void = ($in['kind'] ?? 'back') === 'void';
        $bill = isset($in['bill_uuid']) ? (Shop::table('bills')->where('uuid', $in['bill_uuid'])->lockForUpdate()->first() ?? throw Fail::missing('bills')) : Shop::get('bills', $in['bill_id'], true);
        $id = (int) $bill->id;
        in_array($bill->state, ['paid', 'given', 'part_back'], true) || throw Fail::flow($bill->state, $void ? 'void' : 'back');
        $reason = trim((string) ($in['reason'] ?? ''));
        $reason !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
        $lines = Shop::table('bill_lines')->where('bill_id', $id)->orderBy('no')->lockForUpdate()->get()->keyBy('id');
        $asked = $void ? $lines->filter(fn (object $l): bool => $l->qty > $l->returned)->map(fn (object $l): array => ['line_id' => $l->id, 'qty' => $l->qty - $l->returned])->values()->all() : array_values(array_filter((array) ($in['lines'] ?? []), fn (array $l): bool => (int) $l['qty'] > 0));
        $asked !== [] || throw new Fail('EMPTY', 'কোন ওষুধ কয়টি ফেরত এলো লিখুন।', 'Write what comes back and how many.');
        $neverLeft = $void && ($in['never_left'] ?? false);

        // ---------------------------------------------------------------- may it come back
        [$amount, $vat, $plan] = [0, 0, []];
        foreach ($asked as $one) {
            $line = $lines[(int) $one['line_id']] ?? throw Fail::missing('bill_lines');
            $qty = (int) $one['qty'];
            $was = json_decode($line->was, true);
            if ($qty > $line->qty - $line->returned) {
                throw new Fail('TOO_MANY', "{$was['name']}: ফেরত নেওয়া যাবে সর্বোচ্চ ".($line->qty - $line->returned).'টি।', "{$was['name']}: at most ".($line->qty - $line->returned).' can come back.', 422, ['left' => $line->qty - $line->returned]);
            }
            $product = Shop::get('products', $line->product_id);
            if (! $void && $product->no_return) {
                throw new Fail('NO_RETURN', "{$was['name']} ফেরত নেওয়া হয় না।", "{$was['name']} is not taken back.");
            }
            $money = Calc::refundFor($line->net, $line->qty, $qty, $line->returned);
            $lineVat = Calc::refundFor($line->vat, $line->qty, $qty, $line->returned);
            $amount += $money;
            $vat += $lineVat;
            $plan[] = compact('line', 'qty', 'was', 'product', 'money') + ['opened' => (bool) ($one['opened'] ?? false)];
        }
        // Once everything is back, the rounding goes back too, so the customer gets exactly what was paid.
        $all = $lines->every(fn (object $l): bool => $l->returned + collect($plan)->where('line.id', $l->id)->sum('qty') >= $l->qty);
        $rounding = $all ? $bill->rounding : 0;
        $amount += $rounding;

        $own = Roles::may('undo');
        $late = Calc::daysBetween($bill->day, Shop::day()) > (int) Shop::setting('return_days');
        $isOwner = in_array('owner', Roles::of(Shop::staff()), true);
        if (! $own || ($void && $amount > (int) Shop::setting('void_limit') && ! $isOwner) || (! $void && $late && ! $isOwner)) {
            $own = Approve::need($void ? 'void' : 'return', $amount, ($void ? "মেমো {$bill->memo_no} বাতিল।" : "মেমো {$bill->memo_no} থেকে ফেরত।").($late ? ' ফেরতের দিন পেরিয়ে গেছে।' : ''), $void ? "Cancel memo {$bill->memo_no}." : "Return on memo {$bill->memo_no}.", isset($in['approval']) ? (int) $in['approval'] : null, false);
        }

        // ---------------------------------------------------------------- stock
        $return = Shop::insert('bill_returns', ['branch_id' => Shop::branch(), 'bill_id' => $id, 'uuid' => strtolower((string) ($in['uuid'] ?? \Illuminate\Support\Str::uuid())), 'kind' => $void ? 'void' : 'back', 'amount' => $amount, 'reason' => mb_substr($reason, 0, 300), 'staff_id' => Shop::staff()->id, 'shift_id' => Selling::shift(null), 'day' => Shop::day(), 'at' => now()]);
        $cost = 0;
        $cleared = 0;
        foreach ($plan as $one) {
            ['line' => $line, 'qty' => $qty, 'was' => $was, 'product' => $product] = $one;
            Shop::table('bill_lines')->where('id', $line->id)->update(['returned' => $line->returned + $qty]);
            if ($line->batch_id === null) {
                Shop::insert('bill_return_lines', ['return_id' => $return, 'bill_line_id' => $line->id, 'qty' => $qty, 'amount' => $one['money'], 'cost' => 0, 'place' => 'none']);

                continue;
            }
            $batch = Stock::batch((int) $line->batch_id);
            $ref = ['type' => 'return', 'id' => $return, 'person' => Vault::open($bill->customer_name)];
            // Pieces that were sold without being in the books come back into the open shortage first.
            foreach (Shop::table('shortages')->where('bill_line_id', $line->id)->whereColumn('settled', '<', 'qty')->lockForUpdate()->get() as $short) {
                $take = min($qty, $short->qty - $short->settled);
                $value = Calc::worth($short->qty - $short->settled, $batch->cost_total, $batch->cost_qty) - Calc::worth($short->qty - $short->settled - $take, $batch->cost_total, $batch->cost_qty);
                Shop::table('shortages')->where('id', $short->id)->update(['settled' => $short->settled + $take, 'settled_at' => now(), 'value' => $short->value - $value]);
                $cleared += $value;
                $qty -= $take;
            }
            foreach (self::places($product, $batch, $qty, $one['opened'], $neverLeft) as [$place, $pieces, $why]) {
                $value = Stock::move((int) $line->batch_id, $pieces, $void ? 'void' : 'return', $place, $ref + ['note' => $why]);
                $cost += $value;
                Shop::insert('bill_return_lines', ['return_id' => $return, 'bill_line_id' => $line->id, 'qty' => $pieces, 'amount' => $one['money'], 'cost' => $value, 'place' => $place, 'why_held' => $why]);
                $one['money'] = 0;                                      // counted once when one line goes to two places
            }
            if ($line->schedule === 'antibiotic') {
                Stock::register('antibiotic', $one['qty'], $batch, $ref + ['reason' => $void ? 'void' : 'return']);
            }
            if (Catalog::needsRx($product)) {
                Stock::register('rx', $one['qty'], $batch, $ref + ['reason' => $void ? 'void' : 'return']);
            }
        }

        // ---------------------------------------------------------------- money
        $money = self::refund($bill, $amount, (string) ($in['method'] ?? ''), (string) ($in['trx_id'] ?? ''));
        Books::post($void ? 'void' : 'return', [['4030', $amount - $rounding - $vat], ['2200', $vat], ['4020', $rounding], ...$money, ['1200', $cost], ['1250', $cleared], ['5000', -$cost - $cleared]], 'return', $return, $reason);
        Shop::table('bills')->where('id', $id)->update(['state' => $void ? 'void' : ($all ? 'back' : 'part_back'), 'refunded' => $bill->refunded + $amount, 'void_reason' => $void ? mb_substr($reason, 0, 300) : $bill->void_reason]);
        Audit::add($void ? 'bill.void' : 'bill.return', 'bills', $id, ['state' => $bill->state], ['amount' => $amount, 'printed' => $bill->printed], $reason, $own && Shop::staff()->id == $bill->staff_id);

        return ['return_id' => $return, 'amount' => $amount, 'bill' => self::show($id)];
    }

    /**
     * Where a returned medicine goes. Nobody knows how it was kept, so only a whole closed strip of a medicine that needs no fridge
     * goes back on the shelf.
     *
     * @return list<array{0: string, 1: int, 2: ?string}>
     */
    public static function places(object $product, object $batch, int $qty, bool $opened, bool $neverLeft = false): array
    {
        $why = match (true) {
            $batch->state !== 'active' => 'ব্যাচের বিক্রি বন্ধ',
            ! Calc::isSellable($batch->exp, Shop::now()) => 'মেয়াদ শেষ',
            $neverLeft => null,
            (bool) $product->cold => 'ফ্রিজের ওষুধ',
            $opened => 'খোলা প্যাকেট',
            default => null,
        };
        if ($why !== null) {
            return [['held', $qty, $why]];
        }
        $cut = $neverLeft || ! $product->breakable ? 0 : $qty % max(1, $batch->strip_size);

        return array_values(array_filter([['shelf', $qty - $cut, null], ['held', $cut, 'কাটা পাতা']], fn (array $p): bool => $p[1] > 0));
    }

    /** What was bought on credit is taken off the due first. @return list<array<int|string, mixed>> */
    private static function refund(object $bill, int $amount, string $method, string $trx): array
    {
        $lines = [];
        $dueLeft = (int) Shop::table('payments')->where('bill_id', $bill->id)->where('method', 'due')->sum('amount');
        if ($dueLeft > 0 && $bill->customer_id !== null) {
            $off = min($amount, $dueLeft, max(0, (int) Shop::get('customers', $bill->customer_id, true)->balance));
            if ($off > 0) {
                Shop::insert('payments', ['branch_id' => Shop::branch(), 'bill_id' => $bill->id, 'customer_id' => $bill->customer_id, 'shift_id' => Selling::shift(null), 'method' => 'due', 'amount' => -$off, 'day' => Shop::day(), 'at' => now()]);
                $lines[] = ['1100', -$off, 'party' => 'customer', 'id' => $bill->customer_id];
                $amount -= $off;
            }
        }
        if ($amount > 0) {
            $method = $method ?: 'cash';
            if ($method === 'advance') {
                $bill->customer_id !== null || throw new Fail('NEEDS_CUSTOMER', 'অগ্রিমে রাখতে ক্রেতার নাম লাগবে।', 'Name the customer to keep it as an advance.');
                $lines[] = ['2100', -$amount, 'party' => 'customer', 'id' => $bill->customer_id];
                $account = null;
            } else {
                in_array($method, ['cash', 'bkash', 'nagad', 'rocket', 'card'], true) || throw new Fail('BAD_METHOD', 'টাকা ফেরতের মাধ্যম বাছুন।', 'Choose how it is given back.');
                $account = Books::moneyFor($method);
                $lines[] = ['1000', -$amount, 'money' => $account];
            }
            Shop::insert('payments', ['branch_id' => Shop::branch(), 'bill_id' => $bill->id, 'customer_id' => $bill->customer_id, 'shift_id' => Selling::shift(null), 'method' => $method, 'money_account_id' => $account, 'amount' => -$amount, 'trx_id' => $trx ?: null, 'day' => Shop::day(), 'at' => now()]);
        }

        return $lines;
    }
}
