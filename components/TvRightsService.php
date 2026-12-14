<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubInfrastructure;
use app\models\Competition;
use app\models\Standing;

final class TvRightsService
{
    private const WEEKS_PER_SEASON = 26;

    private const DEFAULT_POOLS = [
        Competition::TIER_A => 500000,
        Competition::TIER_B => 300000,
        Competition::TIER_C => 150000,
    ];

    private const POSITION_MULTIPLIERS = [
        1  => 1.60, 2  => 1.45, 3  => 1.30, 4  => 1.20,
        5  => 1.10, 6  => 1.10, 7  => 1.00, 8  => 1.00,
        9  => 1.00, 10 => 1.00, 11 => 0.85, 12 => 0.85,
        13 => 0.85, 14 => 0.75, 15 => 0.75, 16 => 0.65,
    ];

    public static function weeklyInstallment(int $teamId): int
    {
        $standing = Standing::find()
            ->alias('s')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = s.competition_id')
            ->where(['s.team_id' => $teamId, 'c.type' => 'league'])
            ->one();

        if (!$standing) {
            return 0;
        }

        $competition = Competition::findOne($standing->competition_id);
        if (!$competition) {
            return 0;
        }

        $pool = self::poolForTier((int) $competition->tier);
        $numTeams = max(1, (int) Standing::find()->where(['competition_id' => $competition->id])->count());
        $position = self::teamPosition($standing);

        $multiplier = self::POSITION_MULTIPLIERS[$position] ?? 1.0;
        if ($position > 16) {
            $multiplier = 0.65;
        }
        // SIP-0289 DEP-09: media_room visibility bonus — see ClubInfrastructure::getTeamBonuses().
        $multiplier += (float) ClubInfrastructure::getTeamBonuses($teamId)['mediaRightsBonus'];

        return (int) round(($pool / $numTeams / self::WEEKS_PER_SEASON) * $multiplier);
    }

    private static function poolForTier(int $tier): int
    {
        $envMap = [
            Competition::TIER_A => 'GM_TV_RIGHTS_POOL_A',
            Competition::TIER_B => 'GM_TV_RIGHTS_POOL_B',
            Competition::TIER_C => 'GM_TV_RIGHTS_POOL_C',
        ];

        $envKey = $envMap[$tier] ?? null;
        if ($envKey) {
            $raw = trim((string) getenv($envKey));
            if ($raw !== '' && ctype_digit($raw)) {
                return (int) $raw;
            }
        }

        return self::DEFAULT_POOLS[$tier] ?? 150000;
    }

    private static function teamPosition(Standing $standing): int
    {
        $all = Standing::find()
            ->where(['competition_id' => $standing->competition_id])
            ->orderBy([
                'points' => SORT_DESC,
                new \yii\db\Expression('(goals_for - goals_against) DESC'),
                'goals_for' => SORT_DESC,
            ])
            ->all();

        foreach ($all as $i => $row) {
            if ((int) $row->team_id === (int) $standing->team_id) {
                return $i + 1;
            }
        }

        return count($all);
    }
}
