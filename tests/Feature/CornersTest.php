<?php

namespace Tests\Feature;

use App\Support\Shop;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Features that no other test touches with their own rule. The name begins with their number. */
class CornersTest extends TestCase
{
    public function test_f022_an_old_bill_again_with_the_stock_of_today(): void
    {
        $p = $this->product();
        $this->batch($p, 12, '03/2028', 1000);
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000, ['flags' => ['cold_pack' => true, 'other' => 1]])->assertOk();
        $bill = Shop::table('bills')->value('id');
        // F028: that an ice pack went along is written down, and nothing a browser makes up.
        $this->assertSame(['cold_pack' => true], array_intersect_key(json_decode(Shop::table('bills')->value('flags'), true), ['cold_pack' => 1, 'other' => 1]));
        $line = $this->as('seller', 'GET', "bills/$bill/again")->assertOk()->json('lines.0');
        $this->assertSame([$p, 10, 2], [$line['product_id'], (int) $line['qty'], $line['have']]);
    }

    public function test_f030_a_clinic_gets_a_challan_and_one_bill_for_the_month(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '03/2028', 1000, 700);
        $c = $this->as('owner', 'POST', 'customers', ['name' => 'নমুনা ক্লিনিক', 'phone' => '01712345678'])->json('id');
        $this->as('owner', 'PATCH', "customers/$c", ['name' => 'নমুনা ক্লিনিক', 'phone' => '01712345678', 'credit_limit' => 500000])->assertOk();
        $this->as('owner', 'POST', 'sales', ['uuid' => (string) Str::uuid(), 'kind' => 'wholesale', 'customer' => ['id' => $c], 'lines' => [['product_id' => $p, 'qty' => 20]], 'payments' => [['method' => 'due', 'amount' => 2000]]])->assertOk();
        foreach (["customers/$c/monthly?month=2026-12", 'bills/'.Shop::table('bills')->value('id').'/challan'] as $paper) {
            $this->assertStringStartsWith('%PDF', (string) $this->as('owner', 'GET', $paper)->assertOk()->getContent(), $paper);
        }
        $this->as('rider', 'GET', "customers/$c/monthly")->assertForbidden();
    }

    public function test_f059_f060_a_vital_medicine_that_ran_out_stands_first_and_the_season_is_seen(): void
    {
        $plain = $this->product(['name' => 'Plain']);
        $vital = $this->product(['name' => 'Vital', 'ved' => 'V']);
        $saline = $this->product(['name' => 'Saline']);
        $sell = function (int $product, int $qty, string $day): void {
            $this->travelTo("$day 06:00:00");
            $this->tokens = [];                                         // a login does not last for months
            $this->sale([['product_id' => $product, 'qty' => $qty]], $qty * 100)->assertOk();
        };
        // Last year twice as much saline went in the thirty days after this date as in the thirty before.
        $this->travelTo('2025-11-01 06:00:00');
        $this->batch($saline, 260, '03/2028', 1000);
        $this->batch($plain, 60, '03/2028', 1000);
        $this->batch($vital, 60, '03/2028', 1000);
        $sell($saline, 50, '2025-12-10');
        $sell($saline, 100, '2026-01-05');
        $sell($plain, 60, '2026-12-10');
        $sell($vital, 60, '2026-12-11');
        $sell($saline, 100, '2026-12-12');
        $this->travelTo('2026-12-24 06:00:00');
        $this->tokens = [];
        $rows = collect($this->as('owner', 'GET', 'tobuy')->assertOk()->json('groups'))->flatMap(fn (array $g): array => $g['rows'] ?? $g['lines'] ?? $g['items']);
        $this->assertSame('Vital', $rows->sortBy('rank')->first()['name']);
        $this->assertSame(200, $rows->firstWhere('name', 'Saline')['season']);
        $this->assertNull($rows->firstWhere('name', 'Plain')['season']);
    }

    public function test_f066_the_counter_sees_which_branch_has_it(): void
    {
        $p = $this->product();
        $second = $this->as('owner', 'POST', 'branches', ['name' => 'দ্বিতীয় শাখা'])->assertOk()->json('id') ?? Shop::table('branches')->max('id');
        Shop::within($this->shop, fn () => $this->batch($p, 30, '03/2028', 1000), (int) $second);
        $this->enterShop($this->shop);
        $there = collect($this->as('seller', 'GET', "products/$p/elsewhere")->assertOk()->json('branches'));
        $this->assertSame([['দ্বিতীয় শাখা', 30]], $there->where('qty', '>', 0)->map(fn (array $b): array => [$b['name'], (int) $b['qty']])->values()->all());
    }

    public function test_f097_f112_no_offer_and_no_bonus_on_an_antibiotic(): void
    {
        $plain = $this->product(['name' => 'Plain']);
        $anti = $this->product(['name' => 'Anti', 'schedule' => 'antibiotic']);
        $this->batch($plain, 50, '03/2028', 1000);
        $this->batch($anti, 50, '03/2028', 1000);
        $g = $this->as('owner', 'POST', 'groups', ['name' => 'সদস্য', 'kind' => 'retail', 'discount_bp' => 1000])->assertOk()->json('id') ?? Shop::table('groups')->value('id');
        $c = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678'])->json('id');
        $this->as('owner', 'PATCH', "customers/$c", ['name' => 'করিম', 'phone' => '01712345678', 'group_id' => $g])->assertOk();
        $this->as('owner', 'POST', 'settings', ['bonus_bp' => 200])->assertOk();
        $this->sale([['product_id' => $plain, 'qty' => 10], ['product_id' => $anti, 'qty' => 10]], 1900, ['customer' => ['id' => $c], 'rx' => $this->rx()])->assertOk();
        $this->assertSame([$plain => 100, $anti => 0], Shop::table('bill_lines')->orderBy('product_id')->pluck('discount', 'product_id')->map(fn ($v) => (int) $v)->all());
        $me = collect($this->as('owner', 'GET', 'wages?month=2026-12')->assertOk()->json('staff'))->firstWhere('sales', '>', 0);
        $this->assertSame([900, 18], [$me['sales'], $me['bonus']]);
    }

    public function test_f107_a_report_of_ones_own_shows_no_cost_to_those_who_may_not_see_it(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '03/2028', 1000, 700);
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000)->assertOk();
        $id = $this->as('owner', 'POST', 'own-reports', ['name' => 'আমার', 'source' => 'sales', 'columns' => ['day', 'name', 'qty', 'profit'], 'every' => 'day'])->assertOk()->json('id');
        $keys = array_column($this->as('owner', 'GET', "own-reports/$id")->assertOk()->json('sheets.0.columns'), 'key');
        $this->assertContains('profit', $keys);
        $this->as('seller', 'GET', "own-reports/$id")->assertForbidden();
        $this->as('owner', 'POST', 'own-reports', ['name' => 'x', 'source' => 'sales', 'columns' => ['nothing']])->assertStatus(422);
    }
}
