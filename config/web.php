<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/components/CookieValidationKey.php';
require_once dirname(__DIR__) . '/components/WebEnvironment.php';
\app\components\WebEnvironment::validate(YII_ENV, YII_DEBUG);
$cookieKey = getenv('COOKIE_VALIDATION_KEY');

$config = [
    'id' => 'basic',
    'name' => 'Gold Manager',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log', 'webSecurityBootstrap', 'languageBootstrap', 'timezoneBootstrap', 'activityTrackerBootstrap'],
    'as accountAccess' => ['class' => \app\components\AccountAccessFilter::class],
    'as bankruptcyCheck' => ['class' => \app\components\BankruptcyCheckFilter::class],
    'container' => [
        'singletons' => [
            \yii\mail\MailerInterface::class => static function () {
                $smtpHost = getenv('SMTP_HOST');
                if ($smtpHost) {
                    return \Yii::$container->get(\yii\symfonymailer\Mailer::class, [], [
                        'viewPath' => '@app/mail',
                        'useFileTransport' => false,
                        'transport' => [
                            'scheme' => getenv('SMTP_SCHEME') ?: 'smtp',
                            'host'   => $smtpHost,
                            'port'   => (int) (getenv('SMTP_PORT') ?: 587),
                            'username' => getenv('SMTP_USER') ?: '',
                            'password' => getenv('SMTP_PASS') ?: '',
                        ],
                    ]);
                }
                return \Yii::$container->get(\yii\symfonymailer\Mailer::class, [], [
                    'viewPath' => '@app/mail',
                    'useFileTransport' => true,
                ]);
            },
        ],
    ],
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
        '@webroot' => dirname(__DIR__) . '/web',
    ],
    'components' => [
        'webSecurityBootstrap' => [
            'class' => \app\components\WebSecurityBootstrap::class,
        ],
        'languageBootstrap' => [
            'class' => \app\components\LanguageBootstrap::class,
        ],
        'timezoneBootstrap' => [
            'class' => \app\components\TimezoneBootstrap::class,
        ],
        'activityTrackerBootstrap' => [
            'class' => \app\components\ActivityTrackerBootstrap::class,
        ],
        'request' => [
            'cookieValidationKey' => \app\components\CookieValidationKey::resolve(
                $cookieKey === false ? null : $cookieKey,
                YII_ENV,
                dirname(__DIR__) . '/runtime/cookie-validation.key'
            ),
            // PHP is reachable only through the private Caddy/Nginx Docker chain.
            // Trust forwarded scheme/host data only from RFC1918 proxy addresses.
            'trustedHosts' => [
                '10.0.0.0/8' => ['X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Forwarded-Port'],
                '172.16.0.0/12' => ['X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Forwarded-Port'],
                '192.168.0.0/16' => ['X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Forwarded-Port'],
            ],
        ],
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        'user' => [
            'identityClass' => \app\models\User::class,
            'enableAutoLogin' => true,
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'mailer' => \yii\mail\MailerInterface::class,
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            'targets' => [
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                ],
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['info', 'warning'],
                    'categories' => ['security.auth'],
                    'logFile' => '@runtime/logs/security-auth.log',
                    'maxFileSize' => 1024,
                    'maxLogFiles' => 7,
                ],
            ],
        ],
        'db' => $db,
        'matchEngine' => [
            'class' => \app\components\MatchEngine::class,
        ],
        'playerValuator' => [
            'class' => \app\components\PlayerValuator::class,
        ],
        'redis' => [
            'class'    => \yii\redis\Connection::class,
            'hostname' => getenv('REDIS_HOST') ?: 'redis',
            'port'     => 6379,
            'database' => 0,
        ],
        'queue' => [
            'class'   => \yii\queue\redis\Queue::class,
            'redis'   => 'redis',
            'channel' => 'gold-manager-queue',
        ],

        'i18n' => [
            'translations' => [
                'app' => [
                    'class'          => \yii\i18n\PhpMessageSource::class,
                    'basePath'       => '@app/messages',
                    'sourceLanguage' => 'en-US',
                    'fileMap'        => ['app' => 'app.php'],
                ],
            ],
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                'GET manager/<username:\w+>' => 'user/public-profile',
                'GET club/<id:\d+>' => 'team/profile',
                'GET swagger' => 'swagger/index',
                'GET swagger/openapi' => 'swagger/openapi',
                'POST swagger/generate' => 'swagger/generate',
                'GET api/v1/user/status' => 'api/v1/user/status',
                'GET api/user/status' => 'api/user-status',
            ],
        ],

    ],
    'params' => $params,
];

if (YII_ENV_DEV && YII_DEBUG) {
    if (class_exists(\yii\debug\Module::class)) {
        $config['bootstrap'][] = 'debug';
        $config['modules']['debug'] = ['class' => \yii\debug\Module::class];
    }
    if (class_exists(\yii\gii\Module::class)) {
        $config['bootstrap'][] = 'gii';
        $config['modules']['gii'] = ['class' => \yii\gii\Module::class];
    }
}

return $config;
