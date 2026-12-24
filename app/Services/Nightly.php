<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** What a shop needs once a night: comparing kept balances with the ledgers, expiry, reminders and cleaning up. */
final class Nightly
{
    /** Every place where a kept figure differs from its ledger. Empty when all is well. @return list<array<string, mixed>> */
    public static function differences(): array
    {
        $out = [];
        $moves = DB::table('stock_moves')->where('shop_id', Shop::id())->groupBy('branch_id', 'batch_id', 'place')->selectRaw('branch_id, batch_id, place, sum(qty) as q');
        foreach (Shop::table('stock')->leftJoinSub($moves, 'm', fn ($j) => $j->on('m.branch_id', '=', 'stock.branch_id')->on('m.batch_id', '=', 'stock.batch_id')->on('m.place', '=', 'stock.place'))->whereRaw('stock.qty != coalesce(m.q, 0)')->get(['stock.batch_id', 'stock.qty', 'm.q']) as $row) {
            $out[] = ['what' => 'stock', 'id' => $row->batch_id, 'kept' => $row->qty, 'ledger' => (int) $row->q];
        }
        // The money value of the stock in the books is what the batches are worth.
        $ledger = (int) Shop::table('journal_lines')->where('account', '1200')->sum('amount');
        $value = (int) Shop::table('stock_moves')->sum('value');
        if ($ledger !== $value) {
            $out[] = ['what' => 'stock value', 'kept' => $ledger, 'ledger' => $value];
        }
        foreach (Shop::table('money_accounts')->get() as $a) {
            $sum = (int) Shop::table('journal_lines')->where('money_account_id', $a->id)->sum('amount');
            $sum === (int) $a->balance || $out[] = ['what' => 'money', 'id' => $a->id, 'kept' => $a->balance, 'ledger' => $sum];
        }
        foreach (['1100' => ['balance', 1], '2100' => ['advance', -1]] as $account => [$column, $sign]) {
            $sums = Shop::table('journal_lines')->where(['account' => $account, 'party' => 'customer'])->groupBy('party_id')->selectRaw('party_id, sum(amount) as s')->pluck('s', 'party_id');
            foreach (Shop::table('customers')->pluck($column, 'id') as $id => $kept) {
                $sum = $sign * (int) ($sums[$id] ?? 0);
                $sum === (int) $kept || $out[] = ['what' => "customer $column", 'id' => $id, 'kept' => (int) $kept, 'ledger' => $sum];
            }
        }
        foreach (Shop::table('bills')->whereNotNull('memo_no')->leftJoin('payments', fn ($j) => $j->on('payments.bill_id', '=', 'bills.id')->on('payments.shop_id', '=', 'bills.shop_id'))->groupBy('bills.id', 'bills.total', 'bills.refunded')->selectRaw('bills.id, bills.total - bills.refunded as due, coalesce(sum(payments.amount), 0) as paid')->havingRaw('due != paid')->get() as $b) {
            $out[] = ['what' => 'bill', 'id' => $b->id, 'kept' => (int) $b->due, 'ledger' => (int) $b->paid];
        }
        foreach (Shop::table('journal_lines')->groupBy('journal_id')->selectRaw('journal_id, sum(amount) as s')->havingRaw('s != 0')->get() as $j) {
            $out[] = ['what' => 'entry', 'id' => $j->journal_id, 'kept' => 0, 'ledger' => (int) $j->s];
        }
        // The register of controlled medicine shows exactly what is there.
        foreach (Shop::table('products')->where('schedule', 'controlled')->pluck('id') as $product) {
            foreach (Shop::table('branches')->pluck('id') as $branch) {
                $have = (int) Shop::table('stock')->where(['product_id' => $product, 'branch_id' => $branch])->sum('qty');
                $last = (int) Shop::table('registers')->where(['product_id' => $product, 'branch_id' => $branch, 'book' => 'controlled'])->orderByDesc('no')->value('balance');
                $have === $last || $out[] = ['what' => 'controlled register', 'id' => $product, 'kept' => $last, 'ledger' => $have];
            }
        }

        return $out;
    }

    /** Once a night for every shop. One shop that fails does not stop the others. */
    public static function run(): int
    {
        $bad = 0;
        foreach (DB::table('shops')->pluck('id') as $id) {
            try {
                Shop::within((int) $id, self::shop(...));
            } catch (\Throwable $e) {
                $bad++;
                report($e);
            }
        }
        DB::table('sso_states')->where('at', '<', now()->subDay())->delete();
        DB::table('admin_sessions')->where('expires_at', '<', now())->delete();
        Links::clean();
        Backup::clean();

        return $bad;
    }

    public static function shop(): void
    {
        Care::holdExpired();
        Compliance::remindPapers();
        Money::remindRegular();
        foreach (Shop::table('files')->where('delete_after', '<', now())->get() as $file) {
            Files::delete($file);
        }
        Shop::table('logins')->where('expires_at', '<', now())->delete();
        $wrong = self::differences();
        if ($wrong !== []) {
            // It is never put right by itself. A person must see what happened first.
            Notices::add('ledger:'.self::today(), 1, 'খাতার সঙ্গে '.Say::bn(count($wrong)).'টি জায়গায় অমিল পাওয়া গেছে। সাপোর্টে জানান।', count($wrong).' figures differ from the ledger. Tell support.', 'accounts/books', 0, ['owner', 'accountant']);
            \Illuminate\Support\Facades\Log::error('Ledger differs', ['shop' => Shop::id(), 'what' => array_slice($wrong, 0, 20)]);
        }
        foreach (Shop::table('branches')->where('active', true)->pluck('id') as $branch) {
            Shop::within(Shop::id(), function (): void {
                // The order for a company is ready the day before its representative comes (F069).
                $tomorrow = (int) date('w', strtotime(Shop::today().' +1 day'));
                foreach (Reorder::list()['groups'] as $g) {
                    if (in_array($tomorrow, (array) $g['visit_days'], true)) {
                        Notices::add('visit:'.Shop::branch().":{$g['supplier_id']}:".Shop::today(), 3, "কাল {$g['supplier']}-এর প্রতিনিধি আসবেন। ".Say::bn(count($g['lines'])).'টি ওষুধের অর্ডার তৈরি আছে।', "{$g['supplier']} comes tomorrow. ".count($g['lines']).' medicines are ready to order.', 'buy', 0, ['owner', 'manager', 'store']);
                    }
                }
            }, (int) $branch);
        }
        foreach (Shop::table('saved_reports')->whereNotNull('every')->get() as $r) {
            $due = match ($r->every) {
                'day' => true, 'week' => (int) date('w', strtotime(Shop::today())) === (int) $r->on, 'month' => (int) substr(Shop::today(), 8) === max(1, (int) $r->on), default => false
            };
            if ($due) {
                Notices::add("report:$r->id:".Shop::today(), 3, "রিপোর্ট তৈরি: $r->name", "Report ready: $r->name", "owner/reports?own=$r->id", 0, ['owner']);
                Shop::table('saved_reports')->where('id', $r->id)->update(['last_at' => now()]);
            }
        }
    }

    public static function today(): string
    {
        return Calc::day(now()->timestamp);
    }
}
