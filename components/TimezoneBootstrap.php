<?php

declare(strict_types=1);

namespace app\components;

use yii\base\BootstrapInterface;

/**
 * SIP-0173 #4 — applies the logged-in user's timezone preference on every
 * web request, so all date()/mktime()/strtotime() calls (match kickoff
 * times, countdowns, dashboards, admin views) render in that timezone.
 * Guests get DEFAULT_TIMEZONE.
 * Register in config/web.php: 'bootstrap' => ['log', 'languageBootstrap', 'timezoneBootstrap']
 */
class TimezoneBootstrap implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        if (!($app instanceof \yii\web\Application)) {
            return;
        }

        if ($app->user->isGuest) {
            $app->timeZone = UserTimezoneService::DEFAULT_TIMEZONE;
            return;
        }

        /** @var \app\models\User|null $identity */
        $identity = $app->user->identity;
        $app->timeZone = UserTimezoneService::resolve($identity->timezone ?? null);
    }
}
