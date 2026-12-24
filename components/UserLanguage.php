<?php

declare(strict_types=1);

namespace app\components;

use app\models\User;
use Yii;

/**
 * Builds texts for one recipient in the language saved on their account.
 *
 * News and emails are stored already translated, and console commands or
 * queue jobs have no manager logged in: the texts meant for a manager must be
 * built inside run(), so every Yii::t() call in the closure uses that
 * manager's language. The previous application language is always restored.
 */
final class UserLanguage
{
    /**
     * The recipient's saved language, or Italian when it is missing or not supported.
     */
    public static function of(User|int|null $user): string
    {
        if ($user instanceof User) {
            return LanguageBootstrap::supportedOrDefault((string) $user->language);
        }
        if ($user === null || $user <= 0) {
            return LanguageBootstrap::DEFAULT_LANGUAGE;
        }

        $saved = (new \yii\db\Query())
            ->select('language')
            ->from('{{%user}}')
            ->where(['id' => $user])
            ->scalar();

        return LanguageBootstrap::supportedOrDefault(is_string($saved) ? $saved : null);
    }

    /**
     * Runs $build in the recipient's language.
     *
     * @template T
     * @param callable(): T $build
     * @return T
     */
    public static function run(User|int|null $user, callable $build): mixed
    {
        return self::runIn(self::of($user), $build);
    }

    /**
     * Runs $build in $language (an unsupported value falls back to Italian).
     *
     * @template T
     * @param callable(): T $build
     * @return T
     */
    public static function runIn(?string $language, callable $build): mixed
    {
        $app = Yii::$app;
        $previous = $app->language;
        $app->language = LanguageBootstrap::supportedOrDefault($language);
        try {
            return $build();
        } finally {
            $app->language = $previous;
        }
    }
}
