<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** What the package of a shop allows. The licence panel decides; geckox.net tells us and we keep only its last answer. */
final class Package
{
    /** Starting limits, used only when the panel has not told us any. The features of law and safety are in every package and so not listed. */
    public const START = [
        'starter' => ['max_branches' => 1, 'max_counters' => 1, 'max_staff' => 3, 'wholesale' => false, 'delivery' => false, 'central_buying' => false],
        'pro' => ['max_branches' => 1, 'max_counters' => 4, 'max_staff' => 15, 'wholesale' => true, 'delivery' => true, 'central_buying' => false],
        'chain' => ['max_branches' => null, 'max_counters' => null, 'max_staff' => null, 'wholesale' => true, 'delivery' => true, 'central_buying' => true],
    ];

    private const GRACE = 7 * 86400;

    /** @return object{plan: ?string, name: ?string, state: string, trial: bool, ends_at: ?int, grace_until: ?int, allows: array<string, mixed>} */
    public static function of(): object
    {
        $shop = Shop::row();
        // Practising follows the package of the real shop.
        $shop = $shop->training_of ? DB::table('shops')->find($shop->training_of) : $shop;
        if ($shop->demo !== null) {
            return (object) ['plan' => $shop->demo, 'name' => ucfirst($shop->demo), 'state' => 'active', 'trial' => false, 'ends_at' => null, 'grace_until' => null, 'allows' => self::START[$shop->demo]];
        }

        return self::read(json_decode(DB::table('site_accounts')->where('id', $shop->owner_account)->value('access') ?? 'null', true));
    }

    /** @param array<string, mixed>|null $a */
    public static function read(?array $a): object
    {
        if ($a === null) {
            return (object) ['plan' => null, 'name' => null, 'state' => 'none', 'trial' => false, 'ends_at' => null, 'grace_until' => null, 'allows' => self::START['starter']];
        }
        $plan = in_array($a['plan'] ?? null, Platform::PLANS, true) ? $a['plan'] : 'starter';
        $ends = $a['ends_at'] ?? null;
        $grace = $a['grace_until'] ?? ($ends === null ? null : $ends + self::GRACE);
        $state = $a['status'] ?? 'active';
        // The website may be silent for days. The end of the package still counts.
        if (in_array($state, ['active', 'grace'], true) && $ends !== null && now()->timestamp > $ends) {
            $state = now()->timestamp > $grace ? 'expired' : 'grace';
        }

        return (object) ['plan' => $plan, 'name' => $a['plan_name'] ?? ucfirst($plan), 'state' => $state, 'trial' => (bool) ($a['trial'] ?? false), 'ends_at' => $ends, 'grace_until' => $grace,
            'allows' => is_array($a['entitlements'] ?? null) ? $a['entitlements'] + self::START[$plan] : self::START[$plan]];
    }

    public static function live(): bool
    {
        return in_array(self::of()->state, ['active', 'grace'], true);
    }

    /**
     * New sales stop when the package and its extra days are over. A shift that is open is never cut off, and a bill made
     * offline before the end is still taken.
     */
    public static function needSale(?int $deviceAt = null): void
    {
        $package = self::of();
        if (in_array($package->state, ['active', 'grace'], true)) {
            return;
        }
        $end = $package->grace_until ?? 0;
        if ($deviceAt !== null && $deviceAt <= $end) {
            return;
        }
        $counter = Shop::counterId();
        if ($end > 0 && $counter !== null && Shop::table('shifts')->where('counter_id', $counter)->whereNull('closed_at')->where('opened_at', '<=', gmdate('Y-m-d H:i:s', $end))->exists()) {
            return;
        }
        throw new Fail('PACKAGE_ENDED', 'প্যাকেজের মেয়াদ শেষ, তাই নতুন বিক্রি বন্ধ। পুরোনো তথ্য, রেজিস্টার ও ডাউনলোড চালু আছে। মালিককে নবায়ন করতে বলুন।', 'The package has ended, so new sales are off. Old records, registers and downloads still work. Ask the owner to renew.', 402);
    }

    public static function needLive(): void
    {
        self::live() || throw new Fail('PACKAGE_ENDED', 'প্যাকেজের মেয়াদ শেষ। নতুন কাজের জন্য নবায়ন করুন। পুরোনো তথ্য দেখা ও নামানো যাবে।', 'The package has ended. Renew it for new work. Old records can still be read and downloaded.', 402);
    }

    public static function allows(string $what): bool
    {
        return (bool) (self::of()->allows[$what] ?? false);
    }

    public static function need(string $what): void
    {
        self::allows($what) || throw new Fail('NOT_IN_PACKAGE', 'এই সুবিধা আপনার প্যাকেজে নেই।', 'This is not part of your package.', 402, ['what' => $what]);
    }

    /** Whether one more branch, counter or member of staff fits. */
    public static function room(string $what, int $have): void
    {
        $most = self::of()->allows["max_$what"] ?? null;
        if ($most !== null && $have >= $most) {
            throw new Fail('LIMIT', "এই প্যাকেজে সর্বোচ্চ {$most}টি রাখা যায়। বড় প্যাকেজ নিলে আরও যোগ করতে পারবেন।", "This package holds {$most} at most. A bigger one holds more.", 402, ['what' => $what, 'most' => $most]);
        }
    }

    /** @return array<string, int> shops by package */
    public static function counts(): array
    {
        $counts = array_fill_keys(Platform::PLANS, 0);
        foreach (DB::table('shops')->join('site_accounts', 'site_accounts.id', '=', 'shops.owner_account')->pluck('access') as $access) {
            $package = self::read(json_decode($access ?? 'null', true));
            if (in_array($package->state, ['active', 'grace'], true)) {
                $counts[$package->plan]++;
            }
        }

        return $counts;
    }
}
