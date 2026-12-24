<?php

namespace App\Http\Api;

use App\Services\Books;
use App\Services\Files;
use App\Services\Money;
use App\Services\Paper;
use App\Services\Tables;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BooksApi
{
    public function accounts(): array
    {
        $see = Roles::may('books.see');

        // Somebody at the till chooses an account by its name. What is in it is for others.
        return ['accounts' => array_map(fn (array $a): array => $see ? $a : array_diff_key($a, ['balance' => 1, 'number' => 1]), Money::accounts())];
    }

    public function saveAccount(Request $r): array
    {
        return ['id' => Money::saveAccount($r->all())];
    }

    public function lines(Request $r, int $id): array
    {
        return Money::lines($id, $r->query('before') ? (int) $r->query('before') : null);
    }

    public function move(Request $r): array
    {
        return ['id' => Money::move((int) $r->input('from'), (int) $r->input('to'), (int) $r->input('amount'), (int) $r->input('charge'), $r->input('note'))];
    }

    public function statement(Request $r, int $id): array
    {
        $rows = (array) $r->input('rows');
        if ($r->hasFile('file')) {
            $file = $r->file('file');
            $table = Tables::read($file->getRealPath(), $file->getClientOriginalName(), 5000);
            $rows = [];
            foreach ($table as $line) {
                // Any bank: a date, one or two columns of money, and words.
                $day = null;
                $money = [];
                $text = [];
                foreach ($line as $cell) {
                    if ($day === null && preg_match('#^\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4}#', \App\Domain\Calc::digits($cell)) && ($d = Tables::date(substr(\App\Domain\Calc::digits($cell), 0, 10))) !== null) {
                        $day = $d;
                    } elseif (preg_match('/^-?[\d,]+(\.\d+)?$/', \App\Domain\Calc::digits($cell))) {
                        $money[] = Tables::money($cell);
                    } else {
                        $text[] = $cell;
                    }
                }
                $r->input('order') === 'out_in' && count($money) >= 2 && $money = [$money[1] - $money[0]];
                $r->input('order') === 'in_out' && count($money) >= 2 && $money = [$money[0] - $money[1]];
                $day !== null && ($money[0] ?? 0) !== 0 && $rows[] = ['day' => $day, 'amount' => $money[0], 'text' => trim(implode(' ', $text))];
            }
            $rows !== [] || throw new Fail('EMPTY', 'ফাইলে তারিখ ও টাকাসহ কোনো লাইন পাওয়া যায়নি।', 'No line with a date and an amount was found.');
        }

        return Money::statement($id, $rows) + Money::unmatched($id);
    }

    public function unmatched(int $id): array
    {
        return Money::unmatched($id);
    }

    public function match(Request $r): array
    {
        $r->boolean('write') ? Money::fromStatement((int) $r->input('statement')) : Money::match((int) $r->input('statement'), $r->input('line') === null ? null : (int) $r->input('line'));

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ expenses

    public function expenses(Request $r): array
    {
        [$from, $to] = RxApi::period($r, 31);
        $all = Roles::may('books.see');

        return ['expenses' => Shop::table('expenses')->join('money_accounts', 'money_accounts.id', '=', 'expenses.money_account_id')->join('staff', 'staff.id', '=', 'expenses.staff_id')->where('expenses.branch_id', Shop::branch())->whereBetween('expenses.day', [$from, $to])->when(! $all, fn ($q) => $q->where('expenses.staff_id', Shop::staff()->id))->orderByDesc('expenses.id')->limit(500)
            ->get(['expenses.id', 'expenses.category', 'expenses.amount', 'expenses.note', 'expenses.day', 'expenses.void_at', 'money_accounts.name as account', 'staff.name as by'])->map(fn (object $e): array => (array) $e + ['files' => Files::of('expense', (int) $e->id)])->all(),
            'categories' => array_map(fn (string $code): array => ['bn' => Books::ACCOUNTS[$code][0], 'en' => Books::ACCOUNTS[$code][1]], Money::CATEGORIES),
            'regular' => $all ? Shop::table('regular_expenses')->where('active', true)->orderBy('day_of_month')->get(['id', 'category', 'amount', 'day_of_month', 'note', 'done_month'])->all() : [], 'month' => substr(Shop::day(), 0, 7)];
    }

    public function spend(Request $r): array
    {
        return Money::spend($r->all());
    }

    public function unspend(Request $r, int $id): array
    {
        Money::unspend($id, (string) $r->input('reason'));

        return ['ok' => true];
    }

    public function regular(Request $r): array
    {
        if ($r->filled('id') && $r->boolean('drop')) {
            Shop::table('regular_expenses')->where('id', Shop::get('regular_expenses', $r->input('id'))->id)->update(['active' => false]);

            return ['ok' => true];
        }
        isset(Money::CATEGORIES[$r->input('category')]) && (int) $r->input('amount') > 0 || throw new Fail('BAD_AMOUNT', 'ধরন ও টাকা দিন।', 'Give the kind and the amount.');

        return ['id' => Shop::insert('regular_expenses', ['category' => $r->input('category'), 'amount' => (int) $r->input('amount'), 'day_of_month' => max(1, min(28, (int) $r->input('day_of_month', 1))), 'note' => mb_substr((string) $r->input('note'), 0, 300)])];
    }

    // ------------------------------------------------------------------ day, months, the owner

    public function day(Request $r): array
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->query('day')) ? (string) $r->query('day') : Shop::day();

        return Money::day($day);
    }

    public function closeDay(Request $r): array
    {
        return Money::closeDay((string) ($r->input('day') ?? Shop::day()), (array) $r->input('counted'));
    }

    public function months(): array
    {
        return ['months' => Shop::table('month_locks')->join('staff', 'staff.id', '=', 'month_locks.staff_id')->orderByDesc('month')->get(['month', 'month_locks.at', 'month_locks.opened_at', 'staff.name as by'])->all(), 'first' => substr((string) (Shop::table('journals')->min('day') ?? Shop::day()), 0, 7), 'now' => substr(Shop::day(), 0, 7)];
    }

    public function lock(Request $r): array
    {
        Money::lock((string) $r->input('month'), $r->boolean('on'), $r->input('reason'));

        return $this->months();
    }

    public function owner(Request $r): array
    {
        return ['id' => Money::owner((string) $r->input('what'), (int) $r->input('amount'), (int) $r->input('money_account_id'), $r->input('note'))];
    }

    public function before(Request $r): array
    {
        Money::before($r->all());

        return ['ok' => true];
    }

    public function profit(Request $r): array
    {
        Roles::need('cost');
        [$from, $to] = RxApi::period($r, 1);

        return ['from' => $from, 'to' => $to] + Books::profit($from, $to, $r->query('branch') === 'all' ? null : (int) Shop::branch());
    }

    public function ledger(Request $r): array|Response
    {
        Roles::need('cost');
        [$from, $to] = RxApi::period($r, 31);
        $sheets = Money::ledger($from, $to, $r->query('branch') === 'all' ? null : (int) Shop::branch());
        $r->query('journal') === '1' && $sheets[] = Money::journal($from, $to);

        return Paper::answer((string) $r->query('as'), 'ledger', $sheets);
    }

    public function monthly(Request $r, int $id): Response
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $r->query('month')) ? (string) $r->query('month') : substr(Shop::day(), 0, 7);

        return self::pdf(Money::monthly($id, $month), 'bill');
    }

    public function challan(int $id): Response
    {
        return self::pdf(Paper::challan($id), 'mushak-6-3');
    }

    // ------------------------------------------------------------------ wages

    public function wages(Request $r): array
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $r->query('month')) ? (string) $r->query('month') : substr(Shop::day(), 0, 7);

        return ['month' => $month, 'bonus_bp' => Shop::setting('bonus_bp'), 'staff' => Money::wages($month)];
    }

    public function payWage(Request $r): array
    {
        return Money::payWage($r->all());
    }

    public function advance(Request $r): array
    {
        Money::payAdvance((int) $r->input('staff_id'), (int) $r->input('amount'), (int) $r->input('money_account_id'));

        return ['ok' => true];
    }

    public static function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$name.pdf\"", 'Cache-Control' => 'private, no-store']);
    }
}
