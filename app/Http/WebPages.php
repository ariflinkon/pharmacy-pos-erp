<?php

namespace App\Http;

use App\Http\Api\DoorApi;
use App\Http\Middleware\Enter;
use App\Services\Demo;
use App\Services\Door;
use App\Services\Platform;
use App\Services\Site;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** The few pages that are not the API: the app itself, the way in from geckox.net, and the files of the brand. */
final class WebPages
{
    /** Every page of the app is this one page; what it shows follows from the address. */
    public function app(Request $r): Response
    {
        $r->is('api/*', 'site/*', 'build/*') && abort(404);
        [$js, $css] = self::built();

        return response()->view('app', ['brand' => Platform::face(), 'js' => $js, 'css' => $css])->header('Cache-Control', 'no-cache');
    }

    /** @return array{0: string, 1: list<string>} */
    private static function built(): array
    {
        $file = public_path('build/manifest.json');
        $all = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $main = $all['src/main.tsx'] ?? throw new Fail('NOT_BUILT', 'অ্যাপের ফাইল তৈরি করা হয়নি। ui ফোল্ডারে npm run build চালান।', 'The app has not been built. Run npm run build in the folder ui.', 503);

        return [$main['file'], $main['css'] ?? []];
    }

    /** The counter must open after a power cut without internet, so the browser keeps every file of the app. */
    public function worker(): Response
    {
        $all = json_decode((string) @file_get_contents(public_path('build/manifest.json')), true) ?: [];
        $files = [];
        foreach ($all as $one) {
            $files = [...$files, $one['file'], ...($one['css'] ?? []), ...($one['assets'] ?? [])];
        }
        $base = request()->getBasePath();
        $files = array_map(fn (string $f): string => "$base/build/$f", array_values(array_unique($files)));
        $brand = Platform::brand();
        foreach (array_unique(['anek-bangla-bengali', 'anek-bangla-latin', 'atkinson-hyperlegible-next-latin', Platform::FONTS['font_bn'][$brand['font_bn']][2], Platform::FONTS['font_en'][$brand['font_en']][2]]) as $font) {
            $files[] = "$base/build/fonts/$font-wght-normal.woff2";
        }
        $code = str_replace(['__VERSION__', '__FILES__', '__BASE__'], [substr(hash('sha256', implode('|', $files)), 0, 16), json_encode($files, JSON_UNESCAPED_SLASHES), $base], (string) file_get_contents(resource_path('js/worker.js')));

        return response($code, 200, ['Content-Type' => 'text/javascript', 'Cache-Control' => 'no-cache', 'Service-Worker-Allowed' => "$base/"]);
    }

    public function manifest(): array
    {
        $brand = Platform::face();
        $base = request()->getBasePath();

        // A phone wants the size of a PNG. The mark takes the colour of the brand while there is no icon.
        $png = $brand['pictures']['app'] ?? $brand['pictures']['icon'];
        $size = $png !== null && str_ends_with($png, '.png') ? @getimagesize(storage_path('app/brand/'.basename($png))) : false;

        return ['name' => $brand['name'], 'short_name' => mb_substr($brand['name'], 0, 12), 'start_url' => "$base/", 'scope' => "$base/", 'display' => 'standalone', 'lang' => 'bn', 'background_color' => '#EEF2F1', 'theme_color' => $brand['colour'],
            'icons' => [...($size ? [['src' => $png, 'sizes' => "$size[0]x$size[1]", 'type' => 'image/png', 'purpose' => 'any']] : []), ['src' => $brand['pictures']['icon'] ?? $brand['pictures']['mark'], 'sizes' => 'any', 'purpose' => 'any']]];
    }

    /** The built-in icon, in any colour. */
    public function mark(string $colour): Response
    {
        return response(str_replace('#007A5E', "#$colour", (string) file_get_contents(resource_path('brand/mark.svg'))), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'public, max-age=31536000, immutable', 'Content-Security-Policy' => "default-src 'none'", 'X-Content-Type-Options' => 'nosniff']);
    }

    public function brand(string $file): Response
    {
        $path = storage_path("app/brand/$file");
        preg_match('/^[0-9a-f]{24}\.(png|svg)$/', $file, $m) && is_file($path) || abort(404);

        return response((string) file_get_contents($path), 200, ['Content-Type' => $m[1] === 'png' ? 'image/png' : 'image/svg+xml', 'Cache-Control' => 'public, max-age=31536000, immutable', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'", 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The shop anybody may try, from the product page. A computer that belongs to a shop keeps its place. */
    public function demo(Request $r)
    {
        $here = Door::device($r->cookie(Enter::DEVICE));
        if ($here !== null && ! Demo::isOpen(DB::table('shops')->find($here->shop_id))) {
            throw new Fail('PAIRED', 'এই কম্পিউটার একটি দোকানের সঙ্গে যুক্ত। নমুনা দোকান দেখতে ফোনে বা browser-এর private জানালায় খুলুন।', 'This computer belongs to a shop. Open the demo on a phone or in a private window.', 409);
        }
        $in = Demo::visit() ?? throw new Fail('NOT_SET_UP', 'নমুনা দোকান এখন চালু নেই।', 'The demo shop is not open now.', 404);

        return redirect(url('/'))->withCookie(DoorApi::cookie(Enter::LOGIN, $in['login'], Door::LOGIN_HOURS * 60))->withCookie(DoorApi::cookie(Enter::DEVICE, $in['device'], 60 * 24));
    }

    // ------------------------------------------------------------------ the way in from the website

    public function login(Request $r)
    {
        Site::ready() || throw new Fail('NOT_SET_UP', 'মূল ওয়েবসাইটের সঙ্গে সংযোগ সেট করা হয়নি।', 'The link to the main website is not set up.', 503);
        $back = (string) $r->query('back');
        // The website sends a customer here with their number. Somebody else who is still signed in at this browser goes out first.
        $token = $r->cookie(Enter::LOGIN);
        $token === null || DB::table('logins')->where('token', hash('sha256', $token))->delete();

        return redirect()->away(Site::openUrl('app', preg_match('#^[a-z][a-z0-9/_-]{0,80}$#', $back) ? $back : null));
    }

    public function adminLogin()
    {
        return redirect()->away(Site::openUrl('admin'));
    }

    public function sso(Request $r)
    {
        $in = Site::redeem((string) $r->query('code'), (string) $r->query('state'));
        if ($in['area'] === 'admin') {
            $token = Platform::token(32);
            DB::table('admin_sessions')->where('expires_at', '<', now())->delete();
            DB::table('admin_sessions')->insert(['token' => hash('sha256', $token), 'account' => (int) $in['user']['id'], 'name' => (string) ($in['user']['name'] ?? ''), 'expires_at' => now()->addHours(8)]);
            Platform::audit((string) ($in['user']['name'] ?? $in['user']['id']), 'admin.enter');

            return redirect(url('admin'))->withCookie(DoorApi::cookie(Enter::ADMIN, $token, 480));
        }
        $account = (int) $in['user']['id'];
        $staff = Door::owner($account);
        if ($staff === null) {
            // The website asks for the name and address of the pharmacy, or offers the packages, and sends them back here.
            return redirect()->away($in['access'] === null ? Site::plansUrl() : config('pharmacy.site_url').'/tools/'.config('pharmacy.tool_code').'/start');
        }
        $token = Shop::within((int) $staff->shop_id, fn (): string => Door::login($staff, null));

        return redirect(url($in['back'] ?? '/'))->withCookie(DoorApi::cookie(Enter::LOGIN, $token, Door::LOGIN_HOURS * 60));
    }
}
