<?php

namespace App\Services;

use App\Support\Shop;

/** Who changed what, with the value before and after. Only ever added to. */
final class Audit
{
    /** @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
    public static function add(string $action, ?string $subject = null, ?int $id = null, ?array $before = null, ?array $after = null, ?string $reason = null, bool $own = false): void
    {
        Shop::insert('audits', ['branch_id' => Shop::branch(), 'staff_id' => Shop::staffId(), 'device_id' => Shop::device()->id ?? null, 'action' => $action, 'subject' => $subject, 'subject_id' => $id,
            'before' => $before, 'after' => $after, 'reason' => $reason, 'own_approval' => $own, 'at' => now()]);
    }

    /** Changes a row and keeps what it was. @param array<string, mixed> $values */
    public static function update(string $table, int $id, array $values, string $action, ?string $reason = null): object
    {
        $old = Shop::get($table, $id, true);
        $values = array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v, $values);
        $changed = array_filter($values, fn ($v, $k): bool => (string) ($old->$k ?? '') !== (string) (is_bool($v) ? (int) $v : $v), ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            Shop::table($table)->where('id', $id)->update($values);
            $quiet = array_flip(['pin', 'phone', 'name_enc', 'health', 'address', 'updated_at', 'changed_at', 'pin_tries']);
            self::add($action, $table, $id, array_diff_key(array_intersect_key((array) $old, $changed), $quiet), array_diff_key($changed, $quiet), $reason);
        }

        return Shop::get($table, $id);
    }
}
