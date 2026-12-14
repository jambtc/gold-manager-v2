<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
umask(0077);
$output = getenv('GM_STREAM_E2E_OUTPUT') ?: '';
$runtime = realpath(dirname(__DIR__, 2) . '/runtime');
if ($runtime === false || realpath(dirname($output)) === false || !str_starts_with((string) realpath(dirname($output)), $runtime . DIRECTORY_SEPARATOR)) {
    throw new RuntimeException('An isolated runtime output directory is required.');
}
$username = getenv('GM_E2E_USERNAME') ?: '';
$password = getenv('GM_E2E_PASSWORD') ?: '';
if ($username === '' || $password === '') {
    throw new RuntimeException('Local E2E credentials are required.');
}
$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false]);
$request = static function (string $path, ?array $post = null) use ($curl): array {
    curl_setopt($curl, CURLOPT_URL, 'http://nginx' . $path);
    curl_setopt($curl, CURLOPT_POST, $post !== null);
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException('Local HTTP request failed.');
    }
    return [(int) curl_getinfo($curl, CURLINFO_HTTP_CODE), $body];
};
$dom = static function (string $html): DOMDocument {
    $document = new DOMDocument();
    @$document->loadHTML($html);
    return $document;
};
$publicFixtureId = static function (string $html) use ($dom): ?int {
    foreach ((new DOMXPath($dom($html)))->query('//script[contains(., "window.GM_REPLAY_CONFIG")]') as $script) {
        // Inspect only the first numeric field of this server-generated JS assignment.
        if (preg_match('/window\.GM_REPLAY_CONFIG\s*=\s*\{\s*"fixtureId"\s*:\s*([1-9][0-9]*)/', $script->textContent, $match)) {
            return (int) $match[1];
        }
    }
    return null;
};
try {
    [$status] = $request('/stream/authorize?fixtureId=1');
    if ($status !== 401) {
        throw new RuntimeException('Guest handshake was not denied.');
    }
    [$status] = $request('/');
    if ($status !== 200) {
        throw new RuntimeException('Public homepage is no longer guest-accessible.');
    }
    [$status, $publicHtml] = $request('/public/replay');
    if ($status !== 200 && $status !== 302) {
        throw new RuntimeException('Public replay is no longer guest-accessible.');
    }
    if ($status === 200) {
        $publicId = $publicFixtureId($publicHtml);
        [$tamperedStatus, $tamperedHtml] = $request('/public/replay?id=2147483647');
        if ($tamperedStatus !== 200 || $publicId === null || $publicId !== $publicFixtureId($tamperedHtml)) {
            throw new RuntimeException('Public replay fixture scope changed.');
        }
    }
    [$status, $html] = $request('/site/login');
    $csrf = (new DOMXPath($dom($html)))->query('//input[@name="_csrf"]/@value')->item(0)?->nodeValue;
    if ($status !== 200 || !$csrf) {
        throw new RuntimeException('Login form or CSRF token unavailable.');
    }
    [$status] = $request('/site/login', ['_csrf' => $csrf, 'LoginForm' => ['username' => $username, 'password' => $password, 'rememberMe' => '0']]);
    if ($status !== 302) {
        throw new RuntimeException('Local E2E login failed; no retry attempted.');
    }
    $fixtureId = getenv('GM_E2E_LIVE_FIXTURE_ID') ?: '';
    if (!preg_match('/\A[1-9][0-9]*\z/', $fixtureId)) {
        [$status, $html] = $request('/fixture/index');
        foreach ((new DOMXPath($dom($html)))->query('//a[@href]') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }
            $url = parse_url($link->getAttribute('href'));
            if (!in_array($url['path'] ?? '', ['/fixture/view', '/fixture/replay', '/fixture/live'], true)) {
                continue;
            }
            parse_str($url['query'] ?? '', $query);
            if (isset($query['id']) && is_string($query['id']) && ctype_digit($query['id'])) {
                $fixtureId = $query['id'];
                break;
            }
        }
    }
    if (!preg_match('/\A[1-9][0-9]*\z/', $fixtureId)) {
        throw new RuntimeException('A local fixture is required.');
    }
    [$status] = $request('/stream/authorize?fixtureId=' . $fixtureId);
    if ($status !== 204) {
        throw new RuntimeException('Authenticated handshake was not authorized.');
    }
    $cookies = [];
    foreach (curl_getinfo($curl, CURLINFO_COOKIELIST) as $line) {
        $fields = explode("\t", $line);
        if (count($fields) === 7) {
            $cookies[] = $fields[5] . '=' . $fields[6];
        }
    }
    $payload = json_encode(['fixtureId' => (int) $fixtureId, 'cookie' => implode('; ', $cookies)], JSON_THROW_ON_ERROR);
    if (file_put_contents($output, $payload, LOCK_EX) !== strlen($payload)) {
        throw new RuntimeException('Cannot write isolated E2E session.');
    }
    chmod($output, 0600);
    echo "Local login, guest denial, public replay scope and authenticated handshake passed.\n";
} finally {
    curl_close($curl);
}
