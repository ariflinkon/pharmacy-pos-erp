<?php

namespace App\Http\Api;

use App\Services\Audit;
use App\Services\Books;
use App\Services\Dues;
use App\Services\People;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\Request;

final class PeopleApi
{
    /** By phone at once; by name through the customers of late, because names are encrypted. */
    public function find(Request $r): array
    {
        $find = trim((string) $r->query('q'));
        $phone = Vault::phone($find);
        if (preg_match('/^01\d{9}$/', $phone)) {
            $rows = Shop::table('customers')->where('phone_hash', Vault::phoneHash($phone))->get();
        } else {
            $low = mb_strtolower($find);
            $rows = Shop::table('customers')->where('active', true)->orderByDesc('updated_at')->limit(3000)->get()
                ->filter(fn (object $c): bool => $find === '' || str_contains(mb_strtolower((string) Vault::open($c->name)), $low) || (strlen($phone) >= 4 && str_contains((string) Vault::open($c->phone), $phone)))->take(30);
        }
        $patients = Shop::table('patients')->whereIn('customer_id', $rows->pluck('id'))->whereNull('erased_at')->get()->groupBy('customer_id');

        return ['customers' => $rows->map(fn (object $c): array => People::show($c) + ['patients' => ($patients[$c->id] ?? collect())->map(fn (object $p): array => People::patient($p))->values()->all()])->values()->all()];
    }

    public function make(Request $r): array
    {
        return People::show(People::customer($r->only(['name', 'phone', 'address', 'kind', 'bin', 'group_id', 'credit_limit'])));
    }

    public function show(int $id): array
    {
        $c = Shop::get('customers', $id);
        $out = People::show($c) + Dues::of($id);
        $out['patients'] = Shop::table('patients')->where('customer_id', $id)->whereNull('erased_at')->get()->map(fn (object $p): array => People::patient($p))->all();
        $out['bills'] = Shop::table('bills')->where('customer_id', $id)->whereNotNull('memo_no')->orderByDesc('id')->limit(50)->get(['id', 'memo_no', 'day', 'total', 'refunded', 'state'])->all();
        $out['refills'] = Shop::table('refills')->join('products', 'products.id', '=', 'refills.product_id')->where(['refills.customer_id' => $id, 'refills.active' => true])->orderBy('remind')->get(['refills.id', 'refills.product_id', 'products.name', 'products.strength', 'refills.per_day', 'refills.qty', 'refills.start', 'refills.last', 'refills.remind', 'refills.before', 'refills.patient_id'])->all();

        return $out;
    }

    public function save(Request $r, int $id): array
    {
        $old = Shop::get('customers', $id);
        $set = ['updated_at' => now()];
        if ($r->has('name')) {
            $set['name'] = Vault::lock(trim((string) $r->input('name')));
        }
        if ($r->has('address')) {
            $set['address'] = Vault::lock($r->input('address'));
        }
        if ($r->filled('phone')) {
            $phone = Vault::phone((string) $r->input('phone'));
            preg_match('/^01\d{9}$/', $phone) || throw new Fail('BAD_PHONE', 'ফোন নম্বর ১১ সংখ্যার হবে।', 'A phone number has 11 digits.');
            $hash = Vault::phoneHash($phone);
            Shop::table('customers')->where('phone_hash', $hash)->where('id', '!=', $id)->exists() && throw new Fail('PHONE_TAKEN', 'এই নম্বর আরেক ক্রেতার নামে আছে।', 'Another customer has this number.');
            $set += ['phone' => Vault::lock($phone), 'phone_hash' => $hash];
        }
        foreach (['bin', 'kind'] as $key) {
            $r->has($key) && $set[$key] = $r->input($key);
        }
        if ($r->has('group_id')) {
            $set['group_id'] = $r->input('group_id') ? Shop::get('groups', $r->input('group_id'))->id : null;
        }
        if ($r->has('credit_limit') && (int) $r->input('credit_limit') !== (int) $old->credit_limit) {
            Roles::need('approve');
            $set['credit_limit'] = max(0, (int) $r->input('credit_limit'));
            Audit::add('customer.limit', 'customers', $id, ['credit_limit' => $old->credit_limit], ['credit_limit' => $set['credit_limit']]);
        }
        if ($r->has('instalments')) {
            $set['instalments'] = json_encode($r->input('instalments'));
        }
        Shop::table('customers')->where('id', $id)->update($set);

        return $this->show($id);
    }

    /** Everybody who owes, by age. */
    public function dues(): array
    {
        $rows = Shop::table('customers')->where('balance', '>', 0)->orderByDesc('balance')->limit(500)->get();

        return ['customers' => $rows->map(function (object $c): array {
            $plan = json_decode($c->instalments ?? 'null', true);

            return People::show($c) + ['ages' => Dues::ages(Books::openDues('customer', (int) $c->id)), 'plan' => $plan];
        })->all()];
    }

    // ------------------------------------------------------------------ patients

    public function makePatient(Request $r, int $customer): array
    {
        Shop::get('customers', $customer);
        $id = Shop::insert('patients', ['customer_id' => $customer, 'name' => Vault::lock(trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'রোগীর নাম লিখুন।', 'Write the name of the patient.')), 'created_at' => now(), 'updated_at' => now()] + $this->facts($r));

        return People::patient(Shop::get('patients', $id), true);
    }

    public function patient(int $id): array
    {
        $p = Shop::get('patients', $id);
        if (Roles::may('health')) {
            People::seen($id, 'health');
        }

        return People::patient($p, true) + ['prescriptions' => Shop::table('prescriptions')->where('patient_id', $id)->orderByDesc('id')->limit(30)->get(['id', 'doctor_name', 'written_on', 'state'])->all()];
    }

    public function savePatient(Request $r, int $id): array
    {
        Shop::get('patients', $id);
        $set = $this->facts($r) + ['updated_at' => now()];
        if ($r->filled('name')) {
            $set['name'] = Vault::lock(trim((string) $r->input('name')));
        }
        Shop::table('patients')->where('id', $id)->update($set);
        Audit::add('patient.save', 'patients', $id, null, ['fields' => array_keys($set)]);

        return People::patient(Shop::get('patients', $id), true);
    }

    /** Health is written only with the consent of the patient. A seller may write it down, but never reads it back. @return array<string, mixed> */
    private function facts(Request $r): array
    {
        $set = [];
        if ($r->has('born')) {
            $born = $r->input('born');
            $born === null || (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $born) && $born <= Shop::today()) || throw new Fail('BAD_DATE', 'জন্মতারিখ ঠিক করুন।', 'Correct the date of birth.');
            $set['born'] = $born;
        }
        if ($r->has('sex')) {
            $set['sex'] = in_array($r->input('sex'), ['f', 'm', 'o'], true) ? $r->input('sex') : null;
        }
        if ($r->has('health')) {
            $health = array_intersect_key((array) $r->input('health'), array_flip(['allergies', 'conditions', 'pregnant', 'lactating', 'weight']));
            if (array_filter($health) !== []) {
                $r->boolean('consent') || throw new Fail('CONSENT', 'স্বাস্থ্যের তথ্য রাখতে রোগীর সম্মতি লাগবে।', 'The patient must agree before health data is kept.');
                $set['consent_at'] = now();
            }
            $set['health'] = Vault::lock($health);
        }

        return $set;
    }

    public function erasePatient(int $id): array
    {
        Roles::need('approve');
        Books::tx(fn () => People::erase($id));

        return ['ok' => true];
    }

    public function views(int $id): array
    {
        Shop::get('patients', $id);

        return ['views' => Shop::table('patient_views')->join('staff', 'staff.id', '=', 'patient_views.staff_id')->where('patient_id', $id)->orderByDesc('patient_views.id')->limit(200)->get(['staff.name', 'patient_views.what', 'patient_views.at'])->all()];
    }

    // ------------------------------------------------------------------ groups and medicines taken every day

    public function groups(): array
    {
        return ['groups' => Shop::table('groups')->orderBy('name')->get(['id', 'name', 'kind', 'discount_bp', 'active'])->all()];
    }

    public function saveGroup(Request $r): array
    {
        $row = ['name' => mb_substr(trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'দলের নাম লিখুন।', 'Write the name of the group.'), 0, 100), 'kind' => $r->input('kind') === 'wholesale' ? 'wholesale' : 'member', 'discount_bp' => max(0, min(5000, (int) $r->input('discount_bp'))), 'active' => $r->boolean('active', true)];
        if ($r->input('id')) {
            Audit::update('groups', (int) $r->input('id'), $row, 'group.save');

            return ['id' => (int) $r->input('id')];
        }

        return ['id' => Shop::insert('groups', $row)];
    }

    /** Whose medicine ends soon (F038). */
    public function refills(Request $r): array
    {
        $until = \App\Domain\Calc::addDays(Shop::today(), max(0, min(60, (int) $r->query('days', 0))));
        $rows = Shop::table('refills')->join('products', 'products.id', '=', 'refills.product_id')->join('customers', 'customers.id', '=', 'refills.customer_id')->leftJoin('patients', 'patients.id', '=', 'refills.patient_id')
            ->where('refills.active', true)->where('refills.remind', '<=', $until)->orderBy('refills.last')->limit(300)
            ->get(['refills.id', 'refills.customer_id', 'refills.patient_id', 'refills.product_id', 'products.name', 'products.strength', 'products.strip_size', 'refills.qty', 'refills.per_day', 'refills.last', 'refills.remind', 'refills.told_at', 'customers.name as customer', 'customers.phone', 'patients.name as patient']);

        return ['refills' => $rows->map(fn (object $x): array => ['customer' => Vault::open($x->customer), 'phone' => Vault::open($x->phone), 'patient' => Vault::open($x->patient)] + (array) $x)->all()];
    }

    public function saveRefill(Request $r, int $id): array
    {
        $x = Shop::get('refills', $id);
        $set = [];
        if ($r->has('active')) {
            $set['active'] = $r->boolean('active');
        }
        if ($r->boolean('told')) {
            $set['told_at'] = now();
        }
        if ($r->has('before') || $r->has('per_day')) {
            $before = max(0, min(30, (int) $r->input('before', $x->before)));
            $perDay = max(1, (int) $r->input('per_day', $x->per_day));
            $when = \App\Domain\Calc::refill(['qty' => $x->qty, 'perDay' => $perDay, 'start' => $x->start, 'before' => $before]);
            $set += ['before' => $before, 'per_day' => $perDay, 'last' => $when['last'], 'remind' => $when['remind']];
        }
        Shop::table('refills')->where('id', $id)->update($set);

        return ['ok' => true];
    }
}
