<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$destination = $argv[1] ?? null;
if (! is_string($destination) || $destination === '' || file_exists($destination)) {
    fwrite(STDERR, "Provide a new destination path outside the webroot.\n");
    exit(2);
}

$connection = config('database.connections.'.config('database.default'));
if (! is_array($connection) || ($connection['driver'] ?? null) !== 'mysql') {
    fwrite(STDERR, "A MySQL connection is required.\n");
    exit(2);
}

$command = [
    '/usr/bin/mysqldump',
    '--single-transaction',
    '--quick',
    '--routines',
    '--triggers',
    '--events',
    '--default-character-set=utf8mb4',
    '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
    '--port='.(string) ($connection['port'] ?? 3306),
    '--user='.(string) ($connection['username'] ?? ''),
    (string) ($connection['database'] ?? ''),
];

umask(0077);
$output = fopen($destination, 'x');
if ($output === false) {
    fwrite(STDERR, "Cannot create destination.\n");
    exit(2);
}

$environment = array_merge($_ENV, $_SERVER);
foreach ($environment as $key => $value) {
    if (! is_string($value)) {
        unset($environment[$key]);
    }
}
$environment['MYSQL_PWD'] = (string) ($connection['password'] ?? '');

$process = proc_open($command, [0 => ['pipe', 'r'], 1 => $output, 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
if (! is_resource($process)) {
    fclose($output);
    unlink($destination);
    fwrite(STDERR, "Cannot start mysqldump.\n");
    exit(1);
}

fclose($pipes[0]);
$errors = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$status = proc_close($process);
fclose($output);

if ($status !== 0) {
    unlink($destination);
    fwrite(STDERR, "mysqldump failed with exit code {$status}.\n");
    exit(1);
}

echo 'MySQL backup created (bytes: '.filesize($destination).").\n";
