<?php

declare(strict_types=1);

$path = dirname(__DIR__).'/vendor/php-amqplib/php-amqplib/PhpAmqpLib/Wire/IO/StreamIO.php';

if (! is_file($path)) {
    fwrite(STDERR, "php-amqplib StreamIO.php was not found.\n");
    exit(1);
}

$contents = file_get_contents($path);
$normalized = str_replace("\r\n", "\n", $contents);
$patched = <<<'PHP'
        if ($sec === null) {
            return stream_select($read, $write, $except, $sec);
        }

        return stream_select($read, $write, $except, $sec, $usec);
PHP;

if (str_contains($normalized, $patched)) {
    exit(0);
}

$upstream = <<<'PHP'
        if ($sec === null && PHP_VERSION_ID >= 80100) {
            $usec = 0;
        }

        return stream_select($read, $write, $except, $sec, $usec);
PHP;

if (! str_contains($normalized, $upstream)) {
    fwrite(STDERR, "The php-amqplib StreamIO implementation changed; review the compatibility patch.\n");
    exit(1);
}

$normalized = str_replace($upstream, $patched, $normalized);
$contents = str_contains($contents, "\r\n")
    ? str_replace("\n", "\r\n", $normalized)
    : $normalized;
$temporary = $path.'.tmp';
file_put_contents($temporary, $contents, LOCK_EX);
chmod($temporary, fileperms($path) & 0777);
rename($temporary, $path);

fwrite(STDOUT, "Applied the php-amqplib stream_select compatibility patch.\n");
