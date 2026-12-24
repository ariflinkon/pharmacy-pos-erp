<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Ways in: the owner through geckox.net, the staff with a PIN on a computer or phone that the owner has paired. */
final class Door
{
    public const LOGIN_HOURS = 16;

    private const TRIES = 5;

    /** Makes everything a new shop needs, so that the first memo can be printed at once. */
    public static function makeShop(string $name, ?int $account, string $ownerName, array $more = []): int
    {
        $id = (int) DB::table('shops')->insertGetId(['owner_account' => $account, 'name' => $name, 'identity' => json_encode($more['identity'] ?? (object) [], JSON_UNESCAPED_UNICODE), 'settings' => json_encode($more['settings'] ?? (object) []),
            'demo' => $more['demo'] ?? null, 'training_of' => $more['training_of'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        Shop::within($id, function () use ($name, $account, $ownerName): void {
            $branch = self::makeBranch($name);
            self::makeCounter($branch, '১');
            Shop::insert('staff', ['account' => $account, 'name' => $ownerName, 'roles' => ['owner'], 'sees_cost' => true, 'created_at' => now(), 'updated_at' => now()]);
            foreach ([['bank', null, 'ব্যাংক', 0], ['mfs', 'bkash', 'বিকাশ', 0], ['mfs', 'nagad', 'নগদ (MFS)', 0], ['mfs', 'rocket', 'রকেট', 0], ['card', 'card', 'কার্ড মেশিন', 0]] as [$kind, $method, $label, $fee]) {
                Shop::insert('money_accounts', ['kind' => $kind, 'method' => $method, 'name' => $label, 'fee_bp' => $fee]);
            }
        });

        return $id;
    }

    public static function makeBranch(string $name): int
    {
        $branch = Shop::insert('branches', ['name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Shop::insert('money_accounts', ['branch_id' => $branch, 'kind' => 'cash', 'name' => 'সিন্দুক']);

        return $branch;
    }

    public static function makeCounter(int $branch, string $label): int
    {
        $used = Shop::table('counters')->pluck('letter')->all();
        $letter = 'A';
        while (in_array($letter, $used, true)) {
            $letter = str_increment($letter);
        }
        $id = Shop::insert('counters', ['branch_id' => $branch, 'name' => "কাউন্টার $label", 'letter' => $letter, 'active' => true]);
        Shop::insert('money_accounts', ['branch_id' => $branch, 'counter_id' => $id, 'kind' => 'drawer', 'name' => "ড্রয়ার, কাউন্টার $label"]);

        return $id;
    }

    /** @return string the token, told once */
    public static function login(object $staff, ?object $device): string
    {
        $token = Platform::token(32);
        Shop::table('logins')->where('expires_at', '<', now())->delete();
        Shop::insert('logins', ['staff_id' => $staff->id, 'device_id' => $device->id ?? null, 'token' => hash('sha256', $token), 'expires_at' => now()->addHours(self::LOGIN_HOURS), 'at' => now()]);

        return $token;
    }

    /** Puts the shop of this token in place. */
    public static function enter(?string $login, ?string $device, ?int $branch = null): bool
    {
        // The token is what tells the shop, so these two reads come before there is one.
        $row = $login === null ? null : DB::table('logins')->where('token', hash('sha256', $login))->where('expires_at', '>', now())->first();
        if ($row === null) {
            return false;
        }
        $staff = DB::table('staff')->where(['id' => $row->staff_id, 'shop_id' => $row->shop_id, 'active' => true])->first();
        if ($staff === null) {
            return false;
        }
        $shop = DB::table('shops')->find($row->shop_id);
        $paired = self::device($device);
        // In the practice shop the login itself knows its counter: the device keeps its place in the real shop.
        if ($shop->training_of !== null && $row->device_id !== null) {
            $paired = DB::table('devices')->where(['id' => $row->device_id, 'shop_id' => $shop->id])->first();
        }
        // A device of another shop on the same computer says nothing here.
        $paired = $paired !== null && (int) $paired->shop_id === (int) $shop->id ? $paired : null;
        if ($row->device_id !== null && $paired?->id !== $row->device_id) {
            return false;                                                               // a PIN login works only on the device it was made on
        }
        Shop::enter($shop, $staff, $paired);
        $allowed = json_decode($staff->branches ?? 'null', true);
        $branch ??= $paired->branch_id ?? ($allowed[0] ?? null);
        if ($branch !== null) {
            Shop::get('branches', $branch);
            if ($allowed !== null && ! in_array((int) $branch, array_map('intval', $allowed), true)) {
                throw Fail::denied();
            }
        }
        Shop::enter($shop, $staff, $paired, $branch === null ? null : (int) $branch);

        return true;
    }

    public static function device(?string $token): ?object
    {
        return $token === null ? null : DB::table('devices')->where('token', hash('sha256', $token))->where('active', true)->first();
    }

    /** @return array{token: string, device: object} */
    public static function pair(int $branch, ?int $counter, string $name, string $kind = 'web'): array
    {
        Shop::get('branches', $branch);
        if ($counter !== null) {
            Shop::get('counters', $counter)->branch_id == $branch || throw Fail::missing('counters');
            // One counter, one computer: its memo numbers are given out there, also offline.
            Shop::table('devices')->where('counter_id', $counter)->update(['counter_id' => null]);
        }
        $token = Platform::token(32);
        $id = Shop::insert('devices', ['branch_id' => $branch, 'counter_id' => $counter, 'name' => $name, 'kind' => $kind, 'token' => hash('sha256', $token), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Audit::add('device.pair', 'devices', $id, null, ['name' => $name, 'counter' => $counter]);

        return ['token' => $token, 'device' => Shop::get('devices', $id)];
    }

    /** A short code the owner reads out, for a phone or a second computer. Good once, for ten minutes. */
    public static function pairCode(int $branch, ?int $counter, string $name): string
    {
        $code = (string) random_int(10000000, 99999999);
        Shop::insert('devices', ['branch_id' => Shop::get('branches', $branch)->id, 'counter_id' => $counter, 'name' => $name, 'kind' => 'web', 'pair_code' => hash('sha256', $code), 'pair_until' => now()->addMinutes(10), 'active' => false, 'created_at' => now(), 'updated_at' => now()]);

        return $code;
    }

    /** @return array{token: string, device: object} */
    public static function usePairCode(string $code, string $kind): array
    {
        $row = DB::table('devices')->where('pair_code', hash('sha256', Calc::digits(trim($code))))->where('pair_until', '>', now())->first()
            ?? throw new Fail('BAD_CODE', 'কোডটি ভুল বা পুরোনো। মালিকের কাছ থেকে নতুন কোড নিন।', 'The code is wrong or too old. Ask the owner for a new one.');
        $token = Platform::token(32);

        return Shop::within((int) $row->shop_id, function () use ($row, $token, $kind): array {
            if ($row->counter_id !== null) {
                Shop::table('devices')->where('counter_id', $row->counter_id)->where('id', '!=', $row->id)->update(['counter_id' => null]);
            }
            Shop::table('devices')->where('id', $row->id)->update(['token' => hash('sha256', $token), 'pair_code' => null, 'pair_until' => null, 'active' => true, 'kind' => $kind === 'app' ? 'app' : 'web']);

            return ['token' => $token, 'device' => Shop::get('devices', $row->id)];
        });
    }

    /** @return array{token: string, staff: object} */
    public static function pin(object $device, int $staffId, string $pin): array
    {
        return Shop::within((int) $device->shop_id, function () use ($device, $staffId, $pin): array {
            $staff = Shop::get('staff', $staffId);
            $wrong = new Fail('WRONG_PIN', 'PIN মেলেনি। আবার লিখুন।', 'The PIN is wrong. Try again.', 401);
            if (! $staff->active || $staff->pin === null) {
                throw $wrong;
            }
            if ($staff->pin_locked_until !== null && $staff->pin_locked_until > now()->toDateTimeString()) {
                throw new Fail('PIN_LOCKED', '৫ বার ভুল হয়েছে। ১৫ মিনিট পর আবার চেষ্টা করুন, বা মালিককে নতুন PIN দিতে বলুন।', 'Wrong five times. Try again in 15 minutes, or ask the owner for a new PIN.', 423);
            }
            if (! Hash::check(Calc::digits($pin), $staff->pin)) {
                $tries = $staff->pin_tries + 1;
                Shop::table('staff')->where('id', $staff->id)->update($tries >= self::TRIES ? ['pin_tries' => 0, 'pin_locked_until' => now()->addMinutes(15)] : ['pin_tries' => $tries]);
                throw $wrong;
            }
            $branches = json_decode($staff->branches ?? 'null', true);
            if ($branches !== null && ! in_array((int) $device->branch_id, array_map('intval', $branches), true)) {
                throw new Fail('OTHER_BRANCH', 'আপনি এই শাখার কর্মী নন।', 'You do not work in this branch.', 403);
            }
            Shop::table('staff')->where('id', $staff->id)->update(['pin_tries' => 0, 'pin_locked_until' => null]);

            return ['token' => self::login($staff, $device), 'staff' => $staff];
        }, (int) $device->branch_id);
    }

    public static function setPin(int $staff, string $pin): void
    {
        $pin = Calc::digits($pin);
        preg_match('/^\d{6}$/', $pin) || throw new Fail('BAD_PIN', 'PIN হবে ৬ সংখ্যার।', 'A PIN has 6 digits.');
        if (preg_match('/^(\d)\1{5}$/', $pin) || in_array($pin, ['123456', '654321', '012345'], true)) {
            throw new Fail('EASY_PIN', 'এই PIN সহজে আন্দাজ করা যায়। অন্যটি দিন।', 'This PIN is easy to guess. Take another.');
        }
        Shop::table('staff')->where('id', Shop::get('staff', $staff)->id)->update(['pin' => Hash::make($pin), 'pin_tries' => 0, 'pin_locked_until' => null, 'updated_at' => now()]);
        Audit::add('staff.pin', 'staff', $staff);
    }

    /** Ends every login of somebody, on every device. */
    public static function shut(int $staff): void
    {
        Shop::table('logins')->where('staff_id', $staff)->delete();
    }

    public static function owner(int $account): ?object
    {
        return DB::table('staff')->join('shops', 'shops.id', '=', 'staff.shop_id')->where('staff.account', $account)->where('staff.active', true)->whereNull('shops.training_of')->first(['staff.*']);
    }

    public static function mayHere(string $what): bool
    {
        return Roles::may($what);
    }
}
