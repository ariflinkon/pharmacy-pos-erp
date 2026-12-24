<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;

/** Dues of customers: taken, aged and reminded of. */
final class Dues
{
    /**
     * Takes money for a due, or as an advance.
     *
     * @param  array{uuid?: string, customer_id: int, amount: int, method: string, trx_id?: string, as?: string, device_at?: int}  $in
     * @return array<string, mixed>
     */
    public static function take(array $in): array
    {
        return Once::run($in['uuid'] ?? null, 'due', function () use ($in): array {
            $customer = Shop::get('customers', $in['customer_id'] ?? 0, true);
            $amount = (int) ($in['amount'] ?? 0);
            $amount > 0 || throw new Fail('BAD_AMOUNT', 'কত টাকা নিলেন লিখুন।', 'Write how much was taken.');
            $method = (string) ($in['method'] ?? 'cash');
            $row = ['branch_id' => Shop::branch(), 'customer_id' => $customer->id, 'shift_id' => Selling::shift(null), 'method' => $method, 'money_account_id' => Books::moneyFor($method), 'amount' => $amount, 'day' => Shop::day(), 'at' => now()];
            Selling::trx($row, $method, (string) ($in['trx_id'] ?? ''));
            $due = ($in['as'] ?? 'due') === 'advance' ? 0 : min($amount, max(0, (int) $customer->balance));
            // What is more than the due stays as an advance, so no money is without a name.
            $payment = Shop::insert('payments', $row);
            Books::post('due', [['1000', $amount, 'money' => $row['money_account_id']], ['1100', -$due, 'party' => 'customer', 'id' => $customer->id], ['2100', -($amount - $due), 'party' => 'customer', 'id' => $customer->id]], 'payment', $payment);
            $now = Shop::get('customers', $customer->id);

            return ['payment_id' => $payment, 'for_due' => $due, 'as_advance' => $amount - $due, 'balance' => $now->balance, 'advance' => $now->advance];
        });
    }

    /** By age: up to 7, 15, 30 days and older. @return array{open: list<array<string, mixed>>, ages: array<string, int>} */
    public static function of(int $customer): array
    {
        $open = Books::openDues('customer', $customer);

        return ['open' => $open, 'ages' => self::ages($open)];
    }

    /** @param list<array<string, mixed>> $open @return array<string, int> */
    public static function ages(array $open): array
    {
        $ages = ['d7' => 0, 'd15' => 0, 'd30' => 0, 'older' => 0];
        foreach ($open as $one) {
            $days = Calc::daysBetween($one['day'], Shop::day());
            $ages[$days <= 7 ? 'd7' : ($days <= 15 ? 'd15' : ($days <= 30 ? 'd30' : 'older'))] += $one['due'];
        }

        return $ages;
    }
}
