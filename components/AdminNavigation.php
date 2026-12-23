<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\ManagerMessage;
use app\models\ModerationEvent;
use Yii;

/**
 * SIP-0307 lot 13: grouped side menu shared by every admin page.
 *
 * Before, the admin bar listed 4 sections and the other 11 were reachable only from the
 * dashboard tiles. The menu is plain data here so the layout and the tests read the same list.
 */
final class AdminNavigation
{
    /**
     * Routes that light up another menu entry (pages reached from a list, not from the menu).
     */
    private const ALIASES = [
        'admin/team-roster' => 'admin/standing-health',
        'admin/activity-feed' => 'admin/activity',
    ];

    /**
     * @return list<array{label: string, items: list<array{route: string, icon: string, label: string, count?: string}>}>
     */
    public static function groups(): array
    {
        return [
            ['label' => Yii::t('app', 'Overview'), 'items' => [
                ['route' => 'admin/index', 'icon' => 'bi-sliders', 'label' => Yii::t('app', 'Admin Panel')],
                ['route' => 'admin/stats', 'icon' => 'bi-bar-chart', 'label' => Yii::t('app', 'Platform stats')],
                ['route' => 'admin/activity', 'icon' => 'bi-activity', 'label' => Yii::t('app', 'Activity monitor')],
            ]],
            ['label' => Yii::t('app', 'Matches and leagues'), 'items' => [
                ['route' => 'admin/live', 'icon' => 'bi-broadcast', 'label' => Yii::t('app', 'In progress'), 'count' => 'live'],
                ['route' => 'admin/competitions', 'icon' => 'bi-trophy', 'label' => Yii::t('app', 'Leagues')],
                ['route' => 'admin/standing-health', 'icon' => 'bi-table', 'label' => Yii::t('app', 'Standings health')],
                ['route' => 'admin/cup-tools', 'icon' => 'bi-diagram-3', 'label' => Yii::t('app', 'Cup tools')],
                ['route' => 'admin/friendly', 'icon' => 'bi-play-circle', 'label' => Yii::t('app', 'Quick friendly')],
            ]],
            ['label' => Yii::t('app', 'People'), 'items' => [
                ['route' => 'admin/users', 'icon' => 'bi-people', 'label' => Yii::t('app', 'Managers')],
                ['route' => 'player/index', 'icon' => 'bi-person-badge', 'label' => Yii::t('app', 'Players')],
                ['route' => 'admin/moderation', 'icon' => 'bi-shield-exclamation', 'label' => Yii::t('app', 'Moderation queue'), 'count' => 'moderation'],
                ['route' => 'admin/messages', 'icon' => 'bi-envelope-exclamation', 'label' => Yii::t('app', 'Reported messages'), 'count' => 'messages'],
            ]],
            ['label' => Yii::t('app', 'System'), 'items' => [
                ['route' => 'admin/orchestrator', 'icon' => 'bi-clock-history', 'label' => 'Orchestrator'],
                ['route' => 'admin/jobs', 'icon' => 'bi-cpu', 'label' => Yii::t('app', 'Queued jobs'), 'count' => 'jobs'],
                ['route' => 'admin/prizes', 'icon' => 'bi-cash-coin', 'label' => Yii::t('app', 'League prizes')],
            ]],
        ];
    }

    /**
     * Menu entry that owns the given route; null when the page is not an admin section.
     */
    public static function currentRoute(string $route): ?string
    {
        $route = self::ALIASES[$route] ?? $route;
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['route'] === $route) {
                    return $route;
                }
            }
        }

        return null;
    }

    /**
     * Cheap counters for the queues an admin has to work through. A counter that cannot be read
     * (for example Redis down) is left out instead of breaking every admin page.
     *
     * @return array{live?: int, moderation?: int, messages?: int, jobs?: int}
     */
    public static function counts(): array
    {
        $counts = [];
        try {
            $counts['live'] = (int) Fixture::find()->where(['status' => Fixture::STATUS_PLAYING])->count();
            $counts['moderation'] = (int) ModerationEvent::find()->where(['status' => ModerationEvent::STATUS_PENDING])->count();
            $counts['messages'] = (int) ManagerMessage::find()->where(['is_flagged' => 1])->count();
        } catch (\Throwable $e) {
            Yii::warning('Admin menu counters unavailable: ' . $e->getMessage(), __METHOD__);
        }
        try {
            /** @var \yii\queue\redis\Queue $queue */
            $queue = Yii::$app->get('queue');
            /** @var \yii\redis\Connection $redis */
            $redis = Yii::$app->get('redis');
            $counts['jobs'] = (int) $redis->llen($queue->channel . '.failed');
        } catch (\Throwable $e) {
            Yii::warning('Admin failed-jobs counter unavailable: ' . $e->getMessage(), __METHOD__);
        }

        return $counts;
    }

    /**
     * Badge tone for a counter: red for queues that need a decision, green for live matches.
     */
    public static function tone(string $counter): string
    {
        return match ($counter) {
            'live' => 'green',
            'messages' => 'amber',
            default => 'red',
        };
    }
}
