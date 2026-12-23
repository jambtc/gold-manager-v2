<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AdminNavigation;

/**
 * SIP-0307 lot 13: grouped admin side menu.
 */
final class AdminNavigationTest extends \Codeception\Test\Unit
{
    /** @return list<string> */
    private function routes(): array
    {
        $routes = [];
        foreach (AdminNavigation::groups() as $group) {
            foreach ($group['items'] as $item) {
                $routes[] = $item['route'];
            }
        }
        return $routes;
    }

    public function testEveryAdminSectionIsInTheMenuOnce(): void
    {
        $routes = $this->routes();
        $this->assertSame($routes, array_values(array_unique($routes)));
        foreach ([
            'admin/index', 'admin/stats', 'admin/activity', 'admin/live', 'admin/competitions',
            'admin/standing-health', 'admin/cup-tools', 'admin/friendly', 'admin/users', 'player/index',
            'admin/moderation', 'admin/messages', 'admin/orchestrator', 'admin/jobs', 'admin/prizes',
        ] as $route) {
            $this->assertContains($route, $routes);
        }
    }

    public function testEveryMenuRouteHasAnAction(): void
    {
        foreach ($this->routes() as $route) {
            [$controller, $action] = explode('/', $route);
            $class = 'app\\controllers\\' . str_replace(' ', '', ucwords(str_replace('-', ' ', $controller))) . 'Controller';
            $method = 'action' . str_replace(' ', '', ucwords(str_replace('-', ' ', $action)));
            $this->assertTrue(method_exists($class, $method), "$route has no $class::$method");
        }
    }

    public function testCurrentRouteFollowsAliasesAndIgnoresOtherPages(): void
    {
        $this->assertSame('admin/jobs', AdminNavigation::currentRoute('admin/jobs'));
        $this->assertSame('admin/standing-health', AdminNavigation::currentRoute('admin/team-roster'));
        $this->assertSame('admin/activity', AdminNavigation::currentRoute('admin/activity-feed'));
        $this->assertNull(AdminNavigation::currentRoute('user/profile'));
        $this->assertNull(AdminNavigation::currentRoute('admin/delete-user'));
    }

    public function testCounterTones(): void
    {
        $this->assertSame('green', AdminNavigation::tone('live'));
        $this->assertSame('amber', AdminNavigation::tone('messages'));
        $this->assertSame('red', AdminNavigation::tone('moderation'));
        $this->assertSame('red', AdminNavigation::tone('jobs'));
    }

    public function testCountersOnlyUseKnownKeys(): void
    {
        $declared = [];
        foreach (AdminNavigation::groups() as $group) {
            foreach ($group['items'] as $item) {
                if (isset($item['count'])) {
                    $declared[] = $item['count'];
                }
            }
        }
        sort($declared);
        $this->assertSame(['jobs', 'live', 'messages', 'moderation'], $declared);
    }
}
