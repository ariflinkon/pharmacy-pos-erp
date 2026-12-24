<?php

namespace App\Http\Api;

use App\Http\Middleware\Enter;
use App\Services\Audit;
use App\Services\Demo;
use App\Services\Door;
use App\Services\Package;
use App\Services\Platform;
use App\Services\SafetyData;
use App\Services\Site;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

final class DoorApi
{
    /** Before anybody has signed in: the brand, and on a paired device the names for the PIN pad. */
    public function boot(Request $r): array
    {
        [$login, $token] = Enter::tokens($r);
        $device = Door::device($token);
        $out = ['brand' => Platform::face(), 'now' => now()->timestamp, 'device' => null, 'staff' => [], 'in' => Door::enter($login, $token), 'site' => Site::ready(), 'demo' => (bool) config('pharmacy.demo_open'), 'local' => app()->environment('local')];
        if ($out['in']) {
            Shop::leave();
        }
        if ($device !== null) {
            $shop = DB::table('shops')->find($device->shop_id);
            Shop::enter($shop, null, $device, (int) $device->branch_id);
            $out['device'] = ['name' => $device->name, 'shop' => $shop->name, 'branch' => Shop::get('branches', $device->branch_id)->name];
            $out['staff'] = Shop::table('staff')->where('active', true)->whereNotNull('pin')->orderBy('name')->get(['id', 'name', 'branches'])
                ->filter(fn (object $s): bool => $s->branches === null || in_array((int) $device->branch_id, array_map('intval', json_decode($s->branches, true)), true))->map(fn (object $s): array => ['id' => $s->id, 'name' => $s->name])->values()->all();
            Shop::leave();
        }

        return $out;
    }

    public function pin(Request $r): JsonResponse
    {
        [, $token, $app] = Enter::tokens($r);
        $device = Door::device($token) ?? throw new Fail('NOT_PAIRED', 'এই যন্ত্রটি দোকানের সঙ্গে যুক্ত নয়। মালিকের কাছ থেকে কোড নিন।', 'This device is not paired with the shop. Ask the owner for a code.', 401);
        $in = Door::pin($device, (int) $r->input('staff'), (string) $r->input('pin'));

        return self::withCookie(['ok' => true] + ($app ? ['login' => $in['token']] : []), Enter::LOGIN, $in['token'], Door::LOGIN_HOURS * 60);
    }

    public function pair(Request $r): JsonResponse
    {
        $app = $r->input('kind') === 'app';
        $in = Door::usePairCode((string) $r->input('code'), $app ? 'app' : 'web');

        return self::withCookie(['ok' => true] + ($app ? ['device' => $in['token']] : []), Enter::DEVICE, $in['token'], 60 * 24 * 400);
    }

    public function out(Request $r): JsonResponse
    {
        Shop::table('logins')->where('token', hash('sha256', (string) Enter::tokens($r)[0]))->delete();
        $owner = Shop::staff()->account;

        return response()->json(['ok' => true, 'site' => $owner !== null && Site::ready() ? Site::closeUrl((int) $owner) : null])->withoutCookie(Enter::LOGIN, self::path());
    }

    public function me(): array
    {
        $shop = Shop::row();
        $package = Package::of();
        $staff = Shop::staff();
        $device = Shop::device();
        $allowed = json_decode($staff->branches ?? 'null', true);
        $channels = [];
        foreach (['share', 'whatsapp', 'sms', 'email'] as $name) {
            // A channel that is off leaves no trace here, so no screen can show it.
            if (Platform::channelOn($name)) {
                $channels[] = $name;
            }
        }

        return [
            'now' => now()->timestamp, 'brand' => Platform::face(), 'day' => Shop::day(), 'today' => Shop::today(),
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'name_en' => $shop->name_en, 'identity' => json_decode($shop->identity ?? '{}'), 'demo' => $shop->demo !== null, 'training' => $shop->training_of !== null, 'open' => Demo::isOpen($shop)],
            'settings' => array_combine(array_keys(Shop::DEFAULTS), array_map(Shop::setting(...), array_keys(Shop::DEFAULTS))),
            'staff' => ['id' => $staff->id, 'name' => $staff->name, 'roles' => Roles::of($staff), 'pharmacist' => (bool) $staff->pharmacist, 'owner' => $staff->account !== null, 'discount_limit' => Roles::discountLimit($staff)],
            'may' => Roles::list($staff),
            'branch' => (array) Shop::table('branches')->where('id', Shop::branch())->first(['id', 'name', 'identity']),
            'branches' => Shop::table('branches')->where('active', true)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))->get(['id', 'name'])->all(),
            'device' => $device === null ? null : ['id' => $device->id, 'name' => $device->name, 'counter' => $device->counter_id === null ? null : (array) Shop::table('counters')->where('id', $device->counter_id)->first(['id', 'name', 'letter', 'last_memo'])],
            'package' => ['plan' => $package->plan, 'name' => $package->name, 'state' => $package->state, 'trial' => $package->trial, 'ends_at' => $package->ends_at, 'grace_until' => $package->grace_until, 'allows' => $package->allows],
            'channels' => $channels, 'off' => array_keys(array_filter(Platform::switches(), fn (bool $on): bool => ! $on)), 'safety' => SafetyData::state(),
            'news' => DB::table('announcements')->where('kind', 'news')->where('starts_at', '<=', now())->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->orderByDesc('id')->limit(3)->get(['id', 'text_bn as bn', 'text_en as en'])->all(),
        ];
    }

    /** The owner sits at this computer and makes it a counter. */
    public function pairHere(Request $r): JsonResponse
    {
        $counter = $r->input('counter') === null ? null : (int) $r->input('counter');
        $branch = $counter === null ? (int) ($r->input('branch') ?? Shop::branch()) : (int) Shop::get('counters', $counter)->branch_id;
        $in = Door::pair($branch, $counter, mb_substr(trim((string) $r->input('name')) ?: 'কম্পিউটার', 0, 100));

        return self::withCookie(['ok' => true], Enter::DEVICE, $in['token'], 60 * 24 * 400);
    }

    public function pairCode(Request $r): array
    {
        $counter = $r->input('counter') === null ? null : (int) $r->input('counter');
        $branch = $counter === null ? (int) ($r->input('branch') ?? Shop::branch()) : (int) Shop::get('counters', $counter)->branch_id;

        return ['code' => Door::pairCode($branch, $counter, mb_substr(trim((string) $r->input('name')) ?: 'ফোন', 0, 100))];
    }

    public function devices(): array
    {
        return ['devices' => Shop::table('devices')->where('active', true)->orderBy('id')->get(['id', 'name', 'kind', 'branch_id', 'counter_id', 'seen_at', 'clock_off'])->all(), 'counters' => Shop::table('counters')->where('active', true)->get(['id', 'branch_id', 'name', 'letter'])->all()];
    }

    public function dropDevice(int $id): array
    {
        Shop::get('devices', $id);
        Shop::table('devices')->where('id', $id)->update(['active' => false, 'token' => null, 'counter_id' => null]);
        Shop::table('logins')->where('device_id', $id)->delete();
        Audit::add('device.drop', 'devices', $id);

        return ['ok' => true];
    }

    public function addCounter(Request $r): array
    {
        Package::needLive();
        $branch = Shop::get('branches', $r->input('branch') ?? Shop::branch());
        Package::room('counters', Shop::table('counters')->where('active', true)->count());

        return ['id' => Door::makeCounter((int) $branch->id, \App\Services\Say::bn(1 + Shop::table('counters')->where('branch_id', $branch->id)->count()))];
    }

    public static function withCookie(array $data, string $name, string $value, int $minutes): JsonResponse
    {
        return response()->json($data)->withCookie(self::cookie($name, $value, $minutes));
    }

    public static function cookie(string $name, string $value, int $minutes): Cookie
    {
        return cookie($name, $value, $minutes, self::path(), null, request()->isSecure(), true, false, 'lax');
    }

    /** Only for the folder of this app: other tools stand on the same domain. */
    public static function path(): string
    {
        return request()->getBasePath() ?: '/';
    }
}
