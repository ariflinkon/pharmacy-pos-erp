<?php

namespace Tests\Feature;

use App\Support\Shop;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** One shop never sees another, and nobody sees what the role does not allow. */
class IsolationTest extends TestCase
{
    public function test_every_table_belongs_to_a_shop_or_is_named_as_global(): void
    {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, Tenant::GLOBAL, true)) {
                $this->assertTrue(Schema::hasColumn($table, 'shop_id'), "$table has no shop_id and is not in Tenant::GLOBAL.");
            }
        }
    }

    /** Tables of a shop are opened with Shop::table(). These files may do otherwise, each for the reason beside it. */
    private const MAY_OPEN = [
        'Support/Shop.php',                                             // it is the door
        'Services/Door.php',                                            // the login token tells which shop it is
        'Services/Catalog.php',                                         // spreads a ban to all shops; insertOrIgnore with shop_id
        'Services/Stock.php', 'Services/Notices.php',                   // insertOrIgnore with shop_id
        'Services/Nightly.php',                                         // a sub-query that carries shop_id
        'Http/WebPages.php',                                            // ends the login whose token it holds
        'Services/Links.php',                                           // the token of a public link tells which shop it is
        'Services/Backup.php',                                          // compares whole databases
        'Services/Admin.php',                                           // counts of the super admin, no patient data
    ];

    public function test_no_code_opens_a_table_of_a_shop_past_the_door(): void
    {
        $tenant = array_diff(Schema::getTableListing(schemaQualified: false), Tenant::GLOBAL);
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            if (in_array($file->getRelativePathname(), self::MAY_OPEN, true)) {
                continue;
            }
            preg_match_all("/DB::table\\('([a-z_]+)'\\)/", $file->getContents(), $found);
            $this->assertSame([], array_values(array_intersect($found[1], $tenant)), $file->getRelativePathname().' opens a table of a shop without its shop.');
        }
    }

    public function test_every_address_names_the_right_it_needs(): void
    {
        foreach (Route::getRoutes() as $route) {
            $path = '/'.preg_replace(['/\{(key|book|kind|subject)\}/', '/\{\w+\}/'], ['sales', '1'], $route->uri());
            if (str_starts_with($route->uri(), 'api/v1/admin/')) {
                $this->assertContains('admin', $route->gatherMiddleware());
                $this->json($route->methods()[0], $path, [], ['X-PH' => '1'])->assertUnauthorized();
            } elseif (str_starts_with($route->uri(), 'api/v1/') && ! in_array($route->uri(), ['api/v1/boot', 'api/v1/pin', 'api/v1/pair'], true)) {
                $this->assertNotEmpty(array_filter($route->gatherMiddleware(), fn ($m): bool => is_string($m) && str_starts_with($m, 'enter:')), $route->uri().' needs no right.');
                $this->json($route->methods()[0], $path, [], ['X-PH' => '1'])->assertUnauthorized();
            }
        }
    }

    public function test_21_a_shop_gets_nothing_of_another_shop(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 50, '01/2028', 1000);
        $customer = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678'])->json('id');
        $patient = $this->as('owner', 'POST', "customers/$customer/patients", ['name' => 'রহিমা'])->json('id');
        $bill = $this->sale([['product_id' => $p, 'qty' => 10]], 1000)->json('id');
        $first = $this->shop;

        $this->shop = $this->makeShop(name: 'অন্য দোকান');
        foreach (["products/$p", "products/$p/same", "products/$p/elsewhere", "customers/$customer", "patients/$patient", "bills/$bill", "bills/$bill/again"] as $path) {
            $this->as('owner', 'GET', $path)->assertNotFound();
        }
        $this->sale([['product_id' => $p, 'qty' => 1]], 100)->assertNotFound();
        $this->as('owner', 'POST', 'returns', ['bill_id' => $bill, 'kind' => 'void', 'reason' => 'x'])->assertNotFound();
        $this->as('owner', 'POST', 'dues', ['customer_id' => $customer, 'amount' => 100, 'method' => 'cash'])->assertNotFound();
        $this->as('owner', 'GET', 'customers?q=01712345678')->assertOk()->assertJsonCount(0, 'customers');
        $pull = $this->as('owner', 'GET', 'sync/pull')->assertOk();
        $this->assertSame([[], []], [$pull->json('products'), $pull->json('stock')]);
        // A branch of another shop in the header is refused as well.
        $branch = DB::table('branches')->where('shop_id', $first)->value('id');
        $token = $this->tokens['owner'.Shop::staff()->id];
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer $token.$this->deviceToken", 'X-PH-Branch' => (string) $branch])->assertNotFound();
        // And the database itself does not let a row of one shop name a row of another.
        $this->enterShop($this->shop);
        $this->expectException(\Illuminate\Database\QueryException::class);
        Shop::insert('stock', ['branch_id' => Shop::branch(), 'batch_id' => $b, 'product_id' => $p, 'place' => 'shelf', 'qty' => 1, 'changed_at' => now()]);
    }

    public function test_21_a_seller_gets_no_cost_no_profit_and_no_illness(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '01/2028', 1000, 777);
        $customer = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678'])->json('id');
        $patient = $this->as('seller', 'POST', "customers/$customer/patients", ['name' => 'রহিমা', 'consent' => true, 'health' => ['allergies' => ['Testolum'], 'conditions' => ['ডায়াবেটিস']]])->assertOk();
        $this->assertStringNotContainsString('ডায়াবেটিস', json_encode($patient->json(), JSON_UNESCAPED_UNICODE));
        $id = $patient->json('id');
        $bill = $this->sale([['product_id' => $p, 'qty' => 10]], 1000, [], 'seller')->assertOk()->json();
        foreach (['me', 'sync/pull', "products/$p", 'products', "bills/{$bill['id']}", 'bills', "customers/$customer", "patients/$id", 'customers?q=01712345678'] as $path) {
            $text = json_encode($this->as('seller', 'GET', $path)->assertOk()->json(), JSON_UNESCAPED_UNICODE);
            foreach (['"cost', 'cost_total', 'unit_cost', 'profit"', 'ডায়াবেটিস', '"health":{', '777', '"allergies'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, "$path tells a seller $secret");
            }
        }
        $this->as('pharmacist', 'GET', "patients/$id")->assertJsonPath('health.conditions.0', 'ডায়াবেটিস');
        $this->as('owner', 'GET', "patients/$id")->assertJsonMissingPath('health');
        $this->as('owner', 'GET', "products/$p")->assertJsonPath('batches.0.unit_cost', 78);
        $this->assertSame(1, Shop::table('patient_views')->where('patient_id', $id)->count());
        // The warning itself reaches the seller, and only a pharmacist goes past it.
        $lines = [['product_id' => $p, 'qty' => 1]];
        $this->sale($lines, 100, ['patient_id' => $id], 'seller')->assertStatus(422)->assertJsonPath('error.code', 'SAFETY_STOP');
        $answer = ['patient_id' => $id, 'safety' => [['rule' => 'allergy:testolum', 'reason' => 'চিকিৎসকের সঙ্গে কথা হয়েছে']]];
        $this->sale($lines, 100, $answer, 'seller')->assertStatus(422);
        $this->sale($lines, 100, $answer, 'pharmacist')->assertOk();
    }

    public function test_a_phone_and_an_illness_are_not_readable_in_the_database(): void
    {
        $customer = $this->as('owner', 'POST', 'customers', ['name' => 'করিম মিয়া', 'phone' => '01712345678', 'address' => 'মিরপুর'])->json('id');
        $this->as('pharmacist', 'POST', "customers/$customer/patients", ['name' => 'রহিমা', 'consent' => true, 'health' => ['conditions' => ['ডায়াবেটিস']]])->assertOk();
        $rows = json_encode([DB::table('customers')->get(), DB::table('patients')->get(), DB::table('audits')->get()], JSON_UNESCAPED_UNICODE);
        foreach (['করিম', '01712345678', 'মিরপুর', 'রহিমা', 'ডায়াবেটিস'] as $secret) {
            $this->assertStringNotContainsString($secret, $rows);
        }
        $this->as('owner', 'GET', 'customers?q=০১৭১২৩৪৫৬৭৮')->assertJsonPath('customers.0.name', 'করিম মিয়া');
    }

    public function test_pin_locks_after_five_wrong_tries_and_leaving_closes_the_door(): void
    {
        $seller = $this->staff('seller');
        \App\Services\Door::setPin((int) $seller->id, '৪৮২৯১৩');
        $go = fn (string $pin) => $this->postJson('/api/v1/pin', ['staff' => $seller->id, 'pin' => $pin], ['Authorization' => "Bearer .$this->deviceToken"]);
        $login = $go('482913')->assertOk()->json('login');
        $head = ['Authorization' => "Bearer $login.$this->deviceToken"];
        $this->getJson('/api/v1/me', $head)->assertOk()->assertJsonPath('staff.name', 'টেস্ট seller');
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer $login"])->assertUnauthorized();
        foreach (range(1, 5) as $n) {
            $go('111112')->assertUnauthorized();
        }
        $go('482913')->assertStatus(423);
        $this->travel(16)->minutes();
        $go('482913')->assertOk();
        $this->enterShop($this->shop);
        Shop::table('staff')->where('id', $seller->id)->update(['active' => false]);
        $this->getJson('/api/v1/me', $head)->assertUnauthorized();
        $this->assertStringNotContainsString('482913', json_encode(DB::table('staff')->get()));
    }

    public function test_a_cookie_alone_does_not_change_anything(): void
    {
        $this->as('owner', 'GET', 'me')->assertOk();
        $token = $this->tokens['owner'.Shop::staff()->id];
        $cookies = ['ph_in' => $token, 'ph_dev' => $this->deviceToken];
        $this->withUnencryptedCookies($cookies)->withCredentials()->getJson('/api/v1/me')->assertOk();
        $this->withUnencryptedCookies($cookies)->withCredentials()->postJson('/api/v1/customers', ['name' => 'x'])->assertForbidden();
        $this->withUnencryptedCookies($cookies)->withCredentials()->postJson('/api/v1/customers', ['name' => 'x'], ['X-PH' => '1'])->assertOk();
    }
}
