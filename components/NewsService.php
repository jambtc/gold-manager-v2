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
     * The texts are used as given: use broadcastLocalized() for translated texts.
     */
    public static function broadcast(
        string $category,
        string $icon,
        string $title,
        string $body = '',
        string $linkUrl = '',
        int $priority = 0
    ): int {
        return self::broadcastLocalized($category, $icon, static fn (): array => [$title, $body], $linkUrl, $priority);
    }

    /**
     * Like broadcast(), but $build runs once per manager in that manager's
     * language and returns [title, body]: every Yii::t() call goes inside it.
     *
     * @param callable(): array{0:string,1:string} $build
     */
    public static function broadcastLocalized(
        string $category,
        string $icon,
        callable $build,
        string $linkUrl = '',
        int $priority = 0
    ): int {
        $recipients = (new \yii\db\Query())
            ->select(['t.user_id', 'u.language'])
            ->distinct()
            ->from(['t' => '{{%team}}'])
            ->leftJoin(['u' => '{{%user}}'], 'u.id = t.user_id')
            ->where(['t.is_cpu' => 0])
            ->andWhere(['not', ['t.user_id' => null]])
            ->all();

        $sent = 0;
        foreach ($recipients as $row) {
            $language = is_string($row['language'] ?? null) ? $row['language'] : null;
            [$title, $body] = UserLanguage::runIn($language, $build);
            if (self::create((int) $row['user_id'], $category, $icon, $title, $body, $linkUrl, $priority) <= 0) {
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
