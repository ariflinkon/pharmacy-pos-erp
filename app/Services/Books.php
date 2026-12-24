<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The double-entry books behind the simple screens. Entries are only added: a mistake is answered with an opposite entry.
 * In a line + is debit and - is credit.
 */
final class Books
{
    public const ACCOUNTS = [
        '1000' => ['টাকা (ড্রয়ার, ব্যাংক, MFS)', 'Money (drawers, bank, MFS)', 'asset'],
        '1100' => ['ক্রেতার কাছে পাওনা', 'Customers owe us', 'asset'],
        '1200' => ['ওষুধের মজুদ', 'Stock', 'asset'],
        '1250' => ['অমীমাংসিত ঘাটতি', 'Shortages to settle', 'asset'],
        '1300' => ['কোম্পানির কাছে ফেরতের দাবি', 'Claims at companies', 'asset'],
        '1400' => ['কর্মীর অগ্রিম', 'Staff advances', 'asset'],
        '2000' => ['কোম্পানির পাওনা', 'We owe suppliers', 'debt'],
        '2050' => ['চেক, এখনো পাস হয়নি', 'Cheques not cleared', 'debt'],
        '2100' => ['ক্রেতার অগ্রিম', 'Customer advances', 'debt'],
        '2200' => ['ভ্যাট', 'VAT', 'debt'],
        '2300' => ['ধার', 'Loans', 'debt'],
        '3000' => ['মালিকের মূলধন', "Owner's capital", 'own'],
        '3100' => ['মালিক তুলেছেন', "Owner's drawings", 'own'],
        '3200' => ['শুরুর জের', 'Opening balance', 'own'],
        '4000' => ['বিক্রি', 'Sales', 'income'],
        '4010' => ['ছাড়', 'Discounts', 'income'],
        '4020' => ['খুচরা round', 'Rounding', 'income'],
        '4030' => ['বিক্রি ফেরত', 'Sales returned', 'income'],
        '4200' => ['অন্য আয়', 'Other income', 'income'],
        '4300' => ['আগাম শোধের ছাড়', 'Discount for paying early', 'income'],
        '5000' => ['বিক্রি হওয়া মালের খরচ', 'Cost of goods sold', 'cost'],
        '5100' => ['মেয়াদে নষ্ট', 'Lost to expiry', 'cost'],
        '5110' => ['ভাঙা, হারানো ও গণনার পার্থক্য', 'Broken, lost and count differences', 'cost'],
        '5200' => ['দাবির যে অংশ পাওয়া যায়নি', 'Claims not granted', 'cost'],
        '5900' => ['বাক্সে কম বা বেশি', 'Cash short or over', 'cost'],
        '6000' => ['ভাড়া', 'Rent', 'cost'], '6010' => ['বিদ্যুৎ', 'Electricity', 'cost'], '6020' => ['বেতন', 'Salaries', 'cost'], '6030' => ['নাশতা ও আপ্যায়ন', 'Snacks', 'cost'],
        '6040' => ['যাতায়াত', 'Transport', 'cost'], '6050' => ['মেরামত', 'Repairs', 'cost'], '6060' => ['ব্যাংক ও MFS চার্জ', 'Bank and MFS charges', 'cost'],
        '6070' => ['লাইসেন্স ও ফি', 'Licences and fees', 'cost'], '6090' => ['অন্য খরচ', 'Other expenses', 'cost'],
    ];

    /**
     * @param  list<array{0: string, 1: int, money?: int|null, party?: string, id?: int|null}>  $lines
     */
    public static function post(string $type, array $lines, ?string $refType = null, ?int $refId = null, ?string $note = null, ?string $day = null, ?int $reverses = null, ?int $shift = null): int
    {
        $lines = array_values(array_filter($lines, fn (array $l): bool => $l[1] !== 0));
        if (array_sum(array_column($lines, 1)) !== 0) {
            throw new LogicException("Entry $type does not balance: ".json_encode($lines));
        }
        $day ??= Shop::day();
        if (self::locked($day)) {
            // A locked month stays as it is. The correction stands on the first open day.
            $day = self::firstOpenDay($day);
        }
        $counter = Shop::counterId();
        $shift ??= $counter === null ? null : Shop::table('shifts')->where('counter_id', $counter)->whereNull('closed_at')->orderByDesc('id')->value('id');
        $id = Shop::insert('journals', ['branch_id' => Shop::branch(), 'day' => $day, 'type' => $type, 'ref_type' => $refType, 'ref_id' => $refId, 'reverses' => $reverses, 'note' => $note,
            'staff_id' => Shop::staffId(), 'shift_id' => $shift, 'at' => now()]);
        foreach ($lines as $line) {
            isset(self::ACCOUNTS[$line[0]]) || throw new LogicException("Unknown account $line[0]");
            Shop::insert('journal_lines', ['journal_id' => $id, 'account' => $line[0], 'amount' => $line[1], 'money_account_id' => $line['money'] ?? null, 'party' => $line['party'] ?? null, 'party_id' => $line['id'] ?? null, 'day' => $day]);
            // Balances kept beside the ledger are only a shortcut. The night job compares both.
            if ($line[0] === '1000') {
                Shop::table('money_accounts')->where('id', $line['money'] ?? throw new LogicException('Money without a place.'))->increment('balance', $line[1]);
            } elseif ($line[0] === '1100') {
                Shop::table('customers')->where('id', $line['id'])->increment('balance', $line[1]);
            } elseif ($line[0] === '2100') {
                Shop::table('customers')->where('id', $line['id'])->decrement('advance', $line[1]);
            }
        }

        return $id;
    }

    public static function reverse(int $journal, string $note): int
    {
        $old = Shop::get('journals', $journal);
        $lines = Shop::table('journal_lines')->where('journal_id', $journal)->get()->map(fn (object $l): array => [$l->account, -$l->amount, 'money' => $l->money_account_id, 'party' => $l->party, 'id' => $l->party_id])->all();

        return self::post($old->type, $lines, $old->ref_type, $old->ref_id, $note, null, $journal);
    }

    public static function locked(string $day): bool
    {
        return Shop::table('month_locks')->where('month', substr($day, 0, 7))->whereNull('opened_at')->exists();
    }

    public static function firstOpenDay(string $day): string
    {
        while (self::locked($day)) {
            $day = Calc::addDays(substr($day, 0, 8).'28', 4);
            $day = substr($day, 0, 8).'01';
        }

        return max($day, min($day, Shop::day()));
    }

    /** The drawer of a counter, the MFS account of a branch, or the shop's own when the branch has none. */
    public static function moneyFor(string $method, ?int $counter = null): int
    {
        $counter ??= Shop::counterId();
        $find = Shop::table('money_accounts')->where('active', true);
        $id = $method === 'cash'
            ? ($counter === null ? null : (clone $find)->where('kind', 'drawer')->where('counter_id', $counter)->value('id')) ?? (clone $find)->where('kind', 'cash')->where('branch_id', Shop::branch())->value('id')
            : (clone $find)->where('method', $method)->orderByRaw('branch_id = ? desc', [Shop::branch()])->orderBy('id')->value('id');

        return (int) ($id ?? throw new Fail('NO_MONEY_ACCOUNT', 'এই মাধ্যমের কোনো অ্যাকাউন্ট নেই। হিসাব → ব্যাংক ও MFS থেকে যোগ করুন।', 'There is no account for this way of paying. Add it under Accounts, Bank and MFS.', 422, ['method' => $method]));
    }

    /** @return array<string, int> balance by account between two days */
    public static function sums(?string $from, string $to, ?int $branch = null): array
    {
        return Shop::table('journal_lines')->when($branch, fn ($q) => $q->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('journals.branch_id', $branch))
            ->when($from, fn ($q) => $q->where('journal_lines.day', '>=', $from))->where('journal_lines.day', '<=', $to)
            ->groupBy('account')->selectRaw('account, sum(amount) as s')->pluck('s', 'account')->map(fn ($v): int => (int) $v)->all();
    }

    /** @return array<string, mixed> real profit, with where every figure came from */
    public static function profit(string $from, string $to, ?int $branch = null): array
    {
        $s = self::sums($from, $to, $branch);
        $get = fn (string ...$codes): int => array_sum(array_map(fn (string $c): int => $s[$c] ?? 0, $codes));
        $expenses = [];
        foreach ($s as $code => $sum) {
            $code = (string) $code;
            if ($code >= '6000' && $code < '7000' && $sum !== 0) {
                $expenses[] = ['code' => $code, 'bn' => self::ACCOUNTS[$code][0], 'en' => self::ACCOUNTS[$code][1], 'amount' => $sum];
            }
        }
        $parts = [
            'sales' => -$get('4000'), 'discounts' => $get('4010'), 'returns' => $get('4030'), 'rounding' => -$get('4020'), 'cost' => $get('5000'),
            'expiry' => $get('5100'), 'losses' => $get('5110'), 'claims_lost' => $get('5200'), 'cash_short' => $get('5900'), 'other_income' => -$get('4200', '4300'), 'expenses' => array_sum(array_column($expenses, 'amount')),
        ];
        $gross = $parts['sales'] - $parts['discounts'] - $parts['returns'] + $parts['rounding'] - $parts['cost'];

        return $parts + ['expense_list' => $expenses, 'gross' => $gross,
            'net' => $gross - $parts['expiry'] - $parts['losses'] - $parts['claims_lost'] - $parts['cash_short'] + $parts['other_income'] - $parts['expenses']];
    }

    /** What a party still owes by entry, the oldest paid first. @return list<array{id: int, day: string, due: int, ref_type: ?string, ref_id: ?int}> */
    public static function openDues(string $party, int $id): array
    {
        [$account, $sign] = $party === 'customer' ? ['1100', 1] : ['2000', -1];
        $rows = Shop::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where(['party' => $party, 'party_id' => $id, 'account' => $account])
            ->orderBy('journal_lines.day')->orderBy('journal_lines.id')->get(['journal_lines.id', 'journal_lines.day', 'journal_lines.amount', 'journals.ref_type', 'journals.ref_id']);
        $paid = 0;
        $open = [];
        foreach ($rows as $row) {
            $amount = $row->amount * $sign;
            $amount < 0 ? $paid -= $amount : $open[] = ['id' => $row->id, 'day' => $row->day, 'due' => $amount, 'ref_type' => $row->ref_type, 'ref_id' => $row->ref_id];
        }
        $covered = collect(Calc::payOldest($paid, $open))->pluck('pay', 'id');

        return array_values(array_filter(array_map(fn (array $o): array => ['due' => $o['due'] - ($covered[$o['id']] ?? 0)] + $o, $open), fn (array $o): bool => $o['due'] > 0));
    }

    public static function tx(callable $do): mixed
    {
        return DB::transaction($do, 5);
    }
}
