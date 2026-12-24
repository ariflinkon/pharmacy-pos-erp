<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Makes a table that belongs to one shop. */
final class Tenant
{
    /** Tables that hold no data of a shop. Every other table must have shop_id (tests/Feature/IsolationTest). */
    public const GLOBAL = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'shops', 'site_accounts', 'companies', 'medicines', 'medicine_codes', 'lookalikes',
        'safety_sets', 'safety_rules', 'laws', 'platform', 'platform_audits', 'announcements', 'sso_states', 'admin_sessions', 'channel_months', 'backup_runs',
    ];

    public static function create(string $name, callable $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns): void {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $columns($t);
            // Children point at (shop_id, id), so the database itself refuses a row of one shop that names a row of another.
            $t->unique(['shop_id', 'id'], $t->getTable().'_own');
            $t->foreign('shop_id', $t->getTable().'_shop')->references('id')->on('shops');
        });
    }

    /** A column that points at another table of the same shop. */
    public static function ref(Blueprint $t, string $column, string $table, bool $null = false): void
    {
        $t->unsignedBigInteger($column)->nullable($null);
        $t->foreign(['shop_id', $column], $t->getTable().'_'.$column)->references(['shop_id', 'id'])->on($table);
    }
}
