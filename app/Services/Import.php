<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;

/**
 * F117 to F119: a file is read, the columns are matched, every line is looked at before anything is written, and the whole
 * import can be taken back as long as nothing of it was used.
 */
final class Import
{
    /** field => [Bangla, English, words in the heading that mean it, needed] */
    public const FIELDS = [
        'products' => [
            'name' => ['নাম', 'Name', ['name', 'medicine', 'product', 'brand', 'item', 'নাম', 'ওষুধ', 'পণ্য', 'ঔষধ'], true], 'generic' => ['জেনেরিক', 'Generic', ['generic', 'জেনেরিক'], false], 'strength' => ['শক্তি', 'Strength', ['strength', 'power', 'শক্তি', 'মাত্রা'], false], 'company' => ['কোম্পানি', 'Company', ['company', 'manufacturer', 'কোম্পানি', 'প্রস্তুতকারক'], false],
            'form' => ['ধরন', 'Form', ['form', 'dosage', 'type', 'ধরন'], false], 'barcode' => ['বারকোড', 'Barcode', ['barcode', 'bar code', 'ean', 'বারকোড'], false], 'strip_size' => ['পাতায় কয়টি', 'Pieces per strip', ['strip', 'per pack', 'pack size', 'পাতা'], false], 'box_size' => ['বক্সে কয়টি', 'Pieces per box', ['box', 'বক্স'], false],
            'batch_no' => ['ব্যাচ', 'Batch', ['batch', 'lot', 'ব্যাচ'], false], 'exp' => ['মেয়াদ', 'Expiry', ['expiry', 'exp', 'expire', 'মেয়াদ', 'মেয়াদ'], false], 'qty' => ['এখন কয় পিস আছে', 'Pieces now', ['current stock', 'stock', 'qty', 'quantity', 'balance', 'মজুদ', 'পরিমাণ', 'স্টক'], false],
            'mrp' => ['MRP, এক পাতার', 'MRP of a strip', ['mrp', 'sell', 'sale price', 'retail', 'বিক্রয়', 'বিক্রি', 'এমআরপি'], false], 'cost' => ['কেনা দাম, এক পাতার', 'Cost of a strip', ['cost', 'purchase', 'buy', 'tp', 'trade', 'কেনা', 'ক্রয়'], false], 'shelf' => ['তাক', 'Shelf', ['shelf', 'rack', 'location', 'তাক', 'র‍্যাক'], false],
        ],
        'customers' => ['name' => ['নাম', 'Name', ['name', 'customer', 'নাম', 'ক্রেতা'], true], 'phone' => ['ফোন', 'Phone', ['phone', 'mobile', 'ফোন', 'মোবাইল'], false], 'address' => ['ঠিকানা', 'Address', ['address', 'ঠিকানা'], false], 'due' => ['বাকি', 'Due', ['due', 'balance', 'বাকি', 'পাওনা'], false], 'day' => ['কবে থেকে', 'Since', ['date', 'since', 'তারিখ'], false]],
        'suppliers' => ['name' => ['নাম', 'Name', ['name', 'supplier', 'company', 'নাম', 'কোম্পানি', 'সরবরাহকারী'], true], 'rep_name' => ['প্রতিনিধি', 'Representative', ['rep', 'contact', 'প্রতিনিধি'], false], 'phone' => ['ফোন', 'Phone', ['phone', 'mobile', 'ফোন', 'মোবাইল'], false], 'due' => ['দেনা', 'We owe', ['due', 'payable', 'balance', 'দেনা', 'পাওনা', 'বাকি'], false], 'day' => ['কবে থেকে', 'Since', ['date', 'since', 'তারিখ'], false]],
    ];

    private const FORM_WORDS = ['tab' => 'tablet', 'ট্যাব' => 'tablet', 'cap' => 'capsule', 'ক্যাপ' => 'capsule', 'syr' => 'syrup', 'সিরাপ' => 'syrup', 'susp' => 'suspension', 'সাসপেনশন' => 'suspension', 'drop' => 'drops', 'ড্রপ' => 'drops', 'inj' => 'injection', 'ইনজেকশন' => 'injection', 'vial' => 'vial', 'cream' => 'cream', 'ক্রিম' => 'cream', 'oint' => 'ointment', 'gel' => 'gel', 'inhal' => 'inhaler', 'ইনহেলার' => 'inhaler', 'sachet' => 'sachet', 'supp' => 'suppository', 'spray' => 'spray', 'lotion' => 'lotion', 'powder' => 'powder', 'patch' => 'patch', 'sol' => 'solution'];

    /** Reads the file and keeps it. The columns are guessed from the headings. @return array<string, mixed> */
    public static function start(string $kind, string $path, string $name): array
    {
        isset(self::FIELDS[$kind]) || throw new Fail('BAD_KIND', 'কী আনছেন বাছুন।', 'Choose what to bring in.');
        $rows = Tables::read($path, $name, 20000);
        // A file often begins with a title. The heading is the line that names the most columns.
        [$best, $head] = [0, 0];
        foreach (array_slice($rows, 0, 15) as $i => $row) {
            $n = count(array_filter(self::guess($kind, $row), fn (?int $c): bool => $c !== null));
            $n > $best && [$best, $head] = [$n, $i];
        }
        $heading = array_map(Tables::text(...), $rows[$head] ?? []);
        $body = array_slice($rows, $head + 1);
        $body !== [] || throw new Fail('EMPTY', 'ফাইলে কোনো তথ্য পাওয়া যায়নি।', 'There is no data in the file.');
        $bijoy = [];
        foreach (array_keys($heading) as $c) {
            // One word may look like Bijoy by accident. A column is taken as Bijoy when a good part of it is.
            $cells = array_filter(array_map(fn (array $r): string => $r[$c] ?? '', array_slice($body, 0, 300)));
            $cells !== [] && count(array_filter($cells, Tables::isBijoy(...))) >= max(1, count($cells) * 0.25) && $bijoy[] = $c;
        }
        $id = Shop::insert('imports', ['kind' => $kind, 'name' => mb_substr($name, 0, 200), 'map' => ['columns' => self::guess($kind, $heading), 'heading' => $heading, 'bijoy' => $bijoy], 'rows' => $body, 'staff_id' => Shop::staff()->id, 'at' => now()]);

        return self::see($id);
    }

    /** @param list<string> $heading @return array<string, ?int> */
    private static function guess(string $kind, array $heading): array
    {
        $map = [];
        $taken = [];
        foreach (self::FIELDS[$kind] as $field => [, , $words]) {
            $map[$field] = null;
            foreach ($words as $word) {
                foreach ($heading as $c => $text) {
                    if (! in_array($c, $taken, true) && str_contains(mb_strtolower(Tables::text($text)), $word)) {
                        $map[$field] = $c;
                        $taken[] = $c;
                        break 2;
                    }
                }
            }
        }

        return $map;
    }

    /** What will happen, line by line, with nothing written. @param array<string, mixed>|null $map @return array<string, mixed> */
    public static function see(int $id, ?array $map = null): array
    {
        $x = Shop::get('imports', $id);
        $x->state === 'seen' || throw Fail::flow($x->state, 'seen');
        $kept = json_decode($x->map, true);
        if ($map !== null) {
            foreach (array_keys(self::FIELDS[$x->kind]) as $f) {
                $kept['columns'][$f] = isset($map['columns'][$f]) && $map['columns'][$f] !== '' ? (int) $map['columns'][$f] : null;
            }
            isset($map['bijoy']) && $kept['bijoy'] = array_map('intval', (array) $map['bijoy']);
            Shop::table('imports')->where('id', $id)->update(['map' => json_encode($kept, JSON_UNESCAPED_UNICODE)]);
        }
        [$good, $bad] = self::shape($x->kind, json_decode($x->rows, true), $kept);

        return ['id' => $id, 'kind' => $x->kind, 'name' => $x->name, 'heading' => $kept['heading'], 'columns' => $kept['columns'], 'bijoy' => $kept['bijoy'], 'fields' => array_map(fn (array $f): array => ['bn' => $f[0], 'en' => $f[1], 'need' => $f[3]], self::FIELDS[$x->kind]), 'good' => count($good), 'show' => array_slice($good, 0, 12), 'bad' => array_slice($bad, 0, 300), 'bad_count' => count($bad)];
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array{line: int, bn: string, en: string, text: string}>} */
    private static function shape(string $kind, array $rows, array $map): array
    {
        [$good, $bad] = [[], []];
        foreach ($rows as $n => $cells) {
            $get = function (string $f) use ($cells, $map): string {
                $c = $map['columns'][$f] ?? null;
                $text = $c === null ? '' : trim((string) ($cells[$c] ?? ''));

                return in_array($c, $map['bijoy'], true) ? Tables::fromBijoy($text) : $text;
            };
            $no = function (string $bn, string $en) use (&$bad, $n, $cells): void {
                $bad[] = ['line' => $n + 1, 'bn' => $bn, 'en' => $en, 'text' => mb_substr(implode(' | ', array_filter($cells)), 0, 160)];
            };
            $name = $get('name');
            if ($name === '') {
                $no('নাম নেই', 'No name');

                continue;
            }
            $row = ['name' => mb_substr($name, 0, 160)];
            if ($kind !== 'products') {
                $due = $get('due') === '' ? 0 : Tables::money($get('due'));
                if ($due === null || $due < 0) {
                    $no('টাকার অঙ্ক বোঝা যায়নি', 'The amount cannot be read');

                    continue;
                }
                $phone = $get('phone') === '' ? '' : Vault::phone(strlen(Calc::digits($get('phone'))) === 10 ? '0'.$get('phone') : $get('phone'));
                if ($kind === 'customers' && $phone !== '' && ! preg_match('/^01\d{9}$/', $phone)) {
                    $no('ফোন নম্বর ১১ সংখ্যার নয়', 'The phone number does not have 11 digits');

                    continue;
                }
                $good[] = $row + ['phone' => $phone, 'due' => $due, 'day' => Tables::date($get('day')), 'address' => $get('address'), 'rep_name' => $get('rep_name')];

                continue;
            }
            $form = null;
            foreach (self::FORM_WORDS as $word => $f) {
                if (str_contains(mb_strtolower($get('form').' '.$name), $word)) {
                    $form = $f;
                    break;
                }
            }
            $qty = $get('qty') === '' ? 0 : Tables::whole($get('qty'));
            $mrp = $get('mrp') === '' ? null : Tables::money($get('mrp'));
            $cost = $get('cost') === '' ? null : Tables::money($get('cost'));
            $exp = $get('exp') === '' ? null : Tables::date($get('exp'));
            if ($qty === null || $qty < 0) {
                $no('পরিমাণ বোঝা যায়নি', 'The quantity cannot be read');
            } elseif ($get('mrp') !== '' && ($mrp === null || $mrp <= 0) || $get('cost') !== '' && ($cost === null || $cost < 0)) {
                $no('দাম বোঝা যায়নি', 'The price cannot be read');
            } elseif ($get('exp') !== '' && $exp === null) {
                $no('মেয়াদ বোঝা যায়নি', 'The expiry cannot be read');
            } elseif ($qty > 0 && $mrp === null) {
                $no('মজুদ আছে কিন্তু MRP নেই', 'There is stock but no MRP');
            } elseif ($qty > 0 && $exp === null) {
                $no('মজুদ আছে কিন্তু মেয়াদ নেই', 'There is stock but no expiry');
            } elseif ($qty > 0 && $exp < Shop::today()) {
                $no('মেয়াদ শেষ, মজুদে তোলা যাবে না', 'Expired, not taken into stock');
            } else {
                $strip = max(1, (int) (Tables::whole($get('strip_size')) ?? 1));
                $box = max($strip, (int) (Tables::whole($get('box_size')) ?? $strip));
                $good[] = $row + ['generic' => $get('generic') ?: null, 'strength' => $get('strength') ?: null, 'company' => $get('company') ?: null, 'form' => $form ?? 'tablet', 'barcode' => preg_replace('/\s/', '', $get('barcode')), 'strip_size' => $strip, 'box_size' => $box % $strip === 0 ? $box : $strip, 'batch_no' => $get('batch_no') ?: '-', 'exp' => $exp, 'qty' => $qty, 'mrp' => $mrp, 'cost' => $cost, 'shelf' => $get('shelf')];
            }
        }

        return [$good, $bad];
    }

    /** @return array<string, int> */
    public static function run(int $id): array
    {
        return Books::tx(function () use ($id): array {
            $x = Shop::get('imports', $id, true);
            $x->state === 'seen' || throw Fail::flow($x->state, 'done');
            [$good, $bad] = self::shape($x->kind, json_decode($x->rows, true), json_decode($x->map, true));
            $made = ['products' => [], 'batches' => [], 'customers' => [], 'suppliers' => [], 'journals' => [], 'shelves' => []];
            foreach ($good as $row) {
                match ($x->kind) {
                    'products' => self::product($row, $made), 'customers' => self::customer($row, $made), 'suppliers' => self::supplier($row, $made)
                };
            }
            Shop::table('imports')->where('id', $id)->update(['state' => 'done', 'made' => json_encode($made), 'problems' => json_encode($bad, JSON_UNESCAPED_UNICODE)]);
            Audit::add('import.run', 'imports', $id, null, array_map('count', $made));

            return array_map('count', $made) + ['left_out' => count($bad)];
        });
    }

    /** @param array<string, mixed> $r */
    private static function product(array $r, array &$made): void
    {
        $p = $r['barcode'] ? Shop::table('product_codes')->join('products', 'products.id', '=', 'product_codes.product_id')->where('product_codes.code', $r['barcode'])->first(['products.*']) : null;
        $p ??= Shop::table('products')->where('name', $r['name'])->where(fn ($q) => $r['strength'] === null ? $q : $q->where('strength', $r['strength'])->orWhereNull('strength'))->first();
        if ($p === null) {
            // The same medicine of the central list, when there is exactly one, brings its class and generic along.
            $central = DB::table('medicines')->where(['brand' => $r['name'], 'approved' => true])->whereNull('merged_into')->when($r['strength'], fn ($q) => $q->where('strength', $r['strength']))->limit(2)->pluck('id');
            if ($central->count() === 1) {
                $p = Catalog::ensure((int) $central[0]);
            } else {
                $id = Shop::insert('products', array_merge(Catalog::clean(['name' => $r['name'], 'generic' => $r['generic'], 'strength' => $r['strength'], 'company' => $r['company'], 'form' => $r['form'], 'strip_size' => $r['strip_size'], 'box_size' => $r['box_size']]), ['mrp' => $r['mrp'], 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
                $p = Shop::get('products', $id);
            }
            $made['products'][] = (int) $p->id;
        }
        $r['barcode'] && Shop::insertOnce('product_codes', ['product_id' => $p->id, 'code' => $r['barcode']]);
        if ($r['shelf'] !== '') {
            $shelf = Shop::table('shelves')->where(['branch_id' => Shop::branch(), 'name' => $r['shelf']])->value('id');
            if ($shelf === null) {
                $made['shelves'][] = $shelf = Shop::insert('shelves', ['branch_id' => Shop::branch(), 'kind' => 'shelf', 'name' => mb_substr($r['shelf'], 0, 60), 'x' => 0, 'y' => count($made['shelves'])]);
            }
            Shop::insertOnce('product_shelves', ['product_id' => $p->id, 'shelf_id' => $shelf]);
        }
        if ($r['qty'] > 0) {
            $made['batches'][] = Opening::batch($p, ['batch_no' => $r['batch_no'], 'exp' => $r['exp'], 'mrp' => $r['mrp'], 'pack' => $r['strip_size'], 'cost' => $r['cost'] ?? 0, 'qty' => $r['qty']]);
        } elseif ($r['mrp'] !== null && $p->mrp === null) {
            Shop::table('products')->where('id', $p->id)->update(['mrp' => $r['mrp'], 'changed_at' => now()]);
        }
    }

    /** @param array<string, mixed> $r */
    private static function customer(array $r, array &$made): void
    {
        $last = (int) Shop::table('customers')->max('id');
        $c = People::customer(['name' => $r['name'], 'phone' => $r['phone'], 'address' => $r['address']]);
        $c->id > $last && $made['customers'][] = (int) $c->id;
        if ($r['due'] > 0) {
            Money::before(['who' => 'customer', 'id' => $c->id, 'amount' => $r['due'], 'day' => $r['day']]);
            $made['journals'][] = (int) Shop::table('journals')->max('id');
        }
    }

    /** @param array<string, mixed> $r */
    private static function supplier(array $r, array &$made): void
    {
        $id = Shop::table('suppliers')->where('name', $r['name'])->value('id');
        if ($id === null) {
            $made['suppliers'][] = $id = Shop::insert('suppliers', ['name' => $r['name'], 'rep_name' => $r['rep_name'] ?: null, 'phone' => $r['phone'] ?: null, 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($r['due'] > 0) {
            Money::before(['who' => 'supplier', 'id' => $id, 'amount' => $r['due'], 'day' => $r['day']]);
            $made['journals'][] = (int) Shop::table('journals')->max('id');
        }
    }

    /** Takes the whole import back. What was already sold stops it, since a memo cannot lose its medicine. */
    public static function undo(int $id): void
    {
        Books::tx(function () use ($id): void {
            $x = Shop::get('imports', $id, true);
            $x->state === 'done' || throw Fail::flow($x->state, 'back');
            $made = json_decode($x->made, true);
            foreach ($made['batches'] as $batch) {
                Shop::table('stock_moves')->where('batch_id', $batch)->where('reason', '!=', 'opening')->exists() && throw new Fail('USED', 'এই তালিকার কিছু ওষুধ এর মধ্যে বিক্রি বা সরানো হয়েছে, তাই পুরোটা ফেরানো যাবে না।', 'Some of it was already sold or moved, so it cannot be taken back.', 409);
            }
            foreach ($made['batches'] as $batch) {
                $qty = (int) Shop::table('stock')->where(['batch_id' => $batch, 'place' => 'shelf'])->value('qty');
                $value = Stock::move($batch, -$qty, 'opening', 'shelf', ['type' => 'import', 'id' => $id, 'note' => 'Excel থেকে আনা ফেরানো']);
                Books::post('opening', [['3200', $value], ['1200', -$value]], 'import', $id, 'Excel থেকে আনা ফেরানো');
            }
            foreach ($made['journals'] as $journal) {
                $j = Shop::get('journals', $journal);
                Books::reverse($journal, 'Excel থেকে আনা ফেরানো');
                $j->ref_type === 'purchase' && Shop::table('purchases')->where('id', $j->ref_id)->update(['void_at' => now()]);
            }
            // Rows that something points at stay, switched off. Everything has a history.
            foreach (['products', 'customers', 'suppliers'] as $table) {
                foreach ($made[$table] as $row) {
                    Shop::table($table)->where('id', $row)->update(['active' => false] + ($table === 'products' ? ['changed_at' => now()] : []));
                }
            }
            Shop::table('imports')->where('id', $id)->update(['state' => 'back']);
            Audit::add('import.back', 'imports', $id);
        });
    }
}
