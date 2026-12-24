<?php

use App\Services\Backup;
use App\Services\Demo;
use App\Services\Nightly;
use App\Services\Site;
use App\Support\Fail;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
| Shared hosting runs one cron line every minute: php artisan schedule:run. There is no worker that stays awake.
*/
// Answers nothing: Laravel takes a false for a failure and would write it to the log.
Schedule::call(function (): void {
    if (Site::ready()) {
        Site::refresh();
    }
})->everyFiveMinutes()->name('site')->withoutOverlapping();
Schedule::command('pharmacy:night')->dailyAt('19:30')->withoutOverlapping();          // UTC, so 1:30 at night in Dhaka
Schedule::command('pharmacy:backup')->dailyAt('20:00')->withoutOverlapping();

Artisan::command('pharmacy:key', function (): void {
    $this->line('Put these in .env and keep a copy of each in a safe place, not beside the backups:');
    $this->line('PATIENT_KEY='.base64_encode(random_bytes(32)));
    $this->line('BACKUP_KEY='.base64_encode(random_bytes(32)));
})->purpose('Make the keys for patient data and backups');

Artisan::command('pharmacy:night', function (): int {
    $bad = Nightly::run();
    if (config('pharmacy.demo_open') && class_exists(Demo::class)) {
        Demo::open();
    }
    $this->info("Done, $bad shops had a problem.");

    return $bad === 0 ? 0 : 1;
})->purpose('Expiry, reminders, comparing with the ledgers, and cleaning up');

Artisan::command('pharmacy:backup', function (): int {
    try {
        $file = Backup::make();
    } catch (Throwable $e) {
        DB::table('backup_runs')->insert(['file' => '-', 'problem' => mb_substr($e->getMessage(), 0, 500), 'at' => now()]);
        $this->error($e->getMessage());

        return 1;
    }
    $this->info(basename($file).', '.number_format(filesize($file) / 1024).' KB');

    return 0;
})->purpose('Write an encrypted backup of the whole database');

Artisan::command('pharmacy:restore {file} {--connection=restore}', function (string $file): int {
    $to = (string) $this->option('connection');
    try {
        $n = Backup::restore($file, $to);
    } catch (Fail $e) {
        $this->error($e->en);

        return 1;
    }
    $same = Backup::sums() === Backup::sums($to);
    DB::table('backup_runs')->where('file', basename($file))->update(['restored_at' => now(), 'problem' => $same ? null : 'The sums differ from the live database, which has moved on since or is another one.']);
    $this->info("$n rows are back. ".($same ? 'Every ledger has the same sum as the live database.' : 'The sums differ from the live database. That is right when sales were made after the backup.'));

    return 0;
})->purpose('Fill an empty, migrated database from a backup file');

Artisan::command('pharmacy:demo {--days=92 : how many days the shops have been open}', fn () => Demo::make($this, max(10, (int) $this->option('days'))))->purpose('Make the two demo shops with three months of invented data (local only)');
