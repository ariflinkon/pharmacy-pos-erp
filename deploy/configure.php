<?php

/*
 * Writes the first .env on the server. Every secret is made here and never printed.
 * Usage: PH_DB=name PH_DB_PASS=temporary PH_RESTORE=name PH_RESTORE_PASS=temporary php deploy/configure.php <.env of the website>
 * The user of each database has its name. The two passwords it is given work once: new random ones replace them straight away.
 */

$target = dirname(__DIR__).'/.env';
if (file_exists($target)) {
    exit("The .env file is there already. Nothing changed.\n");
}
[$name, $temporary, $spare, $spareTemporary] = array_map(getenv(...), ['PH_DB', 'PH_DB_PASS', 'PH_RESTORE', 'PH_RESTORE_PASS']);
if (! $name || ! $temporary || ! $spare || ! $spareTemporary) {
    fwrite(STDERR, "PH_DB, PH_DB_PASS, PH_RESTORE and PH_RESTORE_PASS are needed.\n");
    exit(1);
}
// The shared secret is in the .env of the website already. It is copied, never printed.
if (! preg_match('/^PHARMACY_TOOL_SECRET=(\w{64})$/m', (string) @file_get_contents($argv[1] ?? ''), $shared)) {
    fwrite(STDERR, "PHARMACY_TOOL_SECRET is not in the .env of the website.\n");
    exit(1);
}

$new = fn (): string => 'Aa1'.bin2hex(random_bytes(20));
$key = fn (): string => base64_encode(random_bytes(32));
[$password, $sparePassword] = [$new(), $new()];
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$databases = [[$name, $temporary, $password], [$spare, $spareTemporary, $sparePassword]];
$open = array_map(fn (array $d): PDO => new PDO("mysql:host=127.0.0.1;dbname=$d[0]", $d[0], $d[1], $options), $databases);

$values = [
    'APP_NAME' => 'Pharmacy', 'APP_ENV' => 'production', 'APP_KEY' => 'base64:'.$key(), 'APP_DEBUG' => 'false',
    'APP_URL' => 'https://geckox.net/pharmacy',
    'LOG_CHANNEL' => 'daily', 'LOG_LEVEL' => 'warning',
    'DB_CONNECTION' => 'mariadb', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_DATABASE' => $name, 'DB_USERNAME' => $name, 'DB_PASSWORD' => $password,
    'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
    '# Keep a copy of these two outside the server. Without them patient data and backups can never be opened.' => null,
    'PATIENT_KEY' => $key(), 'BACKUP_KEY' => $key(),
    '# Empty = storage/app/backups, which is outside the web root' => null,
    'BACKUP_DIR' => '',
    'RESTORE_DATABASE' => $spare, 'RESTORE_USERNAME' => $spare, 'RESTORE_PASSWORD' => $sparePassword,
    '# TOOL_SECRET is PHARMACY_TOOL_SECRET of the website' => null,
    'SITE_URL' => 'https://geckox.net', 'TOOL_SECRET' => $shared[1], 'PRODUCT_PAGE' => '/pharmacy-software',
    'DEMO_OPEN' => 'true',
    'READER_URL' => '', 'READER_KEY' => '',
];
$lines = '';
foreach ($values as $setting => $value) {
    $lines .= $value === null ? "\n$setting\n" : "$setting=$value\n";
}
umask(0077);
file_put_contents($target, $lines);   // before the passwords change, so that the new ones can never be lost
foreach ($databases as $i => [$database, , $next]) {
    $open[$i]->exec('SET PASSWORD = PASSWORD('.$open[$i]->quote($next).')');
    new PDO("mysql:host=127.0.0.1;dbname=$database", $database, $next, $options);
}
echo "The .env file is ready, with new database passwords.\n";
