<?php

namespace App\Services;

use App\Support\Fail;
use Illuminate\Support\Facades\DB;

/**
 * The central list of medicines and the safety data. Both come from files that the super admin has the right to use; nothing
 * is copied from another website, and no class, dose or warning is made up here. What a file does not say stays unknown.
 */
final class Central
{
    private const MEDICINE = ['brand', 'brand_bn', 'generic', 'ingredients', 'strength', 'form', 'company', 'dar_no', 'kind', 'schedule', 'cold', 'storage', 'strip_size', 'box_size', 'code'];

    /**
     * CSV or Excel with the headings above. Ingredients: "Amoxicillin 500 mg + Clavulanic Acid 125 mg".
     *
     * @return array{added: int, changed: int, skipped: list<array{line: int, why: string}>}
     */
    public static function import(string $path, string $name, string $source): array
    {
        trim($source) !== '' || throw new Fail('REASON', 'তথ্যের উৎস ও অনুমতির কথা লিখুন।', 'Write the source and the permission.');
        $rows = Tables::read($path, $name);
        $head = array_flip(array_map(fn (string $h): string => strtolower(trim($h)), array_shift($rows) ?? []));
        isset($head['brand']) || throw new Fail('BAD_FILE', 'প্রথম লাইনে brand কলাম থাকতে হবে। কলাম: '.implode(', ', self::MEDICINE), 'The first line needs a column brand. Columns: '.implode(', ', self::MEDICINE));
        $companies = DB::table('companies')->pluck('id', 'name')->all();
        [$added, $changed, $skipped] = [0, 0, []];
        foreach (array_chunk($rows, 500, true) as $part) {
            DB::transaction(function () use ($part, $head, &$companies, $source, &$added, &$changed, &$skipped): void {
                foreach ($part as $n => $cells) {
                    $get = fn (string $k): string => isset($head[$k]) ? trim((string) ($cells[$head[$k]] ?? '')) : '';
                    try {
                        $row = self::row($get);
                    } catch (Fail $e) {
                        $skipped[] = ['line' => $n + 2, 'why' => $e->bn];

                        continue;
                    }
                    $company = $get('company');
                    $companies[$company] ??= $company === '' ? null : DB::table('companies')->insertGetId(['name' => $company]);
                    $row += ['company_id' => $companies[$company], 'dar_no' => $get('dar_no') ?: null, 'brand_bn' => $get('brand_bn') ?: null, 'storage' => $get('storage') ?: null, 'source' => mb_substr($source, 0, 60), 'changed_at' => now(), 'updated_at' => now()];
                    $old = DB::table('medicines')->where($row['dar_no'] !== null ? ['dar_no' => $row['dar_no']] : ['brand' => $row['brand'], 'strength' => $row['strength'], 'form' => $row['form'], 'company_id' => $row['company_id']])->first();
                    if ($old === null) {
                        $id = DB::table('medicines')->insertGetId($row + ['created_at' => now()]);
                        $added++;
                    } else {
                        $id = $old->id;
                        // A file without a class does not wipe out one that was checked by hand.
                        $row['schedule'] === null && $row['schedule'] = $old->schedule;
                        DB::table('medicines')->where('id', $id)->update($row);
                        Catalog::spread((int) $id);
                        $changed++;
                    }
                    $get('code') !== '' && DB::table('medicine_codes')->insertOrIgnore(['medicine_id' => $id, 'code' => $get('code')]);
                }
            });
        }
        cache()->forget('medicines.version');

        return compact('added', 'changed', 'skipped');
    }

    /** @return array<string, mixed> */
    private static function row(callable $get): array
    {
        $ingredients = [];
        foreach (preg_split('/\s\+\s/', $get('ingredients') ?: $get('generic')) as $one) {
            if (preg_match('/^(.*?)\s+([\d.,]+\s*(?:mg|mcg|µg|g|ml|iu|%|unit|units|meq|mmol|million).*)$/iu', trim($one), $m)) {
                $ingredients[] = ['name' => $m[1], 'strength' => $m[2]];
            } elseif (trim($one) !== '') {
                $ingredients[] = ['name' => trim($one), 'strength' => null];
            }
        }
        if (count($ingredients) === 1 && $ingredients[0]['strength'] === null) {
            $ingredients[0]['strength'] = $get('strength') ?: null;
        }
        $form = strtolower($get('form')) ?: 'tablet';
        $clean = Catalog::clean(['name' => $get('brand'), 'generic' => $get('generic'), 'ingredients' => $ingredients, 'strength' => $get('strength'), 'form' => in_array($form, Catalog::FORMS, true) ? $form : 'other', 'kind' => $get('kind') ?: 'allopathic', 'schedule' => $get('schedule') ?: null,
            'cold' => in_array(strtolower($get('cold')), ['1', 'yes', 'true', 'হ্যাঁ'], true), 'strip_size' => (int) ($get('strip_size') ?: 1), 'box_size' => (int) ($get('box_size') ?: ($get('strip_size') ?: 1))]);

        return ['brand' => $clean['name']] + array_diff_key($clean, ['name' => 1, 'name_bn' => 1, 'company' => 1, 'ingredients' => 1]) + ['ingredients' => json_encode($clean['ingredients'], JSON_UNESCAPED_UNICODE)];
    }

    /**
     * The official list of DGDA as a FHIR value set. It names brand, generic, strength, form and company in one text, and
     * holds no pack size or class. It is only read when the admin has written down the permission.
     *
     * @return array{added: int, changed: int, skipped: list<array{line: int, why: string}>}
     */
    public static function fhir(string $json, string $permission): array
    {
        $set = json_decode($json, true);
        $list = $set['expansion']['contains'] ?? $set['compose']['include'][0]['concept'] ?? $set['concept'] ?? null;
        is_array($list) || throw new Fail('BAD_FILE', 'এটি FHIR ValueSet বা CodeSystem ফাইল নয়।', 'This is not a FHIR ValueSet or CodeSystem.');
        $file = tempnam(sys_get_temp_dir(), 'fh');
        $out = fopen($file, 'w');
        fputcsv($out, ['brand', 'generic', 'strength', 'form', 'company', 'dar_no'], escape: '');
        foreach ($list as $one) {
            $parts = array_map('trim', preg_split('/\s*[|;]\s*|\s+-\s+/', (string) ($one['display'] ?? '')));
            fputcsv($out, [$parts[0] ?? '', $parts[1] ?? '', $parts[2] ?? '', strtolower($parts[3] ?? ''), $parts[4] ?? '', $one['code'] ?? ''], escape: '');
        }
        fclose($out);
        try {
            return self::import($file, 'fhir.csv', "DGDA; $permission");
        } finally {
            unlink($file);
        }
    }

    // ------------------------------------------------------------------ what shops asked to add (F011)

    /** @return list<array<string, mixed>> with those of the list that may be the same */
    public static function asked(): array
    {
        return DB::table('medicines')->leftJoin('companies', 'companies.id', '=', 'medicines.company_id')->where('approved', false)->whereNull('merged_into')->orderBy('medicines.id')->limit(200)->get(['medicines.*', 'companies.name as company'])->map(fn (object $m): array => ['id' => $m->id, 'brand' => $m->brand, 'generic' => $m->generic, 'strength' => $m->strength, 'form' => $m->form, 'company' => $m->company, 'schedule' => $m->schedule, 'strip_size' => $m->strip_size, 'box_size' => $m->box_size,
            'same' => DB::table('medicines')->leftJoin('companies', 'companies.id', '=', 'medicines.company_id')->where('approved', true)->whereNull('merged_into')->where(fn ($q) => $q->where('brand', 'like', addcslashes(mb_substr($m->brand, 0, 4), '%_\\').'%')->when($m->same_key, fn ($w) => $w->orWhere('same_key', $m->same_key)))->limit(8)->get(['medicines.id', 'brand', 'strength', 'form', 'companies.name as company'])->all()])->all();
    }

    /** @param array<string, mixed> $more what the admin filled in, such as the class */
    public static function approve(int $id, array $more = []): void
    {
        $m = DB::table('medicines')->where(['id' => $id, 'approved' => false])->first() ?? throw Fail::missing('medicines');
        DB::table('medicines')->where('id', $id)->update(self::allowed($more) + ['approved' => true, 'changed_at' => now(), 'updated_at' => now()]);
        Catalog::spread((int) $m->id);
    }

    /** Two entries for one medicine become one. Shops that had the second now have the first. */
    public static function merge(int $id, int $into): void
    {
        $id !== $into && DB::table('medicines')->where(['id' => $into, 'approved' => true])->whereNull('merged_into')->exists() || throw Fail::missing('medicines');
        DB::transaction(function () use ($id, $into): void {
            DB::table('medicines')->where('id', $id)->update(['merged_into' => $into, 'approved' => false, 'changed_at' => now()]);
            DB::table('medicine_codes')->where('medicine_id', $id)->update(['medicine_id' => $into]);
            Catalog::follow($id, $into);
        });
    }

    /** @param array<string, mixed> $in */
    public static function save(int $id, array $in): void
    {
        $old = DB::table('medicines')->find($id) ?? throw Fail::missing('medicines');
        $set = self::allowed($in);
        if (isset($set['state']) && $set['state'] !== $old->state && in_array($set['state'], ['banned', 'recalled'], true)) {
            filled($set['state_source'] ?? null) || throw new Fail('REASON', 'কোন আদেশে নিষিদ্ধ, তারিখ ও সূত্রসহ লিখুন।', 'Write the order, its date and source.');
            DB::table('announcements')->insert(['kind' => $set['state'] === 'banned' ? 'banned' : 'recall', 'text_bn' => "$old->brand $old->strength ".($set['state'] === 'banned' ? 'নিষিদ্ধ' : 'প্রত্যাহার').' করা হয়েছে।', 'text_en' => "$old->brand $old->strength is {$set['state']}.", 'medicine_id' => $id, 'source' => $set['state_source'], 'starts_at' => now()]);
        }
        DB::table('medicines')->where('id', $id)->update($set + ['changed_at' => now(), 'updated_at' => now()]);
        Catalog::spread($id);
    }

    /** A new price that a company or the drug office announced. Shops see it on their price page; a batch keeps the price printed on it. */
    public static function price(int $id, int $mrp, string $source): void
    {
        $m = DB::table('medicines')->where(['id' => $id, 'approved' => true])->first() ?? throw Fail::missing('medicines');
        $mrp > 0 && trim($source) !== '' || throw new Fail('REASON', 'এক প্যাকের নতুন MRP ও সূত্র লিখুন।', 'Write the new MRP of a pack and the source.');
        DB::table('announcements')->insert(['kind' => 'price', 'text_bn' => "$m->brand $m->strength: নতুন MRP ".Say::taka($mrp), 'text_en' => "$m->brand $m->strength: new MRP ".Say::taka($mrp, 'en'), 'medicine_id' => $id, 'mrp' => $mrp, 'source' => mb_substr($source, 0, 500), 'starts_at' => now(), 'ends_at' => now()->addDays(90)]);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function allowed(array $in): array
    {
        $set = array_intersect_key($in, array_flip(['brand', 'brand_bn', 'generic', 'strength', 'dar_no', 'storage', 'strip_size', 'box_size', 'schedule', 'cold', 'state', 'state_source', 'breakable']));
        (! isset($set['schedule']) || in_array($set['schedule'], Catalog::SCHEDULES, true)) && (! isset($set['state']) || in_array($set['state'], ['active', 'off_market', 'banned', 'recalled'], true)) || throw new Fail('BAD_KIND', 'শ্রেণি বা অবস্থা তালিকা থেকে বাছুন।', 'Choose the class or state from the list.');

        return $set;
    }

    // ------------------------------------------------------------------ safety data (F046)

    /** Columns: type, a, b, level, limits (JSON), text_bn, text_en. */
    public static function safety(string $path, string $file, array $about): int
    {
        foreach (['name', 'version', 'source', 'licence', 'dated'] as $need) {
            filled($about[$need] ?? null) || throw new Fail('REASON', 'নাম, version, উৎস, লাইসেন্স ও তারিখ লিখুন।', 'Write the name, version, source, licence and date.');
        }
        $rows = Tables::read($path, $file);
        $head = array_flip(array_map('strtolower', array_shift($rows) ?? []));
        isset($head['type'], $head['a'], $head['level'], $head['text_bn']) || throw new Fail('BAD_FILE', 'কলাম লাগবে: type, a, b, level, limits, text_bn, text_en', 'Columns needed: type, a, b, level, limits, text_bn, text_en');

        return DB::transaction(function () use ($rows, $head, $about): int {
            $set = (int) DB::table('safety_sets')->insertGetId(array_intersect_key($about, array_flip(['name', 'version', 'source', 'licence', 'dated'])) + ['active' => false, 'created_at' => now(), 'updated_at' => now()]);
            $list = [];
            foreach ($rows as $n => $r) {
                $get = fn (string $k): ?string => isset($head[$k]) ? (trim((string) ($r[$head[$k]] ?? '')) ?: null) : null;
                in_array($get('type'), ['pair', 'allergy', 'age', 'pregnancy', 'lactation', 'max_dose'], true) && in_array((int) $get('level'), [1, 2, 3], true) && $get('a') !== null && $get('text_bn') !== null && ($get('type') !== 'pair' || $get('b') !== null) && ($get('limits') === null || json_validate($get('limits')))
                    || throw new Fail('BAD_FILE', 'লাইন '.($n + 2).' ঠিক নেই। পুরো ফাইল বাদ রাখা হলো।', 'Line '.($n + 2).' is wrong. Nothing was taken in.');
                $list[] = ['set_id' => $set, 'type' => $get('type'), 'a' => mb_strtolower($get('a')), 'b' => $get('b') === null ? null : mb_strtolower($get('b')), 'level' => (int) $get('level'), 'limits' => $get('limits'), 'text_bn' => $get('text_bn'), 'text_en' => $get('text_en')];
            }
            foreach (array_chunk($list, 500) as $part) {
                DB::table('safety_rules')->insert($part);
            }

            return $set;
        });
    }

    public static function useSafety(?int $id): void
    {
        DB::transaction(function () use ($id): void {
            DB::table('safety_sets')->update(['active' => false]);
            $id === null || DB::table('safety_sets')->where('id', $id)->update(['active' => true]) === 1 || throw Fail::missing('safety_sets');
        });
    }
}
