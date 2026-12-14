<?php

declare(strict_types=1);

namespace app\components;

use yii\base\BootstrapInterface;

/**
 * SIP-0161: touches `last_activity_at`/`last_activity_ip` for every authenticated
 * web request (throttled), so retention is based on real usage, not just login.
 * Register in config/web.php: 'bootstrap' => ['log', 'languageBootstrap', 'activityTrackerBootstrap']
 */
class ActivityTrackerBootstrap implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        if (!($app instanceof \yii\web\Application)) {
            return;
        }
        if ($app->user->isGuest) {
            return;
        }

        $path = (string) $app->request->pathInfo;
        if (preg_match('#^(assets|css|js|images|fonts|favicon|robots\\.txt)#i', $path)) {
            return;
        }

        /** @var \app\models\User|null $identity */
        $identity = $app->user->identity;
        if ($identity === null) {
            return;
        }

        $ip = (string) ($app->request->userIP ?? '');
        AccountActivityService::touch($identity, $ip);
    }
}
