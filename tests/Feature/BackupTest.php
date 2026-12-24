<?php

namespace Tests\Feature;

use App\Services\Backup;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Test 32: a backup brought back into an empty database has the same sum in every ledger. */
final class BackupTest extends TestCase
{
    /** A backup is one snapshot of what is really stored, so this test does not run inside a transaction. */
    public function beginDatabaseTransaction(): void {}

    protected function tearDown(): void
    {
        Shop::leave();
        Artisan::call('migrate:fresh');
        parent::tearDown();
    }

    public function test_32_a_backup_comes_back_whole(): void
    {
        $folder = sys_get_temp_dir().'/backup-'.uniqid();
        config(['pharmacy.backup_dir' => $folder, 'database.connections.restore.database' => env('RESTORE_DATABASE', 'pharmacy_restore')]);
        $p = $this->product(['schedule' => 'controlled']);
        $this->batch($p, 500, '01/2029', 1000, 700);
        foreach (range(1, 12) as $n) {
            $this->sale([['product_id' => $p, 'qty' => $n]], $n * 100, ['rx' => $this->rx()], 'pharmacist')->assertOk();
        }
        $file = Backup::make();
        $this->assertStringNotContainsString('Testol', file_get_contents($file));
        Artisan::call('migrate:fresh', ['--database' => 'restore']);
        $this->assertGreaterThan(50, Backup::restore($file, 'restore'));
        $this->assertSame(Backup::sums(), Backup::sums('restore'));
        $this->assertSame(json_encode(DB::table('bill_lines')->get()), json_encode(DB::connection('restore')->table('bill_lines')->get()));
        // It is never written over a shop, a damaged file is refused, and so is another key.
        foreach ([[$file, null], [$this->damaged($file), 'fresh'], [$file, 'key']] as [$from, $how]) {
            $how === null || Artisan::call('migrate:fresh', ['--database' => 'restore']);
            $how === 'key' && config(['pharmacy.backup_key' => base64_encode(str_repeat('x', 32))]);
            try {
                Backup::restore($from, 'restore');
                $this->fail('The backup came in anyway.');
            } catch (Fail $e) {
                $this->assertContains($e->why, ['NOT_EMPTY', 'BAD_FILE']);
            }
            $how === null || $this->assertSame(0, DB::connection('restore')->table('shops')->count());
        }
        $this->artisan('pharmacy:restore', ['file' => "$folder/none.phbk"])->expectsOutputToContain('not one of our backups')->assertExitCode(1);
        array_map('unlink', glob("$folder/*"));
        rmdir($folder);
    }

    public function test_without_a_key_no_half_a_backup_is_left(): void
    {
        $folder = sys_get_temp_dir().'/backup-'.uniqid();
        config(['pharmacy.backup_dir' => $folder, 'pharmacy.backup_key' => null]);
        $this->artisan('pharmacy:backup')->expectsOutputToContain('BACKUP_KEY is not set')->assertExitCode(1);
        $this->assertSame([], glob("$folder/*") ?: []);
        is_dir($folder) && rmdir($folder);
    }

    private function damaged(string $file): string
    {
        $bytes = file_get_contents($file);
        $bytes[intdiv(strlen($bytes), 2)] = chr(ord($bytes[intdiv(strlen($bytes), 2)]) ^ 1);
        file_put_contents("$file.bad", $bytes);

        return "$file.bad";
    }
}
