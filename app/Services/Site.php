<?php

namespace App\Services;

use App\Support\Fail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** The website that holds the accounts, packages and payments (docs/online-tools.md in GeckoX-Business-Hub). */
final class Site
{
    public static function ready(): bool
    {
        return filled(config('pharmacy.tool_secret'));
    }

    public static function signature(string $direction, string $path, string $time, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [$direction, $path, $time, hash('sha256', $body)]), (string) config('pharmacy.tool_secret'));
    }

    /** A call from the website to us. */
    public static function verify(Request $request): bool
    {
        $time = (string) $request->header('X-GX-Timestamp');

        return self::ready() && ctype_digit($time) && abs(time() - (int) $time) <= 60
            && hash_equals(self::signature('site-to-tool', '/'.ltrim($request->path(), '/'), $time, $request->getContent()), strtolower((string) $request->header('X-GX-Signature')));
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public static function call(string $name, array $data, int $seconds = 8): array
    {
        self::ready() || throw new Fail('NOT_SET_UP', 'মূল ওয়েবসাইটের সঙ্গে সংযোগ সেট করা হয়নি।', 'The link to the main website is not set up.', 503);
        $path = '/api/tools/'.config('pharmacy.tool_code').'/'.$name;
        $body = json_encode((object) $data, JSON_UNESCAPED_UNICODE);
        $time = (string) time();

        return Http::timeout($seconds)->connectTimeout(3)->acceptJson()->withHeaders(['X-GX-Timestamp' => $time, 'X-GX-Signature' => self::signature('tool-to-site', $path, $time, $body)])
            ->withBody($body, 'application/json')->post(config('pharmacy.site_url').$path)->throw()->json() ?? [];
    }

    public static function openUrl(string $area = 'app', ?string $back = null): string
    {
        $state = Str::random(40);
        DB::table('sso_states')->where('at', '<', now()->subHour())->delete();
        DB::table('sso_states')->insert(['state' => $state, 'area' => $area, 'back' => $back, 'at' => now()]);

        return config('pharmacy.site_url').'/tools/'.config('pharmacy.tool_code').'/open?'.http_build_query(['state' => $state] + ($area === 'admin' ? ['area' => 'admin'] : []));
    }

    /** @return array{area: string, back: ?string, user: array<string, mixed>, access: ?array<string, mixed>} */
    public static function redeem(string $code, string $state): array
    {
        $known = DB::table('sso_states')->where('state', $state)->where('at', '>', now()->subMinutes(15))->first();
        DB::table('sso_states')->where('state', $state)->delete();
        $known !== null || throw new Fail('OLD_LINK', 'লগইনের সময় পেরিয়ে গেছে। আবার চেষ্টা করুন।', 'The sign-in took too long. Try again.', 400);
        $answer = self::call('session', ['code' => $code]);
        ($answer['area'] ?? 'app') === $known->area && isset($answer['user']['id']) || throw Fail::denied();
        self::keep($answer['user'], $answer['access'] ?? null);

        return ['area' => $known->area, 'back' => $known->back, 'user' => $answer['user'], 'access' => $answer['access'] ?? null];
    }

    /** @param array<string, mixed> $user @param array<string, mixed>|null $access */
    public static function keep(array $user, ?array $access): void
    {
        DB::table('site_accounts')->upsert([['id' => (int) $user['id'], 'name' => (string) ($user['name'] ?? ''), 'email' => $user['email'] ?? null, 'phone' => $user['phone'] ?? null,
            'locale' => ($user['locale'] ?? 'bn') === 'en' ? 'en' : 'bn', 'access' => $access === null ? null : json_encode($access), 'access_at' => now(), 'created_at' => now(), 'updated_at' => now()]],
            ['id'], ['name', 'email', 'phone', 'access', 'access_at', 'updated_at']);
    }

    /** Asks again for shops in use whose answer is older than 15 minutes. A silent website changes nothing. */
    public static function refresh(int $most = 20): int
    {
        $done = 0;
        $due = DB::table('site_accounts')->join('shops', 'shops.owner_account', '=', 'site_accounts.id')->where('shops.last_used_at', '>', now()->subDays(2))
            ->where(fn ($q) => $q->whereNull('access_at')->orWhere('access_at', '<', now()->subMinutes(15)))->orderBy('access_at')->limit($most)->pluck('site_accounts.id');
        foreach ($due as $id) {
            try {
                $answer = self::call('access', ['user' => (int) $id], 5);
                DB::table('site_accounts')->where('id', $id)->update(['access' => ($answer['access'] ?? null) === null ? null : json_encode($answer['access']), 'access_at' => now()]);
                $done++;
            } catch (Throwable) {
                break;
            }
        }

        return $done;
    }

    public static function plansUrl(): string
    {
        return config('pharmacy.site_url').'/tools/'.config('pharmacy.tool_code').'/plans';
    }

    public static function closeUrl(int $user): string
    {
        $time = (string) time();

        return config('pharmacy.site_url').'/tools/'.config('pharmacy.tool_code').'/close?'.http_build_query(['time' => $time, 'signature' => self::signature('tool-to-site', "close/$user", $time, '')]);
    }
}
