<?php

declare(strict_types=1);

use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\User;

$base = getenv('GM_E2E_URL') ?: 'http://localhost:30203';
if (PHP_SAPI !== 'cli' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
$config = require dirname(__DIR__, 2) . '/config/console.php';
$config['bootstrap'] = [];
new yii\console\Application($config);
$username = getenv('GM_E2E_USERNAME') ?: '';
$password = getenv('GM_E2E_PASSWORD') ?: '';
$user = User::findOne(['username' => $username, 'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE]);
$team = $user ? Team::findOne(['user_id' => $user->id]) : null;
$stadium = $team ? Stadium::findOne(['team_id' => $team->id]) : null;
if ($password === '' || !$team || !$stadium) {
    throw new RuntimeException('An active local manager with a stadium is required.');
}
$snapshot = static fn(): array => [
    Team::findOne($team->id)->attributes,
    Stadium::findOne($stadium->id)->attributes,
    TeamTransaction::find()->where(['team_id' => $team->id])->orderBy('id')->asArray()->all(),
];
$before = $snapshot();
$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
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
$expect = static function (array $response, int $status): void {
    if ($response[0] !== $status) {
        throw new RuntimeException('Unexpected HTTP status ' . $response[0] . '; expected ' . $status);
    }
};
$csrfFrom = static function (string $html, bool $meta): string {
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $token = (new DOMXPath($dom))->query($meta ? '//meta[@name="csrf-token"]/@content' : '//input[@name="_csrf"]/@value')->item(0)?->nodeValue;
    if (!$token) {
        throw new RuntimeException('CSRF token missing.');
    }
    return $token;
};
try {
    foreach (['upgrade', 'update-price', 'rename', 'repair'] as $action) {
        $expect($request('/stadium/' . $action), 302);
        $expect($request('/stadium/' . $action, []), 302);
    }
    $login = $request('/site/login');
    $expect($login, 200);
    $csrf = $csrfFrom($login[1], false);
    $expect($request('/site/login', ['_csrf' => $csrf, 'LoginForm' => ['username' => $username, 'password' => $password, 'rememberMe' => '0']]), 302);
    // Do not open stadium/view: its existing GET auto-completes pending works.
    $page = $request('/fixture/index');
    $expect($page, 200);
    $csrf = $csrfFrom($page[1], true);
    foreach (['upgrade', 'update-price', 'rename', 'repair'] as $action) {
        $url = '/stadium/' . $action;
        $expect($request($url), 405);
        $expect($request($url, []), 400);
        $expect($request($url, ['_csrf' => 'invalid-token']), 400);
    }
    $expect($request('/stadium/rename', ['_csrf' => $csrf, 'name' => ['invalid']]), 400);
    $expect($request('/stadium/update-price', ['_csrf' => $csrf, 'ticket_price' => ['55']]), 400);
    $expect($request('/stadium/update-price', ['_csrf' => $csrf, 'friendly_ticket_price' => ['12']]), 400);
    $expect($request('/stadium/update-price', ['_csrf' => $csrf, 'ticket_price' => '1e20']), 400);
    // Valid CSRF reaches normal validation but cannot charge a rename for an empty name.
    $expect($request('/stadium/rename', ['_csrf' => $csrf, 'name' => '']), 302);
    if ($before !== $snapshot()) {
        throw new RuntimeException('Stadium, wallet or ledger changed during rejected-request smoke.');
    }
    echo "PASS local HTTP: guest denial, POST-only, CSRF, malformed input; stadium/wallet/ledger unchanged\n";
} finally {
    curl_close($curl);
}
