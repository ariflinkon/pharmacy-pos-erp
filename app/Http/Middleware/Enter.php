<?php

namespace App\Http\Middleware;

use App\Services\Demo;
use App\Services\Door;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Puts the shop and the person in place from the login, and checks the right that the address asks for: enter:sell. */
final class Enter
{
    public const LOGIN = 'ph_in';

    public const DEVICE = 'ph_dev';

    public const ADMIN = 'ph_admin';

    /** The open demo is one shop for all visitors: nobody may change who comes in, put files or links there, or send something out of it. */
    private const NOT_IN_DEMO = '#/(files|links|messages|staff|devices|counters|shop|settings|branches|support|training|imports|own-reports|accounts/\d+/statement|purchases/read|orders/\d+/link|deliveries|requests)(/|$)#';

    public function handle(Request $request, Closure $next, string $right = 'any'): mixed
    {
        [$login, $device, $byHeader] = self::tokens($request);
        // A cookie goes along with a request from any page. This header does not, so another website cannot act for the shop.
        if (! $byHeader && ! $request->isMethod('GET') && $request->header('X-PH') !== '1') {
            throw Fail::denied();
        }
        $branch = $request->header('X-PH-Branch');
        if (! Door::enter($login, $device, ctype_digit((string) $branch) ? (int) $branch : null)) {
            throw new Fail('SIGN_IN', 'আবার প্রবেশ করুন।', 'Sign in again.', 401);
        }
        Roles::need($right);
        if (Demo::isOpen(Shop::row()) && ! $request->isMethod('GET') && preg_match(self::NOT_IN_DEMO, $request->path()) === 1) {
            throw new Fail('DEMO', 'নমুনা দোকানে এই কাজ বন্ধ রাখা আছে। বিক্রি, মজুদ, কেনা ও রেজিস্টার সব চালিয়ে দেখতে পারেন।', 'This is switched off in the demo shop. Selling, stock, buying and registers all work.', 403);
        }
        if (Shop::row()->last_used_at === null || Shop::row()->last_used_at < now()->subMinutes(10)->toDateTimeString()) {
            DB::table('shops')->where('id', Shop::id())->update(['last_used_at' => now()]);
        }

        return $next($request);
    }

    /** Leaves nothing of this shop behind for the next request of the same process. */
    public function terminate(): void
    {
        Shop::leave();
    }

    /** @return array{0: ?string, 1: ?string, 2: bool} */
    public static function tokens(Request $request): array
    {
        $bearer = $request->bearerToken();                              // the phone app: "login.device"
        if ($bearer !== null) {
            [$login, $device] = array_pad(explode('.', $bearer, 2), 2, null);

            return [$login ?: null, $device ?: null, true];
        }

        return [$request->cookie(self::LOGIN), $request->cookie(self::DEVICE), false];
    }
}
