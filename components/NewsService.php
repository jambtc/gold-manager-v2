<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;

class NewsService
{
    public static function create(
        int $userId,
        string $category,
        string $icon,
        string $title,
        string $body = '',
        string $linkUrl = '',
        int $priority = 0
    ): int {
        $item             = new NewsItem();
        $item->user_id    = $userId;
        $item->category   = $category;
        $item->icon       = $icon;
        $item->title      = $title;
        $item->body       = $body ?: null;
        $item->link_url   = $linkUrl ?: null;
        $item->priority   = $priority;
        $item->is_read    = 0;
        $item->created_at = time();
        $item->save(false);
        return (int) $item->id;
    }

    /**
     * SIP-0224: send the same news to every human manager (a club with a real user).
     * Used for league-wide announcements. Returns how many managers were notified.
     */
    public static function broadcast(
        string $category,
        string $icon,
        string $title,
        string $body = '',
        string $linkUrl = '',
        int $priority = 0
    ): int {
        $userIds = (new \yii\db\Query())
            ->select('user_id')
            ->distinct()
            ->from('{{%team}}')
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->column();

        $sent = 0;
        foreach ($userIds as $uid) {
            if (self::create((int) $uid, $category, $icon, $title, $body, $linkUrl, $priority) <= 0) {
                throw new \RuntimeException('Unable to persist League broadcast news.');
            }
            $sent++;
        }

        return $sent;
    }

    public static function unreadCount(int $userId): int
    {
        return (int) NewsItem::find()
            ->where(['user_id' => $userId, 'is_read' => 0])
            ->count();
    }

    public static function markAllRead(int $userId): void
    {
        NewsItem::updateAll(['is_read' => 1], ['user_id' => $userId, 'is_read' => 0]);
    }

    public static function latest(int $userId, int $limit = 3): array
    {
        return NewsItem::find()
            ->where(['user_id' => $userId])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /**
     * @return array{unread_count:int,latest_id:int}
     */
    public static function snapshot(int $userId): array
    {
        $snapshot = (new \yii\db\Query())
            ->select([
                'unread_count' => NewsItem::find()
                    ->select(new \yii\db\Expression('COUNT(*)'))
                    ->where(['user_id' => $userId, 'is_read' => 0]),
                'latest_id' => NewsItem::find()
                    ->select(new \yii\db\Expression('MAX([[id]])'))
                    ->where(['user_id' => $userId]),
            ])
            ->one(NewsItem::getDb());

        return [
            'unread_count' => (int) ($snapshot['unread_count'] ?? 0),
            'latest_id' => (int) ($snapshot['latest_id'] ?? 0),
        ];
    }
}
