<?php

namespace App\Services;

use App\Support\Fail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every night the whole database goes into one encrypted file. It is written in PHP because shared hosting often has no
 * mysqldump. Form: a header line, then blocks of [length, nonce, tag, bytes], each sealed with AES-256-GCM and numbered.
 */
final class Backup
{
    private const HEAD = "PHBK1\n";

    private const KEEP_DAYS = 14;

    public static function dir(): string
    {
        $dir = (string) (config('pharmacy.backup_dir') ?: storage_path('app/backups'));
        is_dir($dir) || mkdir($dir, 0700, true);

        return $dir;
    }

    private static function key(): string
    {
        $key = base64_decode((string) config('pharmacy.backup_key'), true);

        return is_string($key) && strlen($key) === 32 ? $key : throw new Fail('NOT_SET_UP', 'ব্যাকআপের চাবি (BACKUP_KEY) সেট করা হয়নি।', 'BACKUP_KEY is not set.', 503);
    }

    /** @return string the path */
    public static function make(?string $connection = null): string
    {
        self::key();
        $db = DB::connection($connection);
        $file = self::dir().'/backup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.phbk';
        $out = fopen("$file.part", 'wb');
        fwrite($out, self::HEAD);
        $n = 0;
        $put = function (array $what) use ($out, &$n): void {
            $plain = gzcompress(json_encode($what, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 6);
            $nonce = random_bytes(12);
            $sealed = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, "phbk$n");
            fwrite($out, pack('N', strlen($sealed)).$nonce.$tag.$sealed);
            $n++;
        };
        // One snapshot, so that a sale in the middle is either wholly in or wholly out.
        $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->statement('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $tables = array_values(array_diff(self::tables($connection), ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sso_states']));
            $put(['tables' => $tables, 'at' => gmdate('c')]);
            foreach ($tables as $table) {
                $order = Schema::connection($connection)->hasColumn($table, 'id') ? 'id' : Schema::connection($connection)->getColumnListing($table)[0];
                $rows = [];
                foreach ($db->table($table)->orderBy($order)->cursor() as $row) {
                    $rows[] = array_values((array) $row);
                    if (count($rows) === 1000) {
                        $put(['t' => $table, 'r' => $rows]);
                        $rows = [];
                    }
                }
                $rows === [] || $put(['t' => $table, 'r' => $rows]);
            }
            $put(['end' => $n]);
        } finally {
            $db->statement('ROLLBACK');
            $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        fclose($out);
        rename("$file.part", $file);
        DB::table('backup_runs')->insert(['file' => basename($file), 'bytes' => filesize($file), 'sha256' => hash_file('sha256', $file), 'at' => now()]);

        return $file;
    }

    /** @return list<string> */
    private static function tables(?string $connection): array
    {
        $name = DB::connection($connection)->getDatabaseName();

        return array_values(array_map(fn (array $t): string => $t['name'], array_filter(Schema::connection($connection)->getTables(), fn (array $t): bool => $t['schema'] === $name)));
    }

    /** Fills an empty database that has had its migrations. It refuses one that holds a shop. */
    public static function restore(string $file, string $connection): int
    {
        $db = DB::connection($connection);
        $db->table('shops')->exists() && throw new Fail('NOT_EMPTY', 'এই database খালি নয়। শুধু খালি database-এ ফেরানো যায়।', 'This database is not empty.', 409);
        $in = is_file($file) ? fopen($file, 'rb') : false;
        $in !== false && fread($in, strlen(self::HEAD)) === self::HEAD || throw new Fail('BAD_FILE', 'এটি আমাদের ব্যাকআপ ফাইল নয়।', 'This is not one of our backups.');
        $columns = [];
        [$n, $count, $end] = [0, 0, false];
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $db->beginTransaction();
            while (($length = fread($in, 4)) !== '' && $length !== false) {
                $length = unpack('N', $length)[1];
                [$nonce, $tag, $sealed] = [fread($in, 12), fread($in, 16), ''];
                while (strlen($sealed) < $length && ! feof($in)) {
                    $sealed .= fread($in, $length - strlen($sealed));
                }
                $plain = openssl_decrypt($sealed, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, "phbk$n");
                $plain !== false || throw new Fail('BAD_FILE', 'ফাইলটি নষ্ট, বা চাবি অন্য।', 'The file is damaged or the key is another one.');
                $what = json_decode((string) gzuncompress($plain), true, flags: JSON_THROW_ON_ERROR);
                $n++;
                if (isset($what['tables'])) {
                    foreach ($what['tables'] as $t) {
                        $db->table($t)->delete();
                    }
                } elseif (isset($what['t'])) {
                    $columns[$what['t']] ??= Schema::connection($connection)->getColumnListing($what['t']);
                    foreach (array_chunk($what['r'], 200) as $part) {
                        $db->table($what['t'])->insert(array_map(fn (array $r): array => array_combine($columns[$what['t']], $r), $part));
                    }
                    $count += count($what['r']);
                } elseif (isset($what['end'])) {
                    $end = true;
                }
            }
            $end || throw new Fail('BAD_FILE', 'ফাইলটি অসম্পূর্ণ।', 'The file is not complete.');
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
            fclose($in);
        }

        return $count;
    }

    /** The sums that must be equal before and after. @return array<string, mixed> */
    public static function sums(?string $connection = null): array
    {
        $db = DB::connection($connection);
        $out = [];
        foreach (self::tables($connection) as $t) {
            in_array($t, ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sso_states', 'backup_runs'], true) || $out[$t] = $db->table($t)->count();
        }
        foreach (['journal_lines' => 'amount', 'stock_moves' => 'value', 'stock' => 'qty', 'bills' => 'total', 'payments' => 'amount', 'money_accounts' => 'balance', 'registers' => 'qty'] as $t => $c) {
            $out["$t.$c"] = (int) $db->table($t)->sum($c);
        }
        foreach ($db->table('journal_lines')->groupBy('shop_id', 'account')->orderBy('shop_id')->orderBy('account')->selectRaw('shop_id, account, sum(amount) as s')->get() as $r) {
            $out["ledger $r->shop_id/$r->account"] = (int) $r->s;
        }

        return $out;
    }

    public static function clean(): void
    {
        foreach (glob(self::dir().'/backup-*.phbk') ?: [] as $file) {
            filemtime($file) < time() - self::KEEP_DAYS * 86400 && unlink($file);
        }
    }
}
