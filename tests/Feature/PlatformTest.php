<?php

namespace Tests\Feature;

use App\Services\Catalog;
use App\Services\Central;
use App\Services\Platform;
use App\Services\Site;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The website behind the shop, packages, brand, messages, public pages, bringing data in and out (F098, F099, F107, F117 to F120). */
final class PlatformTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private function site(string $path, array $data = [], ?string $secret = null): TestResponse
    {
        $body = json_encode((object) $data);
        $head = ['HTTP_X-GX-Timestamp' => (string) time(), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        $head['HTTP_X-GX-Signature'] = $secret ?? Site::signature('site-to-tool', "/site/$path", $head['HTTP_X-GX-Timestamp'], $body);

        return $this->call('POST', "/site/$path", [], [], [], $head, $body);
    }

    private function access(string $plan = 'pro', array $more = []): array
    {
        return $more + ['license' => 'X', 'plan' => $plan, 'trial' => false, 'starts_at' => now()->timestamp, 'ends_at' => now()->addMonth()->timestamp, 'active' => true, 'plan_name' => ucfirst($plan), 'status' => 'active', 'grace_until' => null, 'entitlements' => null];
    }

    private function admin(string $method, string $path, array $data = []): TestResponse
    {
        DB::table('admin_sessions')->insertOrIgnore(['token' => hash('sha256', 'adm'), 'account' => 1, 'name' => 'অ্যাডমিন', 'expires_at' => now()->addYear()]);

        return $this->withUnencryptedCookies(['ph_admin' => 'adm'])->withCredentials()->json($method, "/api/v1/admin/$path", $data, ['X-PH' => '1']);
    }

    public function test_the_website_sets_up_a_shop_and_opens_and_closes_it(): void
    {
        $this->site('face', [], 'wrong')->assertUnauthorized();
        $user = ['id' => 77, 'name' => 'নমুনা মালিক', 'email' => 'a@example.com', 'phone' => '01700000001', 'locale' => 'bn'];
        $this->site('setup', ['user' => $user, 'access' => $this->access(), 'locale' => 'bn'])->assertOk()->assertJson(['ready' => false, 'member' => false])->assertJsonCount(3, 'fields');
        $answers = ['company' => 'নতুন ফার্মেসি', 'address' => 'বগুড়া', 'phone' => '০১৭০০০০০০০১', 'people' => 'more'];
        $this->site('setup/save', ['user' => $user, 'access' => $this->access(), 'answers' => ['phone' => '12'] + $answers])->assertStatus(422)->assertJsonStructure(['errors' => ['answers.phone']]);
        $this->site('setup/save', ['user' => $user, 'access' => null, 'answers' => $answers])->assertStatus(402)->assertJsonStructure(['message']);
        $this->site('setup/save', ['user' => $user, 'access' => $this->access(), 'answers' => $answers])->assertOk()->assertJson(['ok' => true]);
        $this->site('setup/save', ['user' => $user, 'access' => $this->access(), 'answers' => $answers])->assertOk();
        $this->assertSame(1, DB::table('shops')->where('owner_account', 77)->count());
        $this->site('setup', ['user' => $user, 'access' => $this->access()])->assertExactJson(['ready' => true]);

        // Coming back from the website with a code.
        $to = $this->get('/login?back=owner/staff')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        Http::fake(['*/session' => Http::response(['area' => 'app', 'user' => $user, 'access' => $this->access()])]);
        $in = $this->get('/sso?code=abc&state='.$q['state'])->assertRedirect(url('owner/staff'));
        $login = $in->getCookie('ph_in', false)->getValue();
        $this->get('/sso?code=abc&state='.$q['state'])->assertStatus(400);
        $me = $this->getJson('/api/v1/me', ['Authorization' => "Bearer $login"])->assertOk()->assertJson(['shop' => ['name' => 'নতুন ফার্মেসি'], 'staff' => ['owner' => true], 'package' => ['plan' => 'pro']]);
        $this->assertArrayNotHasKey('price', $me->json('package'));
        $this->site('access-changed', ['user' => 77])->assertOk();
        $this->assertNull(DB::table('site_accounts')->where('id', 77)->value('access_at'));
        $this->site('sign-out', ['user' => 77])->assertOk();
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer $login"])->assertUnauthorized();
        // The answers that the pages in the website's own administration read.
        $this->site('admin/branding')->assertOk()->assertJsonStructure(['name', 'name_en', 'pictures' => ['light', 'dark', 'icon', 'favicon', 'mail'], 'colours' => ['main', 'accent', 'deep', 'ground', 'ink'], 'before']);
        $this->site('admin/channels')->assertOk()->assertJsonStructure(['channels' => ['sms' => ['mode', 'cost', 'plans']], 'plans', 'agencies', 'carriers' => ['sms' => ['ready', 'has_key']]]);
        $this->site('admin/report')->assertOk()->assertJsonStructure(['month', 'months', 'rows']);
    }

    /** Test 28. */
    public function test_28_after_the_package_only_new_sales_stop(): void
    {
        $p = $this->product();
        $this->batch($p, 100, '01/2029', 1000);
        DB::table('site_accounts')->insert(['id' => 5, 'name' => 'ম', 'access' => json_encode($this->access('starter')), 'access_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('shops')->where('id', $this->shop)->update(['demo' => null, 'owner_account' => 5]);
        Shop::table('staff')->whereJsonContains('roles', 'owner')->update(['account' => 5]);
        $line = [['product_id' => $p, 'qty' => 1]];
        // Starter has one branch, one counter and three people.
        $this->as('owner', 'POST', 'counters')->assertStatus(402)->assertJsonPath('error.code', 'LIMIT');
        $this->as('owner', 'POST', 'branches', ['name' => 'দ্বিতীয়'])->assertStatus(402);
        $this->as('owner', 'POST', 'staff', ['name' => 'ক', 'roles' => ['seller']])->assertOk();
        $this->as('owner', 'POST', 'staff', ['name' => 'খ', 'roles' => ['seller']])->assertOk();
        $this->as('owner', 'POST', 'staff', ['name' => 'গ', 'roles' => ['seller']])->assertStatus(402);

        $this->travel(35)->days();                                      // ended 4 days ago: the extra days still run
        $this->tokens = [];
        $shift = $this->as('owner', 'POST', 'shift', ['opening' => 0])->assertOk()->json('id') ?? Shop::table('shifts')->value('id');
        $this->sale($line, 100)->assertOk();
        $this->travel(5)->days();                                       // now the extra days are over too
        $this->tokens = [];
        $this->sale($line, 100)->assertOk();                            // the open shift is never cut off
        $this->as('owner', 'POST', "shift/$shift/close", ['counted' => 200])->assertOk();
        $this->sale($line, 100)->assertStatus(402)->assertJsonPath('error.code', 'PACKAGE_ENDED');
        $this->as('owner', 'GET', 'bills')->assertOk();
        $this->as('owner', 'GET', 'registers/antibiotic?as=pdf')->assertOk();
        $this->as('owner', 'GET', 'inspection')->assertOk();
        $this->assertStringStartsWith('PK', $this->as('owner', 'GET', 'export')->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->as('owner', 'GET', 'export?as=pdf')->assertOk()->getContent());
        $this->as('owner', 'POST', 'staff', ['name' => 'ঘ', 'roles' => ['seller']])->assertStatus(402);
    }

    /** Test 27. */
    public function test_27_the_brand_and_channels_reach_every_shop_at_once(): void
    {
        $me = $this->as('owner', 'GET', 'me')->json();
        $this->assertSame(['share'], $me['channels']);
        $this->assertStringNotContainsStringIgnoringCase('geckox', json_encode($me));
        $this->as('owner', 'POST', 'messages', ['channel' => 'sms', 'kind' => 'due', 'customer_id' => $this->as('owner', 'POST', 'customers', ['name' => 'ক', 'phone' => '01712345678'])->json('id')])->assertNotFound();

        $this->admin('POST', 'brand', ['name' => 'নতুন নাম', 'name_en' => 'New Name', 'pictures' => ['light' => self::PNG]])->assertOk();
        $picture = $this->as('seller', 'GET', 'me')->json('brand.pictures.light');
        $this->assertSame('নতুন নাম', $this->getJson('/api/v1/boot')->json('brand.name'));
        $this->get((string) parse_url($picture, PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->admin('POST', 'brand', ['colour' => '#FFEE88'])->assertStatus(422)->assertJsonPath('error.code', 'LOW_CONTRAST');
        $bad = '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"><script>alert(1)</script><rect width="5" height="5" fill="url(https://x.example/a)"/></svg>';
        $this->admin('POST', 'brand', ['pictures' => ['icon' => base64_encode($bad)]])->assertOk();
        $svg = $this->get((string) parse_url(Platform::face()['pictures']['icon'], PHP_URL_PATH))->assertOk()->getContent();
        foreach (['script', 'onload', 'x.example'] as $no) {
            $this->assertStringNotContainsString($no, $svg);
        }
        $this->admin('POST', 'brand', ['back' => true])->assertOk()->assertJsonPath('brand.pictures.icon', null);

        // What the website's own administration may choose.
        $now = $this->site('admin/branding')->assertOk()->assertJsonPath('main', '#007A5E')->assertJsonPath('title', null)->assertJsonPath('pictures.mark', url('mark/007a5e.svg'))->json();
        foreach (Platform::FONTS as $fonts) {
            foreach ($fonts as $font) {
                $this->assertFileExists(public_path("build/fonts/$font[2]-wght-normal.woff2"));
                $this->assertStringContainsString("font-family: '$font[1]'", (string) file_get_contents(base_path('ui/src/tokens.css')));
            }
        }
        $this->assertSame(['anek', 'noto', 'baloo', 'serif'], array_keys($now['fonts']));
        $this->assertCount(8, $now['themes']);
        foreach ($now['themes'] as $theme) {
            Platform::saveBrand(['colour' => $theme['main'], 'accent' => $theme['accent']]);
        }
        Platform::saveBrand(['colour' => '#007A5E', 'colour_dark' => '#5CC9A7']);
        $new = ['title' => 'দোকানের খাতা', 'title_en' => 'Shop book', 'main' => '#1b5e94', 'accent' => '#8A3A74', 'font' => 'baloo', 'font_en' => 'inter', 'pictures' => ['app' => self::PNG]];
        $this->site('admin/branding/save', $new)->assertOk()->assertJson(['main' => '#1B5E94', 'title_en' => 'Shop book', 'font' => 'baloo', 'colours' => ['main' => '#1B5E94', 'accent' => '#8A3A74'], 'before' => ['name' => 'নতুন নাম']]);
        $face = $this->getJson('/api/v1/boot')->json('brand');
        foreach ([$face['colour_dark'], $face['accent_dark']] as $night) {
            $this->assertGreaterThanOrEqual(4.5, Platform::contrast($night, '#16221F'));
        }
        $this->get('/')->assertOk()->assertSee('<title>দোকানের খাতা</title>', false)->assertSee('--brand:#1B5E94;--accent:#8A3A74', false)->assertSee("'Inter', 'Baloo Da 2'", false)->assertSee('mark/1b5e94.svg')->assertSee('apple-touch-icon');
        $this->get('/app.webmanifest')->assertOk()->assertJsonPath('theme_color', '#1B5E94')->assertJsonPath('icons.0.sizes', '1x1')->assertJsonPath('icons.0.type', 'image/png');
        $this->assertStringContainsString('#1b5e94', $this->get('/mark/1b5e94.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->getContent());
        $this->assertStringContainsString('baloo-da-2-bengali', $this->get('/sw.js')->assertOk()->getContent());
        foreach (['main' => '#FFEE88', 'accent' => '#F2B33D', 'font' => 'x', 'title' => str_repeat('ক', 81)] as $key => $bad) {
            $this->site('admin/branding/save', [$key => $bad])->assertStatus(422);
        }
        // The drawn icon goes with the colour it was drawn in, and all of it comes back together.
        $this->site('admin/branding/save', ['main' => '#6B3FA0'])->assertOk()->assertJsonPath('pictures.app', null);
        $this->site('admin/branding/back')->assertOk()->assertJson(['main' => '#1B5E94', 'accent' => '#8A3A74', 'font_en' => 'inter', 'pictures' => ['app' => $face['pictures']['app']]]);
        // A channel cannot go on without an account of its own.
        $sms = fn (string $mode) => ['channels' => ['sms' => ['mode' => $mode, 'cost' => 40, 'plans' => ['chain' => ['on' => true, 'quota' => 3]]]]];
        $this->admin('POST', 'channels', $sms('on'))->assertStatus(422);
        $this->admin('POST', 'channels', $sms('test'))->assertOk();
        $this->assertContains('sms', $this->as('owner', 'GET', 'me')->json('channels'));
    }

    /** Test 22: neither a medicine nor an illness is in any text or title that leaves the shop. */
    public function test_22_no_message_or_link_names_a_medicine(): void
    {
        $p = $this->product(['name' => 'Gopontol']);
        $this->batch($p, 100, '01/2029', 1000);
        $c = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678', 'credit_limit' => 100000])->json('id');
        $bill = $this->sale([['product_id' => $p, 'qty' => 10]], 0, ['customer' => ['id' => $c], 'payments' => [['method' => 'due', 'amount' => 1000]]])->assertOk()->json('id');
        Platform::saveChannels(['channels' => ['sms' => ['mode' => 'test', 'cost' => 40, 'plans' => ['chain' => ['on' => true, 'quota' => 5]]]]]);
        foreach (['memo' => ['bill_id' => $bill], 'due' => [], 'refill' => [], 'arrived' => [], 'recall' => []] as $kind => $more) {
            $text = $this->as('seller', 'POST', 'messages', $more + ['kind' => $kind, 'customer_id' => $c])->assertOk()->json('text');
            foreach (['Gopontol', 'Testol', 'ওষুধ'] as $no) {
                $this->assertStringNotContainsString($no, json_encode($text, JSON_UNESCAPED_UNICODE));
            }
            $this->as('seller', 'POST', 'messages', $more + ['kind' => $kind, 'customer_id' => $c, 'channel' => 'sms'])->assertOk()->assertJsonPath('state', 'test');
        }
        $this->as('seller', 'POST', 'messages', ['kind' => 'due', 'text' => 'Gopontol', 'customer_id' => $c, 'channel' => 'sms']);
        $this->assertSame(0, Shop::table('messages')->where('body', 'like', '%Gopontol%')->count());
        $this->assertStringNotContainsString('01712345678', json_encode(DB::table('messages')->get()));
        $url = $this->as('seller', 'POST', 'links', ['kind' => 'memo', 'id' => $bill])->assertOk()->json('url');
        $page = $this->get($path = (string) parse_url($url, PHP_URL_PATH))->assertOk()->assertSee('Gopontol')->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();
        preg_match('#<title>(.*?)</title>#', $page, $m);
        $this->assertSame('টেস্ট ফার্মেসি', $m[1]);
        $this->assertStringNotContainsString(substr($url, -20), json_encode(DB::table('links')->get()));
        $this->travel(31)->days();
        $this->get($path)->assertStatus(410);
    }

    public function test_the_phone_sends_a_picture_to_the_bill_and_it_is_locked(): void
    {
        $url = $this->as('seller', 'POST', 'links', ['kind' => 'camera', 'key' => 'bill-1'])->assertOk()->json('url');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->get($path)->assertOk()->assertSee('capture', false);
        $this->post($path, ['photo' => UploadedFile::fake()->createWithContent('a.png', base64_decode(self::PNG))])->assertRedirect();
        $this->post($path, ['photo' => UploadedFile::fake()->createWithContent('a.php', '<?php echo 1;')])->assertStatus(422);
        $files = $this->as('seller', 'GET', 'photos?key=bill-1')->assertOk()->assertJsonCount(1, 'files')->json('files');
        $this->assertSame([], $this->as('pharmacist', 'GET', 'photos?key=bill-1')->json('files'));
        $raw = file_get_contents(storage_path('app/'.Shop::get('files', $files[0])->path));
        $this->assertStringNotContainsString('PNG', $raw);
        $rx = $this->as('seller', 'POST', 'prescriptions', $this->rx(['lines' => [['written' => 'x', 'qty' => 1]], 'files' => $files]))->assertOk()->assertJsonCount(1, 'files')->json('id');
        $this->as('seller', 'GET', "files/{$files[0]}")->assertForbidden();
        $this->as('pharmacist', 'GET', "files/{$files[0]}")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as('rider', 'GET', "files/{$files[0]}")->assertForbidden();
        $this->assertGreaterThan(0, $rx);
    }

    public function test_the_order_page_needs_a_licence_and_the_buyer_agrees_to_the_price(): void
    {
        $this->as('owner', 'POST', 'settings', ['order_page' => true])->assertStatus(422)->assertJsonPath('error.code', 'LICENCE');
        $this->as('owner', 'POST', 'papers', ['kind' => 'drug', 'number' => 'DL-7', 'ends_on' => '2027-12-31'])->assertOk();
        $this->as('owner', 'POST', 'shop', ['identity' => ['foot' => 'আমাদের ওষুধে ডায়াবেটিস নিরাময় হবেই']])->assertStatus(422)->assertJsonPath('error.code', 'CLAIM');
        $this->as('owner', 'POST', 'settings', ['order_page' => true])->assertOk();
        $slug = Shop::setting('order_slug');
        $this->get("/o/$slug")->assertOk()->assertSee('DL-7');
        $follow = $this->post("/o/$slug", ['name' => 'রহিম', 'phone' => '01811111111', 'list' => 'Testol ২ পাতা'])->assertRedirect()->headers->get('Location');
        $path = (string) parse_url($follow, PHP_URL_PATH);
        $this->get($path)->assertOk();
        $this->post($path)->assertStatus(409);
        $this->assertStringNotContainsString('01811111111', json_encode(DB::table('requests')->get()));
        $id = $this->as('seller', 'GET', 'deliveries')->assertOk()->json('requests.0.id');
        $this->as('seller', 'POST', "requests/$id", ['price' => 24000, 'answer' => 'বিকেলে পাবেন'])->assertOk();
        $this->get($path)->assertSee('২৪০');
        $this->post($path)->assertRedirect();
        $this->assertSame('accepted', $this->as('seller', 'GET', 'deliveries')->json('requests.0.state'));
        $this->admin('POST', 'switches', ['name' => 'order_page', 'on' => false])->assertOk();
        $this->get("/o/$slug")->assertStatus(503);
    }

    public function test_a_rider_sees_an_address_and_money_but_no_medicine(): void
    {
        $p = $this->product(['cold' => true]);
        $this->batch($p, 100, '01/2029', 1000);
        $c = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678', 'credit_limit' => 100000])->json('id');
        $bill = $this->sale([['product_id' => $p, 'qty' => 10]], 0, ['customer' => ['id' => $c], 'cold_pack' => true, 'payments' => [['method' => 'due', 'amount' => 1000]]])->assertOk()->json('id');
        $to = ['bill_id' => $bill, 'name' => 'করিম', 'phone' => '01712345678', 'address' => 'মিরপুর ১০', 'collect' => 1000];
        $this->as('seller', 'POST', 'deliveries', ['collect' => 2000] + $to)->assertStatus(422);
        $id = $this->as('seller', 'POST', 'deliveries', $to)->assertOk()->json('id');
        $rider = $this->staff('rider');
        $this->as('seller', 'POST', "deliveries/$id/step", ['to' => 'ready'])->assertOk();
        $this->as('seller', 'POST', "deliveries/$id/step", ['to' => 'rider', 'rider' => $rider->id])->assertOk();
        $seen = json_encode($this->as('rider', 'GET', 'rides')->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('মিরপুর', $seen);
        $this->assertStringNotContainsString('Testol', $seen);
        $this->as('rider', 'GET', "bills/$bill")->assertForbidden();
        $this->as('rider', 'POST', "deliveries/$id/step", ['to' => 'arrived'])->assertOk();
        $this->as('rider', 'POST', "deliveries/$id/step", ['to' => 'settled'])->assertForbidden();
        $this->as('cashier', 'POST', "deliveries/$id/step", ['to' => 'settled'])->assertOk();
        $this->assertSame(0, (int) Shop::get('customers', $c)->balance);
        $this->assertBooks();
    }

    public function test_excel_comes_in_is_looked_at_and_can_go_back(): void
    {
        $csv = "আমার দোকান,,,,\nMedicine Name,Batch,Expiry,Stock,MRP\nNapatest,B1,06/2028,120,12.50\n,B2,06/2028,5,1\nCefitest,C9,ভুল,40,350\nSyruptest,S1,2028-03,12,110\n";
        $this->as('store', 'GET', 'me')->assertOk();
        $head = ['Authorization' => 'Bearer '.$this->tokens['store'.$this->staff('store')->id].".$this->deviceToken", 'Accept' => 'application/json'];
        $got = $this->post('/api/v1/imports', ['kind' => 'products', 'file' => UploadedFile::fake()->createWithContent('stock.csv', $csv)], $head)->assertOk()->json();
        $this->enterShop($this->shop);
        $this->assertSame([2, 2], [$got['good'], $got['bad_count']], json_encode($got['bad'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, Shop::table('products')->count());
        $this->as('store', 'POST', "imports/{$got['id']}/run")->assertOk()->assertJson(['products' => 2, 'batches' => 2, 'left_out' => 2]);
        $p = Shop::table('products')->where('name', 'Napatest')->first();
        $this->assertSame(1250, (int) Shop::table('batches')->where('product_id', $p->id)->value('mrp'));
        $this->assertNull($p->schedule);                                // nobody said what it is, so it is treated as one that needs a prescription
        $this->assertBooks();
        $this->as('store', 'POST', "imports/{$got['id']}/undo")->assertOk();
        $this->assertSame(0, (int) Shop::table('stock')->sum('qty'));
        $this->assertBooks();
        $this->as('seller', 'POST', 'imports')->assertForbidden();
    }

    public function test_practice_never_touches_the_real_shop(): void
    {
        $this->as('seller', 'GET', 'me');
        $login = $this->as('seller', 'POST', 'training/enter')->assertOk()->json('login');
        $head = ['Authorization' => "Bearer $login.$this->deviceToken"];
        $me = $this->getJson('/api/v1/me', $head)->assertOk()->assertJsonPath('shop.training', true)->json();
        $this->assertNotNull($me['device']['counter']);
        $p = DB::table('products')->where(['shop_id' => $me['shop']['id'], 'name' => 'Shikhapar'])->value('id');
        $this->postJson('/api/v1/sales', ['uuid' => (string) Str::uuid(), 'lines' => [['product_id' => $p, 'qty' => 10]], 'payments' => [['method' => 'cash', 'amount' => 1200]]], $head)->assertOk();
        $this->assertSame(0, DB::table('bills')->where('shop_id', $this->shop)->count());
        $this->assertSame(1, DB::table('bills')->where('shop_id', $me['shop']['id'])->count());
        $this->postJson('/api/v1/training/leave', [], $head)->assertOk();
        $this->getJson('/api/v1/me', $head)->assertUnauthorized();
        $this->as('seller', 'GET', 'me')->assertOk()->assertJsonPath('shop.training', false);
        $this->as('seller', 'POST', 'training/leave')->assertStatus(409);
    }

    public function test_the_open_demo_lets_anybody_in_and_keeps_the_dangerous_doors_shut(): void
    {
        $this->get('/demo')->assertNotFound();
        config(['pharmacy.demo_open' => true]);
        $id = $this->makeShop('pro', 'নমুনা ফার্মেসি');
        DB::table('shops')->where('id', $id)->update(['name_en' => 'Open Demo']);
        Shop::leave();
        $in = $this->get('/demo')->assertRedirect();
        $token = fn (string $n, $r) => $r->getCookie($n, false)->getValue();
        $head = ['Authorization' => 'Bearer '.$token('ph_in', $in).'.'.$token('ph_dev', $in)];
        $this->assertSame($token('ph_dev', $in), $token('ph_dev', $this->get('/demo')), 'All visitors share the counter.');
        $this->getJson('/api/v1/me', $head)->assertOk()->assertJsonPath('shop.open', true)->assertJsonPath('device.counter.id', fn ($c): bool => $c !== null);
        $this->postJson('/api/v1/wants', ['name' => 'Something'], $head)->assertOk();
        foreach (['staff', 'files/prescription/1', 'links', 'settings', 'messages', 'devices/code', 'imports', 'shop'] as $shut) {
            $this->postJson("/api/v1/$shut", [], $head)->assertForbidden()->assertJsonPath('error.code', 'DEMO');
        }
        // A computer that belongs to a real shop does not lose it by a visit.
        $this->makeShop();
        $this->withUnencryptedCookies(['ph_dev' => $this->deviceToken])->get('/demo')->assertStatus(409);
    }

    public function test_the_super_admin_runs_the_list_and_sees_no_patient(): void
    {
        $this->getJson('/api/v1/admin/overview')->assertUnauthorized();
        $file = UploadedFile::fake()->createWithContent('list.csv', "brand,generic,strength,form,company,schedule,strip_size,box_size,code\nNapatest,Paratestamol,500 mg,tablet,Test Pharma,otc,10,500,8901234\nAzitest,Azitestmycin,500 mg,tablet,Test Pharma,,6,30,\n");
        $this->withUnencryptedCookies(['ph_admin' => 'adm']);
        $this->admin('GET', 'overview')->assertOk()->assertJsonPath('shops', 0);
        $this->post('/api/v1/admin/medicines/import', ['source' => ''], ['X-PH' => '1', 'Accept' => 'application/json'])->assertStatus(422);
        $this->post('/api/v1/admin/medicines/import', ['source' => 'পরীক্ষা', 'file' => $file], ['X-PH' => '1', 'Accept' => 'application/json'])->assertOk()->assertJson(['added' => 2]);
        $list = $this->admin('GET', 'medicines?q=Azi')->assertOk()->assertJsonPath('unknown', 1)->json('medicines');
        $this->enterShop($this->shop);
        $product = Catalog::ensure((int) $list[0]['id']);
        $this->batch((int) $product->id, 30, '01/2029', 30000);
        // A class set by the admin reaches the shop, and so does a ban, at once.
        $this->admin('POST', "medicines/{$list[0]['id']}", ['schedule' => 'antibiotic'])->assertOk();
        $this->assertSame('antibiotic', DB::table('products')->where('id', $product->id)->value('schedule'));
        $this->admin('POST', "medicines/{$list[0]['id']}/price", ['mrp' => 36000, 'source' => 'কোম্পানির চিঠি'])->assertOk();
        $this->as('owner', 'GET', 'stock/prices')->assertJsonPath('news.0.mrp', 36000);
        $this->admin('POST', "medicines/{$list[0]['id']}", ['state' => 'banned'])->assertStatus(422);
        $this->admin('POST', "medicines/{$list[0]['id']}", ['state' => 'banned', 'state_source' => 'DGDA, পরীক্ষার আদেশ'])->assertOk();
        $this->sale([['product_id' => $product->id, 'qty' => 6]], 30000, ['rx' => $this->rx()], 'pharmacist')->assertStatus(422);
        // Asking for a medicine, and joining it with the one that is there already.
        $mine = $this->as('owner', 'POST', 'products', ['name' => 'Napa test', 'strength' => '500 mg', 'form' => 'tablet', 'strip_size' => 10, 'box_size' => 500, 'schedule' => 'otc', 'ingredients' => [['name' => 'Paratestamol', 'strength' => '500 mg']]])->assertOk()->json();
        $asked = $this->admin('GET', 'asked')->assertOk()->json('asked');
        if ($asked !== []) {
            $into = DB::table('medicines')->where('brand', 'Napatest')->value('id');
            $this->admin('POST', "asked/{$asked[0]['id']}", ['into' => $into])->assertOk();
            $this->assertSame((int) $into, (int) DB::table('products')->where('name', '!=', 'Azitest')->where('shop_id', $this->shop)->value('medicine_id'));
        }
        $this->assertNotEmpty($mine);
        // Looking into a shop needs the owner's yes, for a day, and stands in the history of the shop.
        $this->admin('GET', "shops/$this->shop/support")->assertForbidden();
        $this->as('owner', 'POST', 'support', ['on' => true])->assertOk();
        $seen = json_encode($this->admin('GET', "shops/$this->shop/support")->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('রহিম', $seen);
        $this->enterShop($this->shop);
        $this->assertSame(1, Shop::table('audits')->where('action', 'support.look')->count());
        $this->travel(25)->hours();
        $this->admin('GET', "shops/$this->shop/support")->assertForbidden();
        $this->admin('GET', 'look')->assertOk()->assertJsonStructure(['brand', 'channels', 'switches', 'news', 'history']);
        $this->admin('GET', 'shops')->assertOk();
        $rules = $this->admin('GET', 'rules')->assertOk()->json();
        $vat = collect($rules['laws'])->firstWhere('key', 'vat');
        $this->admin('POST', 'laws', ['key' => 'vat', 'value' => $vat['value'], 'starts' => '2027-07-01'])->assertStatus(422);
        $this->admin('POST', 'laws', ['key' => 'vat', 'value' => $vat['value'], 'starts' => '2027-07-01', 'source' => 'পরীক্ষা'])->assertOk();
    }

    /** Test 20: without safety data the screens say that nothing is checked, and never that all is well. */
    public function test_20_without_safety_data_nothing_says_all_is_well(): void
    {
        $this->assertFalse($this->as('seller', 'GET', 'me')->json('safety.on'));
        $csv = tempnam(sys_get_temp_dir(), 's');
        file_put_contents($csv, "type,a,b,level,limits,text_bn,text_en\npair,testolum,otherum,1,,পরীক্ষার সতর্কতা,Test warning\n");
        $about = ['name' => 'Test', 'version' => '1', 'source' => 'x', 'licence' => 'y', 'dated' => '2026-01-01'];
        try {
            Central::safety($csv, 's.csv', array_diff_key($about, ['licence' => 1]));
            $this->fail('A set without a licence was taken.');
        } catch (Fail $e) {
            $this->assertSame('REASON', $e->why);
        }
        Central::useSafety(Central::safety($csv, 's.csv', $about));
        $this->as('seller', 'GET', 'me')->assertJsonPath('safety.on', true)->assertJsonPath('safety.version', '1');
        $a = $this->product(['name' => 'Testol']);
        $b = $this->product(['name' => 'Other']);
        $this->batch($a, 10, '01/2029', 1000);
        $this->batch($b, 10, '01/2029', 1000);
        $this->sale([['product_id' => $a, 'qty' => 1], ['product_id' => $b, 'qty' => 1]], 200, [], 'seller')->assertStatus(422)->assertJsonPath('error.code', 'SAFETY_STOP');
        unlink($csv);
    }

    public function test_somebody_who_leaves_is_out_at_once_and_settings_are_the_owners(): void
    {
        $id = $this->as('owner', 'POST', 'staff', ['name' => 'নতুন', 'roles' => ['seller'], 'pin' => '482913'])->assertOk()->json('id');
        $this->as('owner', 'POST', 'staff', ['name' => 'x', 'roles' => ['owner']])->assertStatus(422);
        $this->as('owner', 'POST', 'staff', ['name' => 'x', 'roles' => ['pharmacist'], 'pharmacist' => true])->assertStatus(422);
        $login = $this->postJson('/api/v1/pin', ['staff' => $id, 'pin' => '482913'], ['Authorization' => "Bearer .$this->deviceToken"])->json('login');
        $this->as('manager', 'POST', "staff/$id/leave")->assertForbidden();
        $this->as('owner', 'POST', "staff/$id/leave")->assertOk();
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer $login.$this->deviceToken"])->assertUnauthorized();
        $this->postJson('/api/v1/pin', ['staff' => $id, 'pin' => '482913'], ['Authorization' => "Bearer .$this->deviceToken"])->assertUnauthorized();
        $this->as('manager', 'POST', 'settings', ['return_days' => 90])->assertForbidden();
        $this->as('owner', 'POST', 'settings', ['return_days' => 9, 'sounds' => false, 'nonsense' => 1])->assertOk();
        $this->as('owner', 'GET', 'me')->assertJsonPath('settings.return_days', 9)->assertJsonPath('settings.sounds', false)->assertJsonMissingPath('settings.nonsense');
        $this->as('owner', 'GET', 'history?action=settings')->assertOk()->assertJsonPath('history.0.after.return_days', 9);
        $this->as('seller', 'POST', 'feedback', ['kind' => 'complaint', 'text' => 'দেরি হয়েছে'])->assertOk();
        $f = $this->as('owner', 'GET', 'feedback')->json('feedback.0.id');
        $this->as('seller', 'POST', 'feedback', ['id' => $f, 'solution' => 'x'])->assertForbidden();
        $this->as('owner', 'POST', 'feedback', ['id' => $f, 'solution' => 'কথা হয়েছে'])->assertOk();
    }

    public function test_a_quiet_five_minutes_is_not_a_failure(): void
    {
        config(['pharmacy.site_url' => 'https://site.test', 'pharmacy.tool_secret' => str_repeat('a', 64)]);
        $task = collect(app(Schedule::class)->events())->first(fn ($e): bool => $e->description === 'site');
        $task->run(app());
        $this->assertSame(0, $task->exitCode);
    }
}
