<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** F098: what is carried to a house. The rider sees a name, an address and money, never a medicine. */
final class Deliveries
{
    public const FLOW = ['ordered' => ['ready'], 'ready' => ['rider'], 'rider' => ['arrived', 'back'], 'arrived' => ['settled'], 'settled' => [], 'back' => ['ready']];

    /** @param array<string, mixed> $in */
    public static function make(array $in): int
    {
        Package::need('delivery');

        return Books::tx(function () use ($in): int {
            $bill = Shop::get('bills', $in['bill_id'] ?? 0, true);
            in_array($bill->state, ['paid', 'given', 'part_back'], true) || throw Fail::flow($bill->state, 'delivery');
            Shop::table('deliveries')->where('bill_id', $bill->id)->exists() && throw new Fail('TWICE', 'এই বিলের ডেলিভারি আগেই আছে।', 'This bill already has a delivery.', 409);
            foreach (['name' => 'নাম', 'phone' => 'ফোন', 'address' => 'ঠিকানা'] as $key => $bn) {
                filled($in[$key] ?? null) || throw new Fail('NO_NAME', "যার কাছে যাবে তার $bn লিখুন।", "Write the $key of the person.");
            }
            $collect = (int) ($in['collect'] ?? 0);
            $due = (int) Shop::table('payments')->where(['bill_id' => $bill->id, 'method' => 'due'])->sum('amount');
            // Only what is still open on this bill can be collected at the door.
            $collect >= 0 && $collect <= $due || throw new Fail('BAD_AMOUNT', 'এই বিলে বাকি আছে '.Say::taka($due).'। দরজায় এর বেশি নেওয়া যাবে না।', 'This bill has '.Say::taka($due, 'en').' due. No more can be collected.');
            $cold = Shop::table('bill_lines')->join('products', 'products.id', '=', 'bill_lines.product_id')->where('bill_id', $bill->id)->where('products.cold', true)->exists();

            return Shop::insert('deliveries', ['branch_id' => Shop::branch(), 'bill_id' => $bill->id, 'name' => Vault::lock((string) $in['name']), 'phone' => Vault::lock(Vault::phone((string) $in['phone'])), 'address' => Vault::lock((string) $in['address']), 'collect' => $collect, 'cold' => $cold, 'note' => mb_substr((string) ($in['note'] ?? ''), 0, 300), 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public static function step(int $id, string $to, ?int $rider = null, ?string $note = null): void
    {
        Books::tx(function () use ($id, $to, $rider, $note): void {
            $d = Shop::get('deliveries', $id, true);
            in_array($to, self::FLOW[$d->state] ?? [], true) || throw Fail::flow($d->state, $to);
            if (! Roles::may('deliver')) {
                // A rider moves only what was given to them, and does not take money into the books.
                (int) $d->rider_id === (int) Shop::staff()->id && in_array($to, ['arrived', 'back'], true) || throw Fail::denied();
            }
            $set = ['state' => $to, 'updated_at' => now()];
            if ($to === 'rider') {
                $who = Shop::get('staff', $rider ?? $d->rider_id ?? 0);
                in_array('rider', Roles::of($who), true) || throw new Fail('BAD_KIND', 'একজন রাইডার বাছুন।', 'Choose a rider.');
                $set['rider_id'] = $who->id;
            }
            if ($to === 'back') {
                trim((string) $note) !== '' || throw new Fail('REASON', 'কেন ফেরত এলো লিখুন।', 'Write why it came back.');
                $set['note'] = mb_substr((string) $note, 0, 300);
                Notices::add("delivery:$id:".now()->timestamp, 2, 'একটি ডেলিভারি ফেরত এসেছে।', 'A delivery came back.', 'counter/delivery', 0, ['owner', 'manager', 'seller']);
            }
            if ($to === 'settled' && $d->collect > 0) {
                $bill = Shop::get('bills', $d->bill_id);
                Dues::take(['customer_id' => $bill->customer_id, 'amount' => (int) $d->collect, 'method' => 'cash']);
            }
            Shop::table('deliveries')->where('id', $id)->update($set);
        });
    }

    /** @return list<array<string, mixed>> */
    public static function list(bool $mine): array
    {
        return Shop::table('deliveries')->join('bills', 'bills.id', '=', 'deliveries.bill_id')->leftJoin('staff', 'staff.id', '=', 'deliveries.rider_id')->where('deliveries.branch_id', Shop::branch())
            ->when($mine, fn ($q) => $q->where('deliveries.rider_id', Shop::staff()->id)->whereIn('deliveries.state', ['rider', 'arrived']))->orderByRaw("deliveries.state in ('settled')")->orderByDesc('deliveries.id')->limit(200)
            ->get(['deliveries.*', 'bills.memo_no', 'staff.name as rider'])->map(fn (object $d): array => ['id' => $d->id, 'state' => $d->state, 'next' => self::FLOW[$d->state], 'name' => Vault::open($d->name), 'phone' => Vault::open($d->phone), 'address' => Vault::open($d->address), 'collect' => $d->collect, 'cold' => (bool) $d->cold, 'note' => $d->note, 'at' => $d->created_at]
                + ($mine ? [] : ['memo_no' => $d->memo_no, 'bill_id' => $d->bill_id, 'rider' => $d->rider, 'rider_id' => $d->rider_id]))->all();
    }
}
