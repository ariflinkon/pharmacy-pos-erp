<?php

namespace Tests\Feature;

use App\Services\Care;
use App\Services\Door;
use App\Support\Shop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Buying, expiry, counting, claims, recalls and branches (F050 to F078). */
final class StockTest extends TestCase
{
    private function supplier(array $more = []): int
    {
        return Shop::insert('suppliers', $more + ['name' => 'নমুনা ফার্মা', 'credit_days' => 30, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function delivery(int $supplier, array $lines, array $more = [], string $role = 'owner')
    {
        return $this->as($role, 'POST', 'purchases', $more + ['uuid' => (string) Str::uuid(), 'supplier_id' => $supplier, 'invoice_no' => 'INV-'.random_int(1000, 9999), 'invoice_on' => '2026-12-24', 'lines' => $lines]);
    }

    /** Test 3 through the whole system: free goods and discount give the real cost of a piece. */
    public function test_a_delivery_gives_real_cost_and_debt(): void
    {
        $p = $this->product();
        $s = $this->supplier();
        $line = ['product_id' => $p, 'batch_no' => 'N1', 'exp' => '06/28', 'packs' => 10, 'free' => 1, 'per_pack' => 100, 'price' => 88000, 'discount_bp' => 200, 'mrp' => 120000, 'mrp_pack' => 100];
        $this->delivery($s, [$line])->assertOk()->assertJson(['total' => 862400]);
        $batch = Shop::table('batches')->where('batch_no', 'N1')->first();
        $this->assertSame([862400, 1100, '2028-06-30'], [$batch->cost_total, $batch->cost_qty, $batch->exp]);
        $this->assertSame(1100, $this->left($batch->id));
        $this->as('owner', 'GET', "suppliers/$s")->assertOk()->assertJson(['owed' => 862400]);
        // Part by cheque, which bounces, so the debt is open again.
        $pay = $this->as('owner', 'POST', 'debts/pay', ['supplier_id' => $s, 'amount' => 400000, 'cheque_no' => '77', 'cheque_on' => '2026-12-30'])->assertOk()->json('id');
        $this->assertSame(462400, \App\Services\Buying::owed($s));
        $this->as('owner', 'POST', "cheques/$pay", ['to' => 'bounced'])->assertOk();
        $this->assertSame(862400, \App\Services\Buying::owed($s));
        $this->as('owner', 'POST', "cheques/$pay", ['to' => 'passed'])->assertStatus(409);
        $this->as('owner', 'POST', 'debts/pay', ['supplier_id' => $s, 'amount' => 900000])->assertStatus(422);
        $l = Shop::table('purchase_lines')->value('id');
        $this->as('store', 'POST', 'purchases/back', ['line' => $l, 'qty' => 100, 'reason' => 'ভেজা বাক্স'])->assertOk()->assertJson(['amount' => 78400]);
        $this->assertBooks();
    }

    public function test_a_delivery_is_looked_at_before_it_is_taken(): void
    {
        $p = $this->product();
        $this->batch($p, 50, '2027-12-31', 1000, 700, no: 'OLD');
        $s = $this->supplier();
        $line = ['product_id' => $p, 'batch_no' => 'N1', 'exp' => '03/27', 'packs' => 1, 'per_pack' => 100, 'price' => 200000, 'mrp' => 1800];
        $codes = array_column($this->delivery($s, [$line], ['invoice_no' => 'A1'])->assertStatus(422)->assertJsonPath('error.code', 'LOOK')->json('error.warnings'), 'code');
        $this->assertEqualsCanonicalizing(['SHORT_EXPIRY', 'ABOVE_MRP', 'DEARER', 'NEW_MRP'], $codes);
        $this->assertSame(0, Shop::table('purchases')->count());
        $this->delivery($s, [$line], ['invoice_no' => 'A1', 'seen' => $codes])->assertOk();
        $this->delivery($s, [$line], ['invoice_no' => 'A1', 'seen' => $codes])->assertStatus(422)->assertJsonFragment(['code' => 'SAME_INVOICE']);
        // Test 12: the radar shows the medicine with both prices, and the old batch keeps its own.
        $this->as('owner', 'GET', 'stock/prices')->assertOk()->assertJsonPath('products.0.id', $p)->assertJsonCount(2, 'products.0.batches');
        $this->sale([['product_id' => $p, 'qty' => 10]], 1800)->assertOk();
        $this->assertBooks();
    }

    public function test_samples_expired_goods_and_recalled_batches_are_refused(): void
    {
        $p = $this->product();
        $s = $this->supplier();
        $line = ['product_id' => $p, 'batch_no' => 'N1', 'exp' => '06/28', 'packs' => 1, 'per_pack' => 100, 'price' => 7000, 'mrp' => 1000];
        $this->delivery($s, [['sample' => true] + $line])->assertStatus(422)->assertJsonPath('error.code', 'SAMPLE');
        $this->delivery($s, [['note' => 'Physician\'s sample, not for sale'] + $line])->assertStatus(422)->assertJsonPath('error.code', 'SAMPLE');
        $this->delivery($s, [['exp' => '11/26'] + $line])->assertStatus(422)->assertJsonPath('error.code', 'EXPIRED');
        $this->delivery($s, [['batch_no' => ''] + $line])->assertStatus(422)->assertJsonPath('error.code', 'NO_BATCH');
        $this->as('pharmacist', 'POST', 'recalls', ['product_id' => $p, 'batch_no' => 'N1', 'reason' => 'কোম্পানির চিঠি'])->assertOk();
        $this->delivery($s, [$line])->assertStatus(422)->assertJsonPath('error.code', 'RECALLED');
        $this->assertSame(0, Shop::table('purchases')->count());
    }

    /** Test 9 in the books: 1,200 back, 70% allowed. */
    public function test_a_claim_goes_its_way_and_leaves_the_loss(): void
    {
        $s = $this->supplier(['return_bp' => 10000]);
        $b = $this->batch($this->product(), 120, '2027-02-28', 15000, 10000);
        Shop::table('batches')->update(['supplier_id' => $s]);
        $id = $this->as('store', 'POST', 'claims', ['lines' => [['batch_id' => $b, 'qty' => 120]]])->assertOk()->json('ids.0');
        $this->assertSame([0, 120], [$this->left($b), $this->left($b, 'claim')]);
        $this->as('store', 'POST', "claims/$id", ['to' => 'granted', 'bp' => 7000])->assertStatus(403);
        $this->as('owner', 'POST', "claims/$id", ['to' => 'granted', 'bp' => 7000])->assertStatus(409);
        $this->as('store', 'POST', "claims/$id", ['to' => 'sent'])->assertOk();
        $this->as('store', 'POST', "claims/$id", ['to' => 'taken', 'taken_by' => 'করিম'])->assertOk()->assertJsonMissingPath('amount');
        $this->as('owner', 'POST', "claims/$id", ['to' => 'granted', 'bp' => 7000])->assertOk()->assertJson(['due' => 84000, 'loss' => 36000]);
        $this->as('owner', 'POST', "claims/$id", ['to' => 'settled', 'how' => 'money'])->assertOk()->assertJson(['received' => 84000, 'loss' => 36000]);
        $this->assertBooks();
    }

    /** Test 26: what is sold during a count is no difference. */
    public function test_a_count_is_right_while_the_shop_sells(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 50, '2027-12-31', 1000, 700);
        $shelf = Shop::insert('shelves', ['branch_id' => Shop::branch(), 'kind' => 'rack', 'name' => 'ক-১']);
        Shop::insert('product_shelves', ['product_id' => $p, 'shelf_id' => $shelf]);
        $count = $this->as('seller', 'POST', 'counts', ['shelf' => $shelf])->assertOk()->assertJsonMissingPath('lines.0.expected')->json('id');
        $this->sale([['product_id' => $p, 'qty' => 1]], 100)->assertOk();
        $this->as('seller', 'POST', "counts/$count", ['batch_id' => $b, 'counted' => 46])->assertOk();      // 49 in the books, 46 there
        $this->sale([['product_id' => $p, 'qty' => 1]], 100)->assertOk();
        $this->as('seller', 'POST', "counts/$count/finish")->assertOk();
        $this->assertSame(48, $this->left($b), 'Nothing changes before somebody approves.');
        $approval = Shop::table('approvals')->where('kind', 'count')->value('id');
        $this->as('manager', 'POST', "approvals/$approval/decide", ['yes' => true])->assertOk();
        $this->assertSame(45, $this->left($b));
        $this->assertBooks();
    }

    /** Test 14: a recall stops every branch and names everybody who has the batch. */
    public function test_a_recall_reaches_every_branch_and_buyer(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 100, '2027-12-31', 1000, 700, no: 'R9');
        $second = Door::makeBranch('দ্বিতীয়');
        $t = $this->as('store', 'POST', 'transfers', ['to_branch' => $second, 'send' => true, 'lines' => [['product_id' => $p, 'qty' => 30]]])->assertOk()->json('id');
        $this->sale([['product_id' => $p, 'qty' => 5]], 500, ['customer' => ['name' => 'রহিম', 'phone' => '01712345678']])->assertOk();
        $this->sale([['product_id' => $p, 'qty' => 2]], 200)->assertOk();
        $seen = $this->as('pharmacist', 'POST', 'recalls', ['product_id' => $p, 'batch_no' => 'R9', 'reason' => 'DGDA'])->assertOk()->assertJson(['sold_qty' => 7, 'left_qty' => 93]);
        $this->assertSame(['01712345678', null], collect($seen->json('sold'))->pluck('phone')->sortDesc()->values()->all());
        $this->sale([['product_id' => $p, 'qty' => 1]], 100)->assertStatus(409);
        $this->assertSame('sent', Shop::get('transfers', $t)->state);
        $this->assertBooks();
    }

    public function test_what_gets_lost_between_branches_shows(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 100, '2027-12-31', 1000, 700);
        $first = Shop::branch();
        $second = Door::makeBranch('দ্বিতীয়');
        $t = $this->as('owner', 'POST', 'transfers', ['to_branch' => $second, 'send' => true, 'lines' => [['product_id' => $p, 'qty' => 30]]])->json('id');
        $this->assertSame(30, $this->left($b, 'transit'));
        $line = Shop::table('transfer_lines')->value('id');
        $this->as('owner', 'POST', "transfers/$t", ['to' => 'got', 'figures' => [$line => 28]])->assertStatus(409);
        $this->withHeader('X-PH-Branch', (string) $second)->as('owner', 'POST', "transfers/$t", ['to' => 'got', 'figures' => [$line => 28]])->assertOk();
        $this->flushHeaders();
        $this->assertSame([70, 28], [(int) Shop::table('stock')->where(['branch_id' => $first, 'place' => 'shelf'])->value('qty'), (int) Shop::table('stock')->where(['branch_id' => $second, 'place' => 'shelf'])->value('qty')]);
        $this->assertTrue(Shop::table('notices')->where('key', "transfer.short:$t")->exists());
        $this->assertBooks();
    }

    public function test_expired_strips_leave_the_shelf_and_are_destroyed_with_a_witness(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 20, '2026-12-31', 1000, 700);
        $this->as('seller', 'GET', 'stock/expiry')->assertOk()->assertJson(['by_cost' => false])->assertJsonPath('batches.0.value', 2000);
        $this->travelTo('2027-01-01 03:00:00');
        $this->enterShop($this->shop);
        $this->assertSame(1, Care::holdExpired());
        $this->assertSame([0, 20], [$this->left($b), $this->left($b, 'held')]);
        $this->as('manager', 'POST', "batches/$b/hold", ['on' => false, 'reason' => 'ভুল'])->assertStatus(422);
        $in = ['method' => 'পোড়ানো', 'witness' => 'সালাম', 'lines' => [['batch_id' => $b, 'qty' => 20]]];
        $this->as('store', 'POST', 'destructions', ['witness' => ''] + $in)->assertStatus(422);
        $this->as('store', 'POST', 'destructions', $in)->assertOk()->assertJsonStructure(['waiting']);
        $this->assertSame(20, $this->left($b, 'held'));
        $id = $this->as('manager', 'POST', 'destructions', $in)->assertOk()->json('id');
        $this->assertSame(0, $this->left($b, 'held'));
        $png = UploadedFile::fake()->createWithContent('x.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $file = $this->as('store', 'POST', "files/destruction/$id", ['file' => $png])->assertOk()->json('id');
        $this->as('store', 'GET', "files/$file")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as('store', 'POST', "files/destruction/$id", ['file' => UploadedFile::fake()->createWithContent('x.png', '<?php echo 1;')])->assertStatus(422);
        $this->as('owner', 'DELETE', "files/$file")->assertOk();
        $this->assertBooks();
    }

    public function test_a_warm_fridge_names_the_batches_and_waits_for_the_pharmacist(): void
    {
        $p = $this->product(['name' => 'Coldol', 'cold' => true, 'form' => 'pen', 'strip_size' => 1]);
        $b = $this->batch($p, 5, '2027-12-31', 90000, 70000, 1);
        $fridge = Shop::insert('shelves', ['branch_id' => Shop::branch(), 'kind' => 'fridge', 'name' => 'ফ্রিজ']);
        $this->as('seller', 'POST', 'cold', ['shelf' => $fridge, 'tenths' => 45])->assertJson(['outside' => false]);
        $id = $this->as('seller', 'POST', 'cold', ['shelf' => $fridge, 'tenths' => 120])->assertJson(['outside' => true])->json('id');
        $this->as('store', 'POST', 'cold/decision', ['id' => $id, 'decision' => 'সরাও', 'hold' => [$b]])->assertStatus(403);
        $this->as('pharmacist', 'POST', 'cold/decision', ['id' => $id, 'decision' => 'আলাদা রাখা হলো', 'hold' => [$b]])->assertOk();
        $this->assertSame([0, 5], [$this->left($b), $this->left($b, 'held')]);
        $out = $this->as('seller', 'POST', 'outages')->json('id');
        $this->travel(150)->minutes();
        $this->as('seller', 'POST', 'outages', ['id' => $out])->assertJson(['minutes' => 150]);
        $this->assertTrue(Shop::table('notices')->where('key', "outage:$out")->exists());
    }

    /** Test 7 through the system: the days without stock do not count. */
    public function test_f063_a_sensor_writes_by_itself_and_says_it_once(): void
    {
        $fridge = $this->as('store', 'POST', 'shelves', ['kind' => 'fridge', 'name' => 'ফ্রিজ'])->json('id');
        $this->as('store', 'POST', 'links', ['kind' => 'sensor', 'id' => $fridge])->assertForbidden();
        $old = parse_url($this->as('owner', 'POST', 'links', ['kind' => 'sensor', 'id' => $fridge])->assertOk()->json('url'), PHP_URL_PATH).'/t';
        $to = parse_url($this->as('owner', 'POST', 'links', ['kind' => 'sensor', 'id' => $fridge])->assertOk()->json('url'), PHP_URL_PATH).'/t';
        $this->post($old, ['temp' => '4.5'])->assertStatus(410);
        $this->post($to, ['temp' => 'hot'])->assertStatus(422);
        foreach ([['4.5', true], ['4.62', false], ['11', true], ['11.4', false], ['5', true]] as [$degrees, $kept]) {
            $this->post($to, ['temp' => $degrees])->assertOk()->assertExactJson(['ok' => true, 'kept' => $kept]);
        }
        $this->travel(31)->minutes();
        $this->post($to, ['temp' => '5'])->assertJson(['kept' => true]);
        $this->enterShop($this->shop);
        $this->assertSame([45, 110, 50, 50], Shop::table('temperatures')->orderBy('id')->pluck('tenths')->all());
        $this->assertSame(1, Shop::table('notices')->where('key', 'like', 'temp:%')->count());
        $this->assertSame('sensor', Shop::table('temperatures')->value('source'));
    }

    public function test_what_to_buy_and_the_order_made_of_it(): void
    {
        $p = $this->product(['ved' => 'V']);
        $s = $this->supplier(['lead_days' => 3]);
        $b = $this->batch($p, 320, '2028-12-31', 1000, 700);
        Shop::table('batches')->update(['supplier_id' => $s]);
        $this->travelTo('2026-12-04 06:00:00');
        for ($d = 0; $d < 20; $d++) {
            $this->sale([['product_id' => $p, 'qty' => 12]], 1200)->assertOk();
            $this->travel(1)->days();
            $this->tokens = [];
        }
        $this->travelTo('2026-12-24 06:00:00');
        $line = $this->as('store', 'GET', 'tobuy')->assertOk()->json('groups.0.lines.0');
        $this->assertSame([$p, 80, 'V'], [$line['product_id'], $line['stock'], $line['ved']]);
        $this->assertGreaterThan(0, $line['packs']);
        $this->assertArrayNotHasKey('price', $line);
        $o = $this->as('store', 'POST', 'orders', ['supplier_id' => $s, 'lines' => [['product_id' => $p, 'packs' => 2, 'per_pack' => 100]]])->assertOk()->json('id');
        $this->as('store', 'POST', "orders/$o/step", ['to' => 'sent'])->assertOk();
        $this->delivery($s, [['product_id' => $p, 'batch_no' => 'N2', 'exp' => '12/28', 'packs' => 1, 'per_pack' => 100, 'price' => 7000, 'mrp' => 1000]], ['order_id' => $o, 'seen' => ['LESS']])->assertOk();
        $this->assertSame('part', Shop::get('orders', $o)->state);
        $this->assertBooks();
    }
}
