<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$root = dirname(__DIR__);
$path = $root . '/runtime/cookie-validation.key';
if (!is_dir(dirname($path))) {
    fwrite(STDERR, "Create the application runtime directory first.\n");
    exit(1);
}
umask(0077);
$handle = @fopen($path, 'x');
if ($handle === false) {
    fwrite(STDERR, "Local key already exists or cannot be created; no key was changed.\n");
    exit(1);
}
try {
    $key = bin2hex(random_bytes(32));
    if (!chmod($path, 0600) || fwrite($handle, $key) !== strlen($key) || !fflush($handle)) {
        throw new RuntimeException('Cannot persist the local development key.');
    }
} catch (Throwable $error) {
    fclose($handle);
    unlink($path);
    fwrite(STDERR, "Cannot persist the local development key.\n");
    exit(1);
}
fclose($handle);
fwrite(STDOUT, "Local development cookie key created; secret not printed.\n");
