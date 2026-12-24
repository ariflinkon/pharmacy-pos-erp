<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What the super admin decides for every shop: the brand, the channels, the rules of law and switches. */
final class Platform
{
    /** The signal colours of the counter are not here on purpose: they carry a meaning for safety. */
    public const BRAND = ['name' => 'ফার্মেসি কাউন্টার', 'name_en' => 'Pharmacy Counter', 'colour' => '#007A5E', 'colour_dark' => '#5CC9A7', 'font' => 'anek', 'pictures' => []];

    public const FONTS = ['anek' => 'Anek Bangla'];

    /** Parts that can be turned off for every shop at once when something is wrong with them. Nothing of law or safety is here. */
    public const SWITCHES = ['order_page' => true, 'reader' => true, 'training' => true];

    public const PLANS = ['starter', 'pro', 'chain'];

    public const CHANNELS = [
        'whatsapp' => ['mode' => 'off', 'cost' => 100], 'sms' => ['mode' => 'off', 'cost' => 40], 'email' => ['mode' => 'off', 'cost' => 0], 'share' => ['mode' => 'on', 'cost' => 0],
    ];

    /** Rules that began as a source we read ourselves. Each says so on the settings page until somebody confirms it. */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = DB::table('platform')->where('key', $key)->value('value');

        return $value === null ? $default : json_decode($value, true);
    }

    public static function put(string $key, mixed $value): void
    {
        DB::table('platform')->updateOrInsert(['key' => $key], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
    }

    public static function audit(string $who, string $action, mixed $data = null, ?string $reason = null): void
    {
        DB::table('platform_audits')->insert(['who' => $who, 'action' => $action, 'data' => $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE), 'reason' => $reason, 'at' => now()]);
    }

    /** The rule that counts on a day. @return object{value: mixed, source: string, confirmed: bool, starts: string}|null */
    public static function law(string $key, ?string $day = null): ?object
    {
        $row = DB::table('laws')->where('key', $key)->where('starts', '<=', $day ?? Calc::day(now()->timestamp))->orderByDesc('starts')->orderByDesc('id')->first();
        if ($row !== null) {
            $row->value = json_decode($row->value, true);
        }

        return $row;
    }

    /** @return array<string, bool> */
    public static function switches(): array
    {
        return array_replace(self::SWITCHES, (array) self::get('switches', []));
    }

    public static function turn(string $name, bool $on): void
    {
        isset(self::SWITCHES[$name]) || throw Fail::missing('switches');
        self::put('switches', [$name => $on] + self::switches());
    }

    public static function needOn(string $name): void
    {
        self::switches()[$name] || throw new Fail('SWITCHED_OFF', 'এই সুবিধা এখন সাময়িকভাবে বন্ধ আছে।', 'This is switched off for now.', 503);
    }

    // ------------------------------------------------------------------ brand

    /** @return array<string, mixed> */
    public static function brand(): array
    {
        return array_replace(self::BRAND, (array) self::get('brand', []));
    }

    /** @return array<string, mixed> what a page needs to wear the brand */
    public static function face(): array
    {
        $brand = self::brand();
        $pictures = [];
        foreach (['light', 'dark', 'icon', 'favicon', 'mail'] as $key) {
            $pictures[$key] = isset($brand['pictures'][$key]) ? url('brand/'.$brand['pictures'][$key]) : null;
        }

        return ['name' => $brand['name'], 'name_en' => $brand['name_en'], 'font' => $brand['font'], 'pictures' => $pictures, 'colour' => $brand['colour'], 'colour_dark' => $brand['colour_dark'],
            'colours' => ['main' => $brand['colour'], 'accent' => $brand['colour'], 'deep' => '#14211F', 'ground' => '#EEF2F1', 'ink' => '#14211F']];
    }

    /** @param array<string, mixed> $in */
    public static function saveBrand(array $in): void
    {
        $brand = self::brand();
        $before = $brand;
        foreach (['name', 'name_en'] as $key) {
            if (isset($in[$key])) {
                $text = trim((string) $in[$key]);
                $text !== '' && mb_strlen($text) <= 60 || throw new Fail('BAD_NAME', 'নাম ১ থেকে ৬০ অক্ষরের মধ্যে লিখুন।', 'Write a name of 1 to 60 letters.');
                $brand[$key] = $text;
            }
        }
        if (isset($in['font'])) {
            isset(self::FONTS[$in['font']]) || throw new Fail('BAD_FONT', 'এই ফন্ট নেই।', 'This font is not available.');
            $brand['font'] = $in['font'];
        }
        // On the light theme the colour is behind white words and on white paper; on the dark theme it is on dark paper with dark words on it.
        foreach (['colour' => ['#FFFFFF', '#EEF2F1'], 'colour_dark' => ['#16221F', '#0E1715']] as $key => $grounds) {
            if (isset($in[$key])) {
                preg_match('/^#[0-9a-fA-F]{6}$/', (string) $in[$key]) || throw new Fail('BAD_COLOUR', 'রং #007A5E ধাঁচে লিখুন।', 'Write the colour like #007A5E.');
                foreach ($grounds as $ground) {
                    $ratio = self::contrast($in[$key], $ground);
                    $ratio >= 4.5 || throw new Fail('LOW_CONTRAST', 'এই রঙে লেখা পড়া যাবে না (contrast '.number_format($ratio, 1).', দরকার ৪.৫)। '.($key === 'colour' ? 'আরও গাঢ়' : 'আরও হালকা').' রং নিন।',
                        'Words in this colour cannot be read (contrast '.number_format($ratio, 1).', 4.5 is needed). Take a '.($key === 'colour' ? 'darker' : 'lighter').' one.', 422, ['ratio' => $ratio]);
                }
                $brand[$key] = strtoupper($in[$key]);
            }
        }
        foreach ((array) ($in['pictures'] ?? []) as $key => $data) {
            if (in_array($key, ['light', 'dark', 'icon', 'favicon', 'mail'], true)) {
                $brand['pictures'][$key] = $data === null ? null : self::picture((string) base64_decode((string) $data, true));
            }
        }
        self::put('brand', $brand);
        self::put('brand_before', $before);
    }

    public static function brandBack(): void
    {
        $before = self::get('brand_before') ?? throw Fail::missing('brand');
        self::put('brand_before', self::brand());
        self::put('brand', $before);
    }

    /** Checks and keeps a PNG or SVG. The address changes with the content, so browsers never show an old one. */
    private static function picture(string $bytes): string
    {
        $bad = new Fail('BAD_PICTURE', 'PNG বা SVG দিন, সর্বোচ্চ ২ MB।', 'Give a PNG or SVG of 2 MB at most.');
        if ($bytes === '' || strlen($bytes) > 2 * 1024 * 1024) {
            throw $bad;
        }
        if (str_starts_with($bytes, "\x89PNG")) {
            $size = @getimagesizefromstring($bytes);
            is_array($size) && $size[0] <= 4000 && $size[1] <= 4000 || throw $bad;
            $kind = 'png';
        } else {
            $kind = 'svg';
            $doc = new \DOMDocument;
            // No doctype, so no entities. No scripts, handlers, styles from elsewhere or links out.
            stripos($bytes, '<!DOCTYPE') === false && stripos($bytes, '<!ENTITY') === false && @$doc->loadXML($bytes, LIBXML_NONET) && $doc->documentElement?->localName === 'svg' || throw $bad;
            foreach (iterator_to_array($doc->getElementsByTagName('*')) as $node) {
                if (in_array(strtolower($node->localName), ['script', 'foreignobject', 'iframe', 'image', 'use', 'a', 'animate', 'set', 'style'], true)) {
                    $node->parentNode?->removeChild($node);

                    continue;
                }
                foreach (iterator_to_array($node->attributes) as $attribute) {
                    if (stripos($attribute->nodeName, 'on') === 0 || stripos($attribute->nodeName, 'href') !== false || preg_match('/url\s*\(\s*["\']?\s*(?!#)|javascript:|expression/i', $attribute->nodeValue ?? '')) {
                        $node->removeAttributeNode($attribute);
                    }
                }
            }
            $bytes = (string) $doc->saveXML($doc->documentElement);
        }
        $name = substr(hash('sha256', $bytes), 0, 24).'.'.$kind;
        $folder = storage_path('app/brand');
        is_dir($folder) || mkdir($folder, 0755, true);
        file_put_contents("$folder/$name", $bytes);

        return $name;
    }

    public static function contrast(string $a, string $b): float
    {
        $light = function (string $hex): float {
            $parts = array_map(function (string $h): float {
                $c = hexdec($h) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
        };
        [$x, $y] = [$light($a), $light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    // ------------------------------------------------------------------ channels

    /** @return array<string, array{mode: string, cost: int, plans: array<string, array{on: bool, quota: ?int}>}> */
    public static function channels(): array
    {
        $kept = (array) self::get('channels', []);
        $all = [];
        foreach (self::CHANNELS as $name => $start) {
            $plans = [];
            foreach (self::PLANS as $plan) {
                $plans[$plan] = ($kept[$name]['plans'][$plan] ?? []) + ['on' => $name === 'share', 'quota' => null];
            }
            $all[$name] = ['mode' => $kept[$name]['mode'] ?? $start['mode'], 'cost' => $kept[$name]['cost'] ?? $start['cost'], 'plans' => $plans];
        }

        return $all;
    }

    /** Whether this shop has the channel now. A shop without it sees no trace of it. */
    public static function channelOn(string $channel): bool
    {
        $one = self::channels()[$channel];

        return $one['mode'] !== 'off' && ($one['plans'][Package::of()->plan ?? 'pro']['on'] ?? false);
    }

    /** @return array<string, mixed> */
    public static function carriers(): array
    {
        $kept = (array) self::get('carriers', []);
        $sms = ($kept['sms'] ?? []) + ['url' => null, 'method' => 'POST', 'fields' => null, 'sender' => null, 'ok' => null, 'key' => null];
        $wa = ($kept['whatsapp'] ?? []) + ['phone_id' => null, 'template' => null, 'language' => 'bn', 'key' => null];

        return ['sms' => $sms, 'whatsapp' => $wa];
    }

    /** @return array<string, mixed> for the admin page, without the keys */
    public static function channelPage(): array
    {
        $carriers = self::carriers();
        $ready = ['sms' => filled($carriers['sms']['url']) && filled($carriers['sms']['key']), 'whatsapp' => filled($carriers['whatsapp']['phone_id']) && filled($carriers['whatsapp']['template']) && filled($carriers['whatsapp']['key'])];

        return ['channels' => self::channels(), 'plans' => self::PLANS, 'agencies' => Package::counts(),
            'carriers' => collect($carriers)->map(fn (array $c, string $name): array => array_diff_key($c, ['key' => 1]) + ['ready' => $ready[$name], 'has_key' => filled($c['key'])])->all()];
    }

    /** @param array<string, mixed> $in */
    public static function saveChannels(array $in): void
    {
        $carriers = self::carriers();
        foreach (['sms' => ['url', 'method', 'fields', 'sender', 'ok'], 'whatsapp' => ['phone_id', 'template', 'language']] as $name => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $in['carriers'][$name] ?? [])) {
                    $carriers[$name][$key] = $in['carriers'][$name][$key];
                }
            }
            if (filled($in['carriers'][$name]['key'] ?? null)) {
                $carriers[$name]['key'] = Crypt::encryptString((string) $in['carriers'][$name]['key']);
            }
        }
        blank($carriers['sms']['url']) || str_starts_with($carriers['sms']['url'], 'https://') || throw new Fail('BAD_ADDRESS', 'ঠিকানা https:// দিয়ে শুরু হবে।', 'The address must begin with https://.');
        self::put('carriers', $carriers);
        $channels = self::channels();
        foreach ((array) ($in['channels'] ?? []) as $name => $one) {
            if (! isset($channels[$name])) {
                continue;
            }
            $mode = in_array($one['mode'] ?? '', ['off', 'test', 'on'], true) ? $one['mode'] : 'off';
            if ($mode === 'on' && in_array($name, ['sms', 'whatsapp'], true) && ! self::channelPage()['carriers'][$name]['ready']) {
                throw new Fail('NOT_SET_UP', 'আগে এই চ্যানেলের অ্যাকাউন্ট দিন।', 'Fill in the account of this channel first.');
            }
            $channels[$name] = ['mode' => $mode, 'cost' => max(0, (int) ($one['cost'] ?? 0)), 'plans' => []];
            foreach (self::PLANS as $plan) {
                $channels[$name]['plans'][$plan] = ['on' => (bool) ($one['plans'][$plan]['on'] ?? false), 'quota' => isset($one['plans'][$plan]['quota']) ? max(0, (int) $one['plans'][$plan]['quota']) : null];
            }
        }
        self::put('channels', $channels);
    }

    public static function token(int $bytes = 24): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** A link for a patient or company. Only its hash is kept; it ends by itself and can be taken back. */
    public static function link(string $kind, ?int $subject, int $days, array $data = []): string
    {
        $token = self::token();
        Shop::insert('links', ['hash' => hash('sha256', $token), 'kind' => $kind, 'subject_id' => $subject, 'data' => $data, 'expires_at' => now()->addDays($days), 'at' => now()]);

        return url('l/'.$token);
    }

    public static function slug(string $text): string
    {
        return Str::slug($text) ?: Str::lower(Str::random(8));
    }
}
