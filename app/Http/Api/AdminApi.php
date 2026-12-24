<?php

namespace App\Http\Api;

use App\Http\Middleware\Enter;
use App\Services\Admin;
use App\Services\Central;
use App\Services\Platform;
use App\Support\Fail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The super admin. Every change is written down with who did it. */
final class AdminApi
{
    private static function wrote(string $action, mixed $data = null): void
    {
        Platform::audit((string) request()->attributes->get('admin'), $action, $data, mb_substr((string) request()->input('reason'), 0, 500) ?: null);
    }

    public function overview(): array
    {
        return ['name' => request()->attributes->get('admin'), 'brand' => Platform::face()] + Admin::overview() + ['ignored' => Admin::ignored()];
    }

    public function out(Request $r): JsonResponse
    {
        DB::table('admin_sessions')->where('token', hash('sha256', (string) $r->cookie(Enter::ADMIN)))->delete();

        return response()->json(['ok' => true])->withoutCookie(Enter::ADMIN, DoorApi::path());
    }

    public function shops(): array
    {
        return ['shops' => Admin::shops()];
    }

    public function support(int $id): array
    {
        $who = (string) request()->attributes->get('admin');
        $seen = Admin::support($id, $who);
        self::wrote('support.look', ['shop' => $id]);

        return $seen;
    }

    // ------------------------------------------------------------------ medicines

    public function medicines(Request $r): array
    {
        $find = addcslashes(trim((string) $r->query('q')), '%_\\');

        return ['medicines' => DB::table('medicines')->leftJoin('companies', 'companies.id', '=', 'medicines.company_id')->where('approved', true)->whereNull('merged_into')->when($find !== '', fn ($q) => $q->where(fn ($w) => $w->where('brand', 'like', "$find%")->orWhere('generic', 'like', "$find%")->orWhere('dar_no', $find)))
            ->when($r->query('unknown') === '1', fn ($q) => $q->whereNull('schedule'))->when($r->query('stopped') === '1', fn ($q) => $q->where('medicines.state', '!=', 'active'))->orderBy('brand')->limit(100)->get(['medicines.*', 'companies.name as company'])->all(),
            'all' => DB::table('medicines')->where('approved', true)->count(), 'unknown' => DB::table('medicines')->where('approved', true)->whereNull('schedule')->count()];
    }

    public function saveMedicine(Request $r, int $id): array
    {
        Central::save($id, $r->except('reason'));
        self::wrote('medicine.save', ['id' => $id] + $r->except('reason'));

        return ['ok' => true];
    }

    public function price(Request $r, int $id): array
    {
        Central::price($id, (int) $r->input('mrp'), (string) $r->input('source'));
        self::wrote('medicine.price', ['id' => $id, 'mrp' => (int) $r->input('mrp')]);

        return ['ok' => true];
    }

    public function import(Request $r): array
    {
        $file = $r->file('file') ?? throw new Fail('BAD_FILE', 'ফাইল বাছুন।', 'Choose a file.');
        set_time_limit(300);
        $done = strtolower($file->getClientOriginalExtension()) === 'json' ? Central::fhir((string) $file->get(), (string) $r->input('source')) : Central::import($file->getRealPath(), $file->getClientOriginalName(), (string) $r->input('source'));
        self::wrote('medicine.import', ['source' => $r->input('source'), 'added' => $done['added'], 'changed' => $done['changed'], 'skipped' => count($done['skipped'])]);

        return ['skipped' => array_slice($done['skipped'], 0, 200)] + $done;
    }

    public function asked(): array
    {
        return ['asked' => Central::asked()];
    }

    public function answer(Request $r, int $id): array
    {
        $r->filled('into') ? Central::merge($id, (int) $r->input('into')) : Central::approve($id, (array) $r->input('set'));
        self::wrote($r->filled('into') ? 'medicine.merge' : 'medicine.approve', ['id' => $id, 'into' => $r->input('into')]);

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ safety data, names that look alike, law

    public function rules(): array
    {
        return ['sets' => DB::table('safety_sets')->orderByDesc('id')->get()->map(fn (object $s): array => ['rules' => DB::table('safety_rules')->where('set_id', $s->id)->count()] + (array) $s)->all(), 'lookalikes' => DB::table('lookalikes')->orderBy('a')->get()->all(),
            'laws' => DB::table('laws')->orderBy('key')->orderByDesc('starts')->get()->map(fn (object $l): array => ['value' => json_decode($l->value, true)] + (array) $l)->all()];
    }

    public function safety(Request $r): array
    {
        if ($r->has('use')) {
            Central::useSafety($r->input('use') === null ? null : (int) $r->input('use'));
            self::wrote('safety.use', ['set' => $r->input('use')]);

            return ['ok' => true];
        }
        $file = $r->file('file') ?? throw new Fail('BAD_FILE', 'ফাইল বাছুন।', 'Choose a file.');
        $id = Central::safety($file->getRealPath(), $file->getClientOriginalName(), $r->only(['name', 'version', 'source', 'licence', 'dated']));
        self::wrote('safety.add', ['set' => $id] + $r->only(['name', 'version', 'source']));

        return ['id' => $id];
    }

    public function lookalike(Request $r): array
    {
        if ($r->filled('drop')) {
            DB::table('lookalikes')->where('id', (int) $r->input('drop'))->delete();
        } else {
            $pair = array_map(fn (string $k): string => mb_substr(trim((string) $r->input($k)), 0, 160), ['a', 'b']);
            sort($pair);
            $pair[0] !== '' && $pair[1] !== '' && $pair[0] !== $pair[1] && filled($r->input('source')) || throw new Fail('REASON', 'দুটি নাম ও সূত্র লিখুন।', 'Write two names and the source.');
            DB::table('lookalikes')->updateOrInsert(['a' => $pair[0], 'b' => $pair[1]], ['kind' => $r->input('kind') === 'sound' ? 'sound' : 'look', 'source' => mb_substr((string) $r->input('source'), 0, 300)]);
        }
        self::wrote('lookalike', $r->only(['a', 'b', 'drop']));

        return ['ok' => true];
    }

    /** A rule of law is never changed. A new one starts on a day, and old bills keep the one of their day. */
    public function law(Request $r): array
    {
        $old = DB::table('laws')->where('key', (string) $r->input('key'))->orderByDesc('starts')->first() ?? throw Fail::missing('laws');
        if ($r->boolean('confirm')) {
            DB::table('laws')->where('id', (int) $r->input('id'))->update(['confirmed' => true, 'note' => mb_substr((string) $r->input('note'), 0, 500) ?: null, 'updated_at' => now()]);
        } else {
            $value = $r->input('value');
            is_array($value) && array_keys($value) === array_keys(json_decode($old->value, true)) && filled($r->input('source')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('starts')) || throw new Fail('REASON', 'মান, শুরুর তারিখ ও সূত্র লিখুন।', 'Write the value, the first day and the source.');
            DB::table('laws')->insert(['key' => $old->key, 'value' => json_encode($value), 'starts' => $r->input('starts'), 'source' => mb_substr((string) $r->input('source'), 0, 500), 'confirmed' => true, 'note' => mb_substr((string) $r->input('note'), 0, 500) ?: null, 'entered_by' => mb_substr((string) $r->attributes->get('admin'), 0, 120), 'created_at' => now(), 'updated_at' => now()]);
        }
        self::wrote('law', $r->only(['key', 'value', 'starts', 'source', 'confirm', 'id']));

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ brand, channels, switches, news

    public function look(): array
    {
        return ['brand' => Platform::face(), 'before' => Platform::get('brand_before') !== null, 'channels' => Platform::channelPage(), 'months' => Admin::months(), 'report' => Admin::messages((string) (request()->query('month') ?: now()->format('Y-m'))), 'switches' => Platform::switches(), 'reader' => filled(config('pharmacy.reader')),
            'news' => DB::table('announcements')->orderByDesc('id')->limit(50)->get()->all(), 'history' => DB::table('platform_audits')->orderByDesc('id')->limit(100)->get(['who', 'action', 'reason', 'at'])->all()];
    }

    public function saveBrand(Request $r): array
    {
        $r->boolean('back') ? Platform::brandBack() : Platform::saveBrand($r->all());
        self::wrote($r->boolean('back') ? 'brand.back' : 'brand.save', $r->only(['name', 'name_en', 'colour', 'colour_dark']));

        return $this->look();
    }

    public function saveChannels(Request $r): array
    {
        Platform::saveChannels($r->all());
        self::wrote('channels.save', $r->only(['channels']));

        return $this->look();
    }

    public function saveSwitch(Request $r): array
    {
        Platform::turn((string) $r->input('name'), $r->boolean('on'));
        self::wrote('switch', $r->only(['name', 'on']));

        return $this->look();
    }

    public function news(Request $r): array
    {
        if ($r->filled('end')) {
            DB::table('announcements')->where('id', (int) $r->input('end'))->update(['ends_at' => now()]);
        } else {
            filled($r->input('bn')) || throw new Fail('EMPTY', 'ঘোষণা লিখুন।', 'Write the announcement.');
            DB::table('announcements')->insert(['kind' => 'news', 'text_bn' => mb_substr((string) $r->input('bn'), 0, 1000), 'text_en' => mb_substr((string) $r->input('en'), 0, 1000) ?: null, 'starts_at' => now(), 'ends_at' => now()->addDays(max(1, min(90, (int) $r->input('days', 14))))]);
        }
        self::wrote('news', $r->only(['bn', 'end']));

        return $this->look();
    }
}
