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
    public const BRAND = ['name' => 'ফার্মেসি কাউন্টার', 'name_en' => 'Pharmacy Counter', 'colour' => '#007A5E', 'colour_dark' => '#5CC9A7', 'accent' => null, 'title' => null, 'title_en' => null, 'font_bn' => 'anek', 'font_en' => 'anek', 'pictures' => []];

    /** Name for the admin, family in ui/src/tokens.css, file in ui/public/fonts. Names and strengths of medicines keep a letter of their own (--drug). */
    public const FONTS = [
        'font_bn' => ['anek' => ['Anek Bangla', 'Anek Bangla', 'anek-bangla-bengali'], 'noto' => ['Noto Sans Bengali', 'Noto Sans Bengali', 'noto-sans-bengali-bengali'], 'baloo' => ['Baloo Da 2', 'Baloo Da 2', 'baloo-da-2-bengali'], 'serif' => ['Noto Serif Bengali', 'Noto Serif Bengali', 'noto-serif-bengali-bengali']],
        'font_en' => ['anek' => ['Anek', 'Anek Latin', 'anek-bangla-latin'], 'inter' => ['Inter', 'Inter', 'inter-latin'], 'source' => ['Source Sans 3', 'Source Sans 3', 'source-sans-3-latin'], 'atkinson' => ['Atkinson Hyperlegible Next', 'Atkinson Hyperlegible Next', 'atkinson-hyperlegible-next-latin']],
    ];

    /** Ready pairs. Words can be read on each, and none is red or amber: those are warnings at the counter. */
    public const THEMES = [
        ['name' => 'Pharmacy green', 'main' => '#007A5E', 'accent' => '#1B5E94'], ['name' => 'River blue', 'main' => '#1B5E94', 'accent' => '#0B6E7A'],
        ['name' => 'Royal blue', 'main' => '#1D4ED8', 'accent' => '#4B3FA8'], ['name' => 'Deep teal', 'main' => '#0F5C63', 'accent' => '#3F6212'],
        ['name' => 'Forest', 'main' => '#14573C', 'accent' => '#4A6A1F'], ['name' => 'Violet', 'main' => '#6B3FA0', 'accent' => '#1B5E94'],
        ['name' => 'Plum', 'main' => '#8A3A74', 'accent' => '#5B4B8A'], ['name' => 'Slate', 'main' => '#334E68', 'accent' => '#0B6E7A'],
    ];

    /** `app` is the icon of a phone, always PNG: the website's admin draws it from the icon. */
    private const PICTURES = ['light', 'dark', 'icon', 'favicon', 'mail', 'app'];

    /** What a colour has to be read on. On the light theme it is behind white words and on white paper; on the dark theme on dark paper with dark words on it. */
    private const GROUNDS = ['colour' => ['#FFFFFF', '#EEF2F1'], 'accent' => ['#FFFFFF', '#EEF2F1'], 'colour_dark' => ['#16221F', '#0E1715']];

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
        foreach (self::PICTURES as $key) {
            $pictures[$key] = isset($brand['pictures'][$key]) ? url('brand/'.$brand['pictures'][$key]) : null;
        }

        // The built-in icon, for when there is no other.
        $pictures['mark'] = url('mark/'.strtolower(ltrim($brand['colour'], '#')).'.svg');
        $accent = $brand['accent'] ?? $brand['colour'];

        return ['name' => $brand['name'], 'name_en' => $brand['name_en'], 'title' => $brand['title'] ?? $brand['name'], 'title_en' => $brand['title_en'] ?? $brand['name_en'],
            'font_bn' => $brand['font_bn'], 'font_en' => $brand['font_en'], 'stack' => "'".self::FONTS['font_en'][$brand['font_en']][1]."', '".self::FONTS['font_bn'][$brand['font_bn']][1]."'",
            'accent' => $accent, 'accent_dark' => $accent === $brand['colour'] ? $brand['colour_dark'] : self::forNight($accent), 'pictures' => $pictures, 'colour' => $brand['colour'], 'colour_dark' => $brand['colour_dark'],
            'colours' => ['main' => $brand['colour'], 'accent' => $accent, 'deep' => '#14211F', 'ground' => '#EEF2F1', 'ink' => '#14211F']];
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
        // Left empty, the browser tab shows the name.
        foreach (['title', 'title_en'] as $key) {
            if (array_key_exists($key, $in)) {
                $text = trim((string) $in[$key]);
                mb_strlen($text) <= 80 || throw new Fail('BAD_TITLE', 'টাইটেল ৮০ অক্ষরের মধ্যে লিখুন।', 'Write a title of 80 letters at most.');
                $brand[$key] = $text === '' ? null : $text;
            }
        }
        foreach (self::FONTS as $key => $fonts) {
            if (isset($in[$key])) {
                is_string($in[$key]) && isset($fonts[$in[$key]]) || throw new Fail('BAD_FONT', 'এই ফন্ট নেই।', 'This font is not available.');
                $brand[$key] = $in[$key];
            }
        }
        foreach (self::GROUNDS as $key => $grounds) {
            if (isset($in[$key])) {
                preg_match('/^#[0-9a-fA-F]{6}$/', (string) $in[$key]) || throw new Fail('BAD_COLOUR', 'রং #007A5E ধাঁচে লিখুন।', 'Write the colour like #007A5E.');
                foreach ($grounds as $ground) {
                    $ratio = self::contrast($in[$key], $ground);
                    $ratio >= 4.5 || throw new Fail('LOW_CONTRAST', 'এই রঙে লেখা পড়া যাবে না (contrast '.number_format($ratio, 1).', দরকার ৪.৫)। '.($key === 'colour_dark' ? 'আরও হালকা' : 'আরও গাঢ়').' রং নিন।',
                        'Words in this colour cannot be read (contrast '.number_format($ratio, 1).', 4.5 is needed). Take a '.($key === 'colour_dark' ? 'lighter' : 'darker').' one.', 422, ['ratio' => $ratio]);
                }
                $brand[$key] = strtoupper($in[$key]);
            }
        }
        foreach ((array) ($in['pictures'] ?? []) as $key => $data) {
            if (in_array($key, self::PICTURES, true)) {
                $brand['pictures'][$key] = $data === null ? null : self::picture((string) base64_decode((string) $data, true));
            }
        }
        // The icon of a phone was drawn from the old icon or colour.
        if (! isset($in['pictures']['app']) && (array_key_exists('icon', (array) ($in['pictures'] ?? [])) || $brand['colour'] !== $before['colour'])) {
            $brand['pictures']['app'] = null;
        }
        if ($brand !== $before) {
            self::put('brand', $brand);
            self::put('brand_before', $before);
        }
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

    /** The same colour for the dark theme, made lighter until it can be read there. */
    public static function forNight(string $colour): string
    {
        $parts = array_map(hexdec(...), str_split(ltrim($colour, '#'), 2));
        for ($white = 0; $white <= 100; $white += 4) {
            $lighter = vsprintf('#%02X%02X%02X', array_map(fn (int $c): int => intdiv($c * (100 - $white) + 255 * $white, 100), $parts));
            if (min(array_map(fn (string $ground): float => self::contrast($lighter, $ground), self::GROUNDS['colour_dark'])) >= 6) {
                return $lighter;
            }
        }

        return '#FFFFFF';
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
