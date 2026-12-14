<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CookieValidationKey;
use Codeception\Test\Unit;
use Symfony\Component\Process\Process;
use yii\base\InvalidConfigException;

final class CookieValidationKeyTest extends Unit
{
    public function testExplicitSecretWorksWithoutLocalFile(): void
    {
        $key = str_repeat('unit-test-only-', 5);
        $this->assertSame($key, CookieValidationKey::resolve($key, 'prod', '/missing-cookie-key'));
    }

    /** @dataProvider invalidKeyProvider */
    public function testInvalidConfiguredKeyNeverFallsBack(string $key): void
    {
        $this->expectException(InvalidConfigException::class);
        CookieValidationKey::resolve($key, 'dev', '/missing-cookie-key');
    }

    public static function invalidKeyProvider(): array
    {
        return [['short'], [str_repeat('x', 31)], [str_repeat('x', 4097)], [str_repeat('x', 32) . "\n"], [str_repeat(' ', 32)], ['0']];
    }

    /** @dataProvider protectedEnvironmentProvider */
    public function testProductionAndUnknownEnvironmentsRequireExplicitKey(string $environment): void
    {
        $this->expectException(InvalidConfigException::class);
        CookieValidationKey::resolve(null, $environment, __FILE__);
    }

    public static function protectedEnvironmentProvider(): array
    {
        return [['prod'], ['production'], ['staging'], ['DEV'], ['']];
    }

    public function testDevelopmentKeyIsPersistentAndProductionCannotUseIt(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gm-cookie-test-');
        $this->assertNotFalse($file);
        $key = bin2hex(random_bytes(32));
        try {
            file_put_contents($file, $key);
            $this->assertSame($key, CookieValidationKey::resolve(null, 'dev', $file));
            $this->assertSame($key, CookieValidationKey::resolve('', 'test', $file));
            $this->expectException(InvalidConfigException::class);
            CookieValidationKey::resolve(null, 'prod', $file);
        } finally {
            unlink($file);
        }
    }

    public function testMissingLocalKeyFailsWithoutGeneratingOne(): void
    {
        $this->expectException(InvalidConfigException::class);
        CookieValidationKey::resolve(null, 'dev', '/missing-cookie-key');
    }

    public function testGatewayDoesNotProxyOllama(): void
    {
        $root = dirname(__DIR__, 3);
        $config = (string) file_get_contents($root . '/.docker/caddy/Caddyfile');
        $this->assertStringContainsString('@ollama path /ollama /ollama/*', $config);
        $this->assertStringContainsString("handle @ollama {\n\t\trespond 404", $config);
        $this->assertStringNotContainsString('reverse_proxy ollama', $config);
        $compose = (string) file_get_contents($root . '/docker-compose.yml');
        $this->assertStringContainsString('COOKIE_VALIDATION_KEY=${COOKIE_VALIDATION_KEY:-}', $compose);
    }

    public function testWebConfigUsesConfiguredSecret(): void
    {
        $previous = getenv('COOKIE_VALIDATION_KEY');
        $key = str_repeat('unit-test-only-', 5);
        try {
            putenv('COOKIE_VALIDATION_KEY=' . $key);
            $config = require dirname(__DIR__, 3) . '/config/web.php';
            $this->assertSame($key, $config['components']['request']['cookieValidationKey']);
        } finally {
            putenv($previous === false ? 'COOKIE_VALIDATION_KEY' : 'COOKIE_VALIDATION_KEY=' . $previous);
        }
    }

    public function testRotatedKeyRejectsPreviouslySignedCookies(): void
    {
        $security = new \yii\base\Security();
        $previous = str_repeat('previous-test-only-', 3);
        $current = CookieValidationKey::resolve(bin2hex(random_bytes(32)), 'prod', '/missing-cookie-key');
        $signed = $security->hashData('test-cookie-payload', $previous);
        $this->assertFalse($security->validateData($signed, $current));
        $this->assertSame('test-cookie-payload', $security->validateData($security->hashData('test-cookie-payload', $current), $current));
    }

    public function testGeneratorCreatesPrivateSecretWithoutPrintingOrOverwritingIt(): void
    {
        $directory = sys_get_temp_dir() . '/gm-cookie-key-test-' . bin2hex(random_bytes(8));
        mkdir($directory . '/scripts', 0700, true);
        mkdir($directory . '/runtime', 0700);
        $script = $directory . '/scripts/generate-cookie-key.php';
        $file = $directory . '/runtime/cookie-validation.key';
        copy(dirname(__DIR__, 3) . '/scripts/generate-cookie-key.php', $script);
        try {
            $first = new Process([PHP_BINARY, $script]);
            $first->run();
            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $key = (string) file_get_contents($file);
            $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $key);
            $this->assertSame(0600, fileperms($file) & 0777);
            $this->assertStringNotContainsString($key, $first->getOutput() . $first->getErrorOutput());
            $second = new Process([PHP_BINARY, $script]);
            $second->run();
            $this->assertFalse($second->isSuccessful());
            $this->assertSame($key, file_get_contents($file));
            $this->assertStringNotContainsString($key, $second->getOutput() . $second->getErrorOutput());
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            unlink($script);
            rmdir($directory . '/runtime');
            rmdir($directory . '/scripts');
            rmdir($directory);
        }
    }
}
