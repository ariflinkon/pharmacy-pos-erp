<?php

namespace App\Http\Api;

use App\Services\Admin;
use App\Services\Door;
use App\Services\Platform;
use App\Services\Site;
use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What the main website asks of us, signed with the shared secret (docs/online-tools.md in GeckoX-Business-Hub). */
final class SiteApi
{
    public function __invoke(Request $r, string $what): array|JsonResponse
    {
        Site::verify($r) || abort(401);
        $in = $r->json()->all();

        return match ($what) {
            'setup' => $this->setup($in), 'setup/save' => $this->saveSetup($in), 'face' => Platform::face(),
            'access-changed' => $this->changed((int) ($in['user'] ?? 0)), 'sign-out' => $this->signOut((int) ($in['user'] ?? 0)),
            'admin/overview' => Admin::overview(), 'admin/branding' => $this->branding(), 'admin/branding/save' => $this->saveBranding($in), 'admin/branding/back' => $this->brandingBack($in),
            'admin/channels' => Platform::channelPage(), 'admin/channels/save' => $this->saveChannels($in), 'admin/report' => $this->report((string) ($in['month'] ?? '')),
            default => abort(404),
        };
    }

    private function setup(array $in): array
    {
        $user = (array) ($in['user'] ?? []);
        isset($user['id']) || abort(422);
        Site::keep($user, $in['access'] ?? null);
        if (Door::owner((int) $user['id']) !== null) {
            return ['ready' => true];
        }
        $en = ($in['locale'] ?? 'bn') === 'en';

        return ['ready' => false, 'member' => false, 'fields' => [
            ['name' => 'address', 'label' => $en ? 'Address of the pharmacy' : 'ফার্মেসির ঠিকানা', 'type' => 'text', 'max' => 200, 'hint' => $en ? 'It is printed on every memo.' : 'প্রতিটি মেমোতে ছাপা হবে।'],
            ['name' => 'phone', 'label' => $en ? 'Phone of the pharmacy' : 'ফার্মেসির ফোন', 'type' => 'text', 'max' => 20, 'value' => (string) ($user['phone'] ?? '')],
            ['name' => 'people', 'label' => $en ? 'Who works there?' : 'দোকানে কে কাজ করেন?', 'type' => 'choice', 'value' => 'one', 'options' => [['value' => 'one', 'label' => $en ? 'I alone' : 'আমি একা'], ['value' => 'more', 'label' => $en ? 'I and my staff' : 'আমি ও কর্মীরা']]],
        ]];
    }

    private function saveSetup(array $in): array|JsonResponse
    {
        $user = (array) ($in['user'] ?? []);
        $a = array_map(fn ($v): string => is_string($v) ? trim($v) : '', (array) ($in['answers'] ?? []));
        isset($user['id']) || abort(422);
        Site::keep($user, $in['access'] ?? null);
        if (Door::owner((int) $user['id']) !== null) {
            return ['ok' => true];
        }
        ($in['access'] ?? null) !== null || throw new Fail('NO_PACKAGE', 'আগে একটি প্যাকেজ বা ফ্রি ট্রায়াল নিন।', 'Take a package or a free trial first.', 402);
        $en = ($in['locale'] ?? 'bn') === 'en';
        $wrong = [];
        $company = $a['company'] ?? '';
        $company !== '' && mb_strlen($company) <= 120 || $wrong['answers.company'] = [$en ? 'Write the name of the pharmacy.' : 'ফার্মেসির নাম লিখুন।'];
        ($a['address'] ?? '') !== '' || $wrong['answers.address'] = [$en ? 'Write the address.' : 'ঠিকানা লিখুন।'];
        preg_match('/^0\d{8,10}$/', Vault::phone($a['phone'] ?? '')) || $wrong['answers.phone'] = [$en ? 'Write the phone number, such as 01712345678.' : 'ফোন নম্বর লিখুন, যেমন ০১৭১২৩৪৫৬৭৮।'];
        in_array($a['people'] ?? '', ['one', 'more'], true) || $wrong['answers.people'] = [$en ? 'Choose one.' : 'একটি বাছুন।'];
        if ($wrong !== []) {
            return response()->json(['errors' => $wrong], 422);
        }
        try {
            DB::transaction(fn () => Door::makeShop($company, (int) $user['id'], (string) ($user['name'] ?? 'মালিক'), ['identity' => ['address' => mb_substr($a['address'], 0, 200), 'phone' => $a['phone']], 'settings' => ['one_person' => $a['people'] === 'one']]));
        } catch (UniqueConstraintViolationException) {
            // The same form came twice at once. The shop is there.
        }

        return ['ok' => true];
    }

    private function changed(int $user): array
    {
        DB::table('site_accounts')->where('id', $user)->update(['access_at' => null]);

        return ['ok' => true];
    }

    private function signOut(int $user): array
    {
        $staff = Door::owner($user);
        $staff === null || Shop::within((int) $staff->shop_id, fn () => Door::shut((int) $staff->id));
        DB::table('admin_sessions')->where('account', $user)->delete();

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ pages of the website's own administration

    private function branding(): array
    {
        $brand = Platform::brand();
        $face = Platform::face();
        $names = fn (string $key): array => array_map(fn (array $font): string => $font[0], Platform::FONTS[$key]);
        $files = fn (string $key): array => array_map(fn (array $font): string => url("build/fonts/$font[2]-wght-normal.woff2"), Platform::FONTS[$key]);

        // The keys are those of docs/online-tools.md there. A title that is null follows the name.
        return ['title' => $brand['title'], 'title_en' => $brand['title_en'], 'main' => $face['colour'], 'themes' => Platform::THEMES, 'font' => $brand['font_bn'], 'fonts' => $names('font_bn'), 'fonts_en' => $names('font_en'),
            'font_files' => ['bn' => $files('font_bn'), 'en' => $files('font_en')], 'mark' => url('mark').'/{main}.svg'] + $face + ['before' => ($b = Platform::get('brand_before')) === null ? null : ['name' => $b['name'], 'name_en' => $b['name_en']]];
    }

    private function saveBranding(array $in): array
    {
        if (isset($in['font'])) {
            $in['font_bn'] = $in['font'];
        }
        // The website asks for one main colour. The dark theme gets a lighter one of the same kind.
        if (isset($in['main']) && strcasecmp((string) $in['main'], Platform::brand()['colour']) !== 0) {
            $in['colour'] = $in['main'];
            $in['colour_dark'] = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $in['main']) ? Platform::forNight($in['main']) : null;
        }
        Platform::saveBrand($in);
        Platform::audit('site:'.($in['admin'] ?? '?'), 'brand.save', ['name' => $in['name'] ?? null], $in['reason'] ?? null);

        return $this->branding();
    }

    private function brandingBack(array $in): array
    {
        Platform::brandBack();
        Platform::audit('site:'.($in['admin'] ?? '?'), 'brand.back', null, $in['reason'] ?? null);

        return $this->branding();
    }

    private function saveChannels(array $in): array
    {
        Platform::saveChannels($in);
        Platform::audit('site:'.($in['admin'] ?? '?'), 'channels.save', ['channels' => $in['channels'] ?? null], $in['reason'] ?? null);

        return Platform::channelPage();
    }

    private function report(string $month): array
    {
        $months = Admin::months();
        $month = in_array($month, $months, true) ? $month : ($months[0] ?? now()->format('Y-m'));

        return ['month' => $month, 'months' => $months, 'rows' => Admin::messages($month)];
    }
}
