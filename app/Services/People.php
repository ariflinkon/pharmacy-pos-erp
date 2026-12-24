<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** Customers (one phone, one family, one account of dues) and the patients in the family. */
final class People
{
    /** @param array<string, mixed> $in */
    public static function customer(array $in): object
    {
        if (! empty($in['id'])) {
            return Shop::get('customers', $in['id']);
        }
        $name = trim((string) ($in['name'] ?? ''));
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '') {
            preg_match('/^01\d{9}$/', Vault::phone($phone)) || throw new Fail('BAD_PHONE', 'ফোন নম্বর ১১ সংখ্যার হবে, যেমন ০১৭১২৩৪৫৬৭৮।', 'A phone number has 11 digits, such as 01712345678.');
            $hash = Vault::phoneHash($phone);
            $have = Shop::table('customers')->where('phone_hash', $hash)->first();
            if ($have !== null) {
                return $have;
            }
        }
        $name !== '' || $phone !== '' || throw new Fail('NO_NAME', 'নাম বা ফোন নম্বর লিখুন।', 'Write a name or a phone number.');
        $id = Shop::insert('customers', ['kind' => ($in['kind'] ?? '') === 'institution' ? 'institution' : 'person', 'name' => Vault::lock($name), 'phone' => $phone === '' ? null : Vault::lock(Vault::phone($phone)), 'phone_hash' => $hash ?? null,
            'address' => Vault::lock($in['address'] ?? null), 'bin' => $in['bin'] ?? null, 'group_id' => empty($in['group_id']) ? null : Shop::get('groups', $in['group_id'])->id,
            'credit_limit' => Roles::may('approve') && isset($in['credit_limit']) ? (int) $in['credit_limit'] : (int) Shop::setting('default_credit_limit'), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return Shop::get('customers', $id);
    }

    /** @return array<string, mixed> */
    public static function show(object $c): array
    {
        return ['id' => $c->id, 'kind' => $c->kind, 'name' => Vault::open($c->name), 'phone' => Vault::open($c->phone), 'address' => Vault::open($c->address), 'bin' => $c->bin, 'group_id' => $c->group_id, 'credit_limit' => $c->credit_limit,
            'balance' => $c->balance, 'advance' => $c->advance, 'instalments' => json_decode($c->instalments ?? 'null', true), 'active' => (bool) $c->active];
    }

    /** What may be told about a patient. Health is left out of the answer for everybody who may not see it. @return array<string, mixed> */
    public static function patient(object $p, bool $health = false): array
    {
        $out = ['id' => $p->id, 'customer_id' => $p->customer_id, 'name' => Vault::open($p->name), 'born' => $p->born, 'sex' => $p->sex, 'consent' => $p->consent_at !== null];
        if ($health && Roles::may('health')) {
            $out['health'] = (object) Vault::openArray($p->health);
        }

        return $out;
    }

    public static function seen(int $patient, string $what): void
    {
        Shop::insert('patient_views', ['patient_id' => $patient, 'staff_id' => Shop::staff()->id, 'what' => $what, 'at' => now()]);
    }

    /** @return array{allergies: list<string>, ageMonths: ?int, pregnant: bool, lactating: bool} for the safety check only, never sent out */
    public static function health(?object $patient): array
    {
        $h = $patient === null ? [] : Vault::openArray($patient->health);
        $born = $patient?->born;

        return ['allergies' => array_values($h['allergies'] ?? []), 'ageMonths' => $born === null ? null : (int) \Illuminate\Support\Carbon::parse($born)->diffInMonths(now()), 'pregnant' => (bool) ($h['pregnant'] ?? false), 'lactating' => (bool) ($h['lactating'] ?? false)];
    }

    /** Takes the person out and leaves the registers that the law wants kept. */
    public static function erase(int $patientId): void
    {
        $patient = Shop::get('patients', $patientId);
        foreach (Shop::table('prescriptions')->where('patient_id', $patientId)->pluck('id') as $rx) {
            foreach (Shop::table('files')->where(['subject' => 'prescription', 'subject_id' => $rx])->get() as $file) {
                Files::delete($file);
            }
        }
        Shop::table('refills')->where('patient_id', $patientId)->update(['active' => false]);
        Shop::table('patients')->where('id', $patientId)->update(['name' => Vault::lock('মুছে ফেলা রোগী'), 'health' => null, 'born' => null, 'sex' => null, 'consent_at' => null, 'erased_at' => now(), 'updated_at' => now()]);
        if ($patient->customer_id !== null && ! Shop::table('patients')->where('customer_id', $patient->customer_id)->whereNull('erased_at')->exists() && Shop::get('customers', $patient->customer_id)->balance == 0) {
            Shop::table('customers')->where('id', $patient->customer_id)->update(['name' => Vault::lock('মুছে ফেলা ক্রেতা'), 'phone' => null, 'phone_hash' => null, 'address' => null, 'active' => false]);
        }
        Audit::add('patient.erase', 'patients', $patientId);
    }
}
