<?php

namespace App\Http\Api;

use App\Http\Middleware\Enter;
use App\Services\Door;
use App\Services\Platform;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Ways in for trying it out on one's own computer. The addresses exist only where APP_ENV is local (routes/api.php). */
final class LocalApi
{
    public function doors(): array
    {
        $shops = [];
        foreach (DB::table('shops')->whereNotNull('demo')->whereNull('training_of')->orderBy('id')->get() as $shop) {
            $shops[] = ['shop' => $shop->id, 'name' => $shop->name, 'staff' => Shop::within((int) $shop->id, fn (): array => Shop::table('staff')->where('active', true)->orderBy('id')->get()->map(fn (object $s): array => ['id' => $s->id, 'name' => $s->name, 'role' => implode(', ', Roles::of($s))])->all())];
        }

        return ['shops' => $shops];
    }

    public function enter(Request $r): JsonResponse
    {
        abort_unless(DB::table('shops')->where('id', (int) $r->input('shop'))->whereNotNull('demo')->exists(), 404);
        $in = Shop::within((int) $r->input('shop'), function () use ($r): array {
            $staff = Shop::get('staff', $r->input('staff'));
            $branch = json_decode($staff->branches ?? 'null', true)[0] ?? Shop::table('branches')->orderBy('id')->value('id');
            // Every person sits at the first counter of the branch.
            $counter = Shop::table('counters')->where('branch_id', $branch)->orderBy('id')->value('id');
            $device = Door::pair((int) $branch, $counter === null ? null : (int) $counter, 'লোকাল');

            return ['login' => Door::login($staff, $device['device']), 'device' => $device['token']];
        });

        return DoorApi::withCookie(['ok' => true], Enter::LOGIN, $in['login'], Door::LOGIN_HOURS * 60)->withCookie(DoorApi::cookie(Enter::DEVICE, $in['device'], 60 * 24 * 400));
    }

    public function admin(): JsonResponse
    {
        $token = Platform::token(32);
        DB::table('admin_sessions')->insert(['token' => hash('sha256', $token), 'account' => 0, 'name' => 'লোকাল অ্যাডমিন', 'expires_at' => now()->addHours(8)]);

        return DoorApi::withCookie(['ok' => true], Enter::ADMIN, $token, 480);
    }
}
