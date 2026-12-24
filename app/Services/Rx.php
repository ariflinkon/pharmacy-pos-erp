<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** Prescriptions: received, matched, checked, ready, given. Every step knows who and when. */
final class Rx
{
    public const FLOW = [
        'received' => ['matched', 'asked', 'refused'], 'matched' => ['checked', 'asked', 'refused', 'received'], 'checked' => ['ready', 'asked', 'refused'], 'ready' => ['part', 'given', 'refused'],
        'part' => ['part', 'given'], 'asked' => ['matched', 'refused'], 'given' => [], 'refused' => [],
    ];

    /** @param array<string, mixed> $in */
    public static function make(array $in): int
    {
        $doctor = trim((string) ($in['doctor'] ?? ''));
        $doctor !== '' || throw new Fail('RX_DOCTOR', 'চিকিৎসকের নাম লিখুন।', 'Write the name of the doctor.');
        $written = (string) ($in['date'] ?? Shop::today());
        preg_match('/^\d{4}-\d{2}-\d{2}$/', $written) && $written <= Shop::today() || throw new Fail('RX_DATE', 'প্রেসক্রিপশনের তারিখ ঠিক করুন, আজকের পরে হতে পারে না।', 'Correct the date of the prescription. It cannot be after today.');
        $bmdc = trim((string) ($in['bmdc'] ?? '')) ?: null;
        $known = Shop::table('doctors')->where('name', $doctor)->when($bmdc, fn ($q) => $q->where(fn ($w) => $w->where('bmdc', $bmdc)->orWhereNull('bmdc')))->first();
        $doctorId = $known->id ?? Shop::insert('doctors', ['name' => $doctor, 'bmdc' => $bmdc, 'place' => $in['doctor_place'] ?? null]);
        if ($known !== null && $known->bmdc === null && $bmdc !== null) {
            Shop::table('doctors')->where('id', $doctorId)->update(['bmdc' => $bmdc]);
        }
        $patient = empty($in['patient_id']) ? null : Shop::get('patients', $in['patient_id']);
        $id = Shop::insert('prescriptions', ['branch_id' => Shop::branch(), 'customer_id' => $patient->customer_id ?? (empty($in['customer_id']) ? null : Shop::get('customers', $in['customer_id'])->id), 'patient_id' => $patient->id ?? null, 'doctor_id' => $doctorId,
            'patient_name' => $patient !== null ? $patient->name : Vault::lock(trim((string) ($in['patient'] ?? ''))), 'doctor_name' => $doctor, 'bmdc' => $bmdc ?? $known->bmdc ?? null, 'written_on' => $written, 'state' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        foreach ((array) ($in['lines'] ?? []) as $line) {
            self::line($id, $line);
        }
        Shop::insert('prescription_steps', ['prescription_id' => $id, 'from' => null, 'to' => 'received', 'staff_id' => Shop::staff()->id, 'at' => now()]);

        return $id;
    }

    /** @param array<string, mixed> $line */
    public static function line(int $rx, array $line): int
    {
        $product = empty($line['product_id']) ? null : Shop::get('products', $line['product_id']);
        $qty = (int) ($line['qty'] ?? 0);
        $qty > 0 || throw new Fail('RX_QTY', 'প্রেসক্রিপশনে কয়টি লেখা আছে তা দিন।', 'Write how many the prescription says.');

        return Shop::insert('prescription_lines', ['prescription_id' => $rx, 'product_id' => $product->id ?? null, 'written' => mb_substr(trim((string) ($line['written'] ?? '')) ?: trim(($product->name ?? '').' '.($product->strength ?? '')), 0, 200),
            'dose' => $line['dose'] ?? null, 'meal' => $line['meal'] ?? null, 'days' => $line['days'] ?? null, 'qty' => $qty, 'given' => 0]);
    }

    public static function step(int $id, string $to, ?string $note = null): void
    {
        $rx = Shop::get('prescriptions', $id, true);
        in_array($to, self::FLOW[$rx->state], true) || throw Fail::flow($rx->state, $to);
        if (in_array($to, ['checked', 'refused'], true) || ($rx->state === 'asked' && $to === 'matched')) {
            Roles::need('rx.check');
        }
        if (in_array($to, ['refused', 'asked'], true) && trim((string) $note) === '') {
            throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
        }
        if ($to === 'matched' && Shop::table('prescription_lines')->where('prescription_id', $id)->whereNull('product_id')->exists()) {
            throw new Fail('RX_UNMATCHED', 'প্রতিটি লাইনে দোকানের ওষুধ মিলিয়ে দিন।', 'Match every line with a medicine of the shop.');
        }
        self::write($rx, $to, $note);
    }

    private static function write(object $rx, string $to, ?string $note): void
    {
        Shop::table('prescriptions')->where('id', $rx->id)->update(['state' => $to, 'state_note' => $note, 'updated_at' => now()]);
        Shop::insert('prescription_steps', ['prescription_id' => $rx->id, 'from' => $rx->state, 'to' => $to, 'staff_id' => Shop::staff()->id, 'note' => $note, 'at' => now()]);
    }

    /**
     * Gives out against a prescription. More than what is left on it is refused.
     *
     * @param  array<int, int>  $given  product => pieces
     */
    public static function give(int $id, array $given, bool $atCounter): object
    {
        $rx = Shop::get('prescriptions', $id, true);
        if (Shop::setting('rx_queue') && ! $atCounter && ! in_array($rx->state, ['ready', 'part'], true)) {
            throw new Fail('RX_NOT_READY', 'ফার্মাসিস্ট এখনো এই প্রেসক্রিপশন প্রস্তুত করেননি।', 'The pharmacist has not made this prescription ready yet.', 409);
        }
        if (in_array($rx->state, ['refused', 'asked', 'given'], true)) {
            throw new Fail('RX_CLOSED', $rx->state === 'given' ? 'এই প্রেসক্রিপশনের সব ওষুধ দেওয়া হয়ে গেছে।' : 'এই প্রেসক্রিপশন থেকে এখন ওষুধ দেওয়া যাবে না।', 'Nothing can be given on this prescription now.', 409);
        }
        $lines = Shop::table('prescription_lines')->where('prescription_id', $id)->lockForUpdate()->get();
        foreach ($given as $product => $qty) {
            foreach ($lines->where('product_id', $product) as $line) {
                $take = min($qty, $line->qty - $line->given);
                if ($take > 0) {
                    Shop::table('prescription_lines')->where('id', $line->id)->update(['given' => $line->given + $take]);
                    $line->given += $take;
                    $qty -= $take;
                }
            }
            if ($qty > 0) {
                $left = $lines->where('product_id', $product)->sum(fn (object $l): int => $l->qty - $l->given);
                $open = $given[$product] - $qty;
                throw new Fail('RX_MORE', $lines->contains('product_id', $product) ? "প্রেসক্রিপশনে আর {$open}টি বাকি। পরিমাণ কমান।" : 'এই ওষুধ প্রেসক্রিপশনে নেই।', $lines->contains('product_id', $product) ? "Only {$open} are left on the prescription." : 'This medicine is not on the prescription.', 422, ['product_id' => $product, 'left' => $open + $left]);
            }
        }
        $all = $lines->every(fn (object $l): bool => $l->given >= $l->qty);
        // With the queue off, one person at the counter does what the queue does in steps. The history shows that.
        if (in_array($rx->state, ['received', 'matched', 'checked'], true)) {
            self::write($rx, 'ready', 'কাউন্টারে সরাসরি');
            $rx->state = 'ready';
        }
        self::write($rx, $all ? 'given' : 'part', null);

        return Shop::get('prescriptions', $id);
    }
}
