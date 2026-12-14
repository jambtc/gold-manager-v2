<?php

declare(strict_types=1);

// Never expose bootstrap failures before Yii's production error handler exists.
ini_set('display_errors', '0');
require_once __DIR__ . '/../components/WebEnvironment.php';
try {
    $rawEnvironment = defined('YII_ENV') ? YII_ENV : getenv('YII_ENV');
    $rawDebug = defined('YII_DEBUG') ? (YII_DEBUG ? 'true' : 'false') : getenv('YII_DEBUG');
    $profile = \app\components\WebEnvironment::resolve(
        $rawEnvironment === false ? null : $rawEnvironment,
        $rawDebug === false ? null : $rawDebug
    );
} catch (\InvalidArgumentException $error) {
    error_log($error->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Service unavailable.';
    exit;
}
$env = $profile['environment'];
$debug = $profile['debug'];
if ($env === 'dev' && $debug) {
    ini_set('display_errors', '1');
}

defined('YII_DEBUG') or define('YII_DEBUG', $debug);
defined('YII_ENV') or define('YII_ENV', $env);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

$config = require __DIR__ . '/../config/web.php';

(new yii\web\Application($config))->run();
