<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Two shops with three months of business, made by the same code that a real shop runs on: every strip was bought, every memo
 * is in the books. All of it is invented. The brands and generic names belong to no real medicine on purpose, so that nobody
 * takes a class, a price or a use from here.
 */
final class Demo
{
    private static int $days = 92;

    public const PIN = '258036';

    /** name, generic, strength, form, company, class, strip, box, MRP of a strip in poisha, sold a day in a busy shop, cold */
    private const GOODS = [
        ['Napitol', 'Paranolin', '500 mg', 'tablet', 0, 'otc', 10, 500, 1200, 42], ['Napitol Extra', 'Paranolin + Kaferin', '500 mg + 65 mg', 'tablet', 0, 'otc', 12, 240, 3000, 26], ['Napitol XR', 'Paranolin', '665 mg', 'tablet', 0, 'otc', 12, 120, 2400, 10], ['Napitol Syrup', 'Paranolin', '120 mg/5 ml', 'syrup', 0, 'otc', 1, 1, 3500, 2], ['Acedol', 'Paranolin', '500 mg', 'tablet', 1, 'otc', 10, 500, 1200, 20], ['Fasdol', 'Paranolin', '500 mg', 'tablet', 2, 'otc', 10, 300, 1200, 9],
        ['Gasverin', 'Omeprasil', '20 mg', 'capsule', 0, 'rx', 10, 100, 6000, 34], ['Seclor', 'Omeprasil', '20 mg', 'capsule', 1, 'rx', 10, 100, 6000, 22], ['Panstor', 'Pantasil', '40 mg', 'tablet', 2, 'rx', 10, 50, 8000, 16], ['Esomor', 'Esomeprasil', '20 mg', 'capsule', 3, 'rx', 10, 100, 7000, 24], ['Rabistor', 'Rabeprasil', '20 mg', 'tablet', 1, 'rx', 10, 50, 7000, 9], ['Antacil Plus', 'Alumagel + Magnagel', '200 mg + 400 mg', 'tablet', 2, 'otc', 10, 250, 2000, 18], ['Antacil Susp', 'Alumagel + Magnagel', '200 ml', 'suspension', 2, 'otc', 1, 1, 9000, 1],
        ['Moxacor', 'Amoxifen', '500 mg', 'capsule', 0, 'antibiotic', 10, 100, 7000, 9], ['Moxacor DS', 'Amoxifen', '250 mg/5 ml', 'suspension', 0, 'antibiotic', 1, 1, 12000, 1], ['Clavomox', 'Amoxifen + Clavunil', '500 mg + 125 mg', 'tablet', 1, 'antibiotic', 6, 18, 24000, 5], ['Azinor', 'Azithrosin', '500 mg', 'tablet', 2, 'antibiotic', 6, 18, 21000, 6], ['Zithrocal', 'Azithrosin', '500 mg', 'tablet', 3, 'antibiotic', 6, 24, 21000, 3], ['Cefinor', 'Cefuroxal', '250 mg', 'tablet', 0, 'antibiotic', 7, 14, 21000, 4], ['Ciproval', 'Ciproflaxin', '500 mg', 'tablet', 1, 'antibiotic', 10, 50, 15000, 4], ['Metrozil', 'Metronidal', '400 mg', 'tablet', 2, 'antibiotic', 10, 200, 1700, 7], ['Doxinor', 'Doxycyrin', '100 mg', 'capsule', 3, 'antibiotic', 10, 100, 2200, 3],
        ['Amlocor', 'Amlodin', '5 mg', 'tablet', 1, 'rx', 14, 140, 7700, 18], ['Amlocor 10', 'Amlodin', '10 mg', 'tablet', 1, 'rx', 14, 56, 12600, 5], ['Losavin', 'Losartal', '50 mg', 'tablet', 2, 'rx', 10, 100, 10000, 20], ['Losavin Plus', 'Losartal + Hydrothiazil', '50 mg + 12.5 mg', 'tablet', 2, 'rx', 10, 50, 10000, 8], ['Bisocor', 'Bisoprolin', '2.5 mg', 'tablet', 0, 'rx', 14, 56, 8400, 10], ['Atorvin', 'Atorvastal', '10 mg', 'tablet', 3, 'rx', 10, 50, 10000, 15], ['Rosuvin', 'Rosuvastal', '10 mg', 'tablet', 1, 'rx', 10, 30, 20000, 7], ['Ecosprol', 'Aspiral', '75 mg', 'tablet', 0, 'rx', 10, 300, 800, 24], ['Clopival', 'Clopidol', '75 mg', 'tablet', 2, 'rx', 10, 50, 12000, 8],
        ['Glumet', 'Metfordin', '500 mg', 'tablet', 0, 'rx', 10, 100, 4000, 30], ['Glumet SR', 'Metfordin', '500 mg', 'tablet', 0, 'rx', 10, 50, 6000, 8], ['Glicomar', 'Gliclazin', '80 mg', 'tablet', 1, 'rx', 10, 100, 8000, 9], ['Linagil', 'Linaglitin', '5 mg', 'tablet', 3, 'rx', 10, 30, 22000, 6], ['Insumix 30/70', 'Insulan mix', '100 IU/ml', 'pen', 4, 'rx', 1, 5, 98000, 0.5, true], ['Insurap', 'Insulan rapid', '100 IU/ml', 'pen', 4, 'rx', 1, 5, 110000, 0.3, true],
        ['Montel', 'Montelukal', '10 mg', 'tablet', 1, 'rx', 10, 30, 17500, 10], ['Fexolor', 'Fexofenal', '120 mg', 'tablet', 0, 'otc', 10, 50, 9000, 14], ['Cetrinor', 'Cetrizal', '10 mg', 'tablet', 2, 'otc', 10, 100, 3000, 12], ['Desloral', 'Desloratal', '5 mg', 'tablet', 3, 'otc', 10, 50, 4000, 6], ['Tuscoral', 'Ambroxal', '15 mg/5 ml', 'syrup', 0, 'otc', 1, 1, 5000, 2], ['Salbulin Inhaler', 'Salbutal', '100 mcg', 'inhaler', 1, 'rx', 1, 1, 25000, 0.4], ['Bexihal', 'Salmetral + Fluticasal', '25 mcg + 250 mcg', 'inhaler', 1, 'rx', 1, 1, 89500, 0.2],
        ['Ketorin', 'Ketorolin', '10 mg', 'tablet', 2, 'rx', 10, 50, 12000, 6], ['Naprosan', 'Naproxal + Esomeprasil', '500 mg + 20 mg', 'tablet', 0, 'rx', 10, 50, 20000, 7], ['Aceclor', 'Aceclofenal', '100 mg', 'tablet', 3, 'rx', 10, 100, 6000, 11], ['Muscorel', 'Tolpersal', '50 mg', 'tablet', 1, 'rx', 10, 50, 6000, 5], ['Clonapin', 'Clonazepin', '0.5 mg', 'tablet', 2, 'controlled', 10, 50, 6000, 4], ['Morfinor', 'Morfinal', '10 mg', 'tablet', 4, 'controlled', 10, 20, 9000, 0.3],
        ['Calcivit D', 'Calcal + Vitamil D3', '500 mg + 200 IU', 'tablet', 0, 'otc', 15, 30, 10500, 14], ['Neurovita', 'Vitamil B1 + B6 + B12', '100 mg + 200 mg + 200 mcg', 'tablet', 1, 'otc', 10, 50, 10000, 12], ['Zinkal', 'Zincal', '20 mg', 'tablet', 2, 'otc', 10, 100, 3000, 8], ['Ferrocap', 'Ferral + Folal', '150 mg + 0.5 mg', 'capsule', 3, 'otc', 10, 100, 4000, 7], ['Vitacee', 'Vitamil C', '250 mg', 'tablet', 0, 'otc', 10, 250, 1900, 15], ['Saline-N', 'Oral salts N', '10.25 g', 'sachet', 5, 'otc', 1, 20, 600, 9],
        ['Dermocort', 'Betamethal', '10 g', 'cream', 1, 'rx', 1, 1, 6000, 0.5], ['Fungidal', 'Clotrimal', '10 g', 'cream', 2, 'otc', 1, 1, 5000, 0.8], ['Bactrocin', 'Mupiral', '10 g', 'ointment', 0, 'antibiotic', 1, 1, 14000, 0.4], ['Opticin', 'Chloramphenal', '5 ml', 'drops', 3, 'antibiotic', 1, 1, 7000, 0.4], ['Nasolin', 'Xylometal', '0.1%', 'spray', 2, 'otc', 1, 1, 9500, 0.6], ['Domperin', 'Domperidal', '10 mg', 'tablet', 0, 'rx', 10, 100, 3500, 14], ['Ondanor', 'Ondansal', '8 mg', 'tablet', 1, 'rx', 10, 50, 12000, 4], ['Lactulin', 'Lactulal', '100 ml', 'solution', 2, 'otc', 1, 1, 15000, 0.5],
    ];

    private const OTHER = [['গরম পানির ব্যাগ', 'device', 1, 1, 35000, 0], ['হাঁটুর সাপোর্ট', 'device', 1, 1, 42000, 0], ['ডায়াবেটিস স্ট্রিপ', 'device', 1, 1, 95000, 0.3], ['সিরিঞ্জ ৩ মিলি', 'surgical', 1, 100, 800, 6], ['সার্জিক্যাল মাস্ক', 'surgical', 1, 50, 500, 12], ['স্যানিটারি প্যাড', 'sanitary', 1, 1, 14000, 1.2], ['থার্মোমিটার', 'device', 1, 1, 18000, 0.1], ['বেবি ফুড ৩৫০ গ্রাম', 'food', 1, 1, 68000, 0.4]];

    private const COMPANIES = ['নমুনা ফার্মাসিউটিক্যালস', 'পদ্মা ল্যাব (নমুনা)', 'মেঘনা হেলথকেয়ার (নমুনা)', 'যমুনা ড্রাগস (নমুনা)', 'সুরমা বায়োটেক (নমুনা)', 'তিস্তা কনজিউমার (নমুনা)'];

    private const PEOPLE = [['রহিমা খাতুন', 'করিম মিয়া'], ['জাহানারা বেগম', 'আবুল হোসেন'], ['সালমা আক্তার', 'মিজানুর রহমান'], ['নাসরিন সুলতানা', 'কামাল উদ্দিন'], ['ফাতেমা বেগম', 'শফিকুল ইসলাম'], ['রোকেয়া বেগম', 'আনোয়ার হোসেন'], ['শিরিন আক্তার', 'জসিম উদ্দিন'], ['মমতাজ বেগম', 'হাবিবুর রহমান'], ['লাইলী বেগম', 'নুরুল আমিন'], ['পারভীন আক্তার', 'আব্দুল মালেক'], ['শাহনাজ পারভীন', 'গোলাম মোস্তফা'], ['রেহানা বেগম', 'সিরাজুল হক']];

    private const DOCTORS = [['ডা. নমুনা আহমেদ', 'A-00001'], ['ডা. নমুনা চৌধুরী', 'A-00002'], ['ডা. নমুনা সরকার', 'A-00003'], ['ডা. নমুনা ইসলাম', 'A-00004']];

    private static ?Command $out = null;

    public static function make(Command $command, int $days): int
    {
        app()->environment('local') || throw new RuntimeException('Demo shops are made only where APP_ENV is local.');
        self::$out = $command;
        DB::table('shops')->whereNotNull('demo')->exists() && throw new RuntimeException('The demo shops are there already. Run migrate:fresh first to begin again.');
        self::medicines();
        self::shop('শাপলা ফার্মেসি', 'Shapla Pharmacy', 'pro', ['শাপলা ফার্মেসি'], 32, 61, $days);
        self::shop('করতোয়া ফার্মেসি', 'Korotoa Pharmacy', 'chain', ['মিরপুর', 'ধানমন্ডি', 'উত্তরা'], 31, 62, $days);
        $command->info('Every member of staff has the PIN '.self::PIN.'. It works only on this computer.');

        return 0;
    }

    /** The shop anybody may try without signing in. It is made anew every night. */
    public static function open(): void
    {
        self::medicines();
        $old = DB::table('shops')->where('demo', 'pro')->where('name_en', 'Open Demo')->pluck('id');
        self::shop('নমুনা ফার্মেসি', 'Open Demo', 'pro', ['নমুনা ফার্মেসি'], 24, 63, 45);
        foreach ($old as $id) {
            Shop::within((int) $id, fn () => Shop::table('logins')->delete());
            DB::table('shops')->where('id', $id)->update(['name_en' => 'Old Demo', 'last_used_at' => null]);
        }
        self::sweep();
    }

    public static function isOpen(object $shop): bool
    {
        return $shop->demo === 'pro' && $shop->name_en === 'Open Demo';
    }

    /**
     * The way into it from the product page. All visitors share one device, so nobody takes the counter from somebody else.
     *
     * @return array{login: string, device: string}|null
     */
    public static function visit(): ?array
    {
        $shop = config('pharmacy.demo_open') ? DB::table('shops')->where(['demo' => 'pro', 'name_en' => 'Open Demo'])->orderByDesc('id')->first() : null;

        return $shop === null ? null : Shop::within((int) $shop->id, function () use ($shop): array {
            $token = hash_hmac('sha256', "demo:$shop->id", (string) config('app.key'));
            $device = Shop::table('devices')->where('token', hash('sha256', $token))->first();
            if ($device === null) {
                $made = Door::pair((int) Shop::table('branches')->value('id'), (int) Shop::table('counters')->value('id'), 'নমুনা');
                Shop::table('devices')->where('id', $made['device']->id)->update(['token' => hash('sha256', $token)]);
                $device = $made['device'];
            }

            return ['login' => Door::login(Shop::table('staff')->whereJsonContains('roles', 'owner')->first(), $device), 'device' => $token];
        });
    }

    /** Nobody's data: last night's open demo goes away for good. */
    private static function sweep(): void
    {
        $ids = DB::table('shops')->where(['demo' => 'pro', 'name_en' => 'Old Demo'])->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (DB::getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
                if (! in_array($table, \App\Support\Tenant::GLOBAL, true)) {
                    DB::table($table)->whereIn('shop_id', $ids)->delete();
                }
            }
            DB::table('shops')->whereIn('id', $ids)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private static function medicines(): void
    {
        if (DB::table('medicines')->where('source', 'demo')->exists()) {
            return;
        }
        foreach (self::COMPANIES as $name) {
            DB::table('companies')->insertOrIgnore(['name' => $name]);
        }
        $companies = DB::table('companies')->pluck('id', 'name');
        foreach (self::GOODS as $n => $g) {
            [$name, $generic, $strength, $form, $company, $class, $strip, $box] = $g;
            $names = explode(' + ', $generic);
            $strengths = explode(' + ', $strength);
            $clean = Catalog::clean(['name' => $name, 'generic' => $generic, 'ingredients' => array_map(fn (string $one, int $i): array => ['name' => $one, 'strength' => $strengths[$i] ?? $strength], $names, array_keys($names)), 'strength' => $strength, 'form' => $form, 'schedule' => $class, 'cold' => $g[10] ?? false, 'strip_size' => $strip, 'box_size' => $box]);
            $id = DB::table('medicines')->insertGetId(['brand' => $clean['name']] + array_diff_key($clean, ['name' => 1, 'name_bn' => 1, 'company' => 1, 'ingredients' => 1]) + ['ingredients' => json_encode($clean['ingredients'], JSON_UNESCAPED_UNICODE), 'company_id' => $companies[self::COMPANIES[$company]], 'source' => 'demo', 'storage' => ($g[10] ?? false) ? '2 to 8 °C' : null, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('medicine_codes')->insertOrIgnore(['medicine_id' => $id, 'code' => '299'.str_pad((string) $n, 9, '0', STR_PAD_LEFT).self::check('299'.str_pad((string) $n, 9, '0', STR_PAD_LEFT))]);
        }
        DB::table('lookalikes')->insertOrIgnore([['a' => 'Amlocor', 'b' => 'Bisocor', 'kind' => 'look', 'source' => 'demo'], ['a' => 'Losavin', 'b' => 'Rosuvin', 'kind' => 'sound', 'source' => 'demo']]);
    }

    /** The last figure of an EAN-13 code. 299 at the start is for use inside a shop. */
    private static function check(string $twelve): int
    {
        $sum = 0;
        foreach (str_split($twelve) as $i => $d) {
            $sum += (int) $d * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }

    /** @param list<string> $branches */
    private static function shop(string $name, string $en, string $plan, array $branches, int $aDay, int $seed, int $days = 92): void
    {
        self::$days = $days;
        mt_srand($seed);
        $real = Carbon::now();
        $today = Calc::day($real->timestamp);
        $first = Calc::addDays($today, -$days);
        self::clock($first, 9, 0);
        try {
            $id = Door::makeShop($name, null, 'সাবিনা ইয়াসমিন', ['demo' => $plan, 'identity' => ['address' => 'নমুনা সড়ক, ঢাকা', 'phone' => '01700000000', 'licence' => 'DL-NAMUNA-0001', 'pharmacist' => 'তানভীর হাসান', 'registration' => 'নমুনা-১২৩'], 'settings' => ['refill_before' => 3, 'bonus_bp' => 50]]);
            DB::table('shops')->where('id', $id)->update(['name_en' => $en]);
            Shop::within($id, fn () => (new self)->run($branches, $aDay, $first, $today, $real));
        } finally {
            Carbon::setTestNow();
        }
    }

    // ------------------------------------------------------------------ one shop

    /** @var array<string, object> */
    private array $staff = [];

    /** @var array<int, object> devices by branch */
    private array $devices = [];

    /** @var array<int, float> product => sold a day */
    private array $speed = [];

    /** @var array<int, object> */
    private array $products = [];

    /** @var list<array{id: int, patient: int, product: int, dose: int}> */
    private array $regular = [];

    /** @var list<int> */
    private array $suppliers = [];

    private int $safe = 0;

    /** @var array<int, int> product => running total of how often it is asked for */
    private array $odds = [];

    /** @param list<string> $branches */
    private function run(array $branches, int $aDay, string $first, string $today, Carbon $real): void
    {
        $chain = count($branches) > 1;
        $ids = $this->build($branches, $chain, $aDay);
        for ($day = $first; $day < $today; $day = Calc::addDays($day, 1)) {
            foreach ($ids as $n => $branch) {
                $this->day($day, $branch, $n, $aDay, $chain);
            }
            $this->office($day, $ids, $chain);
        }
        foreach ($ids as $n => $branch) {
            $this->today($today, $branch, $n, $aDay, $real);
        }
        $this->loose($ids, $chain);
        Carbon::setTestNow($real);
        $this->as('owner', $ids[0]);
        foreach (['seller', 'pharmacist', 'manager', 'cashier', 'store', 'accountant', 'rider'] as $role) {
            isset($this->staff[$role]) && Door::setPin((int) $this->staff[$role]->id, self::PIN);
        }
        Door::setPin((int) $this->staff['owner']->id, self::PIN);
        Shop::table('duties')->whereNull('to_at')->where('from_at', '<', now()->subDay())->delete();
        Nightly::shop();
        ($wrong = Nightly::differences()) === [] || throw new RuntimeException('The demo books do not agree: '.json_encode($wrong));
        self::$out?->info(Shop::row()->name.': '.Shop::table('bills')->count().' bills, '.Shop::table('batches')->count().' batches.');
    }

    private static function clock(string $day, int $hour, int $minute): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(strtotime("$day 00:00:00 UTC") - Calc::DHAKA + $hour * 3600 + $minute * 60 + mt_rand(0, 59)));
    }

    private function as(string $role, int $branch): void
    {
        Shop::enter(DB::table('shops')->find(Shop::id()), $this->staff[$role] ?? $this->staff['owner'], $this->devices[$branch], $branch);
    }

    /** @param list<string> $branches @return list<int> */
    private function build(array $branches, bool $chain, int $aDay): array
    {
        $this->staff['owner'] = Shop::table('staff')->first();
        $ids = [(int) Shop::table('branches')->value('id')];
        Shop::table('branches')->where('id', $ids[0])->update(['name' => $branches[0]]);
        foreach (array_slice($branches, 1) as $name) {
            $ids[] = $id = Door::makeBranch($name);
            Door::makeCounter($id, '১');
        }
        foreach ($ids as $branch) {
            Shop::enter(Shop::row(), $this->staff['owner'], null, $branch);
            $this->devices[$branch] = Door::pair($branch, (int) Shop::table('counters')->where('branch_id', $branch)->value('id'), 'কাউন্টারের কম্পিউটার')['device'];
        }
        $this->as('owner', $ids[0]);
        $people = ['pharmacist' => ['তানভীর হাসান', 1400000], 'seller' => ['রাসেল মাহমুদ', 900000]] + ($chain ? ['manager' => ['ফারহানা হক', 1600000], 'cashier' => ['শামীম রেজা', 900000], 'store' => ['দেলোয়ার হোসেন', 900000], 'accountant' => ['মৌসুমী দাস', 1200000], 'rider' => ['সোহাগ আলী', 600000]] : ['rider' => ['সোহাগ আলী', 600000]]);
        foreach ($people as $role => [$name, $salary]) {
            $id = Shop::insert('staff', ['name' => $name, 'roles' => [$role], 'pharmacist' => $role === 'pharmacist', 'registration_no' => $role === 'pharmacist' ? 'নমুনা-১২৩' : null, 'salary' => $salary, 'joined_on' => '2025-01-01', 'created_at' => now(), 'updated_at' => now()]);
            $this->staff[$role] = Shop::get('staff', $id);
        }
        $this->safe = (int) Shop::table('money_accounts')->where(['kind' => 'cash', 'branch_id' => $ids[0]])->value('id');
        $bank = (int) Shop::table('money_accounts')->where('kind', 'bank')->value('id');
        Money::owner('capital', 60000000, $bank, 'শুরুর মূলধন');
        foreach ($ids as $branch) {
            Money::owner('capital', 5000000, (int) Shop::table('money_accounts')->where(['kind' => 'cash', 'branch_id' => $branch])->value('id'), 'শুরুর নগদ');
        }
        foreach (self::COMPANIES as $n => $name) {
            $this->suppliers[$n] = Shop::insert('suppliers', ['name' => $name, 'rep_name' => ['মাসুদ', 'রিপন', 'তুহিন', 'জুয়েল', 'সজীব', 'আরিফ'][$n], 'phone' => '0170000001'.$n, 'visit_days' => [$n % 7, ($n + 3) % 7], 'credit_days' => [30, 30, 21, 15, 0, 7][$n], 'return_before_days' => 90, 'return_bp' => [7000, 8000, 10000, 5000, 0, 10000][$n], 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->goods($ids, $aDay);
        $this->people();
        foreach ([['drug', 'DL-NAMUNA-0001', 61], ['trade', 'TL-NAMUNA-77', 190], ['pharmacist', 'নমুনা-১২৩', 300]] as [$kind, $number, $left]) {
            Compliance::savePaper(['kind' => $kind, 'number' => $number, 'issued_on' => Calc::addDays(Shop::today(), self::$days + $left - 730), 'ends_on' => Calc::addDays(Shop::today(), self::$days + $left)]);
        }
        Shop::insert('regular_expenses', ['category' => 'rent', 'amount' => 800000, 'day_of_month' => 5, 'note' => 'দোকান ভাড়া']);

        return $ids;
    }

    /** @param list<int> $ids */
    private function goods(array $ids, int $aDay): void
    {
        $medicines = DB::table('medicines')->where('source', 'demo')->pluck('id', 'brand');
        foreach (self::GOODS as $g) {
            $p = Catalog::ensure((int) $medicines[$g[0]]);
            Shop::table('products')->where('id', $p->id)->update(['mrp' => $g[8], 'ved' => $g[9] >= 15 || ($g[10] ?? false) ? 'V' : ($g[9] >= 5 ? 'E' : 'D')]);
            $this->products[$p->id] = Shop::get('products', $p->id);
            $this->speed[$p->id] = (float) $g[9];
        }
        foreach (self::OTHER as [$name, $kind, $strip, $box, $mrp, $speed]) {
            $id = Shop::insert('products', array_merge(Catalog::clean(['name' => $name, 'kind' => $kind, 'form' => 'other', 'company' => self::COMPANIES[5], 'schedule' => 'otc', 'strip_size' => $strip, 'box_size' => $box]), ['mrp' => $mrp, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
            $this->products[$id] = Shop::get('products', $id);
            $this->speed[$id] = $speed;
        }
        // People ask for a strip at a time, so what sells fast is asked for more often, but not in proportion to pieces.
        $run = 0;
        foreach ($this->speed as $id => $s) {
            $this->odds[$id] = $run += (int) round(sqrt($s) * 100);
        }
        foreach ($this->speed as $id => $s) {
            $strip = (int) $this->products[$id]->strip_size;
            $this->speed[$id] = $aDay * 2.5 * sqrt($s) * 100 / $run * ($strip === 1 ? 1 : 2.5 * $strip);
        }
        $service = Shop::insert('products', array_merge(Catalog::clean(['name' => 'রক্তচাপ মাপা', 'kind' => 'service', 'form' => 'other', 'schedule' => 'otc']), ['mrp' => 3000, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
        $this->products[$service] = Shop::get('products', $service);
        foreach ($ids as $n => $branch) {
            $this->as('owner', $branch);
            $shelves = [];
            foreach (['ক', 'খ', 'গ', 'ঘ'] as $r => $rack) {
                foreach ([1, 2, 3, 4] as $s) {
                    $shelves[] = Shop::insert('shelves', ['branch_id' => $branch, 'kind' => 'shelf', 'name' => "র‍্যাক $rack, তাক ".Say::bn($s), 'x' => $r * 3, 'y' => $s - 1, 'w' => 3, 'h' => 1]);
                }
            }
            $fridge = Shop::insert('shelves', ['branch_id' => $branch, 'kind' => 'fridge', 'name' => 'ফ্রিজ', 'x' => 12, 'y' => 0, 'w' => 2, 'h' => 3]);
            $locked = Shop::insert('shelves', ['branch_id' => $branch, 'kind' => 'drawer', 'name' => 'তালা দেওয়া ড্রয়ার', 'x' => 12, 'y' => 3, 'w' => 2, 'h' => 1]);
            $i = 0;
            foreach ($this->products as $p) {
                if ($p->kind === 'service') {
                    continue;
                }
                Shop::insert('product_shelves', ['product_id' => $p->id, 'shelf_id' => $p->cold ? $fridge : ($p->schedule === 'controlled' ? $locked : $shelves[intdiv($i++, 5) % 16])]);
                if (mt_rand(1, 5) === 1 && $p->kind === 'allopathic') {
                    // A slow strip or two that expired on the way, or is about to.
                    Opening::batch($p, ['batch_no' => $this->batchNo(), 'exp' => $this->monthEnd(Calc::addDays(Shop::today(), self::$days + mt_rand(-40, 20))), 'mrp' => intdiv((int) $p->mrp * 95, 100), 'pack' => $p->strip_size, 'cost' => intdiv((int) $p->mrp * 80, 100), 'qty' => mt_rand(4, 9) * $p->strip_size]);
                }
                // What stood in the shop on the first day. Some of it is close to its end by now, as in any shop.
                $strips = max(2, (int) ceil($this->speed[$p->id] * 20 / $p->strip_size));
                $left = [self::$days + 12, self::$days + 26, self::$days + 55, self::$days + 80, self::$days + 130, self::$days + 220, self::$days + 400][mt_rand(0, 6)];
                Opening::batch($p, ['batch_no' => $this->batchNo(), 'exp' => in_array($p->kind, ['allopathic', 'food', 'device', 'surgical'], true) ? $this->monthEnd(Calc::addDays(Shop::today(), $left)) : null, 'mrp' => (int) $p->mrp, 'pack' => $p->strip_size, 'cost' => intdiv((int) $p->mrp * 86, 100), 'qty' => $strips * $p->strip_size]);
            }
        }
        $this->as('owner', $ids[0]);
    }

    private function batchNo(): string
    {
        return chr(mt_rand(65, 90)).chr(mt_rand(65, 90)).mt_rand(1000, 9999);
    }

    private function monthEnd(string $day): string
    {
        return date('Y-m-t', (int) strtotime($day));
    }

    private function people(): void
    {
        $members = Shop::insert('groups', ['name' => 'নিয়মিত ক্রেতা', 'kind' => 'member', 'discount_bp' => 300]);
        $long = array_values(array_filter($this->products, fn (object $p): bool => in_array($p->name, ['Amlocor', 'Losavin', 'Glumet', 'Atorvin', 'Ecosprol', 'Bisocor'], true)));
        foreach (self::PEOPLE as $n => [$who, $other]) {
            $c = People::customer(['name' => $who, 'phone' => '0171000'.str_pad((string) (1000 + $n), 4, '0'), 'address' => 'নমুনা পাড়া, বাড়ি '.Say::bn($n + 1), 'credit_limit' => 300000]);
            $n < 5 && Shop::table('customers')->where('id', $c->id)->update(['group_id' => $members]);
            $health = $n % 3 === 0 ? ['conditions' => ['ডায়াবেটিস'], 'allergies' => []] : ($n === 4 ? ['allergies' => ['Amoxifen'], 'conditions' => []] : ['conditions' => ['উচ্চ রক্তচাপ'], 'allergies' => []]);
            $patient = 0;
            foreach ([$who, $other] as $k => $name) {
                $id = Shop::insert('patients', ['customer_id' => $c->id, 'name' => \App\Support\Vault::lock($name), 'born' => (1950 + mt_rand(0, 40)).'-0'.mt_rand(1, 9).'-15', 'sex' => $k === 0 ? 'f' : 'm', 'health' => \App\Support\Vault::lock($health), 'consent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $patient = $patient ?: $id;
            }
            if ($n < 9) {
                $this->regular[] = ['id' => (int) $c->id, 'patient' => $patient, 'product' => (int) $long[$n % count($long)]->id, 'dose' => $n % 4 === 0 ? 2 : 1];
            }
        }
        $clinic = Shop::insert('groups', ['name' => 'ক্লিনিক', 'kind' => 'wholesale', 'discount_bp' => 500]);
        $c = People::customer(['name' => 'নমুনা ক্লিনিক', 'phone' => '01720000001', 'address' => 'নমুনা সড়ক', 'credit_limit' => 10000000]);
        Shop::table('customers')->where('id', $c->id)->update(['group_id' => $clinic, 'kind' => 'institution']);
    }

    // ------------------------------------------------------------------ a day

    private function day(string $day, int $branch, int $n, int $aDay, bool $chain): void
    {
        self::clock($day, 8, 40);
        $this->as('pharmacist', $branch);
        $n === 0 && Compliance::clock(true);
        $this->as('seller', $branch);
        Shifts::open(200000);
        $weekday = (int) date('w', (int) strtotime($day));
        $bills = (int) round($aDay * ($weekday === 5 ? 0.6 : 1) * mt_rand(80, 125) / 100);
        $step = intdiv(13 * 60, max(1, $bills));
        for ($i = 0; $i < $bills; $i++) {
            $minute = 9 * 60 + $i * $step + mt_rand(0, max(1, $step - 1));
            self::clock($day, intdiv($minute, 60), $minute % 60);
            $this->bill($branch, $n);
        }
        if (mt_rand(1, 4) === 1) {
            Money::spend(['category' => 'snacks', 'amount' => mt_rand(8, 25) * 1000, 'note' => 'চা-নাস্তা']);
        }
        self::clock($day, 22, 20);
        foreach ([9, 20] as $hour) {
            Care::temperature((int) Shop::table('shelves')->where(['branch_id' => $branch, 'kind' => 'fridge'])->value('id'), $hour === 9 ? mt_rand(34, 58) : mt_rand(38, 68));
        }
        $this->close($branch);
        $this->as('pharmacist', $branch);
        $n === 0 && Compliance::clock(false);
    }

    private function close(int $branch): void
    {
        $this->as('seller', $branch);
        $shift = Shifts::current();
        $should = Shifts::expected($shift)['expected'];
        $off = mt_rand(1, 14) === 1 ? -mt_rand(1, 6) * 1000 : 0;
        Shifts::close((int) $shift->id, $should + $off, [], $off === 0 ? null : 'খুচরা দিতে গিয়ে কম');
    }

    private function bill(int $branch, int $n): void
    {
        $roll = mt_rand(1, 100);
        // Each family with a regular medicine comes when it runs out.
        if ($n === 0 && $roll <= 12) {
            foreach ($this->regular as $r) {
                $last = Shop::table('refills')->where(['customer_id' => $r['id'], 'active' => true])->max('last');
                if ($last === null || $last <= Calc::addDays(Shop::today(), mt_rand(0, 2))) {
                    $this->sell([['product_id' => $r['product'], 'qty' => 30 * $r['dose'], 'dose' => ['code' => $r['dose'] === 2 ? '101' : '001', 'per_day' => $r['dose'], 'days' => 30, 'meal' => 'after', 'regular' => true]]], $branch, ['customer' => ['id' => $r['id']], 'patient_id' => $r['patient']], $roll <= 4 ? 'due' : 'cash');

                    return;
                }
            }
        }
        $lines = [];
        foreach (range(1, [1, 1, 2, 2, 2, 3, 3, 4, 5][mt_rand(0, 8)]) as $k) {
            $p = $this->pick();
            if (isset($lines[$p->id]) || $this->sameGeneric($lines, $p)) {
                continue;
            }
            $qty = $p->strip_size === 1 ? 1 : ($p->schedule === 'antibiotic' ? $p->strip_size * mt_rand(1, 2) : [5, 10, $p->strip_size, 2 * $p->strip_size, 2 * $p->strip_size, 3 * $p->strip_size, 3 * $p->strip_size, 5 * $p->strip_size, 6 * $p->strip_size][mt_rand(0, 8)]);
            $lines[$p->id] = ['product_id' => $p->id, 'qty' => $qty] + (mt_rand(1, 3) === 1 && $p->kind === 'allopathic' ? ['dose' => ['code' => '101', 'per_day' => 2, 'days' => max(1, intdiv($qty, 2)), 'meal' => 'after']] : []);
        }
        $more = $roll > 90 ? ['discount_bp' => [200, 300, 500][mt_rand(0, 2)]] : [];
        $method = $roll > 78 ? 'bkash' : ($roll > 72 ? 'nagad' : ($roll > 68 ? 'card' : 'cash'));
        if ($roll > 65 && $roll <= 68) {
            [$method, $more] = ['due', ['customer' => ['id' => $this->regular[mt_rand(0, count($this->regular) - 1)]['id']]]];
        }
        $bill = $this->sell(array_values($lines), $branch, $more, $method);
        if ($bill === null) {
            return;
        }
        if (mt_rand(1, 60) === 1) {
            $this->as('owner', $branch);
            try {
                Bills::back(['bill_id' => $bill['id'], 'kind' => 'void', 'reason' => 'ভুল ওষুধ তোলা হয়েছিল', 'method' => 'cash', 'never_left' => true]);
            } catch (Fail) {
                // Not every bill can go back in cash.
            }
        } elseif (mt_rand(1, 45) === 1) {
            $line = $bill['lines'][0];
            $this->as('owner', $branch);
            try {
                Bills::back(['bill_id' => $bill['id'], 'kind' => 'back', 'reason' => 'ক্রেতা বদলে নিয়েছেন', 'method' => 'cash', 'lines' => [['line_id' => $line['id'], 'qty' => (int) $line['qty']]]]);
            } catch (Fail) {
            }
        }
        $this->as('seller', $branch);
    }

    private function pick(): object
    {
        $at = mt_rand(1, end($this->odds));
        foreach ($this->odds as $id => $to) {
            if ($at <= $to) {
                return $this->products[$id];
            }
        }
        throw new RuntimeException('Nothing to sell.');
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function sameGeneric(array $lines, object $p): bool
    {
        $names = array_column(json_decode($p->ingredients ?? '[]', true) ?: [], 'name');
        foreach (array_keys($lines) as $id) {
            if (array_intersect($names, array_column(json_decode($this->products[$id]->ingredients ?? '[]', true) ?: [], 'name')) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function sell(array $lines, int $branch, array $more, string $method): ?array
    {
        $needs = array_values(array_filter($lines, fn (array $l): bool => Catalog::needsRx($this->products[$l['product_id']])));
        [$doctor, $bmdc] = self::DOCTORS[mt_rand(0, 3)];
        $who = self::PEOPLE[mt_rand(0, 11)][mt_rand(0, 1)];
        $in = $more + ['uuid' => (string) Str::uuid(), 'lines' => $lines, 'flags' => ['cold_pack' => true]];
        $needs === [] || $in['rx'] = ['doctor' => $doctor, 'bmdc' => $bmdc, 'date' => Shop::today(), 'patient' => $who, 'lines' => array_map(fn (array $l): array => ['product_id' => $l['product_id'], 'qty' => $l['qty']], $needs)];
        $this->as($needs !== [] && array_filter($needs, fn (array $l): bool => $this->products[$l['product_id']]->schedule === 'controlled') !== [] ? 'pharmacist' : 'seller', $branch);
        // The first try tells the price, as the screen of the counter does.
        foreach ([1, 2] as $try) {
            try {
                return Selling::sell($in + ['total' => $in['_total'] ?? 0, 'payments' => isset($in['_total']) ? [['method' => $method, 'amount' => $in['_total']] + (in_array($method, ['bkash', 'nagad', 'rocket'], true) ? ['trx_id' => strtoupper(Str::random(10))] : [])] : []]);
            } catch (Fail $e) {
                if ($e->why === 'PRICE_CHANGED' && $try === 1) {
                    $in['_total'] = (int) $e->data['total'];

                    continue;
                }
                if ($e->why === 'NOT_ENOUGH') {
                    Wants::add(['product_id' => $e->data['product_id'], 'qty' => (int) $e->data['asked']]);
                }

                return null;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ what happens beside the counter

    /** @param list<int> $ids */
    private function office(string $day, array $ids, bool $chain): void
    {
        self::clock($day, 22, 40);
        $weekday = (int) date('w', (int) strtotime($day));
        foreach ($ids as $branch) {
            $this->as('owner', $branch);
            Care::holdExpired();
            if ($weekday === 0 || $weekday === 3) {
                $this->restock($branch);
            }
            $safe = (int) Shop::table('money_accounts')->where(['kind' => 'cash', 'branch_id' => $branch])->value('id');
            $drawer = Shop::get('money_accounts', Shop::table('money_accounts')->where(['kind' => 'drawer', 'branch_id' => $branch])->value('id'));
            // The day's cash goes to the safe, and on Thursday to the bank.
            $drawer->balance > 200000 && Money::move((int) $drawer->id, $safe, (int) $drawer->balance - 200000);
            $have = (int) Shop::get('money_accounts', $safe)->balance;
            $weekday === 4 && $have > 3000000 && Money::move($safe, (int) Shop::table('money_accounts')->where('kind', 'bank')->value('id'), intdiv($have - 2000000, 100000) * 100000);
            $now = Money::day($day);
            Money::closeDay($day, array_map(fn (array $p): array => ['id' => $p['id'], 'counted' => $p['end']], array_values(array_filter($now['places'], fn (array $p): bool => in_array($p['kind'], ['cash', 'drawer'], true)))));
        }
        $this->as('owner', $ids[0]);
        $bank = (int) Shop::table('money_accounts')->where('kind', 'bank')->value('id');
        if ($weekday === 4) {
            foreach (Buying::debts() as $d) {
                $d['due_on'] !== null && $d['due_on'] <= Calc::addDays($day, 3) && $d['left'] > 0 && (int) Shop::get('money_accounts', $bank)->balance > $d['left'] && Buying::pay(['supplier_id' => $d['supplier_id'], 'amount' => $d['left'], 'money_account_id' => $bank]);
            }
        }
        $date = (int) substr($day, 8);
        if ($date === 5) {
            foreach ($ids as $n => $branch) {
                $this->as('owner', $branch);
                Money::spend(['category' => 'rent', 'amount' => 800000, 'money_account_id' => $bank, 'note' => 'দোকান ভাড়া'] + ($n === 0 ? ['regular_id' => Shop::table('regular_expenses')->value('id')] : []));
                Money::spend(['category' => 'electricity', 'amount' => mt_rand(18, 29) * 10000, 'money_account_id' => $bank, 'note' => 'বিদ্যুৎ বিল']);
            }
            $this->as('owner', $ids[0]);
        }
        if ($date === 2) {
            foreach (Money::wages($month = substr(Calc::addDays($day, -5), 0, 7)) as $i => $w) {
                $this->as('owner', $ids[$i % count($ids)]);
                $w['salary'] > 0 && $w['paid'] === null && Money::payWage(['staff_id' => $w['id'], 'month' => $month, 'bonus' => $w['bonus'], 'money_account_id' => $bank]);
            }
        }
        $this->as('owner', $ids[0]);
        if ($date === 10) {
            Money::lock(substr(Calc::addDays($day, -12), 0, 7), true);
        }
        if ($weekday === 1) {
            foreach (Shop::table('customers')->where('balance', '>', 60000)->orderBy('id')->limit(3)->get() as $c) {
                if ($c->kind === 'person' && mt_rand(1, 3) > 1) {
                    self::clock($day, 22, 50);
                    Dues::take(['customer_id' => $c->id, 'amount' => min((int) $c->balance, mt_rand(3, 9) * 10000), 'method' => 'cash']);
                }
            }
        }
        if (in_array($date, [12, 27], true)) {
            $clinic = Shop::table('customers')->where('kind', 'institution')->first();
            $lines = [];
            foreach (['Napitol', 'Saline-N', 'সিরিঞ্জ ৩ মিলি'] as $name) {
                $p = collect($this->products)->firstWhere('name', $name);
                $lines[] = ['product_id' => $p->id, 'qty' => $p->strip_size === 1 ? 20 : 10 * $p->strip_size];
            }
            $this->sell($lines, $ids[0], ['kind' => 'wholesale', 'customer' => ['id' => $clinic->id]], 'due');
        }
    }

    /** Buys what will run out, as the buying page advises. */
    private function restock(int $branch): void
    {
        $have = Shop::table('stock')->where(['branch_id' => $branch, 'place' => 'shelf'])->groupBy('product_id')->selectRaw('product_id, sum(qty) as q')->pluck('q', 'product_id');
        $bySupplier = [];
        foreach ($this->products as $id => $p) {
            $speed = $this->speed[$id] ?? 0;
            // Now and then the company does not have it, so that some shelf stands empty.
            if ($p->kind === 'service' || (float) ($have[$id] ?? 0) > $speed * 8 || mt_rand(1, 100) <= 14) {
                continue;
            }
            $bySupplier[array_search($p->company, self::COMPANIES, true)][] = $p;
        }
        foreach ($bySupplier as $n => $list) {
            $lines = [];
            foreach ($list as $p) {
                $packs = max(1, (int) ceil($this->speed[$p->id] * 24 / $p->box_size));
                $box = intdiv((int) $p->mrp * $p->box_size, $p->strip_size);
                $rise = $p->name === 'Panstor' && Shop::today() > Calc::addDays(Calc::day(time()), -30) ? 112 : 100;
                $lines[] = ['product_id' => $p->id, 'batch_no' => $this->batchNo(), 'exp' => in_array($p->kind, ['allopathic', 'food', 'device', 'surgical'], true) ? $this->monthEnd(Calc::addDays(Shop::today(), mt_rand(300, 800))) : null, 'packs' => $packs, 'free' => $packs >= 10 && $n === 0 ? intdiv($packs, 10) : 0, 'price' => intdiv($box * $rise * [86, 87, 85, 88, 90, 82][$n], 10000), 'mrp' => intdiv((int) $p->mrp * $rise, 100), 'mrp_pack' => $p->strip_size];
            }
            Buying::take(['supplier_id' => $this->suppliers[$n], 'invoice_no' => 'N'.mt_rand(10000, 99999), 'invoice_on' => Shop::day(), 'lines' => $lines, 'seen' => ['SHORT_EXPIRY', 'ABOVE_MRP', 'DEARER', 'NEW_MRP', 'TOO_MUCH', 'SAME_INVOICE']]);
        }
    }

    /** This morning, up to now. The shift stays open. */
    private function today(string $today, int $branch, int $n, int $aDay, Carbon $real): void
    {
        $minutes = intdiv($real->timestamp + Calc::DHAKA, 60) % 1440;
        // Early in the morning there is nothing to show of today, so the shop opens three hours ago and has a few bills already.
        $from = min(9 * 60, max(0, $minutes - 180));
        self::clock($today, intdiv($from, 60), $from % 60);
        $this->as('pharmacist', $branch);
        $n === 0 && Compliance::clock(true);
        $this->as('seller', $branch);
        Shifts::open(200000);
        $bills = max(6, (int) round($aDay * min(1, max(0, $minutes - 540) / 780)));
        for ($i = 0; $i < $bills; $i++) {
            $m = $from + intdiv(($minutes - $from) * $i, $bills);
            self::clock($today, intdiv($m, 60), $m % 60);
            $this->bill($branch, $n);
        }
        Carbon::setTestNow($real);
        $this->as('seller', $branch);
        Care::temperature((int) Shop::table('shelves')->where(['branch_id' => $branch, 'kind' => 'fridge'])->value('id'), 46);
    }

    /** Things that wait for somebody, so that no page of the demo stands empty. @param list<int> $ids */
    private function loose(array $ids, bool $chain): void
    {
        $main = $ids[0];
        $find = fn (string $name): object => collect($this->products)->firstWhere('name', $name);
        $this->as('pharmacist', $main);
        foreach ([['received', 'রহিমা খাতুন', [['Glumet', 60], ['Amlocor', 28]]], ['matched', 'আবুল হোসেন', [['Azinor', 6]]], ['ready', 'সালমা আক্তার', [['Clavomox', 14], ['Gasverin', 14]]], ['asked', 'কামাল উদ্দিন', [['Clonapin', 30]]]] as [$to, $who, $lines]) {
            $id = Rx::make(['doctor' => self::DOCTORS[0][0], 'bmdc' => self::DOCTORS[0][1], 'date' => Shop::today(), 'patient' => $who, 'lines' => array_map(fn (array $l): array => ['product_id' => $find($l[0])->id, 'qty' => $l[1], 'dose' => '101'], $lines)]);
            foreach (['received' => [], 'matched' => ['matched'], 'ready' => ['matched', 'checked', 'ready'], 'asked' => ['asked']][$to] as $step) {
                Rx::step($id, $step, $step === 'asked' ? 'মাত্রা স্পষ্ট নয়, চিকিৎসককে ফোন করা হয়েছে' : null);
            }
        }
        $id = Rx::make(['doctor' => self::DOCTORS[1][0], 'date' => Shop::today(), 'patient' => 'নুরুল আমিন', 'lines' => [['written' => 'Tab. Losa… 50', 'qty' => 30], ['written' => 'Cap. Seclor 20', 'qty' => 14]]]);
        Compliance::reaction(['patient' => 'স. আ.', 'age' => '৩৪', 'medicine' => 'Moxacor 500 mg', 'batch' => 'NM2041', 'what' => 'নমুনা প্রতিবেদন: খাওয়ার পর গায়ে দানা', 'reporter' => 'তানভীর হাসান']);

        $this->as('owner', $main);
        // Goods that go back to a company, in three stages.
        $rows = Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where('stock.branch_id', $main)->where('stock.qty', '>', 0)->whereIn('stock.place', ['held', 'shelf'])->whereNotNull('batches.exp')->where('batches.exp', '<', Calc::addDays(Shop::today(), 75))->orderBy('batches.exp')->limit(9)->get(['stock.batch_id', 'stock.qty', 'stock.place']);
        foreach ($rows->chunk(3)->values() as $i => $part) {
            foreach (Claims::make(['supplier_id' => $this->suppliers[$i], 'lines' => $part->map(fn (object $b): array => ['batch_id' => $b->batch_id, 'qty' => (int) $b->qty, 'place' => $b->place])->values()->all()]) as $claim) {
                $i > 0 && Claims::step($claim, 'sent');
                $i > 1 && Claims::step($claim, 'taken', ['taken_by' => 'রিপন']);
            }
        }
        foreach ($ids as $n => $branch) {
            // Slow medicine that will not all be sold in time, a little in each month of the year.
            $this->as('owner', $branch);
            $slow = array_values(array_filter($this->products, fn (object $p): bool => $p->kind === 'allopathic' && $p->schedule !== 'controlled' && ! $p->cold && $p->strip_size > 1));
            shuffle($slow);
            foreach (array_slice($slow, 0, $n === 0 ? 26 : 9) as $i => $p) {
                Opening::batch($p, ['batch_no' => $this->batchNo(), 'exp' => $this->monthEnd(date('Y-m-01', (int) strtotime(date('Y-m-01', (int) strtotime(Shop::today())).' +'.($i < 2 ? -1 : ($i < 5 ? 0 : ($i < 8 ? 1 : $i % 11 + 1))).' months'))), 'mrp' => (int) $p->mrp, 'pack' => $p->strip_size, 'cost' => intdiv((int) $p->mrp * 86, 100), 'qty' => mt_rand(3, 24) * $p->strip_size]);
            }
        }
        $this->as('owner', $main);
        Wants::add(['name' => 'Levocarnil 500', 'qty' => 10]);
        Wants::add(['name' => 'Levocarnil 500', 'qty' => 20]);
        $offer = Reorder::list()['groups'][0] ?? null;
        if ($offer !== null && $offer['supplier_id'] !== null) {
            Buying::order(['supplier_id' => $offer['supplier_id'], 'lines' => array_map(fn (array $l): array => ['product_id' => $l['product_id'] ?? $l['id'], 'packs' => max(1, (int) ($l['packs'] ?? 1))], array_slice($offer['lines'], 0, 6))]);
        }
        $batch = Shop::table('batches')->where('product_id', $find('Muscorel')->id)->orderByDesc('id')->first();
        Care::recall((int) $batch->product_id, $batch->batch_no, 'নমুনা প্রত্যাহার: কোম্পানির চিঠি', 'নমুনা');
        foreach ([['complaint', 'বিকেলে অনেকক্ষণ দাঁড়াতে হয়েছে।'], ['opinion', 'মেমোতে কীভাবে খেতে হবে লেখা থাকায় সুবিধা হয়।']] as [$kind, $text]) {
            Shop::insert('feedback', ['kind' => $kind, 'text' => $text, 'at' => now()]);
        }
        $credit = Shop::table('bills')->where(['branch_id' => $main, 'state' => 'given'])->whereNotNull('customer_id')->where('kind', 'retail')->orderByDesc('id')->limit(2)->get();
        foreach ($credit as $i => $b) {
            $d = Deliveries::make(['bill_id' => $b->id, 'name' => self::PEOPLE[$i][0], 'phone' => '0171000100'.$i, 'address' => 'নমুনা পাড়া, বাড়ি '.Say::bn($i + 1)]);
            Deliveries::step($d, 'ready');
            $i === 1 && isset($this->staff['rider']) && Deliveries::step($d, 'rider', (int) $this->staff['rider']->id);
        }
        $this->as('seller', $main);
        $big = Shop::table('bills')->where(['branch_id' => $main, 'state' => 'given'])->orderByDesc('total')->first();
        try {
            Approve::need('discount', 45000, 'ছাড় আপনার সীমার বেশি (১২%)।', 'The discount is above your limit.', null);
        } catch (Fail) {
            Shop::insert('approvals', ['branch_id' => $main, 'kind' => 'discount', 'payload' => ['bp' => 1200], 'summary' => 'বিলে ১২% ছাড়, বিক্রেতার সীমা ৫%', 'amount' => 45000, 'asked_by' => Shop::staff()->id, 'reason' => 'পুরোনো ক্রেতা', 'at' => now()]);
        }
        $big && Bills::show((int) $big->id);
        if ($chain) {
            $this->as('store', $ids[0]);
            $p = $find('Gasverin');
            try {
                Transfers::make(['from_branch' => $ids[0], 'to_branch' => $ids[1], 'lines' => [['product_id' => $p->id, 'qty' => 50]], 'send' => true]);
            } catch (Fail) {
            }
            $this->as('store', $ids[1]);
            Transfers::make(['from_branch' => $ids[2], 'to_branch' => $ids[1], 'lines' => [['product_id' => $find('Losavin')->id, 'qty' => 40]]]);
        }
        $count = Shop::table('shelves')->where(['branch_id' => $main, 'kind' => 'shelf'])->value('id');
        $this->as('seller', $main);
        Counting::start((int) $count);
        $this->as('owner', $main);
    }
}
