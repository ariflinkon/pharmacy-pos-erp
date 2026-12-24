<?php

/*
 * Makes the chain of the demo as big as the speed target asks: 40,000 medicines, 500,000 bill lines, 10 branches.
 * Only for measuring. It copies rows as they are, so the ledgers of this database mean nothing.
 *
 *   DB_DATABASE=pharmacy_big php e2e/speed/crowd.php        (a copy of the database with the demo in it)
 */

use App\Services\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
str_ends_with(DB::getDatabaseName(), '_big') || exit("The name of the database has to end in _big.\n");

DB::statement('SET FOREIGN_KEY_CHECKS=0');
DB::statement('SET UNIQUE_CHECKS=0');
$shop = (int) DB::table('shops')->where('demo', 'chain')->value('id');
$columns = fn (string $t): array => DB::getSchemaBuilder()->getColumnListing($t);

// 40,000 medicines and, in the shop, 6,000 of them on the shelf.
$parts = ['ba', 'ce', 'do', 'fi', 'ga', 'lo', 'mi', 'no', 'pra', 'ro', 'sa', 'te', 'va', 'xi', 'zo', 'pi', 'ne', 'ku', 'he', 'lu'];
$rows = [];
for ($i = DB::table('medicines')->count(); $i < 40000; $i++) {
    $name = ucfirst($parts[$i % 20].$parts[intdiv($i, 20) % 20].$parts[intdiv($i, 400) % 20].['', 'n', 'x', 'l', 'r'][intdiv($i, 8000)]);
    $generic = ucfirst($parts[$i % 17].$parts[$i % 19].$parts[$i % 13]).'ine';
    $strength = [5, 10, 20, 50, 100, 250, 500][$i % 7].' mg';
    $ingredients = [['name' => $generic, 'strength' => $strength]];
    $rows[] = ['brand' => $name, 'generic' => $generic, 'ingredients' => json_encode($ingredients), 'same_key' => Catalog::sameKey($ingredients, 'tablet', ''), 'strength' => $strength, 'form' => 'tablet', 'release' => '',
        'kind' => 'medicine', 'schedule' => null, 'cold' => 0, 'strip_size' => 10, 'box_size' => 10, 'breakable' => 1, 'state' => 'active', 'source' => 'crowd', 'approved' => 1, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
}
foreach (array_chunk($rows, 1000) as $some) {
    DB::table('medicines')->insert($some);
}
$same = array_values(array_diff(array_intersect($columns('medicines'), $columns('products')), ['id']));
$list = implode(',', array_map(fn (string $c): string => "`$c`", $same));
DB::statement("INSERT INTO products (shop_id, medicine_id, name, mrp, discount_bp, no_discount, no_return, vat_bp, warranty_months, sold, active, $list) SELECT ?, id, brand, 5000, 0, 0, 0, 0, 0, 0, 1, $list FROM medicines WHERE source = 'crowd' ORDER BY id LIMIT 6000", [$shop]);

while (DB::table('branches')->where('shop_id', $shop)->count() < 10) {
    DB::table('branches')->insert(['shop_id' => $shop, 'name' => 'শাখা '.DB::table('branches')->where('shop_id', $shop)->count(), 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
}
$branches = DB::table('branches')->where('shop_id', $shop)->orderBy('id')->pluck('id')->all();
$first = array_slice($branches, 0, 3);
$case = 'CASE branch_id '.implode(' ', array_map(fn (int $b, int $i): string => "WHEN $b THEN ELT(1 + MOD(%k + $i, 10), ".implode(',', $branches).')', $first, array_keys($first))).' ELSE branch_id END';

// Batches and stock: each new product three batches in each branch.
DB::statement("INSERT INTO batches (shop_id, product_id, batch_no, exp, mrp, pack, strip_size, box_size, cost_total, cost_qty, state, changed_at, created_at, updated_at)
    SELECT p.shop_id, p.id, CONCAT('CRW-', n.n, '-', p.id), LAST_DAY(DATE_ADD(CURDATE(), INTERVAL MOD(p.id * 7 + n.n * 11, 36) MONTH)), 5000, 10, 10, 10, 40000, 100, 'ok', NOW(), NOW(), NOW()
    FROM products p JOIN (SELECT 1 n UNION SELECT 2 UNION SELECT 3) n WHERE p.shop_id = ? AND p.name IN (SELECT brand FROM medicines WHERE source = 'crowd')", [$shop]);
DB::statement("INSERT INTO stock (shop_id, branch_id, batch_id, product_id, place, qty, loose, changed_at)
    SELECT b.shop_id, br.id, b.id, b.product_id, 'shelf', 40, 0, NOW() FROM batches b JOIN branches br ON br.shop_id = b.shop_id WHERE b.shop_id = ? AND b.batch_no LIKE 'CRW-%'", [$shop]);

// The bills with everything that hangs on them, moved up in id each time.
$tables = ['bills' => [], 'bill_lines' => ['bill_id' => 'bills'], 'payments' => ['bill_id' => 'bills'], 'stock_moves' => [], 'journals' => [], 'journal_lines' => ['journal_id' => 'journals']];
$size = $count = $last = [];
foreach (array_keys($tables) as $t) {
    $last[$t] = $size[$t] = (int) DB::table($t)->max('id');
}
$have = DB::table('bill_lines')->where('shop_id', $shop)->count();
$times = (int) ceil((500000 - $have) / $have);
for ($k = 1; $k <= $times; $k++) {
    foreach ($tables as $t => $links) {
        $pick = array_map(fn (string $c): string => match (true) {
            $c === 'id' => 'id + '.($k * $size[$t]),
            isset($links[$c]) => "$c + ".($k * $size[$links[$c]]),
            $c === 'uuid' => 'UUID()', $c === 'memo_no' => "CONCAT('$k-', memo_no)", $c === 'token' => 'NULL', $c === 'trx_key' => 'NULL',
            $c === 'branch_id' => str_replace('%k', (string) $k, $case),
            $c === 'day' => 'day', default => "`$c`",
        }, $columns($t));
        DB::statement("INSERT INTO $t (".implode(',', array_map(fn (string $c): string => "`$c`", $columns($t))).') SELECT '.implode(',', $pick)." FROM $t WHERE shop_id = ? AND id <= ?", [$shop, $size[$t]]);
    }
    echo '.';
}
foreach (['bills', 'bill_lines', 'stock_moves', 'journal_lines', 'medicines', 'products', 'batches', 'stock'] as $t) {
    DB::statement("ANALYZE TABLE $t");
    echo "\n$t ", DB::table($t)->count();
}
echo "\n";
