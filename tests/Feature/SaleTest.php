<?php

namespace Tests\Feature;

use App\Domain\Calc;
use App\Support\Shop;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaleTest extends TestCase
{
    public function test_1_a_strip_of_14_for_25_taka_never_brings_more_than_25(): void
    {
        $p = $this->product(['strip_size' => 14, 'box_size' => 28]);
        $b = $this->batch($p, 28, '01/2028', 2500, 2000);
        foreach ([[5, 892], [5, 892], [4, 714]] as [$qty, $total]) {
            $this->sale([['product_id' => $p, 'qty' => $qty]], $total)->assertOk()->assertJsonPath('total', $total);
        }
        $this->assertSame(2498, (int) Shop::table('bills')->sum('total'));
        $this->sale([['product_id' => $p, 'qty' => 14]], 2500)->assertOk();
        $this->assertSame(0, $this->left($b));
        $this->assertBooks();
    }

    public function test_2_first_expired_goes_first_each_batch_at_its_own_price(): void
    {
        $p = $this->product(['strip_size' => 1, 'box_size' => 1]);
        $a = $this->batch($p, 6, '03/2027', 1000, 850, no: 'A');
        $b = $this->batch($p, 10, '09/2027', 1200, 1020, no: 'B');
        $bill = $this->sale([['product_id' => $p, 'qty' => 10]], 10800)->assertOk()->assertJsonPath('total', 10800)->json();
        $this->assertSame([[$a, 6], [$b, 4]], array_map(fn (array $l): array => [$l['batch_id'], $l['qty']], $bill['lines']));
        $this->assertSame(1620, $bill['total'] - $bill['cost']);
        $this->assertBooks();
    }

    public function test_5_a_return_gives_back_what_was_paid_after_the_discount(): void
    {
        $x = $this->product(['strip_size' => 1, 'box_size' => 1]);
        $y = $this->product(['name' => 'Other', 'strip_size' => 1, 'box_size' => 1]);
        $b = $this->batch($x, 1, '01/2028', 20000);
        $this->batch($y, 1, '01/2028', 80000);
        $bill = $this->sale([['product_id' => $x, 'qty' => 1], ['product_id' => $y, 'qty' => 1]], 95000, ['discount_bp' => 500])->assertOk()->json();
        $this->as('owner', 'POST', 'returns', ['bill_id' => $bill['id'], 'reason' => 'ভুল', 'lines' => [['line_id' => $bill['lines'][0]['id'], 'qty' => 1]]])->assertOk()->assertJsonPath('amount', 19000)->assertJsonPath('bill.state', 'part_back');
        $this->assertSame(1, $this->left($b));
        $this->assertBooks();
    }

    public function test_6_the_drawer_at_the_end_of_the_day(): void
    {
        $p = $this->product(['strip_size' => 1, 'box_size' => 1]);
        $this->batch($p, 100, '01/2028', 1845000);
        $shift = $this->as('owner', 'POST', 'shift', ['cash' => 200000])->assertOk()->json();
        $sold = $this->sale([['product_id' => $p, 'qty' => 1]], 1845000)->assertOk()->json();
        $customer = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '০১৭১২৩৪৫৬৭৮', 'credit_limit' => 500000])->assertOk()->json();
        $this->as('owner', 'POST', 'dues', ['customer_id' => $customer['id'], 'amount' => 150000, 'method' => 'cash'])->assertOk()->assertJsonPath('as_advance', 150000);
        Shop::enter(Shop::row(), Shop::staff(), Shop::get('devices', $this->device->id));
        $drawer = \App\Services\Books::moneyFor('cash');
        \App\Services\Books::post('expense', [['6030', 60000], ['1000', -60000, 'money' => $drawer]]);
        \App\Services\Books::post('supplier', [['5000', 500000], ['1000', -500000, 'money' => $drawer]]);
        \App\Services\Books::post('return', [['4030', 19000], ['1000', -19000, 'money' => $drawer]]);
        // Nobody is told what should be there before counting.
        $this->as('cashier', 'GET', 'shift')->assertOk()->assertJsonMissingPath('shift.parts');
        $this->as('owner', 'POST', "shift/{$shift['id']}/close", ['counted' => 1610000])->assertStatus(422)->assertJsonPath('error.expected', 1616000)->assertJsonPath('error.difference', -6000);
        $this->as('owner', 'POST', "shift/{$shift['id']}/close", ['counted' => 1610000, 'reason' => 'খুচরা দিতে ভুল'])->assertOk()->assertJsonPath('expected', 1616000)->assertJsonPath('difference', -6000);
        $this->assertSame(1610000, (int) Shop::get('money_accounts', $drawer)->balance);
        $this->assertNotNull($sold);
    }

    public function test_10_random_days_keep_every_sum_equal(): void
    {
        mt_srand(7);
        $products = [];
        foreach (range(1, 6) as $n) {
            $strip = [1, 4, 6, 10, 14, 10][$n - 1];
            $products[] = $p = $this->product(['name' => "Med $n", 'strip_size' => $strip, 'box_size' => $strip * 10, 'schedule' => $n === 6 ? 'controlled' : 'otc', 'discount_bp' => $n * 100, 'cold' => $n === 2]);
            foreach (['03/2027', '08/2027'] as $k => $exp) {
                $this->batch($p, mt_rand(30, 200), $exp, mt_rand(500, 40000), mt_rand(300, 500), no: "N$n$k");
            }
        }
        $customer = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678', 'credit_limit' => 100000000])->json('id');
        $this->as('owner', 'POST', 'dues', ['customer_id' => $customer, 'amount' => 50000, 'method' => 'cash', 'as' => 'advance'])->assertOk();
        $bills = [];
        foreach (range(1, 25) as $n) {
            $lines = array_map(fn (int $i): array => ['product_id' => $products[$i], 'qty' => mt_rand(1, 8), 'discount_bp' => mt_rand(0, 800)], (array) array_rand($products, mt_rand(2, 4)));
            $in = ['uuid' => (string) Str::uuid(), 'lines' => $lines, 'discount' => mt_rand(0, 300), 'rx' => $this->rx(), 'customer' => ['id' => $customer], 'payments' => []];
            $total = $this->as('owner', 'POST', 'sales', $in + ['total' => -1])->assertStatus(409)->json('error.total');
            $cash = mt_rand(0, $total);
            $bkash = mt_rand(0, $total - $cash);
            $in['payments'] = [['method' => 'cash', 'amount' => $cash], ['method' => 'bkash', 'amount' => $bkash, 'trx_id' => "TRX00000$n"], ['method' => 'due', 'amount' => $total - $cash - $bkash]];
            $bills[] = $this->as('owner', 'POST', 'sales', $in)->assertOk()->json();
        }
        foreach (array_slice($bills, 0, 12) as $n => $bill) {
            $n % 3 === 0
                ? $this->as('owner', 'POST', 'returns', ['bill_id' => $bill['id'], 'kind' => 'void', 'reason' => 'ভুল বিল'])->assertOk()
                : $this->as('owner', 'POST', 'returns', ['bill_id' => $bill['id'], 'reason' => 'লাগেনি', 'lines' => array_map(fn (array $l): array => ['line_id' => $l['id'], 'qty' => mt_rand(0, $l['qty'])], $bill['lines'])]);
        }
        $this->as('owner', 'POST', 'dues', ['customer_id' => $customer, 'amount' => 70000, 'method' => 'cash'])->assertOk();
        $this->assertBooks();
        $this->assertGreaterThan(20, Shop::table('bills')->whereNotNull('memo_no')->count());
    }

    public function test_11_expiry_is_the_last_minute_of_the_month_in_dhaka(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 20, '01/2027', 1000);
        $this->travelTo('2027-01-31 17:59:59');
        $this->sale([['product_id' => $p, 'qty' => 1]], 100)->assertOk();
        $this->travelTo('2027-01-31 18:00:00');
        $this->sale([['product_id' => $p, 'qty' => 1]], 100)->assertStatus(422)->assertJsonPath('error.code', 'EXPIRED');
        // Not by naming the batch, and not as an offline bill made after midnight.
        $this->sale([['product_id' => $p, 'qty' => 1, 'batch_id' => $b, 'batch_reason' => 'x']], 100)->assertStatus(422)->assertJsonPath('error.code', 'EXPIRED');
        $late = ['uuid' => (string) Str::uuid(), 'type' => 'sale', 'data' => ['device_at' => 1801418400, 'lines' => [['product_id' => $p, 'qty' => 1, 'parts' => [['batch_id' => $b, 'qty' => 1]]]], 'payments' => [['method' => 'cash', 'amount' => 100]]]];
        $this->as('owner', 'POST', 'sync/push', ['ops' => [$late]])->assertOk()->assertJsonPath('done.0.error.code', 'EXPIRED');
        // One made before midnight that arrives later is taken.
        $late['data']['device_at'] = 1801418399;
        $this->as('owner', 'POST', 'sync/push', ['ops' => [['uuid' => (string) Str::uuid()] + $late]])->assertOk()->assertJsonPath('done.0.ok', true);
    }

    public function test_13_more_than_the_mrp_is_refused(): void
    {
        $p = $this->product();
        $this->batch($p, 20, '01/2028', 1000);
        $this->sale([['product_id' => $p, 'qty' => 10, 'price' => 1001]], 1001)->assertStatus(422)->assertJsonPath('error.code', 'ABOVE_MRP');
        $op = ['uuid' => (string) Str::uuid(), 'type' => 'sale', 'data' => ['device_at' => now()->timestamp, 'lines' => [['product_id' => $p, 'qty' => 10, 'price' => 1001]], 'payments' => [['method' => 'cash', 'amount' => 1001]]]];
        $this->as('owner', 'POST', 'sync/push', ['ops' => [$op]])->assertJsonPath('done.0.error.code', 'ABOVE_MRP');
        $this->sale([['product_id' => $p, 'qty' => 10, 'price' => 900]], 900)->assertOk();
    }

    public function test_15_cold_medicine_and_cut_strips_do_not_go_back_on_the_shelf(): void
    {
        $cold = $this->product(['name' => 'Insul', 'form' => 'vial', 'cold' => true, 'strip_size' => 1, 'box_size' => 1, 'breakable' => false]);
        $strip = $this->product();
        $c = $this->batch($cold, 5, '01/2028', 40000);
        $s = $this->batch($strip, 30, '01/2028', 1000);
        $bill = $this->sale([['product_id' => $cold, 'qty' => 1], ['product_id' => $strip, 'qty' => 14]], 41400)->assertOk()->json();
        $this->as('owner', 'POST', 'returns', ['bill_id' => $bill['id'], 'reason' => 'লাগেনি', 'lines' => array_map(fn (array $l): array => ['line_id' => $l['id'], 'qty' => $l['qty']], $bill['lines'])])->assertOk()->assertJsonPath('amount', 41400);
        $this->assertSame([4, 1], [$this->left($c), $this->left($c, 'held')]);
        $this->assertSame([26, 4], [$this->left($s), $this->left($s, 'held')]);
        $this->assertBooks();
    }

    public function test_17_an_antibiotic_needs_a_prescription_and_writes_the_register_itself(): void
    {
        $p = $this->product(['schedule' => 'antibiotic']);
        $this->batch($p, 50, '01/2028', 1000);
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000)->assertStatus(422)->assertJsonPath('error.code', 'NEEDS_RX');
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000, ['rx' => $this->rx(['doctor' => ''])])->assertStatus(422)->assertJsonPath('error.code', 'NEEDS_RX');
        $op = ['uuid' => (string) Str::uuid(), 'type' => 'sale', 'data' => ['device_at' => now()->timestamp, 'lines' => [['product_id' => $p, 'qty' => 10]], 'payments' => [['method' => 'cash', 'amount' => 1000]]]];
        $this->as('owner', 'POST', 'sync/push', ['ops' => [$op]])->assertJsonPath('done.0.error.code', 'NEEDS_RX');
        $this->assertSame(0, Shop::table('bills')->count());
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000, ['rx' => $this->rx()])->assertOk();
        $line = Shop::table('registers')->where('book', 'antibiotic')->sole();
        $this->assertSame([-10, 'out', 'রহিম', 'ডা. নমুনা'], [$line->qty, $line->direction, \App\Support\Vault::open($line->person), json_decode($line->was)->doctor]);
        $this->assertStringNotContainsString('রহিম', json_encode($line, JSON_UNESCAPED_UNICODE));
        // The number of the memo is written beside the line, as an inspector looks for it.
        $sheet = \App\Services\Compliance::register('antibiotic', Shop::today(), Shop::today());
        $this->assertSame(Shop::table('bills')->sole()->memo_no, $sheet['rows'][0][array_search('memo', array_column($sheet['columns'], 'key'), true)]);
        // A class that is not known counts as "needs a prescription".
        $q = $this->product(['name' => 'Unknown', 'schedule' => null]);
        $this->batch($q, 10, '01/2028', 1000);
        $this->sale([['product_id' => $q, 'qty' => 10]], 1000)->assertJsonPath('error.code', 'NEEDS_RX');
    }

    public function test_18_no_more_than_the_prescription_says(): void
    {
        $p = $this->product(['schedule' => 'antibiotic']);
        $this->batch($p, 50, '01/2028', 1000);
        $first = $this->sale([['product_id' => $p, 'qty' => 10]], 1000, ['rx' => $this->rx(['qty' => [$p => 14]])])->assertOk()->json();
        $this->sale([['product_id' => $p, 'qty' => 5]], 500, ['prescription_id' => $first['prescription_id']])->assertStatus(422)->assertJsonPath('error.code', 'RX_MORE');
        $this->assertSame(40, (int) Shop::table('stock')->sum('qty'));
        $this->sale([['product_id' => $p, 'qty' => 4]], 400, ['prescription_id' => $first['prescription_id']])->assertOk();
        $this->assertSame('given', Shop::get('prescriptions', $first['prescription_id'])->state);
    }

    public function test_19_the_controlled_register_always_shows_what_is_there(): void
    {
        $p = $this->product(['schedule' => 'controlled']);
        $b = $this->batch($p, 50, '01/2028', 1000);
        $bill = $this->sale([['product_id' => $p, 'qty' => 13]], 1300, ['rx' => $this->rx()])->assertOk()->json();
        $balance = fn (): int => (int) Shop::table('registers')->where('book', 'controlled')->orderByDesc('no')->value('balance');
        $this->assertSame([37, 37], [$balance(), $this->left($b)]);
        $this->as('owner', 'POST', 'returns', ['bill_id' => $bill['id'], 'kind' => 'void', 'reason' => 'ভুল', 'never_left' => true])->assertOk();
        $this->assertSame([50, 50], [$balance(), $this->left($b)]);
        $this->sale([['product_id' => $p, 'qty' => 1]], 100, ['rx' => $this->rx(['bmdc' => ''])])->assertStatus(422)->assertJsonPath('error.controlled', true);
        $this->assertBooks();
    }

    public function test_24_two_counters_offline_sell_the_same_strip_and_no_bill_is_lost(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 6, '01/2028', 1000, 700);
        $op = fn (int $qty): array => ['uuid' => (string) Str::uuid(), 'type' => 'sale', 'data' => ['device_at' => now()->timestamp, 'lines' => [['product_id' => $p, 'qty' => $qty, 'parts' => [['batch_id' => $b, 'qty' => $qty]]]], 'payments' => [['method' => 'cash', 'amount' => $qty * 100]]]];
        $this->as('owner', 'POST', 'sync/push', ['ops' => [$op(5), $op(4)]])->assertJsonPath('done.0.ok', true)->assertJsonPath('done.1.ok', true);
        $this->assertSame(2, Shop::table('bills')->count());
        $this->assertSame(0, $this->left($b));
        $short = $this->as('store', 'GET', 'shortages')->assertOk()->json('shortages');
        $this->assertSame([3], array_column($short, 'qty'));
        $this->assertBooks();
        $other = $this->batch($p, 10, '06/2028', 1000, 720, no: 'B2');
        $this->as('store', 'POST', "shortages/{$short[0]['id']}", ['how' => 'batch', 'batch_id' => $other])->assertOk();
        $this->assertSame(7, $this->left($other));
        $this->assertSame(0, (int) Shop::table('journal_lines')->where('account', '1250')->sum('amount'));
        $this->assertBooks();
    }

    public function test_25_the_same_bill_five_times_is_one_bill(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '01/2028', 1000);
        $uuid = (string) Str::uuid();
        $ids = array_map(fn (): int => $this->sale([['product_id' => $p, 'qty' => 10]], 1000, ['uuid' => $uuid])->assertOk()->json('id'), range(1, 5));
        $this->assertCount(1, array_unique($ids));
        $this->assertSame([1, 40], [Shop::table('bills')->count(), (int) Shop::table('stock')->sum('qty')]);
    }

    public function test_a_trx_id_pays_once(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '01/2028', 1000);
        $pay = ['payments' => [['method' => 'bkash', 'amount' => 1000, 'trx_id' => 'abc123xyz']]];
        $this->sale([['product_id' => $p, 'qty' => 10]], 0, $pay)->assertOk();
        $this->sale([['product_id' => $p, 'qty' => 10]], 0, $pay)->assertStatus(409)->assertJsonPath('error.code', 'TRX_USED');
        $this->sale([['product_id' => $p, 'qty' => 10]], 0, ['payments' => [['method' => 'bkash', 'amount' => 1000]]])->assertJsonPath('error.code', 'TRX');
    }

    public function test_memo_numbers_carry_the_letter_of_the_counter(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '01/2028', 1000);
        $this->sale([['product_id' => $p, 'qty' => 1]], 100, ['memo_no' => 'A-000007'])->assertJsonPath('memo_no', 'A-000007');
        $this->sale([['product_id' => $p, 'qty' => 1]], 100, ['memo_no' => 'A-000007'])->assertJsonPath('memo_no', 'A-000008');
        $this->sale([['product_id' => $p, 'qty' => 1]], 100, ['memo_no' => 'Z-000001'])->assertJsonPath('memo_no', 'A-000009');
    }

    public function test_a_discount_above_the_limit_needs_the_owner(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '01/2028', 1000);
        $lines = [['product_id' => $p, 'qty' => 10]];
        $this->sale($lines, 900, ['discount_bp' => 1000], 'seller')->assertStatus(403)->assertJsonPath('error.code', 'NEEDS_APPROVAL');
        $ask = $this->as('seller', 'POST', 'approvals', ['kind' => 'discount', 'amount' => 100, 'summary' => 'ছাড়'])->assertOk()->json('id');
        $this->as('seller', 'POST', "approvals/$ask/decide", ['yes' => true])->assertForbidden();
        $this->sale($lines, 900, ['discount_bp' => 1000, 'approvals' => ['discount' => $ask]], 'seller')->assertForbidden();
        $this->as('owner', 'POST', "approvals/$ask/decide", ['yes' => true])->assertOk();
        $this->sale($lines, 900, ['discount_bp' => 1000, 'approvals' => ['discount' => $ask]], 'seller')->assertOk();
        // Used up.
        $this->sale($lines, 900, ['discount_bp' => 1000, 'approvals' => ['discount' => $ask]], 'seller')->assertForbidden();
        $this->sale($lines, 950, ['discount_bp' => 500], 'seller')->assertOk();
    }

    public function test_seller_and_cash_desk_apart(): void
    {
        Shop::set(['cashier_separate' => true]);
        $p = $this->product();
        $b = $this->batch($p, 50, '01/2028', 1000);
        $uuid = (string) Str::uuid();
        $this->as('seller', 'POST', 'sales/token', ['uuid' => $uuid, 'total' => 1000, 'lines' => [['product_id' => $p, 'qty' => 10]]])->assertOk()->assertJsonPath('token', '1');
        $this->assertSame(50, $this->left($b));
        $this->as('cashier', 'POST', 'sales', ['uuid' => $uuid])->assertForbidden();
        $bill = $this->as('cashier', 'POST', 'sales/pay', ['uuid' => $uuid, 'lines' => [['product_id' => $p, 'qty' => 1]], 'payments' => [['method' => 'cash', 'amount' => 1000]]])->assertOk()->assertJsonPath('state', 'paid')->assertJsonPath('seller.staff', 'টেস্ট seller')->json();
        $this->assertSame(40, $this->left($b));
        $this->as('seller', 'POST', "bills/{$bill['id']}/give")->assertOk();
        $this->as('seller', 'POST', "bills/{$bill['id']}/give")->assertStatus(409);
    }

    public function test_stock_is_entered_while_the_first_strip_is_sold(): void
    {
        $p = $this->product();
        $opening = ['uuid' => (string) Str::uuid(), 'batch_no' => 'X9', 'exp' => '05/2028', 'mrp' => 1000, 'qty' => 30];
        $this->sale([['product_id' => $p, 'qty' => 10, 'opening' => $opening]], 1000)->assertOk();
        $this->sale([['product_id' => $p, 'qty' => 10, 'opening' => $opening]], 1000)->assertOk();
        $this->assertSame(10, (int) Shop::table('stock')->sum('qty'));
        $this->assertBooks();
    }

    public function test_the_loose_pieces_in_the_drawer_follow_the_same_rule_as_the_strip_view(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 30, '01/2028', 1000);
        $loose = 0;
        foreach ([3, 4, 5, 10] as $qty) {
            $this->sale([['product_id' => $p, 'qty' => $qty]], $qty * 100)->assertOk();
            $loose = Calc::cutStrip($loose, $qty, 10);
            $this->assertSame($loose, (int) Shop::table('stock')->where('batch_id', $b)->value('loose'));
        }
    }
}
