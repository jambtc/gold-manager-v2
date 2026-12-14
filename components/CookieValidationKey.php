<?php

declare(strict_types=1);

namespace app\components;

use yii\base\InvalidConfigException;

final class CookieValidationKey
{
    public static function resolve(?string $configured, string $environment, string $localFile): string
    {
        if ($configured !== null && $configured !== '') {
            return self::validate($configured);
        }
        if (!in_array($environment, ['dev', 'test'], true)) {
            throw new InvalidConfigException('COOKIE_VALIDATION_KEY is required outside development and test.');
        }
        $key = is_file($localFile) ? file_get_contents($localFile, false, null, 0, 4097) : false;
        if ($key === false) {
            throw new InvalidConfigException('Create a local development key with scripts/generate-cookie-key.php.');
        }
        return self::validate($key);
    }

    private static function validate(string $key): string
    {
        if (preg_match('/\A[\x21-\x7e]{32,4096}\z/D', $key) !== 1) {
            throw new InvalidConfigException('COOKIE_VALIDATION_KEY must contain 32 to 4096 printable non-space characters.');
        }
        return $key;
    }
}
