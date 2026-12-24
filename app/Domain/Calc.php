<?php

namespace App\Domain;

/**
 * Every rule about price, unit, batch and date, without a database and without a clock.
 *
 * ui/src/domain/calc.ts holds the same functions for the counter, which also works offline. Both are checked against
 * shared/cases/calc.json, so a bill made offline and the same bill on the server never differ by a poisha.
 * Money is an integer in poisha, quantity an integer in the smallest unit, a percentage in basis points (500 = 5%).
 */
final class Calc
{
    public const DHAKA = 21600;

    /** The price of loose pieces goes down to a poisha, once, at the end of the line, so it never passes the MRP. */
    public static function linePrice(int $qty, int $packPrice, int $packSize): int
    {
        return intdiv($qty * $packPrice, max(1, $packSize));
    }

    /**
     * First expired, first out. A batch picked by hand goes first. An expired batch is never used.
     *
     * @param  list<array{id: int|string, exp: ?string, qty: int}>  $batches
     * @return array{parts: list<array{id: int|string, qty: int}>, short: int}
     */
    public static function pickBatches(int $qty, array $batches, string $today, int|string|null $first = null): array
    {
        $usable = array_values(array_filter($batches, fn (array $b): bool => $b['qty'] > 0 && ($b['exp'] === null || $b['exp'] >= $today)));
        usort($usable, fn (array $a, array $b): int => [$a['id'] === $first ? 0 : 1, $a['exp'] ?? '9999-12-31', $a['id']] <=> [$b['id'] === $first ? 0 : 1, $b['exp'] ?? '9999-12-31', $b['id']]);
        $parts = [];
        foreach ($usable as $batch) {
            if ($qty <= 0) {
                break;
            }
            $take = min($qty, $batch['qty']);
            $parts[] = ['id' => $batch['id'], 'qty' => $take];
            $qty -= $take;
        }

        return ['parts' => $parts, 'short' => $qty];
    }

    /**
     * What a delivery line really costs, with the free packs counted in.
     *
     * @param  array{packs: int, free: int, perPack: int, price: int, discountBp?: int, discount?: int, vat?: int}  $in
     * @return array{total: int, qty: int}
     */
    public static function buyCost(array $in): array
    {
        $gross = $in['packs'] * $in['price'];

        return ['total' => $gross - self::percent($gross, $in['discountBp'] ?? 0) - ($in['discount'] ?? 0) + ($in['vat'] ?? 0), 'qty' => ($in['packs'] + $in['free']) * $in['perPack']];
    }

    /** For showing only. Sums always start from the total. */
    public static function perPiece(int $total, int $qty): int
    {
        return $qty === 0 ? 0 : self::half($total, $qty);
    }

    /** What is left in a batch is worth this much. A movement costs the difference, so the parts always add up to the whole. */
    public static function worth(int $qty, int $total, int $of): int
    {
        return $of === 0 ? 0 : self::half($qty * $total, $of);
    }

    /**
     * 13, 2p, 2p3, 1b, 1b2p3, 101x7. Null when it cannot be read.
     *
     * @return array{qty: int, dose?: list<int>, days?: int}|null
     */
    public static function parseQty(string $text, int $strip, int $box): ?array
    {
        $text = strtolower((string) preg_replace('/\s+/u', '', self::digits($text)));
        if (preg_match('/^(\d{3,4})[x*](\d{1,3})$/', $text, $m)) {
            $dose = array_map('intval', str_split($m[1]));
            $qty = array_sum($dose) * (int) $m[2];

            return $qty > 0 ? ['qty' => $qty, 'dose' => $dose, 'days' => (int) $m[2]] : null;
        }
        if (! preg_match('/^(?:(\d{1,4})b)?(?:(\d{1,4})p)?(\d{1,6})?$/', $text, $m) || $text === '') {
            return null;
        }
        $qty = (int) ($m[1] ?? 0) * $box + (int) ($m[2] ?? 0) * $strip + (int) ($m[3] ?? 0);

        return $qty > 0 ? ['qty' => $qty] : null;
    }

    /** @return array{strips: int, loose: int} */
    public static function splitQty(int $qty, int $strip): array
    {
        return $strip <= 1 ? ['strips' => 0, 'loose' => $qty] : ['strips' => intdiv($qty, $strip), 'loose' => $qty % $strip];
    }

    /**
     * Shares an amount over lines by their size. The parts add up exactly.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function shareOut(int $amount, array $weights): array
    {
        [$sum, $done, $seen, $parts] = [array_sum($weights), 0, 0, []];
        foreach ($weights as $weight) {
            $seen += $weight;
            $upTo = $sum === 0 ? 0 : intdiv($amount * $seen, $sum);
            $parts[] = $upTo - $done;
            $done = $upTo;
        }

        return $parts;
    }

    /** What the customer paid for these pieces, after every discount. Several returns of one line add up to the line. */
    public static function refundFor(int $net, int $qty, int $back, int $before): int
    {
        return intdiv($net * ($before + $back), $qty) - intdiv($net * $before, $qty);
    }

    public static function percent(int $amount, int $bp): int
    {
        return self::half($amount * $bp, 10000);
    }

    /** Pieces in cut strips after taking some: from the drawer first, and only then a new strip is cut. */
    public static function cutStrip(int $loose, int $take, int $strip): int
    {
        $odd = $strip > 1 ? $take % $strip : 0;

        return $odd <= $loose ? $loose - $odd : $loose + $strip - $odd;
    }

    /**
     * A whole bill. discount is an amount and discountBp a percentage; both are for the bill and leave out products without a discount.
     *
     * @param  array{lines: list<array{qty: int, packPrice: int, pack: int, discountBp?: int, vatBp?: int, noDiscount?: bool}>, discount?: int, discountBp?: int, roundStep?: int}  $in
     * @return array{lines: list<array{gross: int, discount: int, share: int, net: int, vat: int}>, gross: int, lineDiscount: int, billDiscount: int, vat: int, rounding: int, total: int}
     */
    public static function bill(array $in): array
    {
        $lines = $open = [];
        foreach ($in['lines'] as $line) {
            $gross = self::linePrice($line['qty'], $line['packPrice'], $line['pack']);
            $none = $line['noDiscount'] ?? false;
            $discount = $none ? 0 : self::percent($gross, $line['discountBp'] ?? 0);
            $lines[] = ['gross' => $gross, 'discount' => $discount];
            $open[] = $none ? 0 : $gross - $discount;
        }
        $billDiscount = min(array_sum($open), ($in['discount'] ?? 0) + self::percent(array_sum($open), $in['discountBp'] ?? 0));
        $shares = self::shareOut($billDiscount, $open);
        foreach ($lines as $i => $line) {
            $net = $line['gross'] - $line['discount'] - $shares[$i];
            $lines[$i] += ['share' => $shares[$i], 'net' => $net, 'vat' => self::vatInside($net, $in['lines'][$i]['vatBp'] ?? 0)];
        }
        $gross = array_sum(array_column($lines, 'gross'));
        $net = array_sum(array_column($lines, 'net'));
        $step = $in['roundStep'] ?? 0;
        $rounding = self::roundCash($net, $step);
        if ($net + $rounding > $gross) {
            $rounding -= $step;                                         // never above the MRP of the packs
        }
        if ($net + $rounding <= 0) {
            $rounding = 0;
        }

        return ['lines' => $lines, 'gross' => $gross, 'lineDiscount' => array_sum(array_column($lines, 'discount')), 'billDiscount' => $billDiscount,
            'vat' => array_sum(array_column($lines, 'vat')), 'rounding' => $rounding, 'total' => $net + $rounding];
    }

    /** @param array<string, int> $in */
    public static function drawer(array $in): int
    {
        $get = fn (string $key): int => $in[$key] ?? 0;

        return $get('open') + $get('sales') + $get('dues') + $get('added') - $get('expenses') - $get('suppliers') - $get('refunds') - $get('taken');
    }

    /**
     * Days without stock do not count, because nobody could buy then.
     *
     * @param  array{sold: int, days: int, outDays: int, lead: int, cover: int, safety: int, stock: int, pack: int}  $in
     * @return array{perDay: float|int, need: int, packs: int}
     */
    public static function reorder(array $in): array
    {
        $days = $in['days'] - $in['outDays'];
        if ($days <= 0 || $in['sold'] <= 0) {
            return ['perDay' => 0, 'need' => 0, 'packs' => 0];
        }
        $need = max(0, self::up($in['sold'] * ($in['lead'] + $in['cover'] + $in['safety']), $days) - $in['stock']);
        $perDay = round($in['sold'] / $days, 2);

        return ['perDay' => $perDay == (int) $perDay ? (int) $perDay : $perDay, 'need' => $need, 'packs' => self::up($need, max(1, $in['pack']))];
    }

    /**
     * @param  array{qty: int, perDay: int, start: string, before: int}  $in
     * @return array{last: string, remind: string}
     */
    public static function refill(array $in): array
    {
        $last = self::addDays($in['start'], max(1, intdiv($in['qty'], max(1, $in['perDay']))) - 1);

        return ['last' => $last, 'remind' => self::addDays($last, -$in['before'])];
    }

    /** @return array{due: int, loss: int} */
    public static function claim(int $amount, int $bp): array
    {
        $due = self::percent($amount, $bp);

        return ['due' => $due, 'loss' => $amount - $due];
    }

    /** "01/2027" on a pack is good until the last day of that month. Null when it is not a date. */
    public static function expiryDay(string $text): ?string
    {
        $text = trim(self::digits($text));
        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $text, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (! preg_match('#^(\d{1,2})\s*[/.\-]\s*(\d{4}|\d{2})$#', $text, $m) || $m[1] < 1 || $m[1] > 12) {
            return null;
        }
        $year = strlen($m[2]) === 2 ? 2000 + (int) $m[2] : (int) $m[2];

        return sprintf('%04d-%02d-%02d', $year, $m[1], cal_days_in_month(CAL_GREGORIAN, (int) $m[1], $year));
    }

    /** Good through the last day in Dhaka. */
    public static function isSellable(?string $exp, int $now): bool
    {
        return $exp === null || self::day($now) <= $exp;
    }

    /** A computer whose clock went back does not make an expired batch good again. */
    public static function trustedNow(int $clock, int $lastSeen): int
    {
        return max($clock, $lastSeen);
    }

    public static function day(int $now): string
    {
        return gmdate('Y-m-d', $now + self::DHAKA);
    }

    /** The day a sale belongs to, for a shop that is open after midnight. */
    public static function businessDay(int $now, int $endsAtMinute): string
    {
        return self::day($now - $endsAtMinute * 60);
    }

    /** What must be added to reach the nearest step. */
    public static function roundCash(int $total, int $step): int
    {
        return $step <= 0 ? 0 : intdiv($total + intdiv($step, 2), $step) * $step - $total;
    }

    /** VAT that is already in the price. */
    public static function vatInside(int $total, int $bp): int
    {
        return self::half($total * $bp, 10000 + $bp);
    }

    public static function willRemain(int $qty, float|int $perDay, int $daysLeft): int
    {
        return max(0, $qty - (int) floor($perDay * max(0, $daysLeft)));
    }

    /**
     * @param  list<array{id: int|string, day: string, due: int}>  $dues
     * @return list<array{id: int|string, pay: int}>
     */
    public static function payOldest(int $amount, array $dues): array
    {
        usort($dues, fn (array $a, array $b): int => [$a['day'], $a['id']] <=> [$b['day'], $b['id']]);
        $paid = [];
        foreach ($dues as $one) {
            $pay = min($amount, $one['due']);
            if ($pay > 0) {
                $paid[] = ['id' => $one['id'], 'pay' => $pay];
                $amount -= $pay;
            }
        }

        return $paid;
    }

    public static function addDays(string $day, int $days): string
    {
        return gmdate('Y-m-d', (int) strtotime($day.' 00:00:00 UTC') + $days * 86400);
    }

    public static function daysBetween(string $from, string $to): int
    {
        return intdiv((int) strtotime($to.' UTC') - (int) strtotime($from.' UTC'), 86400);
    }

    /** Bangla digits to 0-9. */
    public static function digits(string $text): string
    {
        return strtr($text, array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], array_map('strval', range(0, 9))));
    }

    private static function up(int $a, int $b): int
    {
        return intdiv($a + $b - 1, $b);
    }

    /** Division with the half rounded away from zero. */
    private static function half(int $a, int $b): int
    {
        return $a >= 0 ? intdiv(2 * $a + $b, 2 * $b) : -intdiv(-2 * $a + $b, 2 * $b);
    }
}
