<?php

declare(strict_types=1);

namespace app\components;

use yii\base\BootstrapInterface;
use yii\base\InvalidConfigException;
use yii\web\Application;
use yii\web\Cookie;

final class WebSecurityBootstrap implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        if (!$app instanceof Application) {
            return;
        }
        $flags = self::cookieFlags(YII_ENV, $app->request->isSecureConnection);
        $session = $app->session;
        if ($session->isActive) {
            throw new InvalidConfigException('Web security must bootstrap before the session is opened.');
        }
        $session->cookieParams = array_merge($session->cookieParams, $flags);
        $session->useStrictMode = true;
        $session->useCookies = true;
        $session->useTransparentSessionID = false;
        $app->request->csrfCookie = array_merge($app->request->csrfCookie, $flags);
        $app->user->identityCookie = array_merge($app->user->identityCookie, $flags);
    }

    public static function cookieFlags(string $environment, bool $https): array
    {
        WebEnvironment::validate($environment, false);
        return ['secure' => $environment === 'prod' || $https, 'httpOnly' => true, 'sameSite' => Cookie::SAME_SITE_LAX];
    }
}
