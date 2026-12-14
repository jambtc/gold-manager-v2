<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Standing;
use app\models\Team;

/**
 * SIP-0209: CPU competitive ticket pricing.
 *
 * League attendance is price-inelastic — MatchRevenueService::competitiveAttendance()
 * ignores the ticket price — so gate revenue is linear in price and an engaged human simply
 * pushes the price toward the StadiumController cap (200). Left untouched, CPU clubs keep the
 * seeded default (15) forever and systematically under-earn. This sets each CPU stadium to a
 * tier/level-appropriate price: clearly above the static default, but deliberately below the
 * human hard cap so CPU income stays realistic rather than maxed.
 */
final class CpuStadiumPricingService
{
    /** Base competitive ticket price by league tier (TIER_A = top division). */
    public const BASE_BY_TIER = [
        Competition::TIER_A => 45,
        Competition::TIER_B => 30,
        Competition::TIER_C => 20,
    ];

    /** € added per stadium level above the first. */
    public const LEVEL_STEP = 6;

    /** Lower bound (parity with StadiumController). */
    public const MIN_PRICE = 5;

    /** Realistic CPU ceiling (human hard cap is 200). */
    public const MAX_PRICE = 120;

    public static function targetPrice(int $tier, int $level): int
    {
        $base = self::BASE_BY_TIER[$tier] ?? self::BASE_BY_TIER[Competition::TIER_B];
        $price = $base + max(0, $level - 1) * self::LEVEL_STEP;

        return max(self::MIN_PRICE, min(self::MAX_PRICE, $price));
    }

    /**
     * Set each CPU club's competitive ticket price to a tier/level-appropriate value.
     * Idempotent: only stadiums whose price actually changes are written.
     *
     * @param Team[]|null $cpuTeams pre-loaded CPU teams (for tests); defaults to all CPU clubs.
     * @return int number of stadiums updated
     */
    public static function run(?array $cpuTeams = null): int
    {
        $cpuTeams ??= Team::find()->where(['is_cpu' => 1, 'is_active' => 1])->with('stadium')->all();
        if ($cpuTeams === []) {
            return 0;
        }

        $teamIds = array_map(static fn(Team $t): int => (int) $t->id, $cpuTeams);
        $tierByTeam = self::tiersFor($teamIds);

        $updated = 0;
        foreach ($cpuTeams as $team) {
            $stadium = $team->stadium;
            if ($stadium === null) {
                continue;
            }

            $tier = $tierByTeam[(int) $team->id] ?? Competition::TIER_B;
            $target = self::targetPrice($tier, (int) $stadium->level);
            if ((int) $stadium->ticket_price === $target) {
                continue;
            }

            $stadium->ticket_price = $target;
            $stadium->save(false, ['ticket_price', 'updated_at']);
            $updated++;
        }

        return $updated;
    }

    /**
     * Latest-season league tier per team (mirrors EconomyController::teamTier()).
     *
     * @param int[] $teamIds
     * @return array<int,int> team_id => tier
     */
    private static function tiersFor(array $teamIds): array
    {
        if ($teamIds === []) {
            return [];
        }

        $rows = Standing::find()
            ->alias('s')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = s.competition_id')
            ->where(['s.team_id' => $teamIds, 'c.type' => 'league'])
            ->orderBy(['c.season' => SORT_DESC])
            ->select(['s.team_id', 'c.tier'])
            ->asArray()
            ->all();

        $map = [];
        foreach ($rows as $row) {
            $tid = (int) $row['team_id'];
            // ORDER BY season DESC → first row seen per team is the latest season.
            if (!isset($map[$tid])) {
                $map[$tid] = (int) $row['tier'];
            }
        }

        return $map;
    }
}
