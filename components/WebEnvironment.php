<?php

declare(strict_types=1);

namespace app\components;

/** Shared by the HTTP front controller and container startup, before Yii loads. */
final class WebEnvironment
{
    public static function resolve(?string $environment, ?string $debug): array
    {
        $environment = $environment === null || $environment === '' ? 'prod' : $environment;
        $debug = filter_var($debug === null || $debug === '' ? 'false' : $debug, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($debug === null) {
            throw new \InvalidArgumentException('Invalid YII_DEBUG configuration.');
        }
        self::validate($environment, $debug);
        return ['environment' => $environment, 'debug' => $debug];
    }

    public static function validate(string $environment, bool $debug): void
    {
        if (!in_array($environment, ['prod', 'dev', 'test'], true)) {
            throw new \InvalidArgumentException('YII_ENV must be prod, dev or test.');
        }
        if ($environment === 'prod' && $debug) {
            throw new \InvalidArgumentException('YII_DEBUG must be disabled in production.');
        }
    }
}
