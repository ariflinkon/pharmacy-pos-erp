<?php

namespace App\Support;

/** Who may do what (docs/SPEC.md, part 7). The server asks this for every address; the screens only hide what it refuses. */
final class Roles
{
    public const ALL = ['owner', 'manager', 'pharmacist', 'seller', 'cashier', 'store', 'accountant', 'rider'];

    private const MAY = [
        'sell' => ['owner', 'manager', 'pharmacist', 'seller'],
        'pay' => ['owner', 'manager', 'pharmacist', 'seller', 'cashier'],
        'bills' => ['owner', 'manager', 'pharmacist', 'seller', 'cashier', 'accountant'],
        'undo' => ['owner', 'manager'],
        'undo.ask' => ['owner', 'manager', 'pharmacist', 'seller', 'cashier'],
        'rx' => ['owner', 'manager', 'pharmacist', 'seller'],
        'stock.see' => ['owner', 'manager', 'pharmacist', 'seller', 'cashier', 'store', 'accountant'],
        'stock' => ['owner', 'manager', 'pharmacist', 'store'],
        'stock.count' => ['owner', 'manager', 'pharmacist', 'seller', 'store'],
        'stock.approve' => ['owner', 'manager'],
        'buy' => ['owner', 'manager', 'pharmacist', 'store'],
        'buy.see' => ['owner', 'manager', 'pharmacist', 'store', 'accountant'],
        'supplier.pay' => ['owner', 'accountant'],
        'customers' => ['owner', 'manager', 'pharmacist', 'seller', 'cashier', 'accountant'],
        'register.see' => ['owner', 'manager', 'pharmacist', 'accountant'],
        'register' => ['pharmacist'],
        'papers' => ['owner', 'manager', 'pharmacist'],
        'books.see' => ['owner', 'manager', 'accountant'],
        'books' => ['owner', 'accountant'],
        'spend' => ['owner', 'manager', 'accountant', 'cashier'],
        'today' => ['owner', 'manager', 'accountant'],
        'reports' => ['owner', 'manager', 'accountant'],
        'approve' => ['owner', 'manager'],
        'staff' => ['owner'],
        'staff.see' => ['owner', 'manager'],
        'settings' => ['owner'],
        'export' => ['owner', 'accountant'],
        'import' => ['owner', 'manager', 'store'],
        'deliver' => ['owner', 'manager', 'pharmacist', 'seller', 'cashier'],
        'ride' => ['rider', 'owner', 'manager'],
        'any' => self::ALL,
    ];

    /** @return list<string> */
    public static function of(object $staff): array
    {
        $roles = json_decode($staff->roles, true) ?: [];
        // In a shop with one person, that person stands at every place.
        if (in_array('owner', $roles, true) && Shop::setting('one_person')) {
            $roles = [...$roles, 'manager', 'seller', 'cashier', 'store', 'accountant', 'rider'];
        }
        if ($staff->pharmacist) {
            $roles[] = 'pharmacist';
        }

        return array_values(array_unique($roles));
    }

    public static function may(string $what, ?object $staff = null): bool
    {
        $staff ??= Shop::staffId() === null ? null : Shop::staff();
        if ($staff === null) {
            return false;
        }
        $roles = self::of($staff);

        return match ($what) {
            // Only a registered pharmacist checks a prescription or goes past a warning that stops.
            'rx.check', 'safety.pass' => in_array('pharmacist', $roles, true),
            'cost' => array_intersect($roles, ['owner', 'accountant']) !== [] || (in_array('manager', $roles, true) && (Shop::setting('manager_sees_cost') || $staff->sees_cost))
                || (in_array('store', $roles, true) && (Shop::setting('store_sees_cost') || $staff->sees_cost)),
            'health' => in_array('pharmacist', $roles, true) || (in_array('owner', $roles, true) && Shop::setting('owner_sees_health')),
            default => array_intersect($roles, self::MAY[$what] ?? throw new \LogicException("Unknown right: $what")) !== [],
        };
    }

    public static function need(string $what): void
    {
        self::may($what) || throw Fail::denied();
    }

    /** @return list<string> everything this person may do, for the screens */
    public static function list(object $staff): array
    {
        return array_values(array_filter([...array_keys(self::MAY), 'rx.check', 'safety.pass', 'cost', 'health'], fn (string $what): bool => self::may($what, $staff)));
    }

    /** The largest discount this person gives alone. */
    public static function discountLimit(object $staff): int
    {
        $roles = self::of($staff);
        if (in_array('owner', $roles, true)) {
            return 10000;
        }
        $limits = (array) Shop::setting('discount_limit_bp');

        return $staff->discount_limit_bp ?? (int) max([0, ...array_map(fn (string $role): int => (int) ($limits[$role] ?? 0), $roles)]);
    }
}
