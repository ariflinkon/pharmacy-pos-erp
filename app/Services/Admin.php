<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** What the super admin sees: shops and figures about use, never a patient, a customer or what somebody bought. */
final class Admin
{
    /** @return list<array<string, mixed>> */
    public static function shops(): array
    {
        $week = now()->subDays(7)->toDateTimeString();

        return DB::table('shops')->leftJoin('site_accounts', 'site_accounts.id', '=', 'shops.owner_account')->whereNull('shops.training_of')->orderByDesc('shops.last_used_at')->limit(2000)->get(['shops.id', 'shops.name', 'shops.demo', 'shops.created_at', 'shops.last_used_at', 'site_accounts.access', 'site_accounts.name as owner'])->map(function (object $s) use ($week): array {
            $p = $s->demo !== null ? (object) ['plan' => $s->demo, 'state' => 'demo', 'trial' => false, 'ends_at' => null] : Package::read(json_decode($s->access ?? 'null', true));

            return ['id' => $s->id, 'name' => $s->name, 'owner' => $s->owner, 'plan' => $p->plan, 'state' => $p->state, 'trial' => $p->trial, 'ends_at' => $p->ends_at, 'since' => $s->created_at, 'last' => $s->last_used_at, 'idle' => $s->last_used_at === null || $s->last_used_at < $week,
                'branches' => DB::table('branches')->where(['shop_id' => $s->id, 'active' => true])->count(), 'staff' => DB::table('staff')->where(['shop_id' => $s->id, 'active' => true])->count(), 'bills' => DB::table('bills')->where('shop_id', $s->id)->whereNotNull('memo_no')->where('day', '>=', now()->subDays(30)->toDateString())->count()];
        })->all();
    }

    /** @return array<string, mixed> */
    public static function overview(): array
    {
        $shops = array_filter(self::shops(), fn (array $s): bool => $s['state'] !== 'demo');
        $trials = $bought = 0;
        foreach (DB::table('site_accounts')->whereNotNull('access')->pluck('access') as $a) {
            $a = json_decode($a, true);
            if (($a['had_trial'] ?? $a['trial'] ?? false)) {
                $trials++;
                ($a['trial'] ?? false) || $bought++;
            }
        }

        return ['shops' => count($shops), 'live' => count(array_filter($shops, fn (array $s): bool => in_array($s['state'], ['active', 'grace'], true))), 'idle' => count(array_filter($shops, fn (array $s): bool => $s['idle'])), 'plans' => Package::counts(), 'trials' => $trials, 'bought' => $bought,
            'medicines' => DB::table('medicines')->where('approved', true)->count(), 'asked' => DB::table('medicines')->where('approved', false)->whereNull('merged_into')->count(), 'safety' => SafetyData::state(),
            'backup' => DB::table('backup_runs')->orderByDesc('id')->first(), 'proved' => DB::table('backup_runs')->whereNotNull('restored_at')->max('restored_at')];
    }

    /** Warnings that nearly everybody passes. A warning nobody heeds only teaches people to click (F047). @return list<array<string, mixed>> */
    public static function ignored(): array
    {
        return DB::table('safety_events')->where('at', '>', now()->subDays(90))->groupBy('rule', 'level')->selectRaw("rule, level, max(text) as text, count(*) as shown, sum(answer != 'changed') as went_on")->havingRaw('count(*) >= 10')->orderByRaw("sum(answer != 'changed') / count(*) desc")->limit(100)->get()
            ->map(fn (object $r): array => ['rule' => $r->rule, 'level' => $r->level, 'text' => $r->text, 'shown' => (int) $r->shown, 'went_on' => (int) $r->went_on])->all();
    }

    /** @return list<string> the months in which messages went out, the newest first */
    public static function months(): array
    {
        $months = DB::table('messages')->selectRaw("distinct date_format(date_add(at, interval 6 hour), '%Y-%m') as month")->orderByDesc('month')->pluck('month')->all();

        return array_values(array_unique([now()->addHours(6)->format('Y-m'), ...$months]));
    }

    /** What each shop sent by each channel. Not to whom, and not what. @return list<array<string, mixed>> */
    public static function messages(string $month): array
    {
        $from = gmdate('Y-m-d H:i:s', strtotime("$month-01 UTC") - Calc::DHAKA);
        $to = gmdate('Y-m-d H:i:s', strtotime("$month-01 +1 month UTC") - Calc::DHAKA);
        $cost = DB::table('channel_months')->where('month', $month)->get()->keyBy(fn (object $r): string => "$r->shop $r->channel");

        return DB::table('messages')->join('shops', 'shops.id', '=', 'messages.shop_id')->leftJoin('site_accounts', 'site_accounts.id', '=', 'shops.owner_account')->where('messages.at', '>=', $from)->where('messages.at', '<', $to)->groupBy('shops.id', 'shops.name', 'shops.demo', 'site_accounts.name', 'site_accounts.access', 'messages.channel')->orderBy('shops.name')
            ->selectRaw("shops.id, shops.name as agency, shops.demo, site_accounts.name as owner, site_accounts.access, messages.channel, sum(state = 'sent') as messages, sum(if(state = 'sent', parts, 0)) as parts, sum(state = 'test') as test, sum(state in ('failed', 'refused')) as failed")->get()
            ->map(fn (object $r): array => ['agency' => $r->agency, 'owner' => $r->owner ?? '', 'plan' => $r->demo ?? Package::read(json_decode($r->access ?? 'null', true))->plan ?? '', 'channel' => $r->channel, 'messages' => (int) $r->messages, 'parts' => (int) $r->parts, 'test' => (int) $r->test, 'failed' => (int) $r->failed, 'cost' => (int) ($cost["$r->id $r->channel"]->cost ?? 0)])->all();
    }

    // ------------------------------------------------------------------ support with the owner's permission

    public static function grant(bool $on): ?string
    {
        Shop::table('support_grants')->whereNull('ended_at')->update(['ended_at' => now()]);
        Audit::add($on ? 'support.allow' : 'support.end', 'shops', Shop::id());
        if (! $on) {
            return null;
        }
        Shop::insert('support_grants', ['staff_id' => Shop::staff()->id, 'until' => now()->addDay(), 'at' => now()]);

        return now()->addDay()->toDateTimeString();
    }

    /** Only to look, only while the owner allows it, and every look is written into the shop's own history. @return array<string, mixed> */
    public static function support(int $shop, string $who): array
    {
        $grant = DB::table('support_grants')->where('shop_id', $shop)->whereNull('ended_at')->where('until', '>', now())->first();
        $grant !== null || throw new Fail('NO_GRANT', 'এই দোকানের মালিক এখন সাপোর্টের অনুমতি দেননি।', 'The owner of this shop has not allowed support now.', 403);

        return Shop::within($shop, function () use ($who, $grant): array {
            Audit::add('support.look', 'shops', Shop::id(), null, ['who' => $who]);

            return ['until' => $grant->until, 'name' => Shop::row()->name, 'settings' => array_diff_key(json_decode(Shop::row()->settings ?? '{}', true) ?: [], ['order_slug' => 1]), 'counts' => ['products' => Shop::table('products')->count(), 'batches' => Shop::table('batches')->count(), 'bills' => Shop::table('bills')->count(), 'shortages' => Shop::table('shortages')->whereNull('settled_at')->count()],
                'devices' => Shop::table('devices')->where('active', true)->get(['name', 'kind', 'seen_at', 'clock_off'])->all(), 'differences' => Nightly::differences(),
                // Memo numbers and totals, without who bought or what.
                'bills' => Shop::table('bills')->orderByDesc('id')->limit(30)->get(['memo_no', 'state', 'total', 'offline', 'at', 'device_at'])->all()];
        });
    }
}
