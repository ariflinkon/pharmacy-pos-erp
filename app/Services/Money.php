<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** Money that is not a sale: accounts, moving, expenses, the owner's money, closing a day, statements, months and wages. */
final class Money
{
    public const CATEGORIES = ['rent' => '6000', 'electricity' => '6010', 'salary' => '6020', 'snacks' => '6030', 'transport' => '6040', 'repairs' => '6050', 'charges' => '6060', 'licences' => '6070', 'other' => '6090'];

    // ------------------------------------------------------------------ accounts (F088, F090)

    /** @return list<array<string, mixed>> */
    public static function accounts(): array
    {
        return Shop::table('money_accounts')->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', Shop::branch()))->orderByDesc('active')->orderByRaw("field(kind, 'drawer', 'cash', 'mfs', 'bank', 'card')")->orderBy('id')
            ->get(['id', 'branch_id', 'counter_id', 'kind', 'method', 'name', 'number', 'fee_bp', 'balance', 'active'])->map(fn (object $a): array => (array) $a)->all();
    }

    /** @param array<string, mixed> $in */
    public static function saveAccount(array $in): int
    {
        $name = trim((string) ($in['name'] ?? '')) ?: throw new Fail('NO_NAME', 'অ্যাকাউন্টের নাম লিখুন।', 'Write the name of the account.');
        $row = ['name' => mb_substr($name, 0, 100), 'number' => mb_substr((string) ($in['number'] ?? ''), 0, 60) ?: null, 'fee_bp' => max(0, min(1000, (int) ($in['fee_bp'] ?? 0))), 'active' => (bool) ($in['active'] ?? true)];
        if (! empty($in['id'])) {
            Audit::update('money_accounts', (int) $in['id'], $row, 'money.account');

            return (int) $in['id'];
        }
        in_array($in['kind'] ?? '', ['bank', 'mfs', 'card'], true) || throw new Fail('BAD_KIND', 'ব্যাংক, MFS বা কার্ড বাছুন।', 'Choose bank, MFS or card.');
        $method = $in['kind'] === 'mfs' ? (in_array($in['method'] ?? '', ['bkash', 'nagad', 'rocket'], true) ? $in['method'] : throw new Fail('BAD_KIND', 'বিকাশ, নগদ না রকেট বাছুন।', 'Choose bKash, Nagad or Rocket.')) : ($in['kind'] === 'card' ? 'card' : null);

        return Shop::insert('money_accounts', $row + ['branch_id' => Shop::branch(), 'kind' => $in['kind'], 'method' => $method, 'balance' => 0]);
    }

    /** From one place to another, with what the bank or MFS keeps. */
    public static function move(int $from, int $to, int $amount, int $charge = 0, ?string $note = null): int
    {
        return Books::tx(function () use ($from, $to, $amount, $charge, $note): int {
            $a = Shop::get('money_accounts', $from, true);
            $b = Shop::get('money_accounts', $to, true);
            $amount > 0 && $charge >= 0 && $a->id !== $b->id || throw new Fail('BAD_AMOUNT', 'কোথা থেকে কোথায় কত টাকা ঠিক করুন।', 'Correct from where, to where and how much.');
            self::enough($a, $amount + $charge);

            return Books::post('transfer_money', [['1000', -$amount - $charge, 'money' => $a->id], ['1000', $amount, 'money' => $b->id], ['6060', $charge]], null, null, $note);
        });
    }

    private static function enough(object $account, int $amount): void
    {
        // A drawer or safe cannot hold less than nothing. A bank account may be overdrawn.
        in_array($account->kind, ['drawer', 'cash', 'mfs'], true) && $account->balance < $amount && throw new Fail('NO_MONEY', "{$account->name}: আছে ".Say::taka((int) $account->balance).', এত টাকা নেই।', "{$account->name} holds ".Say::taka((int) $account->balance, 'en').', not that much.');
    }

    /** The movements of one account, the newest first. @return array<string, mixed> */
    public static function lines(int $id, ?int $before = null): array
    {
        $a = Shop::get('money_accounts', $id);

        return ['account' => ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'balance' => $a->balance], 'lines' => Shop::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->leftJoin('staff', 'staff.id', '=', 'journals.staff_id')->leftJoin('statement_lines', 'statement_lines.journal_line_id', '=', 'journal_lines.id')
            ->where('journal_lines.money_account_id', $id)->when($before, fn ($q) => $q->where('journal_lines.id', '<', $before))->orderByDesc('journal_lines.id')->limit(100)
            ->get(['journal_lines.id', 'journal_lines.day', 'journal_lines.amount', 'journals.type', 'journals.note', 'journals.ref_type', 'journals.ref_id', 'staff.name as by', 'statement_lines.id as matched'])->map(fn (object $l): array => ['bn' => Words::of(Words::ENTRIES, $l->type), 'en' => Words::of(Words::ENTRIES, $l->type, 'en')] + (array) $l)->all()];
    }

    // ------------------------------------------------------------------ statements

    /**
     * Lines of a statement, put beside the ledger. Same amount and within three days is a match; a person can change it.
     *
     * @param  list<array{day: string, amount: int, text?: string}>  $rows
     * @return array{added: int, matched: int}
     */
    public static function statement(int $account, array $rows): array
    {
        return Books::tx(function () use ($account, $rows): array {
            Shop::get('money_accounts', $account);
            [$added, $matched, $seen] = [0, 0, []];
            foreach (array_slice($rows, 0, 3000) as $r) {
                preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($r['day'] ?? '')) && (int) ($r['amount'] ?? 0) !== 0 || throw new Fail('BAD_DATE', 'তারিখ ও টাকা ঠিক করুন।', 'Correct the date and amount.');
                $row = ['money_account_id' => $account, 'day' => $r['day'], 'amount' => (int) $r['amount'], 'text' => mb_substr((string) ($r['text'] ?? ''), 0, 300)];
                // The same statement a second time adds nothing, while two equal lines within one statement are two.
                $key = json_encode($row);
                $seen[$key] = ($seen[$key] ?? 0) + 1;
                if (Shop::table('statement_lines')->where($row)->count() >= $seen[$key]) {
                    continue;
                }
                $line = Shop::table('journal_lines')->where(['money_account_id' => $account, 'amount' => $row['amount']])->whereBetween('day', [Calc::addDays($r['day'], -3), Calc::addDays($r['day'], 3)])->whereNotIn('id', Shop::table('statement_lines')->whereNotNull('journal_line_id')->select('journal_line_id'))->orderByRaw('abs(datediff(day, ?))', [$r['day']])->value('id');
                Shop::insert('statement_lines', $row + ['journal_line_id' => $line]);
                $added++;
                $line !== null && $matched++;
            }

            return compact('added', 'matched');
        });
    }

    /** @return array<string, mixed> */
    public static function unmatched(int $account): array
    {
        Shop::get('money_accounts', $account);

        return ['statement' => Shop::table('statement_lines')->where('money_account_id', $account)->whereNull('journal_line_id')->orderBy('day')->get(['id', 'day', 'amount', 'text'])->all(),
            'books' => Shop::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('money_account_id', $account)->whereNotIn('journal_lines.id', Shop::table('statement_lines')->whereNotNull('journal_line_id')->select('journal_line_id'))->orderByDesc('journal_lines.day')->limit(300)->get(['journal_lines.id', 'journal_lines.day', 'journal_lines.amount', 'journals.type', 'journals.note'])->map(fn (object $l): array => ['bn' => Words::of(Words::ENTRIES, $l->type), 'en' => Words::of(Words::ENTRIES, $l->type, 'en')] + (array) $l)->all()];
    }

    public static function match(int $statement, ?int $line): void
    {
        $s = Shop::get('statement_lines', $statement);
        if ($line !== null) {
            $l = Shop::get('journal_lines', $line);
            (int) $l->money_account_id === (int) $s->money_account_id && (int) $l->amount === (int) $s->amount || throw new Fail('BAD_AMOUNT', 'দুই দিকের টাকা সমান নয়।', 'The two amounts differ.');
        }
        Shop::table('statement_lines')->where('id', $statement)->update(['journal_line_id' => $line]);
    }

    /** What the bank took or gave and the books do not know, written from the statement itself. */
    public static function fromStatement(int $statement): void
    {
        Books::tx(function () use ($statement): void {
            $s = Shop::get('statement_lines', $statement, true);
            $s->journal_line_id === null || throw Fail::flow('matched', 'matched');
            $j = Books::post('charge', [['1000', (int) $s->amount, 'money' => $s->money_account_id], [$s->amount < 0 ? '6060' : '4200', -(int) $s->amount]], 'statement', $statement, $s->text, $s->day);
            Shop::table('statement_lines')->where('id', $statement)->update(['journal_line_id' => Shop::table('journal_lines')->where(['journal_id' => $j, 'account' => '1000'])->value('id')]);
        });
    }

    // ------------------------------------------------------------------ expenses (F092)

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public static function spend(array $in): array
    {
        return Once::run($in['uuid'] ?? null, 'expense', function () use ($in): array {
            $code = self::CATEGORIES[$in['category'] ?? ''] ?? throw new Fail('BAD_KIND', 'খরচের ধরন বাছুন।', 'Choose the kind of expense.');
            $amount = (int) ($in['amount'] ?? 0);
            $amount > 0 || throw new Fail('BAD_AMOUNT', 'কত টাকা খরচ লিখুন।', 'Write how much was spent.');
            // Somebody at the till pays from the drawer in front of them and nothing else.
            $account = Shop::get('money_accounts', Roles::may('books') || Roles::may('approve') ? ($in['money_account_id'] ?? Books::moneyFor('cash')) : Books::moneyFor('cash'), true);
            self::enough($account, $amount);
            $id = Shop::insert('expenses', ['branch_id' => Shop::branch(), 'category' => $in['category'], 'amount' => $amount, 'money_account_id' => $account->id, 'note' => mb_substr((string) ($in['note'] ?? ''), 0, 300), 'shift_id' => Selling::shift(null), 'staff_id' => Shop::staff()->id, 'day' => Shop::day(), 'at' => now()]);
            Books::post('expense', [[$code, $amount], ['1000', -$amount, 'money' => $account->id]], 'expense', $id, $in['note'] ?? null);
            if (! empty($in['regular_id'])) {
                Shop::table('regular_expenses')->where('id', Shop::get('regular_expenses', $in['regular_id'])->id)->update(['done_month' => substr(Shop::day(), 0, 7)]);
                Notices::done('regular:'.$in['regular_id'].':%');
            }

            return ['id' => $id];
        });
    }

    public static function unspend(int $id, string $reason): void
    {
        Books::tx(function () use ($id, $reason): void {
            $x = Shop::get('expenses', $id, true);
            $x->void_at === null || throw Fail::flow('void', 'void');
            trim($reason) !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
            Books::reverse((int) Shop::table('journals')->where(['ref_type' => 'expense', 'ref_id' => $id])->whereNull('reverses')->value('id'), $reason);
            Shop::table('expenses')->where('id', $id)->update(['void_at' => now()]);
            Audit::add('expense.void', 'expenses', $id, null, ['amount' => $x->amount], $reason);
        });
    }

    /** Reminds of the rent and what else comes every month. */
    public static function remindRegular(): void
    {
        $month = substr(Shop::day(), 0, 7);
        foreach (Shop::table('regular_expenses')->where('active', true)->where(fn ($q) => $q->whereNull('done_month')->orWhere('done_month', '<', $month))->where('day_of_month', '<=', (int) substr(Shop::day(), 8))->get() as $r) {
            Notices::add("regular:$r->id:$month", 3, 'এ মাসের '.(Books::ACCOUNTS[self::CATEGORIES[$r->category]][0]).' দেওয়া হয়নি'.($r->note ? " ($r->note)" : '').'।', Books::ACCOUNTS[self::CATEGORIES[$r->category]][1].' of this month is not paid.', 'accounts/spend', (int) $r->amount, ['owner', 'manager', 'accountant']);
        }
    }

    // ------------------------------------------------------------------ the owner's money (F096)

    public static function owner(string $what, int $amount, int $account, ?string $note = null): int
    {
        return Books::tx(function () use ($what, $amount, $account, $note): int {
            $a = Shop::get('money_accounts', $account, true);
            $amount > 0 || throw new Fail('BAD_AMOUNT', 'কত টাকা লিখুন।', 'Write how much.');
            [$type, $code, $in] = ['capital' => ['capital', '3000', true], 'draw' => ['draw', '3100', false], 'loan' => ['loan', '2300', true], 'repay' => ['loan', '2300', false]][$what] ?? throw new Fail('BAD_KIND', 'মূলধন, তোলা না ধার বাছুন।', 'Choose capital, drawing or loan.');
            $in || self::enough($a, $amount);
            $sign = $in ? 1 : -1;
            $id = Books::post($type, [['1000', $sign * $amount, 'money' => $a->id], [$code, -$sign * $amount]], null, null, $note);
            Audit::add("owner.$what", 'journals', $id, null, ['amount' => $amount], $note);

            return $id;
        });
    }

    // ------------------------------------------------------------------ dues from before the software (F119)

    /** @param array<string, mixed> $in */
    public static function before(array $in): void
    {
        Books::tx(function () use ($in): void {
            $amount = (int) ($in['amount'] ?? 0);
            $amount > 0 || throw new Fail('BAD_AMOUNT', 'কত টাকা লিখুন।', 'Write how much.');
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['day'] ?? '')) && $in['day'] <= Shop::day() ? $in['day'] : Shop::day();
            if (($in['who'] ?? '') === 'supplier') {
                $s = Shop::get('suppliers', $in['id'] ?? 0);
                $id = Shop::insert('purchases', ['branch_id' => Shop::branch(), 'supplier_id' => $s->id, 'invoice_no' => 'শুরুর দেনা', 'invoice_on' => $day, 'due_on' => Calc::addDays($day, (int) $s->credit_days), 'total' => $amount, 'staff_id' => Shop::staff()->id, 'day' => $day, 'at' => now()]);
                Books::post('opening', [['3200', $amount], ['2000', -$amount, 'party' => 'supplier', 'id' => $s->id]], 'purchase', $id, 'শুরুর দেনা', $day);
            } else {
                $c = Shop::get('customers', $in['id'] ?? 0);
                Books::post('opening', [['1100', $amount, 'party' => 'customer', 'id' => $c->id], ['3200', -$amount]], 'customer', (int) $c->id, 'শুরুর বাকি', $day);
            }
            Audit::add('opening.due', null, null, null, array_intersect_key($in, ['who' => 1, 'id' => 1, 'amount' => 1, 'day' => 1]));
        });
    }

    // ------------------------------------------------------------------ closing a day (F089)

    /** What each place of money should hold after this day. @return array<string, mixed> */
    public static function day(string $day): array
    {
        $branch = Shop::branch();
        $done = Shop::table('day_closes')->where(['branch_id' => $branch, 'day' => $day])->first();
        $places = [];
        foreach (self::accounts() as $a) {
            $sum = Shop::table('journal_lines')->where('money_account_id', $a['id']);
            $in = (int) (clone $sum)->where('day', $day)->where('amount', '>', 0)->sum('amount');
            $out = -(int) (clone $sum)->where('day', $day)->where('amount', '<', 0)->sum('amount');
            $end = (int) (clone $sum)->where('day', '<=', $day)->sum('amount');
            if ($a['active'] || $end !== 0) {
                $places[] = ['id' => $a['id'], 'name' => $a['name'], 'kind' => $a['kind'], 'in' => $in, 'out' => $out, 'end' => $end];
            }
        }
        $methods = Shop::table('payments')->where('branch_id', $branch)->where('day', $day)->groupBy('method')->selectRaw('method, sum(amount) as s')->pluck('s', 'method')->map(fn ($v): int => (int) $v)->all();

        return ['day' => $day, 'places' => $places, 'methods' => $methods, 'open_shifts' => Shop::table('shifts')->join('counters', 'counters.id', '=', 'shifts.counter_id')->join('staff', 'staff.id', '=', 'shifts.staff_id')->where('shifts.branch_id', $branch)->whereNull('closed_at')->get(['shifts.id', 'counters.name as counter', 'staff.name as by', 'shifts.opened_at'])->all(),
            'shifts' => Shop::table('shifts')->join('counters', 'counters.id', '=', 'shifts.counter_id')->join('staff', 'staff.id', '=', 'shifts.staff_id')->where('shifts.branch_id', $branch)->whereNotNull('closed_at')->where('closed_at', '>', now()->subDays(2))->orderByDesc('shifts.id')->get(['shifts.id', 'counters.name as counter', 'staff.name as by', 'shifts.expected', 'shifts.counted', 'shifts.difference', 'shifts.reason', 'shifts.closed_at'])->all(),
            'closed' => $done === null ? null : ['at' => $done->at, 'lines' => json_decode($done->lines, true)]];
    }

    /** @param list<array{id: int, counted: int, reason?: string}> $counted */
    public static function closeDay(string $day, array $counted): array
    {
        return Books::tx(function () use ($day, $counted): array {
            $day <= Shop::day() || throw new Fail('BAD_DATE', 'আগামী দিন বন্ধ করা যায় না।', 'A day to come cannot be closed.');
            $now = self::day($day);
            $now['closed'] === null || throw Fail::flow('closed', 'closed');
            $now['open_shifts'] === [] || throw new Fail('SHIFT_OPEN', 'আগে খোলা শিফট বন্ধ করুন।', 'Close the open shifts first.', 409);
            $places = array_column($now['places'], null, 'id');
            $lines = [];
            foreach ($counted as $c) {
                $p = $places[(int) $c['id']] ?? throw Fail::missing('money_accounts');
                $difference = (int) $c['counted'] - $p['end'];
                $reason = trim((string) ($c['reason'] ?? ''));
                $difference === 0 || $reason !== '' || throw new Fail('REASON', "{$p['name']}: ".Say::taka(abs($difference)).($difference < 0 ? ' কম' : ' বেশি').'। কারণ লিখুন।', "{$p['name']}: write why it differs by ".Say::taka(abs($difference), 'en').'.', 422, ['id' => $p['id'], 'difference' => $difference]);
                $difference === 0 || Books::post('short', [['1000', $difference, 'money' => $p['id']], ['5900', -$difference]], 'day', null, "{$p['name']}: $reason", $day);
                $lines[] = ['id' => $p['id'], 'name' => $p['name'], 'kind' => $p['kind'], 'expected' => $p['end'], 'counted' => (int) $c['counted'], 'difference' => $difference, 'reason' => $reason];
            }
            Shop::insert('day_closes', ['branch_id' => Shop::branch(), 'day' => $day, 'lines' => $lines, 'staff_id' => Shop::staff()->id, 'at' => now()]);
            Audit::add('day.close', null, null, null, ['day' => $day, 'differences' => array_sum(array_column($lines, 'difference'))]);

            return self::day($day);
        });
    }

    // ------------------------------------------------------------------ months (F095)

    public static function lock(string $month, bool $on, ?string $reason = null): void
    {
        preg_match('/^\d{4}-\d{2}$/', $month) && $month < substr(Shop::day(), 0, 7) || throw new Fail('BAD_DATE', 'শেষ হওয়া মাসই লক করা যায়।', 'Only a month that is over can be locked.');
        if ($on) {
            Shop::insertOnce('month_locks', ['month' => $month, 'staff_id' => Shop::staff()->id, 'at' => now()]);
            Shop::table('month_locks')->where('month', $month)->update(['opened_at' => null, 'staff_id' => Shop::staff()->id, 'at' => now()]);
        } else {
            in_array('owner', Roles::of(Shop::staff()), true) || throw Fail::denied();
            trim((string) $reason) !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
            Shop::table('month_locks')->where('month', $month)->update(['opened_at' => now()]);
        }
        Audit::add($on ? 'month.lock' : 'month.open', null, null, null, ['month' => $month], $reason);
    }

    // ------------------------------------------------------------------ wages (F112)

    /**
     * What each person gets for a month. A bonus on sales leaves out antibiotics, controlled and prescription medicine, as
     * the law and the spec want, so nobody earns by selling more of them.
     *
     * @return list<array<string, mixed>>
     */
    public static function wages(string $month): array
    {
        $from = "$month-01";
        $to = date('Y-m-t', (int) strtotime($from));
        $bp = (int) Shop::setting('bonus_bp');
        $paid = Shop::table('payrolls')->where('month', $month)->get()->keyBy('staff_id');
        $sold = Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->whereBetween('bill_lines.day', [$from, $to])->where('bills.state', '!=', 'void')->where('bill_lines.schedule', 'otc')->where('bill_lines.qty', '>', 0)->groupBy('bills.staff_id')->selectRaw('bills.staff_id, sum(round(bill_lines.net * (bill_lines.qty - bill_lines.returned) / bill_lines.qty)) as s')->pluck('s', 'staff_id');
        $advance = Shop::table('journal_lines')->where(['account' => '1400', 'party' => 'staff'])->groupBy('party_id')->selectRaw('party_id, sum(amount) as s')->pluck('s', 'party_id');

        return Shop::table('staff')->where(fn ($q) => $q->where('active', true)->orWhereIn('id', $paid->keys()))->orderBy('name')->get()->map(function (object $s) use ($paid, $sold, $advance, $bp, $from, $to): array {
            $done = $paid[$s->id] ?? null;
            $days = Shop::table('duties')->where('staff_id', $s->id)->whereIn('kind', ['work', 'night'])->whereBetween('from_at', [$from, "$to 23:59:59"])->pluck('from_at')->map(fn (string $at): string => Calc::day(strtotime("$at UTC")))->unique()->count();

            return ['id' => $s->id, 'name' => $s->name, 'salary' => (int) ($done->salary ?? $s->salary), 'sales' => (int) ($sold[$s->id] ?? 0), 'bonus' => (int) ($done->bonus ?? Calc::percent((int) ($sold[$s->id] ?? 0), $bp)), 'owes' => (int) ($advance[$s->id] ?? 0), 'days' => $days, 'leave' => Shop::table('duties')->where(['staff_id' => $s->id, 'kind' => 'leave'])->whereBetween('from_at', [$from, "$to 23:59:59"])->count(),
                'paid' => $done === null ? null : ['paid' => $done->paid, 'advance' => $done->advance, 'cut' => $done->cut, 'at' => $done->at]];
        })->all();
    }

    public static function payAdvance(int $staff, int $amount, int $account): void
    {
        Books::tx(function () use ($staff, $amount, $account): void {
            $s = Shop::get('staff', $staff);
            $a = Shop::get('money_accounts', $account, true);
            $amount > 0 || throw new Fail('BAD_AMOUNT', 'কত টাকা লিখুন।', 'Write how much.');
            self::enough($a, $amount);
            Books::post('advance', [['1400', $amount, 'party' => 'staff', 'id' => $s->id], ['1000', -$amount, 'money' => $a->id]], 'staff', $staff);
            Audit::add('staff.advance', 'staff', $staff, null, ['amount' => $amount]);
        });
    }

    /** @param array{staff_id: int, month: string, bonus?: int, advance?: int, cut?: int, money_account_id: int, note?: string} $in */
    public static function payWage(array $in): array
    {
        return Books::tx(function () use ($in): array {
            $s = Shop::get('staff', $in['staff_id'] ?? 0, true);
            $month = (string) ($in['month'] ?? '');
            preg_match('/^\d{4}-\d{2}$/', $month) || throw new Fail('BAD_DATE', 'কোন মাস বাছুন।', 'Choose the month.');
            Shop::table('payrolls')->where(['staff_id' => $s->id, 'month' => $month])->exists() && throw new Fail('PAID', 'এই মাসের বেতন দেওয়া হয়ে গেছে।', 'This month is already paid.', 409);
            [$bonus, $advance, $cut] = array_map(fn (string $k): int => max(0, (int) ($in[$k] ?? 0)), ['bonus', 'advance', 'cut']);
            $owes = (int) Shop::table('journal_lines')->where(['account' => '1400', 'party' => 'staff', 'party_id' => $s->id])->sum('amount');
            $advance <= $owes || throw new Fail('TOO_MUCH', 'অগ্রিম বাকি আছে '.Say::taka($owes).'।', 'The advance that is left is '.Say::taka($owes, 'en').'.');
            $paid = (int) $s->salary + $bonus - $advance - $cut;
            $paid >= 0 || throw new Fail('BAD_AMOUNT', 'কাটার পর টাকা শূন্যের নিচে যায়।', 'The cuts are more than the salary.');
            $a = Shop::get('money_accounts', $in['money_account_id'] ?? 0, true);
            self::enough($a, $paid);
            $id = Shop::insert('payrolls', ['staff_id' => $s->id, 'month' => $month, 'salary' => $s->salary, 'bonus' => $bonus, 'advance' => $advance, 'cut' => $cut, 'paid' => $paid, 'how' => ['account' => $a->name, 'note' => $in['note'] ?? null], 'at' => now()]);
            Books::post('salary', [['6020', (int) $s->salary + $bonus - $cut], ['1400', -$advance, 'party' => 'staff', 'id' => $s->id], ['1000', -$paid, 'money' => $a->id]], 'payroll', $id, $month);

            return ['id' => $id, 'paid' => $paid];
        });
    }

    // ------------------------------------------------------------------ the ledger for the accountant (F094)

    /** @return list<array<string, mixed>> trial balance, profit and loss, balance sheet */
    public static function ledger(string $from, string $to, ?int $branch = null): array
    {
        $end = Books::sums(null, $to, $branch);
        $period = Books::sums($from, $to, $branch);
        $trial = [];
        foreach (Books::ACCOUNTS as $code => $a) {
            $sum = $end[$code] ?? 0;
            $sum === 0 || $trial[] = ['code' => (string) $code, 'name' => $a[0], 'debit' => $sum > 0 ? $sum : null, 'credit' => $sum < 0 ? -$sum : null];
        }
        $p = Books::profit($from, $to, $branch);
        $rows = [['name' => 'বিক্রি', 'amount' => $p['sales']], ['name' => 'বাদ: ছাড়', 'amount' => -$p['discounts']], ['name' => 'বাদ: ফেরত', 'amount' => -$p['returns']], ['name' => 'খুচরা round', 'amount' => $p['rounding']], ['name' => 'বাদ: বিক্রি হওয়া মালের আসল খরচ', 'amount' => -$p['cost']], ['name' => 'মোট লাভ', 'amount' => $p['gross']],
            ['name' => 'বাদ: মেয়াদে নষ্ট', 'amount' => -$p['expiry']], ['name' => 'বাদ: ভাঙা ও হারানো', 'amount' => -$p['losses']], ['name' => 'বাদ: দাবির ক্ষতি', 'amount' => -$p['claims_lost']], ['name' => 'বাদ: বাক্সে কম', 'amount' => -$p['cash_short']], ['name' => 'অন্য আয়', 'amount' => $p['other_income']]];
        foreach ($p['expense_list'] as $e) {
            $rows[] = ['name' => 'বাদ: '.$e['bn'], 'amount' => -$e['amount']];
        }
        $rows[] = ['name' => 'আসল লাভ', 'amount' => $p['net']];
        $sheet = [];
        $profit = 0;
        foreach (Books::ACCOUNTS as $code => $a) {
            $sum = $end[$code] ?? 0;
            if (in_array($a[2], ['income', 'cost'], true)) {
                $profit -= $sum;
            } elseif ($sum !== 0) {
                $sheet[] = ['side' => ['asset' => 'সম্পদ', 'debt' => 'দায়', 'own' => 'মালিকের'][$a[2]], 'name' => $a[0], 'amount' => $a[2] === 'asset' ? $sum : -$sum];
            }
        }
        $sheet[] = ['side' => 'মালিকের', 'name' => 'এ পর্যন্ত লাভ', 'amount' => $profit];

        return [
            Paper::sheet('ট্রায়াল ব্যালান্স', 'Trial balance', [['code', 'কোড', 'Code'], ['name', 'হিসাব', 'Account'], ['debit', 'ডেবিট', 'Debit', 'money'], ['credit', 'ক্রেডিট', 'Credit', 'money']], $trial, ['debit', 'credit'], Say::date($to).' পর্যন্ত'),
            Paper::sheet('লাভ-ক্ষতি', 'Profit and loss', [['name', 'বিবরণ', 'Item'], ['amount', 'টাকা', 'Amount', 'money']], $rows, [], Say::date($from).' থেকে '.Say::date($to)),
            Paper::sheet('ব্যালান্স শিট', 'Balance sheet', [['side', 'দিক', 'Side'], ['name', 'হিসাব', 'Account'], ['amount', 'টাকা', 'Amount', 'money']], $sheet, [], Say::date($to).' তারিখে'),
        ];
    }

    /** Every entry of a period, for the books of the accountant. @return array<string, mixed> */
    public static function journal(string $from, string $to): array
    {
        $rows = Shop::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->leftJoin('money_accounts', 'money_accounts.id', '=', 'journal_lines.money_account_id')->whereBetween('journal_lines.day', [$from, $to])->orderBy('journal_lines.id')->limit(50000)->get(['journals.id', 'journal_lines.day', 'journals.type', 'journal_lines.account', 'journal_lines.amount', 'journals.note', 'money_accounts.name as place'])
            ->map(fn (object $l): array => ['no' => $l->id, 'day' => $l->day, 'type' => Words::of(Words::ENTRIES, $l->type), 'name' => $l->account.' '.Books::ACCOUNTS[$l->account][0].($l->place ? " ($l->place)" : ''), 'debit' => $l->amount > 0 ? $l->amount : null, 'credit' => $l->amount < 0 ? -$l->amount : null, 'note' => $l->note]);

        return Paper::sheet('জার্নাল', 'Journal', [['no', 'এন্ট্রি', 'Entry', 'number'], ['day', 'তারিখ', 'Date', 'date'], ['type', 'ধরন', 'Kind'], ['name', 'হিসাব', 'Account'], ['debit', 'ডেবিট', 'Debit', 'money'], ['credit', 'ক্রেডিট', 'Credit', 'money'], ['note', 'বিবরণ', 'Note']], $rows, ['debit', 'credit']);
    }

    /** The monthly bill of a clinic or another shop (F030). */
    public static function monthly(int $customer, string $month): string
    {
        $c = Shop::get('customers', $customer);
        $from = "$month-01";
        $to = date('Y-m-t', (int) strtotime($from));
        $before = (int) Shop::table('journal_lines')->where(['account' => '1100', 'party' => 'customer', 'party_id' => $customer])->where('day', '<', $from)->sum('amount');
        $rows = Shop::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->leftJoin('bills', fn ($j) => $j->on('bills.id', '=', 'journals.ref_id')->where('journals.ref_type', 'bill'))->where(['account' => '1100', 'party' => 'customer', 'party_id' => $customer])->whereBetween('journal_lines.day', [$from, $to])->orderBy('journal_lines.id')->get(['journal_lines.day', 'journals.type', 'journal_lines.amount', 'bills.memo_no']);
        $list = [['day' => $from, 'what' => 'আগের জের', 'amount' => $before]];
        foreach ($rows as $r) {
            $list[] = ['day' => $r->day, 'what' => Words::of(Words::ENTRIES, $r->type).($r->memo_no ? " $r->memo_no" : ''), 'amount' => $r->amount];
        }

        return Paper::pdf([Paper::sheet('মাসিক বিল: '.Vault::open($c->name), 'Monthly bill: '.Vault::open($c->name), [['day', 'তারিখ', 'Date', 'date'], ['what', 'বিবরণ', 'Item'], ['amount', 'টাকা', 'Amount', 'money']], $list, ['amount'], Say::month($from))]);
    }
}
