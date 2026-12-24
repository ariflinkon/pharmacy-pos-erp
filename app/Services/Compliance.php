<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** Registers, papers, who is on duty, and the file for an inspection (F079 to F086). */
final class Compliance
{
    public const PAPERS = ['drug' => ['ড্রাগ লাইসেন্স', 'Drug licence'], 'trade' => ['ট্রেড লাইসেন্স', 'Trade licence'], 'pharmacist' => ['ফার্মাসিস্টের নিবন্ধন', 'Pharmacist registration'], 'vat' => ['ভ্যাট নিবন্ধন', 'VAT registration'], 'fire' => ['ফায়ার লাইসেন্স', 'Fire licence'], 'model' => ['মডেল ফার্মেসির স্বীকৃতি', 'Model pharmacy accreditation'], 'narcotic' => ['নিয়ন্ত্রিত ওষুধের লাইসেন্স', 'Controlled medicine licence'], 'other' => ['অন্য কাগজ', 'Other paper']];

    /** From the national guideline on accreditation; the shop answers, the software fills in what it can see itself. */
    public const CHECKS = [
        'space' => ['দোকানের মেঝে', 'Floor space', ['model_pharmacy' => 'কমপক্ষে ৩০০ বর্গফুট', 'model_shop' => 'কমপক্ষে ১২০ বর্গফুট']],
        'dispenser' => ['ওষুধ দেন ও পরামর্শ দেন', 'Dispenses and counsels', ['model_pharmacy' => 'গ্র্যাজুয়েট ফার্মাসিস্ট (এ গ্রেড)', 'model_shop' => 'কমপক্ষে সি গ্রেড ফার্মেসি টেকনিশিয়ান']],
        'registration' => ['ফার্মেসি কাউন্সিলের বৈধ নিবন্ধন', 'Valid registration of the Pharmacy Council', ['model_pharmacy' => null, 'model_shop' => null]],
        'licence' => ['বৈধ ড্রাগ লাইসেন্স', 'Valid drug licence', ['model_pharmacy' => null, 'model_shop' => null]],
        'air' => ['শীতাতপ নিয়ন্ত্রণ', 'Air conditioning', ['model_pharmacy' => 'আবশ্যক', 'model_shop' => 'থাকলে ভালো']],
        'fridge' => ['ওষুধ রাখার উপযুক্ত ফ্রিজ', 'Pharmacy refrigerator', ['model_pharmacy' => 'আবশ্যক', 'model_shop' => 'ঠান্ডা ওষুধ রাখলে']],
        'temperature' => ['তাপমাত্রার নিয়মিত খাতা', 'Regular temperature log', ['model_pharmacy' => null, 'model_shop' => null]],
        'shelves' => ['গোছানো তাকের ব্যবস্থা', 'Suitable shelving', ['model_pharmacy' => null, 'model_shop' => null]],
        'expired' => ['মেয়াদোত্তীর্ণ ওষুধ আলাদা রাখার ব্যবস্থা', 'Expired medicine kept apart', ['model_pharmacy' => null, 'model_shop' => null]],
        'otc' => ['OTC ওষুধের তালিকা', 'List of OTC medicine', ['model_pharmacy' => null, 'model_shop' => null]],
        'antibiotic' => ['অ্যান্টিবায়োটিক বিক্রির রেজিস্টার', 'Register of antibiotics sold', ['model_pharmacy' => null, 'model_shop' => null]],
        'counsel' => ['পরামর্শ দেওয়ার আলাদা জায়গা', 'Counselling corner', ['model_pharmacy' => null, 'model_shop' => null]],
        'computer' => ['ফার্মেসি চালানোর সফটওয়্যারসহ কম্পিউটার', 'Computer with pharmacy software', ['model_pharmacy' => 'আবশ্যক', 'model_shop' => 'আবশ্যক নয়']],
    ];

    public const CHECKS_SOURCE = 'National Guideline on Accreditation of Model Pharmacy and Model Medicine Shop in Bangladesh (DGDA)';

    // ------------------------------------------------------------------ registers

    /** @return array<string, mixed> a sheet */
    public static function register(string $book, string $from, string $to, ?int $product = null): array
    {
        $titles = ['antibiotic' => ['অ্যান্টিবায়োটিক রেজিস্টার', 'Antibiotic register'], 'controlled' => ['নিয়ন্ত্রিত ওষুধের রেজিস্টার', 'Controlled medicine register'], 'rx' => ['প্রেসক্রিপশনের রেজিস্টার', 'Prescription register']];
        isset($titles[$book]) || throw Fail::missing('registers');
        $reasons = Words::REASONS;
        // Who took it is in the register by law. Only those who may see a register get here.
        $rows = Shop::table('registers')->join('products', 'products.id', '=', 'registers.product_id')->leftJoin('staff', 'staff.id', '=', 'registers.staff_id')
            ->leftJoin('bills', fn ($j) => $j->on('bills.id', '=', 'registers.ref_id')->on('bills.shop_id', '=', 'registers.shop_id')->where('registers.ref_type', 'bill'))->where(['registers.branch_id' => Shop::branch(), 'book' => $book])->whereBetween('registers.day', [$from, $to])
            ->when($product, fn ($q) => $q->where('registers.product_id', $product))->orderBy('registers.no')->get(['registers.*', 'products.name', 'products.strength', 'staff.name as by', 'bills.memo_no'])->map(function (object $r) use ($reasons): array {
                $was = json_decode($r->was, true) ?: [];

                return ['no' => $r->no, 'day' => $r->day, 'medicine' => trim(($was['name'] ?? $r->name).' '.($was['strength'] ?? $r->strength)), 'batch' => $was['batch'] ?? '', 'exp' => $was['exp'] ?? null, 'in' => $r->qty > 0 ? $r->qty : null, 'out' => $r->qty < 0 ? -$r->qty : null, 'balance' => $r->balance,
                    'who' => $r->person !== null ? (string) Vault::open($r->person) : ($was['supplier'] ?? ($reasons[$was['reason'] ?? ''][0] ?? '')), 'doctor' => trim(($was['doctor'] ?? '').(isset($was['bmdc']) ? ' ('.$was['bmdc'].')' : '')), 'memo' => $r->memo_no ?? $was['invoice'] ?? '', 'by' => $r->by];
            });
        $columns = [['no', 'ক্রম', 'No', 'number'], ['day', 'তারিখ', 'Date', 'date'], ['medicine', 'ওষুধ', 'Medicine'], ['batch', 'ব্যাচ', 'Batch'], ['exp', 'মেয়াদ', 'Expiry', 'month'], ['in', 'এলো', 'In', 'qty'], ['out', 'গেল', 'Out', 'qty'],
            ...($book === 'controlled' ? [['balance', 'রইল', 'Balance', 'qty']] : []), ['who', 'রোগী বা সরবরাহকারী', 'Patient or supplier'], ['doctor', 'চিকিৎসক', 'Doctor'], ['memo', 'মেমো বা চালান', 'Memo or invoice'], ['by', 'কে দিলেন', 'By']];

        return Paper::sheet($titles[$book][0], $titles[$book][1], $columns, $rows, [], Say::date($from).' থেকে '.Say::date($to));
    }

    // ------------------------------------------------------------------ papers

    /** @return list<array<string, mixed>> */
    public static function papers(): array
    {
        return Shop::table('papers')->orderBy('ends_on')->get()->map(fn (object $p): array => ['id' => $p->id, 'kind' => $p->kind, 'bn' => self::PAPERS[$p->kind][0] ?? $p->kind, 'en' => self::PAPERS[$p->kind][1] ?? $p->kind, 'number' => $p->number, 'issued_on' => $p->issued_on, 'ends_on' => $p->ends_on, 'note' => $p->note,
            'days' => $p->ends_on === null ? null : Calc::daysBetween(Shop::today(), $p->ends_on), 'files' => Files::of('paper', (int) $p->id)])->all();
    }

    /** @param array<string, mixed> $in */
    public static function savePaper(array $in): int
    {
        isset(self::PAPERS[$in['kind'] ?? '']) || throw new Fail('BAD_KIND', 'কোন কাগজ বাছুন।', 'Choose the kind of paper.');
        $day = fn (string $key): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in[$key] ?? '')) ? $in[$key] : null;
        $row = ['branch_id' => empty($in['branch_id']) ? null : Shop::get('branches', $in['branch_id'])->id, 'kind' => $in['kind'], 'number' => mb_substr((string) ($in['number'] ?? ''), 0, 80), 'issued_on' => $day('issued_on'), 'ends_on' => $day('ends_on'), 'note' => mb_substr((string) ($in['note'] ?? ''), 0, 300), 'updated_at' => now()];
        if (empty($in['id'])) {
            return Shop::insert('papers', $row + ['created_at' => now()]);
        }
        $id = (int) Shop::get('papers', $in['id'])->id;
        Shop::table('papers')->where('id', $id)->update($row);
        Notices::done("paper:$id:%");

        return $id;
    }

    /** 90, 60 and 30 days before a paper ends, and every day after it did. */
    public static function remindPapers(): void
    {
        foreach (self::papers() as $p) {
            if ($p['days'] !== null && $p['days'] <= 90) {
                $step = $p['days'] < 0 ? 0 : ($p['days'] <= 30 ? 30 : ($p['days'] <= 60 ? 60 : 90));
                Notices::add("paper:{$p['id']}:$step", $step <= 30 ? 1 : 2, $p['days'] < 0 ? "{$p['bn']}: মেয়াদ শেষ হয়ে গেছে।" : "{$p['bn']}: মেয়াদ শেষ হতে ".Say::bn($p['days']).' দিন বাকি।', $p['days'] < 0 ? "{$p['en']} has ended." : "{$p['en']} ends in {$p['days']} days.", 'rx/inspection', 0, ['owner', 'manager', 'pharmacist']);
            }
        }
    }

    // ------------------------------------------------------------------ duty (F084, F111)

    /** @return array<string, mixed> */
    public static function onDuty(): array
    {
        return ['mine' => ($mine = Shop::table('duties')->where('staff_id', Shop::staff()->id)->whereNull('to_at')->whereIn('kind', ['work', 'night'])->first()) === null ? null : ['id' => $mine->id, 'from_at' => $mine->from_at, 'kind' => $mine->kind],
            'now' => Shop::table('duties')->join('staff', 'staff.id', '=', 'duties.staff_id')->where('duties.branch_id', Shop::branch())->whereNull('duties.to_at')->whereIn('duties.kind', ['work', 'night'])->get(['staff.name', 'staff.pharmacist', 'duties.from_at', 'duties.kind'])->all()];
    }

    public static function clock(bool $in, string $kind = 'work'): void
    {
        $open = Shop::table('duties')->where('staff_id', Shop::staff()->id)->whereNull('to_at')->whereIn('kind', ['work', 'night'])->first();
        if ($in && $open === null) {
            Shop::insert('duties', ['branch_id' => Shop::branch(), 'staff_id' => Shop::staff()->id, 'kind' => $kind === 'night' ? 'night' : 'work', 'from_at' => now()]);
        } elseif (! $in && $open !== null) {
            Shop::table('duties')->where('id', $open->id)->update(['to_at' => now()]);
        }
    }

    // ------------------------------------------------------------------ inspection

    /** What an inspector will ask for, and whether it is there. @return list<array{key: string, bn: string, en: string, ok: bool, to: string}> */
    public static function ready(): array
    {
        $today = Shop::today();
        $papers = collect(self::papers());
        $valid = fn (string $kind): bool => $papers->contains(fn (array $p): bool => $p['kind'] === $kind && ($p['days'] === null || $p['days'] >= 0));
        $onShelf = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.branch_id' => Shop::branch(), 'stock.place' => 'shelf'])->where('stock.qty', '>', 0);
        $fridge = Shop::table('shelves')->where(['branch_id' => Shop::branch(), 'kind' => 'fridge'])->pluck('id');
        $days = Shop::table('temperatures')->where('branch_id', Shop::branch())->where('at', '>', now()->subDays(7))->pluck('at')->map(fn (string $at): string => Calc::day(strtotime("$at UTC")))->unique()->count();
        $list = [
            ['drug', 'ড্রাগ লাইসেন্স আছে ও মেয়াদ আছে', 'Drug licence valid', $valid('drug'), 'rx/inspection'],
            ['trade', 'ট্রেড লাইসেন্স আছে ও মেয়াদ আছে', 'Trade licence valid', $valid('trade'), 'rx/inspection'],
            ['pharmacist', 'ফার্মাসিস্টের নিবন্ধন লেখা আছে', 'Pharmacist registration written', Shop::table('staff')->where(['active' => true, 'pharmacist' => true])->whereNotNull('registration_no')->where('registration_no', '!=', '')->exists(), 'owner/staff'],
            ['expired', 'তাকে মেয়াদোত্তীর্ণ কিছু নেই', 'Nothing expired on the shelf', ! (clone $onShelf)->where('batches.exp', '<', $today)->exists(), 'stock'],
            ['recalled', 'তাকে প্রত্যাহার করা ব্যাচ নেই', 'No recalled batch on the shelf', ! (clone $onShelf)->where('batches.state', 'recalled')->exists(), 'stock/recalls'],
            ['held', 'আলাদা রাখা মেয়াদোত্তীর্ণ মালের ব্যবস্থা হয়েছে', 'Expired goods kept apart are dealt with', ! Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.branch_id' => Shop::branch(), 'stock.place' => 'held'])->where('stock.qty', '>', 0)->where('batches.exp', '<', Calc::addDays($today, -30))->exists(), 'stock'],
            ['temperature', 'গত ৭ দিন তাপমাত্রা লেখা হয়েছে', 'Temperature written on the last 7 days', $fridge->isEmpty() || $days >= 7, 'stock/fridge'],
            ['controlled', 'নিয়ন্ত্রিত ওষুধ আজ গোনা হয়েছে', 'Controlled medicine counted today', ! Shop::table('products')->where('schedule', 'controlled')->exists() || Shop::table('counts')->where(['branch_id' => Shop::branch(), 'kind' => 'controlled', 'state' => 'done'])->where('done_at', '>', now()->subDay())->exists(), 'stock/count'],
            ['invoices', 'গত ৩০ দিনের চালানের ছবি রাখা আছে', 'Invoices of 30 days are kept as pictures', ! Shop::table('purchases')->where('branch_id', Shop::branch())->where('day', '>', Calc::addDays($today, -30))->whereNotIn('id', Shop::table('files')->where('subject', 'purchase')->whereNotNull('subject_id')->select('subject_id'))->exists(), 'buy/invoices'],
        ];

        return array_map(fn (array $x): array => ['key' => $x[0], 'bn' => $x[1], 'en' => $x[2], 'ok' => $x[3], 'to' => $x[4]], $list);
    }

    public static function inspection(string $from, string $to): string
    {
        $papers = Paper::sheet('লাইসেন্স ও কাগজ', 'Papers', [['bn', 'কাগজ', 'Paper'], ['number', 'নম্বর', 'Number'], ['issued_on', 'দেওয়ার তারিখ', 'Issued', 'date'], ['ends_on', 'মেয়াদ', 'Ends', 'date']], self::papers());
        $staff = Paper::sheet('ফার্মাসিস্ট', 'Pharmacists', [['name', 'নাম', 'Name'], ['registration_no', 'নিবন্ধন নম্বর', 'Registration']], Shop::table('staff')->where(['active' => true, 'pharmacist' => true])->get(['name', 'registration_no']));
        $duty = Paper::sheet('ফার্মাসিস্টের উপস্থিতি', 'Pharmacist on duty', [['name', 'নাম', 'Name'], ['from_at', 'শুরু', 'From', 'time'], ['to_at', 'শেষ', 'To', 'time']], Shop::table('duties')->join('staff', 'staff.id', '=', 'duties.staff_id')->where(['duties.branch_id' => Shop::branch(), 'staff.pharmacist' => true])->whereIn('duties.kind', ['work', 'night'])->whereBetween('from_at', [$from, "$to 23:59:59"])->orderBy('from_at')->get(['staff.name', 'from_at', 'to_at']));
        $cold = Paper::sheet('তাপমাত্রার খাতা', 'Temperature log', [['at', 'সময়', 'Time', 'time'], ['place', 'জায়গা', 'Place'], ['degrees', '°C', '°C'], ['decision', 'সিদ্ধান্ত', 'Decision'], ['by', 'কে', 'By']],
            Shop::table('temperatures')->leftJoin('shelves', 'shelves.id', '=', 'temperatures.shelf_id')->leftJoin('staff', 'staff.id', '=', 'temperatures.staff_id')->where('temperatures.branch_id', Shop::branch())->whereBetween('temperatures.at', [$from, "$to 23:59:59"])->orderBy('temperatures.at')->get(['temperatures.at', 'shelves.name as place', 'temperatures.tenths', 'temperatures.outside', 'temperatures.decision', 'staff.name as by'])
                ->map(fn (object $t): array => ['place' => $t->place ?? 'ঘর', 'degrees' => Say::bn(number_format($t->tenths / 10, 1)).($t->outside ? ' (সীমার বাইরে)' : '')] + (array) $t));
        $held = Paper::sheet('মেয়াদোত্তীর্ণ ও আলাদা রাখা ওষুধ', 'Expired and kept apart', [['medicine', 'ওষুধ', 'Medicine'], ['batch_no', 'ব্যাচ', 'Batch'], ['exp', 'মেয়াদ', 'Expiry', 'date'], ['qty', 'পরিমাণ', 'Quantity', 'qty']],
            Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->where('stock.branch_id', Shop::branch())->whereIn('stock.place', ['held', 'claim'])->where('stock.qty', '>', 0)->orderBy('batches.exp')->get(['products.name', 'products.strength', 'batches.batch_no', 'batches.exp', 'stock.qty'])->map(fn (object $b): array => ['medicine' => "$b->name $b->strength"] + (array) $b));
        $gone = [];
        foreach (Shop::table('destructions')->where('branch_id', Shop::branch())->whereBetween('day', [$from, $to])->orderBy('id')->get() as $d) {
            foreach (json_decode($d->lines, true) as $l) {
                $gone[] = ['day' => $d->day, 'medicine' => $l['name'], 'batch' => $l['batch'], 'qty' => $l['qty'], 'method' => $d->method, 'witness' => $d->witness];
            }
        }
        $destroyed = Paper::sheet('ধ্বংসের রেকর্ড', 'Destroyed', [['day', 'তারিখ', 'Date', 'date'], ['medicine', 'ওষুধ', 'Medicine'], ['batch', 'ব্যাচ', 'Batch'], ['qty', 'পরিমাণ', 'Quantity', 'qty'], ['method', 'কীভাবে', 'How'], ['witness', 'সাক্ষী', 'Witness']], $gone);
        $invoices = Paper::sheet('কেনার চালান', 'Purchase invoices', [['invoice_on', 'তারিখ', 'Date', 'date'], ['name', 'সরবরাহকারী', 'Supplier'], ['licence_no', 'লাইসেন্স', 'Licence'], ['invoice_no', 'চালান নম্বর', 'Invoice']], Shop::table('purchases')->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')->where('purchases.branch_id', Shop::branch())->whereBetween('purchases.day', [$from, $to])->orderBy('purchases.id')->get(['invoice_on', 'suppliers.name', 'suppliers.licence_no', 'invoice_no']));

        return Paper::pdf([$papers, $staff, $duty, self::register('antibiotic', $from, $to), self::register('controlled', $from, $to), self::register('rx', $from, $to), $cold, $held, $destroyed, $invoices], 'bn', true);
    }

    // ------------------------------------------------------------------ model pharmacy (F086)

    /** @return array<string, mixed> */
    public static function checklist(string $kind): array
    {
        in_array($kind, ['model_pharmacy', 'model_shop'], true) || throw Fail::missing('checklists');
        $last = Shop::table('checklists')->where('kind', $kind)->orderByDesc('id')->first();
        $answers = $last === null ? [] : json_decode($last->answers, true);
        $seen = collect(self::ready())->pluck('ok', 'key');
        $known = ['licence' => $seen['drug'], 'registration' => $seen['pharmacist'], 'expired' => $seen['expired'], 'temperature' => $seen['temperature'], 'antibiotic' => true, 'computer' => true];

        return ['kind' => $kind, 'source' => self::CHECKS_SOURCE, 'at' => $last->at ?? null, 'items' => array_map(fn (string $key, array $c): array => ['key' => $key, 'bn' => $c[0], 'en' => $c[1], 'need' => $c[2][$kind], 'seen' => $known[$key] ?? null, 'answer' => $answers[$key] ?? null], array_keys(self::CHECKS), self::CHECKS)];
    }

    /** @param array<string, bool> $answers */
    public static function saveChecklist(string $kind, array $answers): void
    {
        in_array($kind, ['model_pharmacy', 'model_shop'], true) || throw Fail::missing('checklists');
        Shop::insert('checklists', ['kind' => $kind, 'answers' => array_map('boolval', array_intersect_key($answers, self::CHECKS)), 'staff_id' => Shop::staff()->id, 'at' => now()]);
    }

    // ------------------------------------------------------------------ adverse reaction (F043)

    /** @param array<string, mixed> $in */
    public static function reaction(array $in): int
    {
        Roles::need('rx.check');
        filled($in['medicine'] ?? null) && filled($in['what'] ?? null) || throw new Fail('EMPTY', 'কোন ওষুধে কী হয়েছে লিখুন।', 'Write the medicine and what happened.');
        $keep = array_map(fn ($v): string => mb_substr((string) $v, 0, 1000), array_intersect_key($in, array_flip(['patient', 'age', 'sex', 'weight', 'medicine', 'batch', 'company', 'dose', 'started', 'stopped', 'other', 'what', 'began', 'serious', 'result', 'history', 'reporter', 'phone'])));

        return Shop::insert('reactions', ['data' => Vault::lock($keep), 'staff_id' => Shop::staff()->id, 'at' => now()]);
    }

    public static function reactionPdf(int $id): string
    {
        $r = Shop::get('reactions', $id);
        $d = Vault::openArray($r->data);
        $names = ['patient' => 'রোগীর নাম বা সংক্ষেপ', 'age' => 'বয়স', 'sex' => 'লিঙ্গ', 'weight' => 'ওজন', 'medicine' => 'সন্দেহজনক ওষুধ', 'batch' => 'ব্যাচ নম্বর', 'company' => 'প্রস্তুতকারক', 'dose' => 'মাত্রা ও ব্যবহারের নিয়ম', 'started' => 'শুরুর তারিখ', 'stopped' => 'বন্ধের তারিখ', 'other' => 'একসঙ্গে চলা অন্য ওষুধ', 'what' => 'প্রতিক্রিয়ার বর্ণনা', 'began' => 'কখন শুরু হয়', 'serious' => 'কতটা গুরুতর', 'result' => 'এখন কী অবস্থা', 'history' => 'আগের রোগ বা অ্যালার্জি', 'reporter' => 'যিনি জানাচ্ছেন', 'phone' => 'যোগাযোগ'];
        $rows = implode('', array_map(fn (string $key, string $name): string => '<tr><td width="34%"><b>'.$name.'</b></td><td>'.nl2br(e($d[$key] ?? '')).'&nbsp;</td></tr>', array_keys($names), $names));

        return Paper::print('<h2>ওষুধের বিরূপ প্রতিক্রিয়ার প্রতিবেদন</h2><p class="note">ঔষধ প্রশাসন অধিদপ্তরের (DGDA) ADRM সেলে পাঠানোর জন্য। গোপনীয়।</p><table>'.$rows.'</table><table class="sign"><tr><td>স্বাক্ষর</td><td>তারিখ '.Say::time($r->at).'</td></tr></table>');
    }
}
