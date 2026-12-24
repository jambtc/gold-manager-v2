<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

$config = [
    'id' => 'basic-console',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'app\commands',
    // Same default as config/web.php. News and emails for a manager use that manager's
    // saved language instead (components/UserLanguage.php).
    'language' => 'it-IT',
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
        '@tests' => '@app/tests',
        '@webroot' => dirname(__DIR__) . '/web',
    ],
    'components' => [
        // Queue jobs (e.g. retention notices) send email too (SIP-0298).
        'mailer' => require __DIR__ . '/mailer.php',
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        'log' => [
            'targets' => [
                [
                    'class'    => \yii\log\FileTarget::class,
                    'levels'   => ['error', 'warning', 'info'],
                    'categories' => ['queue', 'yii\queue\*'],
                    'logFile'  => '@runtime/logs/queue.log',
                    'logVars'  => [],
                ],
                [
                    'class'   => \yii\log\FileTarget::class,
                    'levels'  => ['error', 'warning'],
                    'logFile' => '@runtime/logs/app.log',
                    'logVars' => [],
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
            'as log'  => \yii\queue\LogBehavior::class,
        ],
    ],
    'bootstrap' => ['log', 'queue'],
    'params' => $params,
    'controllerMap' => [
        // Serializes every migrate action behind a MySQL GET_LOCK: the php
        // container's entrypoint and the deploy workflow both run `migrate/up`
        // around the same boot, with no coordination between them otherwise.
        'migrate' => [
            'class' => \app\commands\LockedMigrateController::class,
        ],
    ],
    /*
    'controllerMap' => [
        'fixture' => [ // Fixture generation command line.
            'class' => 'yii\faker\FixtureController',
        ],
    ],
    */
];

if (YII_ENV_DEV) {
    if (class_exists(\yii\gii\Module::class)) {
        $config['bootstrap'][] = 'gii';
        $config['modules']['gii'] = ['class' => \yii\gii\Module::class];
    }
    if (class_exists(\yii\debug\Module::class)) {
        $config['bootstrap'][] = 'debug';
        $config['modules']['debug'] = ['class' => \yii\debug\Module::class];
    }
}

return $config;
