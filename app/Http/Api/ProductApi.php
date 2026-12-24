<?php

namespace App\Http\Api;

use App\Services\Audit;
use App\Services\Books;
use App\Services\Catalog;
use App\Services\Opening;
use App\Services\Stock;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProductApi
{
    /** A search on the server for phones and reports. The counter searches in its own copy (ui/src/domain/search.ts). */
    public function list(Request $r): array
    {
        $find = addcslashes(trim((string) $r->query('q')), '%_\\');
        $rows = Shop::table('products')->when($find !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "$find%")->orWhere('name_bn', 'like', "$find%")->orWhere('generic', 'like', "%$find%")->orWhere('company', 'like', "$find%")))
            ->when($r->query('kind'), fn ($q) => $q->where('kind', $r->query('kind')))->when($r->query('schedule'), fn ($q) => $q->where('schedule', $r->query('schedule')))
            ->orderByDesc('sold')->orderBy('name')->offset(max(0, (int) $r->query('skip')))->limit(100)->get(['id', 'name', 'name_bn', 'generic', 'strength', 'form', 'company', 'kind', 'schedule', 'cold', 'strip_size', 'box_size', 'mrp', 'discount_bp', 'state', 'active', 'ved']);
        $have = Shop::table('stock')->where(['branch_id' => Shop::branch(), 'place' => 'shelf'])->whereIn('product_id', $rows->pluck('id'))->groupBy('product_id')->selectRaw('product_id, sum(qty) as q')->pluck('q', 'product_id');

        return ['products' => $rows->map(fn (object $p): array => (array) $p + ['qty' => (int) ($have[$p->id] ?? 0)])->all()];
    }

    /** One medicine on one page: batches, places, movements (F050). */
    public function show(int $id): array
    {
        $p = Shop::get('products', $id);
        $cost = Roles::may('cost');
        $batches = Shop::table('batches')->join('stock', 'stock.batch_id', '=', 'batches.id')->leftJoin('suppliers', 'suppliers.id', '=', 'batches.supplier_id')->where('batches.product_id', $id)->where('stock.qty', '>', 0)->orderByRaw('batches.exp is null, batches.exp')
            ->get(['batches.id', 'batches.batch_no', 'batches.exp', 'batches.mrp', 'batches.pack', 'batches.state', 'batches.state_reason', 'batches.cost_total', 'batches.cost_qty', 'batches.purchase_id', 'stock.branch_id', 'stock.place', 'stock.qty', 'stock.loose', 'suppliers.name as supplier'])
            ->map(function (object $b) use ($cost): array {
                $out = (array) $b;
                unset($out['cost_total'], $out['cost_qty']);

                return $cost ? $out + ['unit_cost' => \App\Domain\Calc::perPiece($b->cost_total, $b->cost_qty)] : $out;
            })->all();
        $moves = Shop::table('stock_moves')->leftJoin('staff', 'staff.id', '=', 'stock_moves.staff_id')->join('batches', 'batches.id', '=', 'stock_moves.batch_id')->where('stock_moves.product_id', $id)->orderByDesc('stock_moves.id')->limit(200)
            ->get(['stock_moves.id', 'stock_moves.branch_id', 'stock_moves.place', 'stock_moves.qty', 'stock_moves.after', 'stock_moves.reason', 'stock_moves.ref_type', 'stock_moves.ref_id', 'stock_moves.note', 'stock_moves.at', 'staff.name as by', 'batches.batch_no'])->all();
        $p->ingredients = json_decode($p->ingredients ?? '[]', true);

        return ['product' => (array) $p, 'batches' => $batches, 'moves' => $moves, 'codes' => Shop::table('product_codes')->where('product_id', $id)->pluck('code')->all(),
            'shelves' => Shop::table('product_shelves')->where('product_id', $id)->pluck('shelf_id')->all(), 'branches' => Shop::table('branches')->pluck('name', 'id')->all()];
    }

    /** From the central list, or the shop's own at once. What the shop adds also goes to the admin, who may put it in the central list (F011). */
    public function make(Request $r): array
    {
        return Books::tx(function () use ($r): array {
            if ($r->input('medicine_id')) {
                return ['id' => Catalog::ensure((int) $r->input('medicine_id'))->id];
            }
            $in = Catalog::clean($r->all());
            $same = Shop::table('products')->where('name', $in['name'])->where('form', $in['form'])->where(fn ($q) => $in['strength'] === null ? $q->whereNull('strength') : $q->where('strength', $in['strength']))->first();
            if ($same !== null && ! $r->boolean('anyway')) {
                throw new Fail('SAME_PRODUCT', 'এই ওষুধ আগে থেকেই তালিকায় আছে।', 'This medicine is already in the list.', 409, ['product_id' => $same->id]);
            }
            if (in_array($in['kind'], ['allopathic', 'unani', 'ayurvedic', 'herbal', 'homeopathic'], true)) {
                $company = $in['company'] === null ? null : (DB::table('companies')->where('name', $in['company'])->value('id') ?? DB::table('companies')->insertGetId(['name' => $in['company']]));
                $medicine = DB::table('medicines')->insertGetId(['brand' => $in['name'], 'brand_bn' => $in['name_bn'], 'generic' => $in['generic'], 'ingredients' => json_encode($in['ingredients']), 'same_key' => $in['same_key'], 'strength' => $in['strength'], 'form' => $in['form'], 'release' => $in['release'], 'company_id' => $company, 'kind' => $in['kind'],
                    // The class is what a shop says until the admin has looked. Unknown counts as "needs a prescription".
                    'schedule' => $in['schedule'] === 'otc' ? null : $in['schedule'], 'cold' => $in['cold'], 'strip_size' => $in['strip_size'], 'box_size' => $in['box_size'], 'breakable' => $in['breakable'], 'source' => 'shop', 'asked_by_shop' => Shop::id(), 'approved' => false, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $id = Catalog::ensure((int) $medicine)->id;
            } else {
                $id = Shop::insert('products', $in + ['changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $extra = $this->own($r);
            $extra !== [] && Shop::table('products')->where('id', $id)->update($extra);
            Audit::add('product.make', 'products', $id, null, ['name' => $in['name']]);

            return ['id' => $id];
        });
    }

    /** What a shop may decide itself for a medicine of the central list. What the medicine is stays with the central list. @return array<string, mixed> */
    private function own(Request $r): array
    {
        $set = [];
        foreach (['discount_bp' => 5000, 'warranty_months' => 240, 'lead_days' => 365, 'cover_days' => 365, 'safety_days' => 365, 'vat_bp' => 5000] as $key => $most) {
            if ($r->has($key)) {
                $set[$key] = $r->input($key) === null ? ($key === 'discount_bp' || $key === 'warranty_months' ? 0 : null) : max(0, min($most, (int) $r->input($key)));
            }
        }
        foreach (['no_discount', 'no_return', 'active'] as $key) {
            $r->has($key) && $set[$key] = $r->boolean($key);
        }
        if ($r->has('ved')) {
            $set['ved'] = in_array($r->input('ved'), ['V', 'E', 'D'], true) ? $r->input('ved') : null;
        }
        if ($r->has('mrp')) {
            $set['mrp'] = $r->input('mrp') === null ? null : max(0, (int) $r->input('mrp'));
        }

        return $set;
    }

    public function save(Request $r, int $id): array
    {
        $p = Shop::get('products', $id);
        $set = $this->own($r);
        if ($p->medicine_id === null && $r->has('name')) {
            $set += Catalog::clean($r->all());
        } else {
            // The pack may differ from the central list in what this shop buys.
            foreach (['strip_size', 'box_size'] as $key) {
                $r->has($key) && $set[$key] = max(1, (int) $r->input($key));
            }
            if (($set['box_size'] ?? $p->box_size) % ($set['strip_size'] ?? $p->strip_size) !== 0) {
                throw new Fail('BAD_PRODUCT', 'এক বক্সে পুরো পাতা থাকতে হবে।', 'A box must hold whole strips.');
            }
        }
        Audit::update('products', $id, $set + ['changed_at' => now()->toDateTimeString()], 'product.save');

        return $this->show($id);
    }

    /** An unknown code is taught once and remembered (F008). */
    public function learn(Request $r, int $id): array
    {
        $code = trim((string) $r->input('code'));
        preg_match('/^[\x21-\x7e]{4,60}$/', $code) || throw new Fail('BAD_CODE', 'কোডটি পড়া যায়নি, আবার স্ক্যান করুন।', 'The code could not be read. Scan again.');
        $have = Shop::table('product_codes')->where('code', $code)->first();
        if ($have !== null && (int) $have->product_id !== $id) {
            throw new Fail('CODE_TAKEN', 'এই কোড আরেকটি পণ্যের: '.Shop::get('products', $have->product_id)->name, 'This code belongs to '.Shop::get('products', $have->product_id)->name, 409, ['product_id' => $have->product_id]);
        }
        $have ?? Shop::insert('product_codes', ['product_id' => Shop::get('products', $id)->id, 'code' => $code]);

        return ['ok' => true];
    }

    /** A code of our own for a product without one, to print on a label. */
    public function ownCode(int $id): array
    {
        Shop::get('products', $id);
        $code = Shop::table('product_codes')->where('product_id', $id)->value('code');
        if ($code === null) {
            $code = 'P'.str_pad((string) $id, 9, '0', STR_PAD_LEFT);
            Shop::insert('product_codes', ['product_id' => $id, 'code' => $code]);
        }

        return ['code' => $code];
    }

    public function opening(Request $r, int $id): array
    {
        $product = Shop::get('products', $id);

        return ['batch_id' => Books::tx(fn (): int => Opening::batch($product, $r->all()))];
    }

    /** Where this medicine is in the other branches, from the counter (F066). */
    public function elsewhere(int $id): array
    {
        Shop::get('products', $id);

        return ['branches' => Shop::table('stock')->join('branches', 'branches.id', '=', 'stock.branch_id')->join('batches', 'batches.id', '=', 'stock.batch_id')->where(['stock.product_id' => $id, 'stock.place' => 'shelf', 'batches.state' => 'active'])->where('stock.qty', '>', 0)
            ->where(fn ($q) => $q->whereNull('batches.exp')->orWhere('batches.exp', '>=', Shop::today()))->groupBy('branches.id', 'branches.name')->selectRaw('branches.id, branches.name, sum(stock.qty) as qty')->get()->map(fn (object $b): array => ['id' => $b->id, 'name' => $b->name, 'qty' => (int) $b->qty])->all()];
    }

    /** The same ingredients, strengths, form and release, or nothing (F005). */
    public function same(int $id): array
    {
        $p = Shop::get('products', $id);
        if ($p->same_key === null) {
            return ['products' => []];
        }

        return ['products' => Shop::table('products')->where('same_key', $p->same_key)->where('id', '!=', $id)->where('active', true)->whereIn('state', ['active', 'off_market'])->get(['id', 'name', 'strength', 'form', 'release', 'company', 'mrp', 'strip_size'])
            ->map(fn (object $s): array => (array) $s + ['qty' => array_sum(array_column(array_filter(Stock::sellable((int) $s->id), fn (array $b): bool => $b['exp'] === null || $b['exp'] >= Shop::today()), 'qty'))])->sortByDesc('qty')->values()->all()];
    }

    // ------------------------------------------------------------------ shelves

    public function shelves(): array
    {
        return ['shelves' => Shop::table('shelves')->where('branch_id', Shop::branch())->get()->all(), 'places' => Shop::table('product_shelves')->join('shelves', 'shelves.id', '=', 'product_shelves.shelf_id')->join('products', 'products.id', '=', 'product_shelves.product_id')->where('shelves.branch_id', Shop::branch())->get(['product_shelves.shelf_id', 'products.id', 'products.name', 'products.strength'])->all()];
    }

    public function saveShelf(Request $r): array
    {
        $kind = $r->input('kind');
        in_array($kind, ['rack', 'shelf', 'drawer', 'fridge'], true) || throw new Fail('BAD_KIND', 'ধরন বাছুন।', 'Choose the kind.');
        $name = trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'নাম লিখুন, যেমন ক-৩।', 'Write a name, such as A-3.');
        $row = ['kind' => $kind, 'name' => mb_substr($name, 0, 60), 'x' => max(0, min(40, (int) $r->input('x'))), 'y' => max(0, min(40, (int) $r->input('y'))), 'w' => max(1, min(24, (int) $r->input('w', 2))), 'h' => max(1, min(12, (int) $r->input('h', 1)))];
        if ($r->input('id')) {
            Shop::table('shelves')->where('id', Shop::get('shelves', $r->input('id'))->id)->update($row);

            return ['id' => (int) $r->input('id')];
        }

        return ['id' => Shop::insert('shelves', $row + ['branch_id' => Shop::branch()])];
    }

    public function dropShelf(int $id): array
    {
        Shop::get('shelves', $id);
        if (Shop::table('temperatures')->where('shelf_id', $id)->exists() || Shop::table('counts')->where('shelf_id', $id)->exists()) {
            throw new Fail('IN_USE', 'এই জায়গার গণনা বা তাপমাত্রার খাতা আছে, তাই মোছা যাবে না। নাম বদলান।', 'This place has counts or temperatures in the books and cannot be removed. Rename it.');
        }
        Shop::table('product_shelves')->where('shelf_id', $id)->delete();
        Shop::table('shelves')->where('id', $id)->delete();

        return ['ok' => true];
    }

    public function place(Request $r, int $id): array
    {
        Shop::get('products', $id);
        $mine = Shop::table('shelves')->where('branch_id', Shop::branch())->pluck('id')->all();
        $want = array_values(array_intersect($mine, array_map('intval', (array) $r->input('shelves'))));
        Books::tx(function () use ($id, $mine, $want): void {
            Shop::table('product_shelves')->where('product_id', $id)->whereIn('shelf_id', $mine)->delete();
            Shop::insertAll('product_shelves', array_map(fn (int $s): array => ['product_id' => $id, 'shelf_id' => $s], $want));
        });

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ discounts

    public function discounts(): array
    {
        return ['discounts' => Shop::table('discounts')->orderByDesc('active')->get()->all(), 'companies' => Shop::table('products')->whereNotNull('company')->distinct()->orderBy('company')->pluck('company')->all()];
    }

    public function saveDiscount(Request $r): array
    {
        in_array($r->input('scope'), ['company', 'kind'], true) && filled($r->input('value')) || throw new Fail('BAD_KIND', 'কোম্পানি বা ধরন বাছুন।', 'Choose a company or a kind.');
        $row = ['scope' => $r->input('scope'), 'value' => (string) $r->input('value'), 'bp' => max(0, min(5000, (int) $r->input('bp'))), 'starts' => $r->input('starts') ?: null, 'ends' => $r->input('ends') ?: null, 'active' => $r->boolean('active', true)];
        if ($r->input('id')) {
            Audit::update('discounts', (int) $r->input('id'), $row, 'discount.save');

            return ['id' => (int) $r->input('id')];
        }
        $id = Shop::insert('discounts', $row);
        Audit::add('discount.make', 'discounts', $id, null, $row);

        return ['id' => $id];
    }
}
