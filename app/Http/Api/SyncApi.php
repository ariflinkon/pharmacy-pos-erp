<?php

namespace App\Http\Api;

use App\Domain\Calc;
use App\Services\Bills;
use App\Services\Opening;
use App\Services\SafetyData;
use App\Services\Selling;
use App\Services\Shifts;
use App\Services\Wants;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** What the counter keeps to work a whole day without internet, and the bills it made meanwhile. */
final class SyncApi
{
    private const PRODUCT = ['id', 'medicine_id', 'name', 'name_bn', 'generic', 'ingredients', 'same_key', 'strength', 'form', 'release', 'company', 'kind', 'schedule', 'cold', 'strip_size', 'box_size', 'breakable', 'state', 'mrp', 'discount_bp', 'no_discount', 'no_return', 'vat_bp', 'sold', 'active'];

    /** Everything of this shop that changed since the last time. Cost is never part of it. */
    public function pull(Request $r): array
    {
        $since = ctype_digit((string) $r->query('since')) ? gmdate('Y-m-d H:i:s', max(0, (int) $r->query('since') - 5)) : null;
        $now = now()->timestamp;
        $branch = Shop::branch();
        $changed = fn ($q, string $column) => $since === null ? $q : $q->where($column, '>=', $since);
        if (Shop::device() !== null) {
            $off = ctype_digit((string) $r->query('clock')) ? (int) $r->query('clock') - $now : 0;
            Shop::table('devices')->where('id', Shop::device()->id)->update(['seen_at' => now(), 'clock_off' => $off]);
        }
        $products = $changed(Shop::table('products'), 'changed_at')->get(self::PRODUCT)->map(function (object $p): array {
            $p->ingredients = json_decode($p->ingredients ?? '[]', true);

            return (array) $p;
        })->all();
        // A batch with nothing left is told once, so the counter can drop it.
        $stock = $changed(Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.branch_id' => $branch, 'stock.place' => 'shelf']), 'stock.changed_at')
            ->when($since === null, fn ($q) => $q->where('stock.qty', '>', 0))->get(['batches.id', 'batches.product_id', 'batches.batch_no', 'batches.exp', 'batches.mrp', 'batches.pack', 'batches.strip_size', 'batches.box_size', 'batches.state', 'stock.qty', 'stock.loose'])->all();
        $states = $since === null ? [] : Shop::table('batches')->where('changed_at', '>=', $since)->get(['id', 'state', 'mrp'])->all();

        return ['now' => $now, 'full' => $since === null, 'products' => $products, 'stock' => $stock, 'batches' => $states,
            'codes' => Shop::table('product_codes')->get(['code', 'product_id'])->all(), 'shelves' => Shop::table('shelves')->where('branch_id', $branch)->get(['id', 'kind', 'name', 'x', 'y', 'w', 'h', 'parent_id'])->all(),
            'places' => Shop::table('product_shelves')->join('shelves', 'shelves.id', '=', 'product_shelves.shelf_id')->where('shelves.branch_id', $branch)->get(['product_id', 'shelf_id'])->all(),
            'lookalikes' => DB::table('lookalikes')->get(['a', 'b', 'kind'])->all(), 'groups' => Shop::table('groups')->where('active', true)->get(['id', 'name', 'kind', 'discount_bp'])->all(),
            'discounts' => Shop::table('discounts')->where('active', true)->get(['scope', 'value', 'bp', 'starts', 'ends'])->all(), 'vat' => \App\Services\Platform::law('vat', Shop::day())->value ?? ['medicine_bp' => 0, 'other_bp' => 0],
            'banned' => DB::table('medicines')->whereIn('state', ['banned', 'recalled'])->pluck('id')->all(), 'safety' => SafetyData::state(),
            'last_memo' => Shop::counterId() === null ? null : (int) Shop::get('counters', Shop::counterId())->last_memo, 'shift' => ($s = Shifts::current()) === null ? null : ['id' => $s->id, 'uuid' => $s->uuid, 'opened_at' => $s->opened_at, 'staff_id' => $s->staff_id],
            'pharmacist_on' => Shop::table('duties')->join('staff', 'staff.id', '=', 'duties.staff_id')->where(['duties.branch_id' => $branch, 'staff.pharmacist' => true])->whereIn('duties.kind', ['work', 'night'])->whereNull('duties.to_at')->exists()];
    }

    /** The central list, in pages, small: the counter keeps all of it to search without internet. */
    public function medicines(Request $r): array
    {
        $after = (int) $r->query('after');
        $since = ctype_digit((string) $r->query('since')) ? gmdate('Y-m-d H:i:s', (int) $r->query('since')) : null;
        $rows = DB::table('medicines')->leftJoin('companies', 'companies.id', '=', 'medicines.company_id')->where('medicines.id', '>', $after)->whereNull('merged_into')
            ->where(fn ($q) => $q->where('approved', true)->orWhere('asked_by_shop', Shop::id()))->when($since, fn ($q) => $q->where('changed_at', '>=', $since))->orderBy('medicines.id')->limit(5000)
            ->get(['medicines.id', 'brand', 'brand_bn', 'generic', 'strength', 'form', 'release', 'companies.name', 'schedule', 'cold', 'strip_size', 'box_size', 'same_key', 'state', 'kind', 'breakable']);

        // Rows as lists: a third of the size.
        return ['rows' => $rows->map(fn (object $m): array => array_values((array) $m))->all(), 'next' => $rows->count() === 5000 ? $rows->last()->id : null, 'now' => now()->timestamp];
    }

    /** Safety rules for the medicines of this shop, for a warning without internet. */
    public function rules(): array
    {
        $set = SafetyData::active();
        if ($set === null) {
            return ['state' => SafetyData::state(), 'rules' => []];
        }
        $names = Shop::table('products')->whereNotNull('ingredients')->pluck('ingredients')->flatMap(fn (string $i): array => array_map(fn (array $one): string => mb_strtolower(trim($one['name'])), json_decode($i, true) ?: []))->unique()->values()->all();

        return ['state' => SafetyData::state(), 'rules' => SafetyData::shape(DB::table('safety_rules')->where('set_id', $set->id)->whereIn('a', $names)->limit(50000)->get()->all())];
    }

    /** Things done offline, in the order they happened. Each one stands alone: one refused bill does not hold up the others. */
    public function push(Request $r): array
    {
        $done = [];
        foreach (array_slice((array) $r->input('ops'), 0, 50) as $op) {
            $uuid = (string) ($op['uuid'] ?? '');
            try {
                $done[] = ['uuid' => $uuid, 'ok' => true, 'answer' => $this->one((string) ($op['type'] ?? ''), ['uuid' => $uuid] + (array) ($op['data'] ?? []))];
            } catch (Fail $e) {
                $done[] = ['uuid' => $uuid, 'ok' => false, 'error' => ['code' => $e->why, 'bn' => $e->bn, 'en' => $e->en] + $e->data];
            } catch (Throwable $e) {
                Log::error('Offline work was not taken: '.$e::class.' '.$e->getFile().':'.$e->getLine());
                $done[] = ['uuid' => $uuid, 'ok' => false, 'retry' => true, 'error' => ['code' => 'SERVER', 'bn' => 'সার্ভারে সমস্যা, পরে আবার পাঠানো হবে।', 'en' => 'The server had a problem. It will be sent again.']];
            }
        }

        return ['done' => $done, 'now' => now()->timestamp];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function one(string $type, array $data): array
    {
        $late = ['offline' => true];
        [$right, $do] = match ($type) {
            'sale' => ['sell', fn (): array => Selling::sell($late + $data)],
            'return' => ['undo.ask', fn (): array => Bills::back($late + $data)],
            'due' => ['pay', fn (): array => \App\Services\Dues::take($late + $data)],
            'want' => ['sell', fn (): array => Wants::add($data)],
            'shift.open' => ['pay', fn (): array => Shifts::open((int) ($data['cash'] ?? 0), $data['uuid'])],
            'shift.close' => ['pay', fn (): array => \App\Services\Once::run($data['uuid'], 'shift.close', fn (): array => Shifts::close((int) (Shop::table('shifts')->where('uuid', $data['shift'] ?? '')->value('id') ?? throw Fail::missing('shifts')), (int) ($data['counted'] ?? 0), (array) ($data['other'] ?? []), $data['reason'] ?? 'অফলাইনে বন্ধ করা হয়েছে'))],
            'opening' => ['stock.count', fn (): array => ['batch_id' => Opening::batch(Shop::get('products', $data['product_id'] ?? 0), $data)]],
            default => throw new Fail('UNKNOWN', 'অজানা কাজ।', 'Unknown work.'),
        };
        Roles::need($right);
        // Who did it is the person who was at the counter then, not the one signed in now.
        if (! empty($data['by']) && (int) $data['by'] !== (int) Shop::staff()->id) {
            $by = Shop::get('staff', $data['by']);
            $before = Shop::staff();
            Shop::enter(Shop::row(), $by, Shop::device(), Shop::branch());
            try {
                Roles::need($right);

                return $do();
            } finally {
                Shop::enter(Shop::row(), $before, Shop::device(), Shop::branch());
            }
        }

        return $do();
    }
}
