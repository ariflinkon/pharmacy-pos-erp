<?php

namespace App\Services;

use App\Support\Roles;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** Things that need somebody. One key is one notice: it is not said twice. */
final class Notices
{
    /** @param list<string>|null $roles */
    public static function add(string $key, int $level, string $bn, string $en, ?string $to = null, int $amount = 0, ?array $roles = null): void
    {
        $row = ['level' => $level, 'bn' => mb_substr($bn, 0, 500), 'en' => mb_substr($en, 0, 500), 'to' => $to, 'amount' => $amount, 'roles' => $roles === null ? null : json_encode($roles)];
        $have = Shop::table('notices')->where('key', $key)->first();
        if ($have === null) {
            DB::table('notices')->insertOrIgnore(['shop_id' => Shop::id(), 'key' => $key, 'at' => now()] + $row);
        } elseif ($have->done_at === null) {
            Shop::table('notices')->where('id', $have->id)->update($row);
        }
    }

    public static function done(string $like): void
    {
        Shop::table('notices')->where('key', 'like', $like)->whereNull('done_at')->update(['done_at' => now()]);
    }

    /** @return list<array<string, mixed>> */
    public static function mine(int $most = 50): array
    {
        $roles = Roles::of(Shop::staff());

        return Shop::table('notices')->whereNull('done_at')->orderBy('level')->orderByDesc('amount')->limit(300)->get()
            ->filter(fn (object $n): bool => $n->roles === null || array_intersect($roles, json_decode($n->roles, true)) !== [])->take($most)
            ->map(fn (object $n): array => ['id' => $n->id, 'key' => $n->key, 'level' => $n->level, 'bn' => $n->bn, 'en' => $n->en, 'to' => $n->to, 'amount' => $n->amount, 'at' => $n->at])->values()->all();
    }
}
