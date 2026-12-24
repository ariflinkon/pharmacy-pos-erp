<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Support\Str;

/** The cash of one counter from opening to closing, and a day of a branch. */
final class Shifts
{
    public static function current(): ?object
    {
        $counter = Shop::counterId();

        return $counter === null ? null : Shop::table('shifts')->where('counter_id', $counter)->whereNull('closed_at')->orderByDesc('id')->first();
    }

    /** @return array<string, mixed> */
    public static function open(int $cash, ?string $uuid = null): array
    {
        $counter = Shop::counterId() ?? throw new Fail('NO_COUNTER', 'এই কম্পিউটার কোনো কাউন্টারে যুক্ত নয়।', 'This computer is not paired with a counter.');
        $cash >= 0 || throw new Fail('BAD_AMOUNT', 'বাক্সে কত টাকা আছে লিখুন।', 'Write how much is in the drawer.');

        return Once::run($uuid, 'shift.open', function () use ($cash, $counter, $uuid): array {
            Shop::get('counters', $counter, true);
            self::current() === null || throw new Fail('SHIFT_OPEN', 'এই কাউন্টারে আগের শিফট খোলা আছে। আগে সেটি বন্ধ করুন।', 'A shift is open on this counter. Close it first.', 409);
            $drawer = Shop::get('money_accounts', Books::moneyFor('cash'));
            // The rest was brought from, or put into, the safe.
            if ($drawer->balance != $cash) {
                $safe = Shop::table('money_accounts')->where(['kind' => 'cash', 'branch_id' => Shop::branch()])->value('id');
                Books::post('float', [['1000', $cash - $drawer->balance, 'money' => $drawer->id], ['1000', $drawer->balance - $cash, 'money' => $safe]], 'counter', $counter, 'শিফটের শুরুর টাকা');
            }
            $id = Shop::insert('shifts', ['branch_id' => Shop::branch(), 'counter_id' => $counter, 'staff_id' => Shop::staff()->id, 'uuid' => $uuid ?? (string) Str::uuid(), 'open_cash' => $cash, 'opened_at' => now()]);

            return self::show($id);
        });
    }

    /** What must be in the drawer, by kind of movement. @return array<string, int> */
    public static function expected(object $shift): array
    {
        $drawer = Shop::table('money_accounts')->where('counter_id', $shift->counter_id)->where('kind', 'drawer')->value('id');
        $sums = Shop::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('journals.shift_id', $shift->id)->where('journal_lines.money_account_id', $drawer)
            ->groupBy('journals.type')->selectRaw('journals.type, sum(journal_lines.amount) as s')->pluck('s', 'type');
        $get = fn (string ...$types): int => (int) array_sum(array_map(fn (string $t): int => (int) ($sums[$t] ?? 0), $types));
        $known = ['sale', 'due', 'expense', 'supplier', 'return', 'void', 'short'];
        $rest = (int) $sums->except($known)->sum();
        $in = ['open' => $shift->open_cash, 'sales' => $get('sale'), 'dues' => $get('due'), 'expenses' => -$get('expense'), 'suppliers' => -$get('supplier'), 'refunds' => -$get('return', 'void'), 'added' => max(0, $rest), 'taken' => max(0, -$rest)];

        return $in + ['expected' => \App\Domain\Calc::drawer($in)];
    }

    /** @param array<string, int> $other counted MFS and card, by method @return array<string, mixed> */
    public static function close(int $id, int $counted, array $other = [], ?string $reason = null, ?int $handTo = null): array
    {
        return Books::tx(function () use ($id, $counted, $other, $reason, $handTo): array {
            $shift = Shop::get('shifts', $id, true);
            $shift->closed_at === null || throw Fail::flow('closed', 'closed');
            (int) $shift->staff_id === (int) Shop::staff()->id || Roles::may('approve') || throw Fail::denied();
            $should = self::expected($shift)['expected'];
            $difference = $counted - $should;
            if ($difference !== 0 && trim((string) $reason) === '') {
                // The figure itself is told only now, after the count was given.
                throw new Fail('DIFFERENCE', $difference < 0 ? 'গোনা টাকা হিসাবের চেয়ে কম। কারণ লিখুন।' : 'গোনা টাকা হিসাবের চেয়ে বেশি। কারণ লিখুন।', $difference < 0 ? 'There is less than there should be. Write why.' : 'There is more than there should be. Write why.', 422, ['expected' => $should, 'difference' => $difference]);
            }
            if ($difference !== 0) {
                $drawer = Shop::table('money_accounts')->where('counter_id', $shift->counter_id)->where('kind', 'drawer')->value('id');
                Books::post('short', [['1000', $difference, 'money' => $drawer], ['5900', -$difference]], 'shift', $id, $reason, shift: $id);
            }
            Shop::table('shifts')->where('id', $id)->update(['closed_at' => now(), 'counted' => $counted, 'counted_other' => json_encode((object) $other), 'expected' => $should, 'difference' => $difference, 'reason' => $reason, 'handed_to' => $handTo === null ? null : Shop::get('staff', $handTo)->id]);
            Audit::add('shift.close', 'shifts', $id, null, ['counted' => $counted, 'expected' => $should], $reason);
            if ($difference !== 0) {
                Notices::add("shift:$id", 2, "শিফটে ".Say::taka(abs($difference)).($difference < 0 ? ' কম' : ' বেশি').": ".Shop::get('staff', $shift->staff_id)->name, 'A shift was '.($difference < 0 ? 'short' : 'over').' by '.Say::taka(abs($difference), 'en').'.', 'accounts/day', abs($difference), ['owner', 'manager']);
            }

            return self::show($id);
        });
    }

    /** @return array<string, mixed> */
    public static function show(int $id): array
    {
        $s = Shop::get('shifts', $id);
        $out = ['id' => $s->id, 'uuid' => $s->uuid, 'counter_id' => $s->counter_id, 'staff_id' => $s->staff_id, 'staff' => Shop::get('staff', $s->staff_id)->name, 'open_cash' => $s->open_cash, 'opened_at' => $s->opened_at, 'closed_at' => $s->closed_at, 'counted' => $s->counted, 'counted_other' => json_decode($s->counted_other ?? 'null', true), 'expected' => $s->expected, 'difference' => $s->difference, 'reason' => $s->reason];
        // Before the count, the person at the drawer is not told what should be in it.
        if ($s->closed_at !== null || (! Shop::setting('closing_blind') || Roles::may('books.see'))) {
            $out['parts'] = self::expected($s);
        }

        return $out;
    }
}
