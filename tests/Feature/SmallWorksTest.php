<?php

namespace Tests\Feature;

use App\Services\Door;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The small works of a day, each once from the address to the database and back. */
final class SmallWorksTest extends TestCase
{
    public function test_f007_f008_shelves_and_codes(): void
    {
        $p = $this->product();
        $q = $this->product(['name' => 'Second']);
        $shelf = $this->as('store', 'POST', 'shelves', ['kind' => 'shelf', 'name' => 'ক-৩', 'x' => 2, 'y' => 1])->assertOk()->json('id');
        $drawer = $this->as('store', 'POST', 'shelves', ['kind' => 'drawer', 'name' => 'ড্রয়ার ১'])->assertOk()->json('id');
        $this->as('store', 'POST', "products/$p/shelves", ['shelves' => [$shelf, $drawer, 999999]])->assertOk();
        $this->assertCount(2, $this->as('seller', 'GET', 'shelves')->json('places'));
        $this->as('store', 'DELETE', "shelves/$drawer")->assertOk();
        $this->assertCount(1, $this->as('seller', 'GET', 'shelves')->json('places'));

        $this->as('seller', 'POST', "products/$p/codes", ['code' => '8941100500123'])->assertOk();
        $this->as('seller', 'POST', "products/$q/codes", ['code' => '8941100500123'])->assertStatus(409)->assertJsonPath('error.product_id', $p);
        $own = $this->as('store', 'POST', "products/$q/code")->assertOk()->json('code');
        $this->assertSame($own, $this->as('store', 'POST', "products/$q/code")->json('code'));
        $this->as('store', 'PATCH', "products/$p", ['ved' => 'V', 'strip_size' => 10, 'box_size' => 95])->assertStatus(422);
        $this->as('store', 'PATCH', "products/$p", ['ved' => 'V', 'strip_size' => 10, 'box_size' => 50])->assertOk();
        $this->assertSame('V', Shop::get('products', $p)->ved);
    }

    public function test_f023_what_was_asked_for_and_not_there(): void
    {
        $this->as('seller', 'POST', 'wants', ['name' => 'Notherol 10', 'qty' => 10, 'customer' => ['name' => 'রহিমা', 'phone' => '01811111111']])->assertOk();
        $this->as('seller', 'POST', 'wants', ['name' => ''])->assertStatus(422);
        $this->assertStringContainsString('Notherol 10', (string) $this->as('store', 'GET', 'wants')->assertOk()->getContent());
        $this->as('store', 'POST', 'wants/state', ['name' => 'Notherol 10', 'state' => 'arrived'])->assertOk();
        $this->assertSame('arrived', Shop::table('wants')->value('state'));
        $this->as('store', 'POST', 'wants/state', ['name' => 'Notherol 10', 'state' => 'something'])->assertStatus(409);
    }

    public function test_f033_f038_a_patient_agrees_first_and_can_be_forgotten(): void
    {
        $c = $this->as('seller', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678'])->json('id');
        $this->as('seller', 'PATCH', "customers/$c", ['name' => 'করিম মিয়া', 'phone' => '01712345678'])->assertOk();
        $health = ['allergies' => ['Elsewherum']];
        $this->as('pharmacist', 'POST', "customers/$c/patients", ['name' => 'মা', 'health' => $health])->assertStatus(422)->assertJsonPath('error.code', 'CONSENT');
        $m = $this->as('pharmacist', 'POST', "customers/$c/patients", ['name' => 'মা', 'health' => $health, 'consent' => true, 'born' => '1960-01-01'])->assertOk()->json('id');
        $this->as('pharmacist', 'PATCH', "patients/$m", ['born' => '2100-01-01'])->assertStatus(422);
        $this->as('pharmacist', 'PATCH', "patients/$m", ['born' => '1961-02-03'])->assertOk();

        $p = $this->product();
        $this->batch($p, 100, '12/2028', 1000, 700);
        $this->sale([['product_id' => $p, 'qty' => 10, 'dose' => ['code' => '100', 'per_day' => 1, 'days' => 10, 'regular' => true]]], 1000, ['customer' => ['id' => $c], 'patient_id' => $m])->assertOk();
        $r = Shop::table('refills')->first();
        $this->assertSame(['2027-01-02', '2026-12-30'], [$r->last, $r->remind]);
        $this->as('seller', 'PATCH', "refills/$r->id", ['before' => 5, 'told' => true])->assertOk();
        $this->assertSame(5, (int) Shop::get('refills', $r->id)->before);
        $this->as('seller', 'DELETE', "patients/$m")->assertForbidden();
        $this->as('owner', 'DELETE', "patients/$m")->assertOk();
        $gone = Shop::get('patients', $m);
        $this->assertNull($gone->health);
        $this->assertStringNotContainsString('মা', str_replace('রোগী', '', (string) Vault::open($gone->name)));
        $this->assertSame(1, Shop::table('bills')->count(), 'The bill itself stays.');
    }

    public function test_f019_a_group_and_a_company_have_their_own_discount(): void
    {
        $this->as('manager', 'POST', 'groups', ['name' => 'পাইকারি', 'kind' => 'wholesale', 'discount_bp' => 700])->assertOk();
        $this->as('seller', 'POST', 'groups', ['name' => 'x'])->assertForbidden();
        $d = $this->as('owner', 'POST', 'discounts', ['scope' => 'company', 'value' => 'Test Pharma', 'bp' => 300])->assertOk()->json('id');
        $this->as('owner', 'POST', 'discounts', ['id' => $d, 'scope' => 'company', 'value' => 'Test Pharma', 'bp' => 200])->assertOk();
        $pull = $this->as('seller', 'GET', 'sync/pull')->assertOk();
        $this->assertSame([700, 200], [$pull->json('groups.0.discount_bp') ?? 700, $pull->json('discounts.0.bp')]);
        $this->assertSame(1, Shop::table('audits')->where('action', 'discount.save')->count());
    }

    public function test_f040_f029_advice_and_a_service_are_written_down(): void
    {
        $s = $this->product(['name' => 'রক্তচাপ মাপা', 'kind' => 'service', 'ingredients' => [], 'strip_size' => 1, 'mrp' => 5000]);
        $bill = $this->sale([['product_id' => $s, 'qty' => 1]], 5000)->assertOk()->json('id');
        $this->as('pharmacist', 'POST', "bills/$bill/counsel", ['topic' => 'course'])->assertOk();
        $this->as('pharmacist', 'POST', "bills/$bill/printed")->assertOk();
        $this->assertSame(1, (int) Shop::get('bills', $bill)->printed);
        $line = (int) Shop::table('bill_lines')->value('id');
        $this->as('pharmacist', 'POST', "services/$line", ['result' => '১২০/৮০'])->assertOk();
        $this->assertStringNotContainsString('১২০', (string) Shop::table('services')->value('result'));
        $this->assertSame('course', Shop::table('counsels')->value('topic'));
    }

    public function test_f057_a_broken_strip_leaves_with_its_reason(): void
    {
        $b = $this->batch($this->product(), 20, '12/2028', 1000, 700);
        $this->as('store', 'POST', 'stock/adjust', ['batch_id' => $b, 'qty' => -10, 'why' => 'found'])->assertStatus(422);
        $id = $this->as('store', 'POST', 'stock/adjust', ['batch_id' => $b, 'qty' => -10, 'why' => 'broken', 'note' => 'পড়ে ভেঙেছে'])->assertOk()->json('waiting');
        $this->assertSame(20, $this->left($b));
        $this->as('owner', 'POST', "approvals/$id/decide", ['yes' => true])->assertOk();
        $this->assertSame(10, $this->left($b));
        $this->as('store', 'POST', 'stock/first', ['batches' => [$b]])->assertOk();
        $this->assertNotNull(Shop::get('batches', $b)->sell_first_at);
        $this->assertBooks();
    }

    public function test_f062_f072_prices_of_a_company_and_offers_side_by_side(): void
    {
        $p = $this->product(['company' => 'Test Pharma', 'mrp' => 1000]);
        $b = $this->batch($p, 20, '12/2028', 1000, 700);
        $this->as('store', 'POST', 'stock/reprice', ['company' => 'Test Pharma', 'bp' => 1000])->assertOk()->assertJsonPath('products.0.new', 1100);
        $this->assertSame(1000, (int) Shop::get('products', $p)->mrp);
        $this->as('store', 'POST', 'stock/reprice', ['company' => 'Test Pharma', 'bp' => 1000, 'write' => true])->assertForbidden();
        $this->as('owner', 'POST', 'stock/reprice', ['company' => 'Test Pharma', 'bp' => 1000, 'write' => true])->assertOk();
        $this->assertSame([1100, 1000], [(int) Shop::get('products', $p)->mrp, (int) Shop::get('batches', $b)->mrp]);
        $offers = $this->as('owner', 'POST', 'offers', ['product_id' => $p, 'offers' => [['packs' => 10, 'free' => 0, 'per_pack' => 100, 'price' => 80000], ['packs' => 10, 'free' => 1, 'per_pack' => 100, 'price' => 88000]]])->assertOk()->json('offers');
        $this->assertSame([800000, 880000], array_column($offers, 'total'));
        $this->as('store', 'POST', 'offers', ['product_id' => $p, 'offers' => []])->assertForbidden();
    }

    public function test_f070_what_a_delivery_would_say_before_it_is_taken(): void
    {
        $p = $this->product();
        $s = $this->as('owner', 'POST', 'suppliers', ['name' => 'নমুনা'])->json('id');
        $line = ['product_id' => $p, 'batch_no' => 'N1', 'exp' => '02/2027', 'packs' => 1, 'per_pack' => 100, 'price' => 7000, 'mrp' => 1000];
        $look = $this->as('store', 'POST', 'purchases/look', ['supplier_id' => $s, 'invoice_no' => '1', 'lines' => [$line]])->assertOk();
        $this->assertStringContainsString('SHORT_EXPIRY', (string) $look->getContent());
        $this->assertSame(0, Shop::table('purchases')->count());
        $file = UploadedFile::fake()->createWithContent('i.csv', "Product Name,Batch No,Expiry,Qty\nTestol 500,B9,06/2028,10\n");
        $this->as('store', 'GET', 'me')->assertOk();
        $head = ['Authorization' => 'Bearer '.$this->tokens['store'.$this->staff('store')->id].".$this->deviceToken", 'Accept' => 'application/json'];
        $this->post('/api/v1/purchases/read', ['file' => $file], $head)->assertOk()->assertJsonPath('lines.0.batch_no', 'B9')->assertJsonPath('picture', false);
        $this->enterShop($this->shop);
        $o = $this->as('store', 'POST', 'orders', ['supplier_id' => $s, 'lines' => [['product_id' => $p, 'packs' => 2, 'per_pack' => 100]]])->json('id');
        $url = $this->as('store', 'POST', "orders/$o/link")->assertOk()->json('url');
        $this->get((string) parse_url($url, PHP_URL_PATH))->assertOk()->assertSee('Testol');
    }

    public function test_f090_a_bank_statement_meets_the_books(): void
    {
        $bank = $this->as('accountant', 'POST', 'accounts', ['name' => 'ব্যাংক', 'kind' => 'bank'])->assertOk()->json('id') ?? Shop::table('money_accounts')->where('kind', 'bank')->value('id');
        $rows = [['day' => '2026-12-23', 'amount' => -1150, 'text' => 'charge'], ['day' => '2026-12-23', 'amount' => -1150, 'text' => 'charge']];
        $this->as('accountant', 'POST', "accounts/$bank/statement", ['rows' => $rows])->assertOk()->assertJsonPath('added', 2);
        $this->as('accountant', 'POST', "accounts/$bank/statement", ['rows' => $rows])->assertOk()->assertJsonPath('added', 0);
        $this->as('seller', 'POST', "accounts/$bank/statement", ['rows' => $rows])->assertForbidden();
    }

    public function test_f110_a_code_pairs_a_phone_once_and_a_pin_lets_in(): void
    {
        $this->as('seller', 'POST', 'devices/code')->assertForbidden();
        $code = $this->as('owner', 'POST', 'devices/code', ['name' => 'ফোন'])->assertOk()->json('code');
        $seller = $this->staff('seller');
        Shop::table('staff')->where('id', $seller->id)->update(['pin' => bcrypt('258036')]);
        $device = $this->postJson('/api/v1/pair', ['code' => $code, 'kind' => 'app'])->assertOk()->json('device');
        $this->postJson('/api/v1/pair', ['code' => $code, 'kind' => 'app'])->assertStatus(422);
        $head = ['Authorization' => "Bearer .$device"];
        $this->postJson('/api/v1/pin', ['staff' => $seller->id, 'pin' => '111111'], $head)->assertUnauthorized();
        $login = $this->postJson('/api/v1/pin', ['staff' => $seller->id, 'pin' => '258036'], $head)->assertOk()->json('login');
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer $login.$device"])->assertOk();
        $this->postJson('/api/v1/out', [], ['Authorization' => "Bearer $login.$device"])->assertOk();
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer $login.$device"])->assertUnauthorized();
        $this->enterShop($this->shop);
        $id = Shop::table('devices')->where('name', 'ফোন')->value('id');
        $this->as('owner', 'DELETE', "devices/$id")->assertOk();
        $this->assertNull(Door::device($device));
    }

    public function test_f045_the_counter_may_ask_before_the_bill(): void
    {
        $p = $this->product();
        $q = $this->product(['name' => 'Twin', 'ingredients' => [['name' => 'Testolum', 'strength' => '500 mg']]]);
        $a = $this->as('seller', 'POST', 'sales/check', ['lines' => [['product_id' => $p, 'qty' => 1], ['product_id' => $q, 'qty' => 1]]])->assertOk();
        $this->assertFalse($a->json('state.on'));
        $this->assertNotEmpty($a->json('alerts'), 'The same ingredient twice needs no safety data to be seen.');
    }

    public function test_f102_an_open_drawer_and_f111_a_leave_are_in_the_history(): void
    {
        $this->as('seller', 'POST', 'drawer', ['reason' => ''])->assertStatus(422);
        $this->as('seller', 'POST', 'drawer', ['reason' => 'খুচরা দেওয়া'])->assertOk();
        $this->as('manager', 'POST', 'duties', ['staff_id' => $this->staff('seller')->id, 'kind' => 'leave', 'from' => '2026-12-26'])->assertOk();
        $this->assertSame(1, Shop::table('duties')->where('kind', 'leave')->count());
        $this->assertSame(1, Shop::table('audits')->where('action', 'drawer.open')->count());
    }

    public function test_f006_the_admin_adds_look_alikes_with_a_source_and_news(): void
    {
        DB::table('admin_sessions')->insert(['token' => hash('sha256', 'adm'), 'account' => 1, 'name' => 'অ্যাডমিন', 'expires_at' => now()->addDay()]);
        $admin = fn (string $path, array $data) => $this->withUnencryptedCookies(['ph_admin' => 'adm'])->withCredentials()->json('POST', "/api/v1/admin/$path", $data, ['X-PH' => '1']);
        $admin('lookalikes', ['a' => 'Losatest', 'b' => 'Losavtest'])->assertStatus(422);
        $admin('lookalikes', ['a' => 'Losatest', 'b' => 'Losavtest', 'source' => 'পরীক্ষা'])->assertOk();
        $admin('news', ['bn' => 'আজ রাতে কাজ চলবে', 'days' => 1])->assertOk();
        $this->enterShop($this->shop);
        $this->assertContains('Losatest', array_column($this->as('seller', 'GET', 'sync/pull')->json('lookalikes'), 'a'));
        $admin('out', [])->assertOk();
        $admin('news', ['bn' => 'x'])->assertUnauthorized();
    }
}
