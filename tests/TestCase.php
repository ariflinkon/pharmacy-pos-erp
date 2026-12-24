<?php

namespace Tests;

use App\Services\Books;
use App\Services\Door;
use App\Services\Opening;
use App\Support\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Every test runs on MariaDB, as the live server does: locks, isolation and collation differ elsewhere. */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected int $shop;

    protected object $device;

    protected string $deviceToken;

    /** @var array<string, string> tokens by role */
    protected array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-24 06:00:00');                         // noon in Dhaka
        $this->shop = $this->makeShop();
    }

    protected function tearDown(): void
    {
        Shop::leave();
        parent::tearDown();
    }

    protected function makeShop(string $plan = 'chain', string $name = 'টেস্ট ফার্মেসি'): int
    {
        $id = Door::makeShop($name, null, 'মালিক', ['demo' => $plan]);
        $this->enterShop($id);
        ['token' => $this->deviceToken, 'device' => $this->device] = Door::pair(Shop::branch(), (int) Shop::table('counters')->value('id'), 'টেস্ট');
        $this->tokens = [];

        return $id;
    }

    protected function enterShop(int $id): void
    {
        Shop::enter(DB::table('shops')->find($id));
        $staff = Shop::table('staff')->whereJsonContains('roles', 'owner')->first();
        Shop::enter(DB::table('shops')->find($id), $staff);
    }

    protected function staff(string $role, array $more = []): object
    {
        $id = Shop::table('staff')->whereJsonContains('roles', $role)->where('name', "টেস্ট $role")->value('id')
            ?? Shop::insert('staff', $more + ['name' => "টেস্ট $role", 'roles' => [$role], 'pharmacist' => $role === 'pharmacist', 'created_at' => now(), 'updated_at' => now()]);

        return Shop::get('staff', $id);
    }

    /** Calls the API as somebody with this role, at the paired counter. */
    protected function as(string $role, string $method, string $path, array $data = [], ?object $staff = null): TestResponse
    {
        $this->enterShop($this->shop);
        $staff ??= $role === 'owner' ? Shop::staff() : $this->staff($role);
        $device = Shop::table('devices')->where('id', $this->device->id)->first();
        $token = $this->tokens[$role.$staff->id] ??= Door::login($staff, $device);
        $answer = $this->json($method, "/api/v1/$path", $data, ['Authorization' => "Bearer $token.$this->deviceToken"]);
        $this->enterShop($this->shop);

        return $answer;
    }

    protected function product(array $more = []): int
    {
        // Every product has an ingredient of its own, or the warning "same ingredient twice" would stop the bill, and rightly so.
        $name = $more['name'] ?? 'Testol';

        return Shop::insert('products', $more + ['name' => $name, 'strength' => '500 mg', 'generic' => "{$name}um", 'ingredients' => [['name' => "{$name}um", 'strength' => '500 mg']], 'form' => 'tablet', 'schedule' => 'otc', 'strip_size' => 10, 'box_size' => 100, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Stock from before the software. cost is for one pack. */
    protected function batch(int $product, int $qty, string $exp, int $mrp, int $cost = 0, ?int $pack = null, string $no = 'B1'): int
    {
        $p = Shop::get('products', $product);

        return Books::tx(fn (): int => Opening::batch($p, ['batch_no' => $no, 'exp' => $exp, 'mrp' => $mrp, 'cost' => $cost, 'pack' => $pack ?? $p->strip_size, 'qty' => $qty]));
    }

    protected function sale(array $lines, int $total, array $more = [], string $role = 'owner'): TestResponse
    {
        return $this->as($role, 'POST', 'sales', $more + ['uuid' => (string) Str::uuid(), 'lines' => $lines, 'payments' => [['method' => 'cash', 'amount' => $total]]]);
    }

    protected function rx(array $more = []): array
    {
        return $more + ['doctor' => 'ডা. নমুনা', 'patient' => 'রহিম', 'date' => '2026-12-23', 'bmdc' => 'A-12345'];
    }

    protected function left(int $batch, string $place = 'shelf'): int
    {
        return (int) Shop::table('stock')->where(['batch_id' => $batch, 'place' => $place])->sum('qty');
    }

    /** Test 10: batches = stock = ledger, a bill = its payments, and the books balance. */
    protected function assertBooks(): void
    {
        $this->assertSame([], \App\Services\Nightly::differences(), 'The books do not agree.');
    }
}
