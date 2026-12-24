<?php

declare(strict_types=1);

namespace app\components;

use yii\base\BootstrapInterface;
use yii\web\Request;

/**
 * Picks the UI language on every web request.
 *
 * - Logged-in manager: the language saved in Settings.
 * - Visitor (or a saved value outside the supported list): the browser's
 *   Accept-Language, matched against the supported languages.
 * - Nothing matches: Italian, the game's main audience.
 *
 * Register in config/web.php: 'bootstrap' => ['log', 'languageBootstrap']
 */
class LanguageBootstrap implements BootstrapInterface
{
    /** Languages with a message catalogue. The first one is the fallback. */
    public const SUPPORTED = ['it-IT', 'en-US'];

    public const DEFAULT_LANGUAGE = 'it-IT';

    public function bootstrap($app): void
    {
        if (!($app instanceof \yii\web\Application)) {
            return;
        }

        $userLanguage = null;
        if (!$app->user->isGuest) {
            /** @var \app\models\User|null $identity */
            $identity = $app->user->identity;
            $userLanguage = $identity !== null ? (string) $identity->language : null;
        }

        $app->language = self::resolve($userLanguage, $app->request);
    }

    /**
     * The saved preference when it is supported, otherwise Italian.
     * Used where there is no browser to ask (console commands, queue jobs).
     */
    public static function supportedOrDefault(?string $language): string
    {
        return $language !== null && in_array($language, self::SUPPORTED, true)
            ? $language
            : self::DEFAULT_LANGUAGE;
    }

    /**
     * The saved preference wins when it is supported; otherwise the browser decides.
     * Request::getPreferredLanguage() returns the first supported entry when no
     * Accept-Language value matches, so an empty or unknown header gives Italian.
     */
    public static function resolve(?string $userLanguage, Request $request): string
    {
        if ($userLanguage !== null && in_array($userLanguage, self::SUPPORTED, true)) {
            return $userLanguage;
        }

        $preferred = $request->getPreferredLanguage(self::SUPPORTED);

        return in_array($preferred, self::SUPPORTED, true) ? $preferred : self::DEFAULT_LANGUAGE;
    }
}
