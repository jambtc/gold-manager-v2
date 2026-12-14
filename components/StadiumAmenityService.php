<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubInfrastructure;

/**
 * SIP-0279: weekly passive revenue from the 3 stadium amenities that give one
 * (parking, museum, shopping mall) — rate per level read from
 * ClubInfrastructure::WEEKLY_REVENUE_PER_LEVEL, the single source of truth also used by
 * ClubInfrastructure::getDescription() so the number shown to the manager and the number
 * actually paid can never drift apart. Same pattern as TvRightsService::weeklyInstallment().
 */
final class StadiumAmenityService
{
    public static function weeklyInstallment(int $teamId): int
    {
        $rows = ClubInfrastructure::find()
            ->where([
                'team_id' => $teamId,
                'type' => array_keys(ClubInfrastructure::WEEKLY_REVENUE_PER_LEVEL),
            ])
            ->andWhere(['>', 'level', 0])
            ->all();

        $total = 0;
        foreach ($rows as $row) {
            $rate = ClubInfrastructure::WEEKLY_REVENUE_PER_LEVEL[$row->type] ?? 0;
            $total += $rate * (int) $row->level;
        }

        return $total;
    }
}
