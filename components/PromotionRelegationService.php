<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Fixture;
use app\models\NewsItem;
use app\models\Standing;
use app\models\Team;
use Yii;

/** SIP-0253: source of truth for coordinated A/B/C movement. */
final class PromotionRelegationService
{
    public const MOVEMENT_COUNT = 3;

    public static function wasApplied(string $country, int $season): bool
    {
        return (new \yii\db\Query())->from('{{%division_movement_run}}')->where([
            'country_code' => strtoupper($country),
            'season' => $season,
            'status' => 'completed',
        ])->exists();
    }

    /**
     * Freeze all three tables and apply movements before any single league rollover resets data.
     *
     * @return array{applied:bool,moves:int,replacements:int}
     */
    public static function prepareCountry(string $country, int $season): array
    {
        $country = strtoupper($country);
        if (self::wasApplied($country, $season)) {
            return ['applied' => false, 'moves' => 0, 'replacements' => 0];
        }

        $competitions = self::tierCompetitions($country, $season);
        self::assertReady($competitions, $season);

        $tx = Yii::$app->db->beginTransaction();
        try {
            foreach ($competitions as $competition) {
                self::archiveStanding($competition, $season);
                CompetitionHonourService::record(CompetitionHonourService::leagueTitle($competition, $season));
            }
            $ranked = self::archivedRanks($competitions, $season);
            [$ranked, $vacancies] = self::prepareMembership($competitions, $ranked);
            $plan = self::buildPlan($ranked);
            self::applyMembership($competitions, $plan);
            self::notifyMoves($competitions, $plan);
            $replacementIds = self::replaceSerieCBottom($competitions[Competition::TIER_C], $plan['retired_c']);
            foreach ($competitions as $competition) {
                self::assertFullMembership($competition);
            }

            Yii::$app->db->createCommand()->insert('{{%division_movement_run}}', [
                'country_code' => $country,
                'season' => $season,
                'status' => 'completed',
                'details_json' => json_encode($plan + ['replacement_ids' => $replacementIds, 'vacancies' => $vacancies], JSON_THROW_ON_ERROR),
                'created_at' => time(),
                'updated_at' => time(),
            ])->execute();
            $tx->commit();
            return ['applied' => true, 'moves' => 12, 'replacements' => count($replacementIds)];
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
    }

    /** @param array<int,int[]> $ranked @return array<string,int[]> */
    public static function buildPlan(array $ranked): array
    {
        foreach ([Competition::TIER_A, Competition::TIER_B, Competition::TIER_C] as $tier) {
            if (count($ranked[$tier] ?? []) < 2 * self::MOVEMENT_COUNT + 1) {
                throw new \RuntimeException("Tier {$tier} has insufficient archived teams.");
            }
        }
        $a = array_values($ranked[Competition::TIER_A]);
        $b = array_values($ranked[Competition::TIER_B]);
        $c = array_values($ranked[Competition::TIER_C]);
        $n = self::MOVEMENT_COUNT;

        return [
            'promoted_b' => array_slice($b, 0, $n),
            'relegated_a' => array_slice($a, -$n),
            'promoted_c' => array_slice($c, 0, $n),
            'relegated_b' => array_slice($b, -$n),
            'retired_c' => array_slice($c, -$n),
        ];
    }

    /** @return array<int,Competition> */
    private static function tierCompetitions(string $country, int $season): array
    {
        $rows = Competition::find()->where([
            'type' => Competition::TYPE_LEAGUE,
            'country_code' => $country,
            'season' => $season,
            'group_number' => 1,
        ])->all();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->tier] = $row;
        }
        if (count($result) !== 3) {
            throw new \RuntimeException("{$country} season {$season}: exactly one Serie A/B/C group is required.");
        }
        return $result;
    }

    /** @param array<int,Competition> $competitions */
    private static function assertReady(array $competitions, int $season): void
    {
        foreach ($competitions as $competition) {
            $total = (int) Fixture::find()->where(['competition_id' => $competition->id, 'season' => $season])->count();
            $unfinished = (int) Fixture::find()->where(['competition_id' => $competition->id, 'season' => $season])
                ->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])->count();
            if ($total === 0 || $unfinished > 0) {
                throw new \RuntimeException("Competition #{$competition->id} is not ready for coordinated rollover.");
            }
        }
    }

    private static function archiveStanding(Competition $competition, int $season): void
    {
        $exists = (new \yii\db\Query())->from('{{%standing_archive}}')->where([
            'competition_id' => $competition->id, 'season' => $season,
        ])->exists();
        if ($exists) {
            return;
        }
        $rows = Standing::find()->where(['competition_id' => $competition->id])->orderBy([
            'points' => SORT_DESC,
            new \yii\db\Expression('(goals_for - goals_against) DESC'),
            'goals_for' => SORT_DESC,
            'team_id' => SORT_ASC,
        ])->all();
        $now = time();
        $batch = [];
        foreach ($rows as $i => $row) {
            $batch[] = [(int) $row->id, (int) $competition->id, (int) $row->team_id, $season, $i + 1,
                (int) $row->points, (int) $row->played, (int) $row->won, (int) $row->drawn,
                (int) $row->lost, (int) $row->goals_for, (int) $row->goals_against, $now];
        }
        Yii::$app->db->createCommand()->batchInsert('{{%standing_archive}}', [
            'standing_id', 'competition_id', 'team_id', 'season', 'final_position', 'points',
            'played', 'won', 'drawn', 'lost', 'goals_for', 'goals_against', 'archived_at',
        ], $batch)->execute();
    }

    /** @param array<int,Competition> $competitions @return array<int,int[]> */
    private static function archivedRanks(array $competitions, int $season): array
    {
        $result = [];
        foreach ($competitions as $tier => $competition) {
            $result[$tier] = array_map('intval', (new \yii\db\Query())->select('team_id')
                ->from('{{%standing_archive}}')->where(['competition_id' => $competition->id, 'season' => $season])
                ->orderBy(['final_position' => SORT_ASC])->column());
        }
        return $result;
    }

    /**
     * Fill only next-season places. New clubs must not enter the archived relegation zone.
     * @param Competition[] $competitions
     * @param array<int,int[]> $ranked
     * @return array{array<int,int[]>,array<int,int[]>}
     */
    private static function prepareMembership(array $competitions, array $ranked): array
    {
        $created = [];
        foreach ($competitions as $tier => $competition) {
            $ids = $ranked[$tier];
            $count = count($ids);
            if ($count > LeagueIntegrity::SIZE || $count < 2 * self::MOVEMENT_COUNT + 1) {
                throw new \RuntimeException("Review division size for league #{$competition->id}.");
            }
            $clubs = Team::find()->where(['id' => $ids, 'is_active' => 1])->indexBy('id')->all();
            if (count($clubs) !== $count) {
                throw new \RuntimeException('Inactive or repeated league club.');
            }
            foreach ($clubs as $club) {
                if ($club->country_code === $competition->country_code) {
                    continue;
                }
                // SIP-0303: explicit one-off approval, never infer a transfer from a country mismatch.
                if (!LeagueIntegrity::isApprovedSwap($competition, $club)) {
                    throw new \RuntimeException("Foreign club #{$club->id} in league #{$competition->id}.");
                }
                if (
                    Team::find()->where(['name' => 'Coastal Rovers'])->exists()
                    || Standing::deleteAll(['competition_id' => $competition->id, 'team_id' => $club->id]) !== 1
                ) {
                    throw new \RuntimeException('Cannot safely replace the duplicate registration.');
                }
                $club->name = 'Coastal Rovers';
                if (!$club->save(false, ['name', 'updated_at'])) {
                    throw new \RuntimeException('Club rename failed.');
                }
                $new = (new WorldSeeder())->seedCpuTeamForCompetition($competition);
                $created[$tier][] = (int) $new->id;
                $index = array_search((int) $club->id, $ids, true);
                if ($index === false) {
                    throw new \RuntimeException('Missing archived position.');
                }
                $ranked[$tier][$index] = (int) $new->id;
            }
            for ($n = $count; $n < LeagueIntegrity::SIZE; $n++) {
                $created[$tier][] = (int) (new WorldSeeder())->seedCpuTeamForCompetition($competition)->id;
            }
        }
        return [$ranked, $created];
    }

    public static function assertFullMembership(Competition $competition): void
    {
        $ids = Standing::find()->select('team_id')->where(['competition_id' => $competition->id])->column();
        $valid = Team::find()->where(['id' => $ids, 'country_code' => $competition->country_code, 'is_active' => 1])->count();
        $duplicate = Standing::find()->alias('s')->innerJoin(Competition::tableName() . ' c', 'c.id=s.competition_id')
            ->where(['s.team_id' => $ids, 'c.type' => Competition::TYPE_LEAGUE])
            ->andWhere(['<>', 'c.id', $competition->id])->exists();
        if (count($ids) !== LeagueIntegrity::SIZE || (int) $valid !== LeagueIntegrity::SIZE || $duplicate) {
            throw new \RuntimeException("Invalid next-season membership for league #{$competition->id}.");
        }
    }

    /**
     * @param array<int,Competition> $competitions
     * @param array<string,int[]> $plan
     */
    private static function applyMembership(array $competitions, array $plan): void
    {
        $a = $competitions[Competition::TIER_A]->id;
        $b = $competitions[Competition::TIER_B]->id;
        $c = $competitions[Competition::TIER_C]->id;
        foreach ([[$b, $a, 'promoted_b'], [$a, $b, 'relegated_a'], [$c, $b, 'promoted_c'], [$b, $c, 'relegated_b']] as [$from, $to, $key]) {
            $moved = Standing::updateAll(['competition_id' => $to], ['competition_id' => $from, 'team_id' => $plan[$key]]);
            if ($moved !== self::MOVEMENT_COUNT) {
                throw new \RuntimeException('Unexpected division movement count.');
            }
        }
    }

    /** @param int[] $teamIds @return int[] */
    private static function replaceSerieCBottom(Competition $serieC, array $teamIds): array
    {
        $replacementIds = [];
        foreach ($teamIds as $teamId) {
            $old = Team::findOne($teamId);
            if ($old === null) {
                continue;
            }
            $userId = $old->user_id !== null ? (int) $old->user_id : null;
            Standing::deleteAll(['competition_id' => $serieC->id, 'team_id' => $teamId]);
            $old->is_active = 0;
            $old->user_id = null;
            $old->save(false, ['is_active', 'user_id', 'updated_at']);

            $new = (new WorldSeeder())->seedCpuTeamForCompetition($serieC, 3_000_000);
            if ($userId !== null) {
                $new->user_id = $userId;
                $new->is_cpu = 0;
                $new->save(false, ['user_id', 'is_cpu', 'updated_at']);
                UserLanguage::run($userId, static fn (): int => NotificationService::notify(
                    $userId,
                    NewsItem::CAT_SYSTEM,
                    'refresh',
                    Yii::t('app', 'New Serie C club assigned'),
                    Yii::t('app', 'Your former club left the professional pyramid. You have been assigned {team}.', ['team' => $new->name]),
                    '/team/view',
                    1
                ));
            }
            $replacementIds[] = (int) $new->id;
        }
        return $replacementIds;
    }

    /** @param array<int,Competition> $competitions @param array<string,int[]> $plan */
    private static function notifyMoves(array $competitions, array $plan): void
    {
        $moves = [
            [$plan['promoted_b'], $competitions[Competition::TIER_A], true],
            [$plan['relegated_a'], $competitions[Competition::TIER_B], false],
            [$plan['promoted_c'], $competitions[Competition::TIER_B], true],
            [$plan['relegated_b'], $competitions[Competition::TIER_C], false],
        ];
        foreach ($moves as [$teamIds, $target, $promotion]) {
            foreach (Team::find()->where(['id' => $teamIds])->andWhere(['not', ['user_id' => null]])->all() as $team) {
                $division = Competition::TIER_NAMES[(int) $target->tier] ?? $target->name;
                UserLanguage::run((int) $team->user_id, static fn (): int => NotificationService::notify(
                    (int) $team->user_id,
                    NewsItem::CAT_SYSTEM,
                    $promotion ? 'arrow-up' : 'arrow-down',
                    $promotion
                        ? Yii::t('app', 'Promoted to {division}', ['division' => $division])
                        : Yii::t('app', 'Relegated to {division}', ['division' => $division]),
                    $promotion
                        ? Yii::t('app', '{team} finished in the promotion places and will play in {division}.', ['team' => $team->name, 'division' => $division])
                        : Yii::t('app', '{team} finished in the relegation places and will play in {division}.', ['team' => $team->name, 'division' => $division]),
                    '/standing/index?competitionId=' . (int) $target->id,
                    1
                ));
            }
        }
    }
}
