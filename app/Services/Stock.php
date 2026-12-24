<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;

/** Every piece that moves goes through move(): one batch, one ledger line, and for a controlled medicine one line in its register. */
final class Stock
{
    /** Where a batch lies: shelf is for sale, held is kept apart, claim waits for the company, transit is on its way to a branch. */
    public const PLACES = ['shelf', 'held', 'claim', 'transit'];

    /**
     * Must run inside a transaction. The row of the batch stays locked until the end of it, so two counters cannot sell the same strip.
     *
     * @param  array{type?: string, id?: int, note?: string, branch?: int, day?: string, person?: ?string, extra?: array<string, mixed>, value?: int}  $ref
     * @return int what these pieces cost, never negative
     */
    public static function move(int $batchId, int $qty, string $reason, string $place = 'shelf', array $ref = []): int
    {
        if ($qty === 0) {
            return 0;
        }
        $branch = $ref['branch'] ?? Shop::branch();
        $batch = self::batch($batchId);
        $key = ['branch_id' => $branch, 'batch_id' => $batchId, 'place' => $place];
        $row = Shop::table('stock')->where($key)->lockForUpdate()->first();
        if ($row === null) {
            DB::table('stock')->insertOrIgnore(['shop_id' => Shop::id(), 'product_id' => $batch->product_id, 'qty' => 0, 'changed_at' => now()] + $key);
            $row = Shop::table('stock')->where($key)->lockForUpdate()->first();
        }
        $after = $row->qty + $qty;
        if ($after < 0) {
            throw new Fail('NOT_ENOUGH', "মজুদে আছে {$row->qty}টি। পরিমাণ কমান বা অন্য ব্যাচ নিন।", "Only {$row->qty} left. Take fewer, or another batch.", 409,
                ['batch_id' => $batchId, 'product_id' => $batch->product_id, 'left' => $row->qty, 'asked' => -$qty]);
        }
        $value = Calc::worth($after, $batch->cost_total, $batch->cost_qty) - Calc::worth($row->qty, $batch->cost_total, $batch->cost_qty);
        $loose = $place !== 'shelf' || ! $batch->breakable ? 0 : min($after, $qty < 0 ? Calc::cutStrip($row->loose, -$qty, $batch->strip_size) : $row->loose + $qty % max(1, $batch->strip_size));
        // Loose pieces that make a whole strip again are still loose: a cut strip does not grow back.
        Shop::table('stock')->where('id', $row->id)->update(['qty' => $after, 'loose' => $loose, 'changed_at' => now()]);
        Shop::insert('stock_moves', ['branch_id' => $branch, 'batch_id' => $batchId, 'product_id' => $batch->product_id, 'place' => $place, 'qty' => $qty, 'value' => $value, 'after' => $after, 'reason' => $reason,
            'ref_type' => $ref['type'] ?? null, 'ref_id' => $ref['id'] ?? null, 'staff_id' => Shop::staffId(), 'note' => $ref['note'] ?? null, 'day' => $ref['day'] ?? Shop::day(), 'at' => now()]);
        if ($batch->schedule === 'controlled') {
            self::register('controlled', $qty, $batch, $ref + ['branch' => $branch, 'reason' => $reason, 'place' => $place]);
        }

        return abs($value);
    }

    /** From one place to another in the same branch, such as the shelf to "kept apart". */
    public static function shift(int $batchId, int $qty, string $from, string $to, string $reason, array $ref = []): int
    {
        $value = self::move($batchId, -$qty, $reason, $from, $ref);
        self::settle($value, self::move($batchId, $qty, $reason, $to, $ref), $batchId);

        return $value;
    }

    /** Each pile rounds its own worth, so moving between two piles can leave a poisha over. It goes to the books, never lost. */
    public static function settle(int $out, int $in, int $batch): void
    {
        if ($out !== $in) {
            Books::post('rounding', [['1200', $in - $out], ['5110', $out - $in]], 'batch', $batch);
        }
    }

    /**
     * One line in a register of the law. The books are per branch and numbered without gaps.
     *
     * @param  array<string, mixed>  $ref
     */
    public static function register(string $book, int $qty, object $batch, array $ref): void
    {
        $branch = $ref['branch'] ?? Shop::branch();
        Shop::table('branches')->where('id', $branch)->lockForUpdate()->first();       // one writer at a time, so no number is used twice
        $no = 1 + (int) Shop::table('registers')->where(['branch_id' => $branch, 'book' => $book])->max('no');
        $balance = $book === 'controlled' ? (int) Shop::table('stock')->where(['branch_id' => $branch, 'product_id' => $batch->product_id])->sum('qty') : null;
        Shop::insert('registers', ['branch_id' => $branch, 'book' => $book, 'no' => $no, 'direction' => $qty > 0 ? 'in' : 'out', 'product_id' => $batch->product_id, 'batch_id' => $batch->id, 'qty' => $qty, 'balance' => $balance,
            'was' => ['name' => $batch->name, 'strength' => $batch->strength, 'generic' => $batch->generic, 'form' => $batch->form, 'batch' => $batch->batch_no, 'exp' => $batch->exp, 'reason' => $ref['reason'] ?? null, 'place' => $ref['place'] ?? null] + ($ref['extra'] ?? []),
            'person' => Vault::lock($ref['person'] ?? null), 'ref_type' => $ref['type'] ?? null, 'ref_id' => $ref['id'] ?? null, 'staff_id' => Shop::staffId(), 'day' => $ref['day'] ?? Shop::day(), 'at' => now()]);
    }

    public static function batch(int $id): object
    {
        return Shop::table('batches')->join('products', 'products.id', '=', 'batches.product_id')->where('batches.id', $id)
            ->first(['batches.*', 'products.name', 'products.strength', 'products.generic', 'products.form', 'products.schedule', 'products.breakable', 'products.cold', 'products.kind', 'products.company']) ?? throw Fail::missing('batches');
    }

    /** Batches of a product that may be sold in this branch now. @return list<array<string, mixed>> */
    public static function sellable(int $product, ?int $branch = null): array
    {
        return Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.product_id' => $product, 'stock.branch_id' => $branch ?? Shop::branch(), 'stock.place' => 'shelf', 'batches.state' => 'active'])
            ->where('stock.qty', '>', 0)->orderByRaw('batches.exp is null, batches.exp, batches.id')->get(['batches.id', 'batches.exp', 'stock.qty', 'batches.mrp', 'batches.pack'])->map(fn (object $b): array => (array) $b)->all();
    }

    /**
     * Finds the batch, or makes it. The same number with another price or expiry is another batch.
     *
     * @param  array{batch_no: string, exp: ?string, mrp: int, pack: int, cost_total?: int, cost_qty?: int, supplier_id?: ?int, purchase_id?: ?int}  $in
     */
    public static function makeBatch(object $product, array $in): int
    {
        return Shop::insert('batches', ['product_id' => $product->id, 'batch_no' => $in['batch_no'], 'exp' => $in['exp'], 'mrp' => $in['mrp'], 'pack' => max(1, $in['pack']), 'strip_size' => $product->strip_size, 'box_size' => $product->box_size,
            'cost_total' => $in['cost_total'] ?? 0, 'cost_qty' => max(1, $in['cost_qty'] ?? 1), 'supplier_id' => $in['supplier_id'] ?? null, 'purchase_id' => $in['purchase_id'] ?? null, 'state' => 'active', 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
