<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** The central medicine list and what a shop puts on top of it: its own price, shelf and discount. */
final class Catalog
{
    public const FORMS = ['tablet', 'capsule', 'syrup', 'suspension', 'drops', 'injection', 'vial', 'cream', 'ointment', 'gel', 'inhaler', 'pen', 'sachet', 'suppository', 'spray', 'solution', 'lotion', 'powder', 'patch', 'other'];

    public const KINDS = ['allopathic', 'unani', 'ayurvedic', 'herbal', 'homeopathic', 'device', 'food', 'sanitary', 'surgical', 'cosmetic', 'service'];

    public const SCHEDULES = ['otc', 'rx', 'antibiotic', 'controlled'];

    /** Copied to the shop, so a shop works offline and an old memo never changes. */
    private const SHARED = ['brand_bn' => 'name_bn', 'generic' => 'generic', 'ingredients' => 'ingredients', 'same_key' => 'same_key', 'strength' => 'strength', 'form' => 'form', 'release' => 'release', 'kind' => 'kind',
        'schedule' => 'schedule', 'cold' => 'cold', 'strip_size' => 'strip_size', 'box_size' => 'box_size', 'breakable' => 'breakable', 'state' => 'state'];

    /**
     * Equal only when all ingredients with their strengths, the form and the release are equal (F005).
     *
     * @param  list<array{name: string, strength?: ?string}>  $ingredients
     */
    public static function sameKey(array $ingredients, string $form, string $release): ?string
    {
        if ($ingredients === []) {
            return null;
        }
        $parts = [];
        foreach ($ingredients as $one) {
            $strength = preg_replace('/\s+/', '', mb_strtolower((string) ($one['strength'] ?? '')));
            if ($strength === '') {
                return null;                                            // not known, so never offered as the same
            }
            $parts[] = preg_replace('/\s+/', ' ', mb_strtolower(trim($one['name']))).'@'.$strength;
        }
        sort($parts);

        return hash('sha256', implode('+', $parts).'|'.mb_strtolower($form).'|'.mb_strtoupper(trim($release)));
    }

    /** SR, ER, XR and so on, from the name or the form. */
    public static function release(string $text): string
    {
        return preg_match('/\b(SR|ER|XR|CR|MR|LA|DR|EC|TR|PR|XL|OD|ODT|DT|FT)\b/', $text, $m) ? $m[1] : (preg_match('/(sustained|extended|prolonged|modified|controlled|delayed|enteric)/i', $text, $m)
            ? ['sustained' => 'SR', 'extended' => 'ER', 'prolonged' => 'PR', 'modified' => 'MR', 'controlled' => 'CR', 'delayed' => 'DR', 'enteric' => 'EC'][strtolower($m[1])] : '');
    }

    /** The product of this shop for a medicine of the central list, made the first time it is needed. */
    public static function ensure(int $medicine): object
    {
        $have = Shop::table('products')->where('medicine_id', $medicine)->first();
        if ($have !== null) {
            return $have;
        }
        $m = DB::table('medicines')->leftJoin('companies', 'companies.id', '=', 'medicines.company_id')->where('medicines.id', $medicine)->first(['medicines.*', 'companies.name as company']) ?? throw Fail::missing('medicines');
        if (! $m->approved && (int) $m->asked_by_shop !== Shop::id()) {
            throw Fail::missing('medicines');
        }
        if ($m->merged_into !== null) {
            return self::ensure((int) $m->merged_into);
        }
        $row = ['medicine_id' => $m->id, 'name' => $m->brand, 'company' => $m->company, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        foreach (self::SHARED as $from => $to) {
            $row[$to] = $m->$from;
        }
        DB::table('products')->insertOrIgnore(['shop_id' => Shop::id()] + $row);
        $product = Shop::table('products')->where('medicine_id', $medicine)->first();
        foreach (DB::table('medicine_codes')->where('medicine_id', $medicine)->pluck('code') as $code) {
            DB::table('product_codes')->insertOrIgnore(['shop_id' => Shop::id(), 'product_id' => $product->id, 'code' => $code]);
        }

        return $product;
    }

    /** Pushes a change of the central list to every shop that has the medicine. A ban works at once. */
    public static function spread(int $medicine): int
    {
        $m = DB::table('medicines')->find($medicine);
        $set = ['changed_at' => now()];
        foreach (self::SHARED as $from => $to) {
            $set[$to] = $m->$from;
        }

        return DB::table('products')->where('medicine_id', $medicine)->update($set);
    }

    /** Shops that had one entry of the central list now have the other, unless they have both already. */
    public static function follow(int $from, int $into): void
    {
        DB::table('products')->where('medicine_id', $from)->whereNotIn('shop_id', DB::table('products')->where('medicine_id', $into)->select('shop_id'))->update(['medicine_id' => $into, 'changed_at' => now()]);
        DB::table('products')->where('medicine_id', $from)->update(['medicine_id' => null]);
        self::spread($into);
    }

    /** What the law asks for: null means the class is not known, and then a medicine is treated as one that needs a prescription. */
    public static function needsRx(object $product): bool
    {
        return in_array($product->schedule, ['rx', 'antibiotic', 'controlled'], true) || ($product->schedule === null && $product->kind === 'allopathic');
    }

    public static function vatBp(object $product): int
    {
        if ($product->vat_bp !== null) {
            return (int) $product->vat_bp;
        }
        $medicine = in_array($product->kind, ['allopathic', 'unani', 'ayurvedic', 'herbal', 'homeopathic'], true);

        return self::vat()[$medicine ? 'medicine_bp' : 'other_bp'];
    }

    /** Nothing for a shop without a VAT registration number. @return array{medicine_bp: int, other_bp: int} */
    public static function vat(): array
    {
        $law = blank(json_decode(Shop::row()->identity ?? '{}', true)['bin'] ?? null) ? null : Platform::law('vat', Shop::day());

        return ['medicine_bp' => (int) ($law->value['medicine_bp'] ?? 0), 'other_bp' => (int) ($law->value['other_bp'] ?? 0)];
    }

    /** Checks and shapes what somebody typed for a product. @param array<string, mixed> $in @return array<string, mixed> */
    public static function clean(array $in): array
    {
        $need = fn (bool $ok, string $bn, string $en) => $ok || throw new Fail('BAD_PRODUCT', $bn, $en);
        $name = trim((string) ($in['name'] ?? ''));
        $need($name !== '' && mb_strlen($name) <= 160, 'পণ্যের নাম লিখুন।', 'Write the name of the product.');
        $form = $in['form'] ?? 'tablet';
        $kind = $in['kind'] ?? 'allopathic';
        $need(in_array($form, self::FORMS, true) && in_array($kind, self::KINDS, true), 'ধরন তালিকা থেকে বাছুন।', 'Choose the kind from the list.');
        $strip = max(1, (int) ($in['strip_size'] ?? 1));
        $box = max(1, (int) ($in['box_size'] ?? $strip));
        $need($box % $strip === 0, 'এক বক্সে পুরো পাতা থাকতে হবে। যেমন ১০-এর পাতা হলে বক্স ৫০ বা ১০০।', 'A box must hold whole strips, such as 100 for strips of 10.');
        $schedule = $in['schedule'] ?? null;
        $need($schedule === null || in_array($schedule, self::SCHEDULES, true), 'শ্রেণি তালিকা থেকে বাছুন।', 'Choose the class from the list.');
        $ingredients = array_values(array_filter(array_map(fn ($i): array => ['name' => trim((string) ($i['name'] ?? '')), 'strength' => trim((string) ($i['strength'] ?? '')) ?: null], (array) ($in['ingredients'] ?? [])), fn (array $i): bool => $i['name'] !== ''));
        $release = strtoupper(trim((string) ($in['release'] ?? ''))) ?: self::release($name);

        return ['name' => $name, 'name_bn' => ($in['name_bn'] ?? null) ?: null, 'generic' => ($in['generic'] ?? null) ?: (implode(' + ', array_column($ingredients, 'name')) ?: null), 'ingredients' => $ingredients,
            'same_key' => self::sameKey($ingredients, $form, $release), 'strength' => ($in['strength'] ?? null) ?: (implode(' + ', array_filter(array_column($ingredients, 'strength'))) ?: null), 'form' => $form, 'release' => mb_substr($release, 0, 10),
            'company' => ($in['company'] ?? null) ?: null, 'kind' => $kind, 'schedule' => $schedule, 'cold' => (bool) ($in['cold'] ?? false), 'strip_size' => $strip, 'box_size' => $box, 'breakable' => (bool) ($in['breakable'] ?? ! in_array($form, ['syrup', 'suspension', 'drops', 'vial', 'cream', 'ointment', 'gel', 'inhaler', 'pen'], true))];
    }
}
