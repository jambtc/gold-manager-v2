<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\WebEnvironment;
use app\components\WebSecurityBootstrap;
use Codeception\Test\Unit;
use yii\web\Cookie;
use yii\web\Request;

final class WebSecurityConfigTest extends Unit
{
    /** @dataProvider profileProvider */
    public function testEnvironmentProfiles(?string $environment, ?string $debug, bool $valid): void
    {
        if (!$valid) {
            $this->expectException(\InvalidArgumentException::class);
        }
        $profile = WebEnvironment::resolve($environment, $debug);
        if ($valid) {
            $this->assertSame($environment ?: 'prod', $profile['environment']);
            $this->assertIsBool($profile['debug']);
        }
    }

    public static function profileProvider(): array
    {
        return [
            [null, null, true], ['prod', 'false', true], ['dev', 'true', true], ['test', '1', true],
            ['prod', 'true', false], ['prod', '1', false], ['prod', 'on', false],
            ['unknown', 'false', false], ['PROD', 'false', false], ['prod', 'invalid', false],
        ];
    }

    /** @dataProvider cookieProvider */
    public function testCookieFlags(string $environment, bool $https, bool $secure): void
    {
        $flags = WebSecurityBootstrap::cookieFlags($environment, $https);
        $this->assertSame($secure, $flags['secure']);
        $this->assertTrue($flags['httpOnly']);
        $this->assertSame(Cookie::SAME_SITE_LAX, $flags['sameSite']);
    }

    public static function cookieProvider(): array
    {
        return [['prod', false, true], ['prod', true, true], ['dev', false, false], ['dev', true, true], ['test', false, false]];
    }

    /** @dataProvider proxyProvider */
    public function testOnlyTrustedProxyCanMarkRequestSecure(string $remote, bool $expected): void
    {
        $backup = $_SERVER;
        try {
            $_SERVER['REMOTE_ADDR'] = $remote;
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            unset($_SERVER['HTTPS'], $_SERVER['HTTP_FRONT_END_HTTPS'], $_SERVER['HTTP_X_FORWARDED_SSL']);
            $config = require dirname(__DIR__, 3) . '/config/web.php';
            $request = new Request(['trustedHosts' => $config['components']['request']['trustedHosts']]);
            $this->assertSame($expected, $request->isSecureConnection);
        } finally {
            $_SERVER = $backup;
        }
    }

    public static function proxyProvider(): array
    {
        return [['172.20.0.4', true], ['10.0.1.2', true], ['203.0.113.9', false]];
    }

    public function testSecurityBootstrapPrecedesAnyIdentityOrActivityLookup(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $bootstrap = $config['bootstrap'];
        $position = array_search('webSecurityBootstrap', $bootstrap, true);
        $this->assertNotFalse($position);
        foreach (['languageBootstrap', 'timezoneBootstrap', 'activityTrackerBootstrap'] as $component) {
            $this->assertLessThan(array_search($component, $bootstrap, true), $position);
        }
    }
}
