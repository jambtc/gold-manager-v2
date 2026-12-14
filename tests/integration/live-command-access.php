<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
$config = require dirname(__DIR__, 2) . '/config/console.php';
$config['bootstrap'] = [];
new yii\console\Application($config);
$username = getenv('GM_E2E_USERNAME') ?: '';
$password = getenv('GM_E2E_PASSWORD') ?: '';
if ($username === '' || $password === '') {
    throw new RuntimeException('Local manager credentials required.');
}
$user = app\models\User::findOne(['username' => $username]);
$team = $user ? app\models\Team::findOne(['user_id' => $user->id]) : null;
if (!$user || !$team || $user->role !== 'manager' || $user->status !== 'active') {
    throw new RuntimeException('An active local manager with a team is required.');
}
// Use a finished foreign fixture so even a regression cannot alter a live game.
$fixture = app\models\Fixture::find()->alias('f')
    ->innerJoin('{{%match_state}} ms', 'ms.fixture_id=f.id')
    ->where(['f.status' => app\models\Fixture::STATUS_FINISHED, 'ms.phase' => 'finished'])
    ->andWhere(['!=', 'f.home_team_id', (int) $team->id])
    ->andWhere(['!=', 'f.away_team_id', (int) $team->id])
    ->orderBy(['f.id' => SORT_DESC])->one();
if (!$fixture) {
    throw new RuntimeException('A finished foreign fixture is required for this read-only HTTP check.');
}
$fixtureId = (int) $fixture->id;
$before = app\models\MatchState::findOne(['fixture_id' => $fixtureId])->attributes;
$commandCount = (int) app\models\MatchCommand::find()->where(['fixture_id' => $fixtureId])->count();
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
try {
    $expect($request('/live-action/roster?fixtureId=' . $fixtureId), 302);
    foreach (['tactic', 'effort'] as $action) {
        $expect($request('/live-action/' . $action . '?fixtureId=' . $fixtureId, []), 302);
    }
    $login = $request('/site/login');
    $expect($login, 200);
    $dom = new DOMDocument();
    @$dom->loadHTML($login[1]);
    $csrf = (new DOMXPath($dom))->query('//input[@name="_csrf"]/@value')->item(0)?->nodeValue;
    if (!$csrf) {
        throw new RuntimeException('Login CSRF token missing.');
    }
    $expect($request('/site/login', ['_csrf' => $csrf, 'LoginForm' => ['username' => $username, 'password' => $password, 'rememberMe' => '0']]), 302);
    $page = $request('/fixture/index');
    $expect($page, 200);
    $dom = new DOMDocument();
    @$dom->loadHTML($page[1]);
    $csrf = (new DOMXPath($dom))->query('//meta[@name="csrf-token"]/@content')->item(0)?->nodeValue;
    if (!$csrf) {
        throw new RuntimeException('Authenticated CSRF token missing.');
    }
    $expect($request('/live-action/roster?fixtureId=' . $fixtureId), 403);
    foreach (['tactic', 'effort'] as $action) {
        $url = '/live-action/' . $action . '?fixtureId=' . $fixtureId;
        $expect($request($url), 405);
        $expect($request($url, []), 400);
        $expect($request($url, ['_csrf' => $csrf, 'tactic' => 'offensive', 'effort_level' => 75]), 403);
    }
    $expect($request('/fixture/get-events?fixtureId=' . $fixtureId), 200);
    if (
        $before !== app\models\MatchState::findOne(['fixture_id' => $fixtureId])->attributes
        || $commandCount !== (int) app\models\MatchCommand::find()->where(['fixture_id' => $fixtureId])->count()
    ) {
        throw new RuntimeException('Rejected requests changed fixture state or queued commands.');
    }
    echo "Local HTTP guest/foreign-command denial, POST/CSRF checks and cross-team spectating passed; fixture unchanged.\n";
} finally {
    curl_close($curl);
}
