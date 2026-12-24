<?php

namespace App\Support;

use App\Domain\Calc;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The shop, branch and person this request works for, and the only door to the tables of a shop.
 *
 * Shop::table() always carries shop_id. The shop comes from the login and never from the request. Without a shop nothing
 * can be read. tests/Feature/IsolationTest refuses code that opens such a table in another way.
 */
final class Shop
{
    private static ?object $shop = null;

    private static ?object $staff = null;

    private static ?object $device = null;

    private static ?int $branch = null;

    /** @var array<string, mixed>|null */
    private static ?array $settings = null;

    /** What a shop starts with. Everything about money, law or safety that the shop may decide stands here. */
    public const DEFAULTS = [
        'day_ends_at' => 0, 'cashier_separate' => false, 'round_step' => 0, 'manager_sees_cost' => false, 'store_sees_cost' => false, 'owner_sees_health' => false,
        'discount_limit_bp' => ['manager' => 1000, 'pharmacist' => 500, 'seller' => 500], 'void_limit' => 200000, 'adjust_limit' => 100000, 'return_days' => 7, 'one_person' => false,
        'rx_queue' => false, 'scan_check' => false, 'alert_days' => [180, 90, 60, 30], 'lead_days' => 3, 'cover_days' => 15, 'safety_days' => 5, 'refill_before' => 3,
        'fridge_min' => 20, 'fridge_max' => 80, 'room_max' => 300, 'rx_photo_months' => 24, 'invoice_months' => 24, 'reader_on' => false, 'order_page' => false, 'order_slug' => null,
        'memo_width' => 80, 'sounds' => true, 'keys' => [], 'recent_health_days' => 90, 'lookalike_ask' => true, 'closing_blind' => true, 'member_discount_bp' => 0, 'bonus_bp' => 0, 'label_size' => '38x25',
        'customer_screen' => false, 'pay_number' => null, 'default_credit_limit' => 0, 'order_min_stock_first' => true,
    ];

    public static function enter(object $shop, ?object $staff = null, ?object $device = null, ?int $branch = null): void
    {
        [self::$shop, self::$staff, self::$device, self::$settings] = [$shop, $staff, $device, null];
        self::$branch = $branch;
    }

    public static function leave(): void
    {
        self::$shop = self::$staff = self::$device = self::$branch = self::$settings = null;
    }

    /** Runs a job of one shop and goes back to where it was. */
    public static function within(int $id, callable $do, ?int $branch = null): mixed
    {
        $before = [self::$shop, self::$staff, self::$device, self::$branch];
        self::enter(DB::table('shops')->find($id) ?? throw new LogicException("Shop $id does not exist."), null, null, $branch);
        try {
            return $do();
        } finally {
            [self::$shop, self::$staff, self::$device, self::$branch] = $before;
            self::$settings = null;
        }
    }

    public static function id(): int
    {
        return self::$shop->id ?? throw new LogicException('No shop: a table of a shop was opened outside of a login.');
    }

    public static function row(): object
    {
        self::id();

        return self::$shop;
    }

    public static function staff(): object
    {
        return self::$staff ?? throw Fail::denied();
    }

    public static function staffId(): ?int
    {
        return self::$staff->id ?? null;
    }

    public static function device(): ?object
    {
        return self::$device;
    }

    public static function counterId(): ?int
    {
        return self::$device->counter_id ?? null;
    }

    /** The branch of this device, or the one chosen by somebody who may see several. */
    public static function branch(): int
    {
        return self::$branch ??= (int) (self::$device->branch_id ?? self::table('branches')->where('active', true)->orderBy('id')->value('id'));
    }

    public static function table(string $name): Builder
    {
        if (in_array($name, Tenant::GLOBAL, true)) {
            throw new LogicException("$name is not a table of a shop.");
        }

        return DB::table($name)->where("$name.shop_id", self::id());
    }

    /** @param array<string, mixed> $row */
    public static function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId(self::pack($row));
    }

    /** Does nothing when the row is already there. @param array<string, mixed> $row */
    public static function insertOnce(string $table, array $row): bool
    {
        return DB::table($table)->insertOrIgnore(self::pack($row)) > 0;
    }

    /** @param list<array<string, mixed>> $rows */
    public static function insertAll(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $part) {
            DB::table($table)->insert(array_map(self::pack(...), $part));
        }
    }

    /** The second check: a number from a request must belong to this shop. */
    public static function get(string $table, mixed $id, bool $lock = false): object
    {
        return self::table($table)->where("$table.id", (int) $id)->when($lock, fn (Builder $q) => $q->lockForUpdate())->first() ?? throw Fail::missing($table);
    }

    public static function setting(string $key): mixed
    {
        self::$settings ??= array_replace(self::DEFAULTS, json_decode(self::row()->settings ?? '{}', true) ?: []);

        return self::$settings[$key] ?? null;
    }

    /** @param array<string, mixed> $values */
    public static function set(array $values): void
    {
        $now = array_replace(json_decode(DB::table('shops')->where('id', self::id())->value('settings') ?? '{}', true) ?: [], $values);
        DB::table('shops')->where('id', self::id())->update(['settings' => json_encode($now, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        self::$shop->settings = json_encode($now);
        self::$settings = null;
    }

    public static function now(): int
    {
        return now()->timestamp;
    }

    /** Today in Dhaka, for expiry. */
    public static function today(): string
    {
        return Calc::day(self::now());
    }

    /** The day of the books, for a shop that closes after midnight. */
    public static function day(?int $at = null): string
    {
        return Calc::businessDay($at ?? self::now(), (int) self::setting('day_ends_at'));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function pack(array $row): array
    {
        return ['shop_id' => self::id()] + array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v, $row);
    }
}
