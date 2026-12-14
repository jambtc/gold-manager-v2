<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use Codeception\Test\Unit;

final class ProxyHttpsConfigTest extends Unit
{
    public function testYiiTrustsForwardedHttpsOnlyFromPrivateProxyRanges(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/web.php';
        $trustedHosts = $config['components']['request']['trustedHosts'] ?? [];

        $this->assertSame(
            ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            array_keys($trustedHosts)
        );
        foreach ($trustedHosts as $headers) {
            $this->assertContains('X-Forwarded-Proto', $headers);
            $this->assertContains('X-Forwarded-Host', $headers);
        }
        $this->assertArrayNotHasKey('0.0.0.0/0', $trustedHosts);
    }

    public function testProxyChainForwardsAndPreservesOriginalScheme(): void
    {
        $root = dirname(__DIR__, 3);
        $caddy = (string) file_get_contents($root . '/.docker/caddy/Caddyfile');
        $nginx = (string) file_get_contents($root . '/.docker/nginx/conf.d/default.conf');

        $this->assertStringContainsString('trusted_proxies static private_ranges', $caddy);
        $this->assertStringContainsString(
            'fastcgi_param HTTP_X_FORWARDED_PROTO $http_x_forwarded_proto;',
            $nginx
        );
        $this->assertStringContainsString(
            'fastcgi_param HTTP_X_FORWARDED_HOST $http_x_forwarded_host;',
            $nginx
        );
    }
}
