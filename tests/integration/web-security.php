<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$root = dirname(__DIR__, 2);
/** @var list<array{string, string, int, bool}> $cases */
$cases = [
    ['prod', 'false', 200, true], ['dev', 'true', 200, false],
    ['prod', 'true', 503, true], ['invalid', 'false', 503, true], ['prod', 'invalid', 503, true],
];
foreach ($cases as [$environment, $debug, $expected, $secure]) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Cannot allocate a local test port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    if ($address === false) {
        throw new RuntimeException('Cannot resolve the local test port.');
    }
    $server = new Process([PHP_BINARY, '-S', $address, '-t', $root . '/web'], $root, [
        'YII_ENV' => $environment,
        'YII_DEBUG' => $debug,
        'COOKIE_VALIDATION_KEY' => bin2hex(random_bytes(32)),
    ]);
    $server->start();
    $curl = curl_init('http://' . $address . '/site/login');
    /** @var ArrayObject<int, string> $headers */
    $headers = new ArrayObject();
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($headers): int {
            $headers->append($line);
            return strlen($line);
        },
    ]);
    try {
        $body = false;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $headers->exchangeArray([]);
            $body = curl_exec($curl);
            if ($body !== false) {
                break;
            }
            usleep(100000);
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($body === false || $status !== $expected) {
            throw new RuntimeException('Unexpected HTTP response for environment profile ' . $environment . '/' . $debug . '.');
        }
        if ($expected === 503) {
            if (trim($body) !== 'Service unavailable.') {
                throw new RuntimeException('Invalid profile exposed bootstrap details.');
            }
        } else {
            $cookies = [];
            foreach ($headers as $header) {
                if (preg_match('/^Set-Cookie:\s*([^=;]+)=/i', $header, $match)) {
                    $parts = explode(';', $header);
                    array_shift($parts);
                    $cookies[$match[1]] = array_map(static fn(string $part): string => strtolower(trim($part)), $parts);
                }
            }
            foreach (['PHPSESSID', '_csrf'] as $name) {
                $flags = $cookies[$name] ?? [];
                if (!in_array('httponly', $flags, true) || !in_array('samesite=lax', $flags, true) || in_array('secure', $flags, true) !== $secure) {
                    throw new RuntimeException('Invalid cookie flags for ' . $name . ' in ' . $environment . '.');
                }
            }
            if ($environment === 'prod') {
                foreach (['/debug/default/index', '/gii'] as $path) {
                    curl_setopt($curl, CURLOPT_URL, 'http://' . $address . $path);
                    curl_exec($curl);
                    if ((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 404) {
                        throw new RuntimeException('Development module available in production.');
                    }
                }
            }
        }
        echo 'Profile ' . $environment . '/' . $debug . ' passed.' . PHP_EOL;
    } finally {
        curl_close($curl);
        $server->stop(0.5);
    }
}
echo "Cookie flags and safe bootstrap failures verified on isolated localhost HTTP servers; no public TLS/VPS certification.\n";
