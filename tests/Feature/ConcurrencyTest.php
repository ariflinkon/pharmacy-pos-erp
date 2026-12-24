<?php

namespace Tests\Feature;

use App\Services\Door;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Two real processes on MariaDB want the last strip at the same moment. */
class ConcurrencyTest extends TestCase
{
    /** The other process must see the rows, so this test does not run inside a transaction. */
    public function beginDatabaseTransaction(): void {}

    protected function tearDown(): void
    {
        Shop::leave();
        Artisan::call('migrate:fresh');
        parent::tearDown();
    }

    /** @param list<array{0: string, 1: array<string, mixed>}> $asks @return list<array<string, mixed>> */
    private function together(array $asks): array
    {
        $this->travelBack();
        $start = microtime(true) + 0.5;
        $files = $pids = [];
        foreach ($asks as $n => [$token, $in]) {
            $files[] = $file = tempnam(sys_get_temp_dir(), 'sale');
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                Door::enter($token, 'device'.($in['device'] ?? $n));
                time_sleep_until($start);
                try {
                    file_put_contents($file, json_encode(['ok' => \App\Services\Selling::sell($in)['id']]));
                } catch (Fail $e) {
                    file_put_contents($file, json_encode(['why' => $e->why] + $e->data));
                } catch (\Throwable $e) {
                    file_put_contents($file, json_encode(['crash' => $e->getMessage()]));
                }
                posix_kill(getmypid(), SIGKILL);                        // PHPUnit must not go on in the copy
            }
            $pids[] = $pid;
        }
        array_map(fn (int $pid) => pcntl_waitpid($pid, $status), $pids);
        DB::purge();

        return array_map(function (string $file): array {
            $answer = json_decode((string) file_get_contents($file), true);
            unlink($file);

            return $answer ?? ['crash' => 'no answer'];
        }, $files);
    }

    /** @return array{0: int, 1: int, 2: string, 3: string} */
    private function setTwoCounters(int $qty): array
    {
        $p = $this->product();
        $b = $this->batch($p, $qty, '01/2030', 1000);
        $tokens = [];
        foreach ([1, 2] as $n) {
            Shop::insert('staff', ['name' => "S$n", 'roles' => ['seller'], 'created_at' => now(), 'updated_at' => now()]);
        }
        Shop::table('devices')->update(['counter_id' => null]);
        foreach (Shop::table('staff')->where('name', 'like', 'S%')->get() as $staff) {
            $tokens[] = Door::login($staff, null);
        }
        DB::table('logins')->update(['expires_at' => '2099-01-01']);

        return [$p, $b, ...$tokens];
    }

    public function test_23_five_and_four_of_the_last_six(): void
    {
        [$p, $b, $one, $two] = $this->setTwoCounters(6);
        $in = fn (int $qty): array => ['uuid' => (string) Str::uuid(), 'lines' => [['product_id' => $p, 'qty' => $qty]], 'payments' => [['method' => 'cash', 'amount' => $qty * 100]]];
        $this->pairBoth();
        foreach (range(1, 4) as $round) {
            $this->enterShop($this->shop);
            Shop::table('stock')->where('batch_id', $b)->update(['qty' => 6]);
            $answers = $this->together([[$one, $in(5)], [$two, $in(4)]]);
            $ok = array_filter($answers, fn (array $a): bool => isset($a['ok']));
            $no = array_values(array_filter($answers, fn (array $a): bool => ($a['why'] ?? '') === 'NOT_ENOUGH'));
            $this->assertCount(1, $ok, json_encode($answers));
            $this->assertCount(1, $no, json_encode($answers));
            $this->assertSame(isset($answers[0]['ok']) ? 1 : 2, $no[0]['left']);
        }
    }

    public function test_the_same_bill_from_two_requests_at_once_is_one_bill(): void
    {
        [$p, $b, $one] = $this->setTwoCounters(100);
        $this->pairBoth();
        $in = ['uuid' => (string) Str::uuid(), 'lines' => [['product_id' => $p, 'qty' => 5]], 'payments' => [['method' => 'cash', 'amount' => 500]], 'device' => 0];
        $answers = $this->together([[$one, $in], [$one, $in], [$one, $in]]);
        $this->assertCount(1, array_unique(array_column($answers, 'ok')), json_encode($answers));
        $this->assertCount(3, array_column($answers, 'ok'), json_encode($answers));
        $this->enterShop($this->shop);
        $this->assertSame(95, $this->left($b));
        $this->assertBooks();
    }

    /** Two computers, each with its own counter, as in a shop. */
    private function pairBoth(): void
    {
        $first = Shop::table('counters')->value('id');
        $second = Door::makeCounter(Shop::branch(), '২');
        $ids = Shop::table('logins')->orderBy('id')->pluck('id');
        foreach ([$first, $second] as $n => $counter) {
            $device = Shop::insert('devices', ['branch_id' => Shop::branch(), 'counter_id' => $counter, 'name' => "D$n", 'token' => hash('sha256', "device$n"), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            Shop::table('logins')->where('id', $ids[$n] ?? 0)->update(['device_id' => $device]);
        }
    }
}
