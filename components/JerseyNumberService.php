<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;

final class JerseyNumberService
{
    public const MIN = 1;
    public const MAX = 99;

    public static function assign(Player $player): void
    {
        $teamId = (int) ($player->team_id ?? 0);
        if ($teamId <= 0) {
            $player->number = null;
            return;
        }

        $current = (int) ($player->number ?? 0);
        if ($current >= self::MIN && $current <= self::MAX
            && self::isAvailable($teamId, $current, (int) ($player->id ?? 0))) {
            return;
        }

        $player->number = self::nextAvailable($teamId, (int) ($player->id ?? 0));
    }

    public static function nextAvailable(int $teamId, int $excludePlayerId = 0): int
    {
        $query = Player::find()
            ->select('number')
            ->where(['team_id' => $teamId])
            ->andWhere(['between', 'number', self::MIN, self::MAX]);
        if ($excludePlayerId > 0) {
            $query->andWhere(['!=', 'id', $excludePlayerId]);
        }
        $used = array_fill_keys(array_map('intval', $query->column()), true);

        for ($number = self::MIN; $number <= self::MAX; $number++) {
            if (!isset($used[$number])) {
                return $number;
            }
        }

        throw new \DomainException("Team {$teamId} has no free jersey number between 1 and 99.");
    }

    private static function isAvailable(int $teamId, int $number, int $excludePlayerId): bool
    {
        $query = Player::find()->where(['team_id' => $teamId, 'number' => $number]);
        if ($excludePlayerId > 0) {
            $query->andWhere(['!=', 'id', $excludePlayerId]);
        }
        return !$query->exists();
    }
}
