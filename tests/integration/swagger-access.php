<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
umask(0077);
$target = dirname(__DIR__, 2) . '/runtime/openapi/swagger.json';
$original = is_file($target) ? file_get_contents($target) : null;
if ($original === false) {
    throw new RuntimeException('Cannot preserve existing export.');
}
$assertStatus = static function (array $response, int $expected): void {
    if ($response[0] !== $expected) {
        throw new RuntimeException('Unexpected Swagger HTTP status: ' . $response[0] . ', expected ' . $expected);
    }
};
$csrf = static function (string $html): string {
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $token = (new DOMXPath($dom))->query('//input[@name="_csrf"]/@value')->item(0)?->nodeValue;
    if (!$token) {
        throw new RuntimeException('CSRF form token missing.');
    }
    return $token;
};
try {
    foreach (['guest', 'manager', 'admin'] as $role) {
        $curl = curl_init();
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false]);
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
        try {
            if ($role !== 'guest') {
                $prefix = $role === 'admin' ? 'GM_E2E_ADMIN_' : 'GM_E2E_';
                $username = getenv($prefix . 'USERNAME') ?: '';
                $password = getenv($prefix . 'PASSWORD') ?: '';
                if ($username === '' || $password === '') {
                    throw new RuntimeException('Local E2E credentials missing.');
                }
                $login = $request('/site/login');
                $assertStatus($login, 200);
                $assertStatus($request('/site/login', ['_csrf' => $csrf($login[1]), 'LoginForm' => ['username' => $username, 'password' => $password, 'rememberMe' => '0']]), 302);
            }
            foreach (['index', 'openapi', 'generate'] as $action) {
                $assertStatus($request('/swagger/' . $action), $role === 'admin' ? ($action === 'generate' ? 405 : 200) : 403);
            }
            if ($role === 'admin') {
                $assertStatus($request('/swagger/generate', []), 400);
                $form = $request('/swagger/index');
                $result = $request('/swagger/generate', ['_csrf' => $csrf($form[1])]);
                $assertStatus($result, 200);
                $spec = json_decode((string) file_get_contents($target), true, 512, JSON_THROW_ON_ERROR);
                if (!isset($spec['openapi']) || str_contains($result[1], dirname($target))) {
                    throw new RuntimeException('Invalid export or internal path disclosure.');
                }
            }
        } finally {
            curl_close($curl);
        }
    }
    echo "Swagger local HTTP access, real login, methods, CSRF and export passed.\n";
} finally {
    if ($original !== null) {
        if (file_put_contents($target, $original, LOCK_EX) !== strlen($original)) {
            throw new RuntimeException('Cannot restore existing export.');
        }
    } elseif (is_file($target)) {
        unlink($target);
    }
}
