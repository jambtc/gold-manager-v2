<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CrossSeriesPlayoff;
use app\models\CrossSeriesPlayoffParticipant;
use app\models\Fixture;
use app\models\ManagerAchievement;
use app\models\ManagerTrophy;
use app\models\NewsItem;
use app\models\Team;
use Yii;
use yii\helpers\Url;

/**
 * SIP-0158: generates and processes cross-series champions playoffs.
 *
 * Trigger flow:
 *   1. actionAutoRollover() completes → calls generateAllPending()
 *   2. generateAllPending() finds tier+country combos with 2+ finished parallel leagues
 *      and no existing playoff for that season → calls generateForGroup()
 *   3. Fixtures are created; playoff status → in_progress
 *   4. processCompletedPlayoffs() is called by actionAutoRollover() or PlayoffController
 *      to award the winner once all playoff fixtures are finished.
 */
final class CrossSeriesPlayoffService
{
    private const ENABLED_TIERS_ENV = 'GM_CROSS_SERIES_PLAYOFF_ENABLED_TIERS';
    private const ENABLED_ENV       = 'GM_CROSS_SERIES_PLAYOFF_ENABLED';

    /** @return array{generated:int, skipped:int} */
    public static function generateAllPending(): array
    {
        if (!self::isEnabled()) {
            return ['generated' => 0, 'skipped' => 0];
        }

        $enabledTiers = self::enabledTiers();

        $rows = Yii::$app->db->createCommand(
            'SELECT tier, country_code, season, COUNT(*) AS group_count
             FROM {{%competition}}
             WHERE type = :league AND group_number >= 1
             GROUP BY tier, country_code, season
             HAVING COUNT(*) >= 2',
            [':league' => 'league']
        )->queryAll();

        $generated = 0;
        $skipped   = 0;

        foreach ($rows as $row) {
            $tier        = (int) $row['tier'];
            $countryCode = (string) $row['country_code'];
            $season      = (int) $row['season'];

            if (!in_array($tier, $enabledTiers, true)) {
                $skipped++;
                continue;
            }

            $existing = CrossSeriesPlayoff::findOne(['season' => $season, 'tier' => $tier, 'country_code' => $countryCode]);
            if ($existing) {
                $skipped++;
                continue;
            }

            $competitions = Competition::find()
                ->where(['type' => 'league', 'tier' => $tier, 'country_code' => $countryCode, 'season' => $season])
                ->andWhere(['>=', 'group_number', 1])
                ->all();

            if (count($competitions) < 2) {
                $skipped++;
                continue;
            }

            $allDone = true;
            foreach ($competitions as $comp) {
                $pending = (int) Fixture::find()
                    ->where(['competition_id' => $comp->id])
                    ->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])
                    ->count();
                if ($pending > 0) {
                    $allDone = false;
                    break;
                }
            }

            if (!$allDone) {
                $skipped++;
                continue;
            }

            if (self::generateForGroup($tier, $countryCode, $season, $competitions)) {
                $generated++;
            } else {
                $skipped++;
            }
        }

        return ['generated' => $generated, 'skipped' => $skipped];
    }

    /** @return array{processed:int, awarded:int} */
    public static function processCompletedPlayoffs(): array
    {
        $processed = 0;
        $awarded   = 0;

        $playoffs = CrossSeriesPlayoff::find()
            ->where(['status' => CrossSeriesPlayoff::STATUS_IN_PROGRESS])
            ->all();

        foreach ($playoffs as $playoff) {
            $pending = (int) Fixture::find()
                ->where(['competition_id' => $playoff->playoff_competition_id])
                ->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])
                ->count();

            if ($pending > 0) {
                continue;
            }

            $processed++;

            $winner = self::determineWinner($playoff);
            if ($winner) {
                self::awardPlayoff($playoff, $winner);
                $awarded++;
            }
        }

        return ['processed' => $processed, 'awarded' => $awarded];
    }

    /** @param Competition[] $competitions */
    private static function generateForGroup(int $tier, string $countryCode, int $season, array $competitions): bool
    {
        $participants = self::buildParticipants($competitions);
        if (count($participants) < 2) {
            return false;
        }

        $db     = Yii::$app->db;
        $tx     = $db->beginTransaction();
        $format = CrossSeriesPlayoff::formatForCount(count($participants));

        try {
            $tierName = Competition::TIER_NAMES[$tier] ?? "Tier $tier";
            $playoffComp          = new Competition();
            $playoffComp->name    = "$tierName Champions Playoff S{$season}";
            $playoffComp->season  = $season;
            $playoffComp->type    = 'playoff';
            $playoffComp->tier    = $tier;
            $playoffComp->group_number  = 0;
            $playoffComp->country_code  = $countryCode;
            if (!$playoffComp->save(false)) {
                $tx->rollBack();
                return false;
            }

            $playoff                       = new CrossSeriesPlayoff();
            $playoff->season               = $season;
            $playoff->tier                 = $tier;
            $playoff->country_code         = $countryCode;
            $playoff->playoff_competition_id = (int) $playoffComp->id;
            $playoff->status               = CrossSeriesPlayoff::STATUS_IN_PROGRESS;
            $playoff->format               = $format;
            if (!$playoff->save(false)) {
                $tx->rollBack();
                return false;
            }

            $now = time();
            foreach ($participants as $seedIdx => $p) {
                $part                        = new CrossSeriesPlayoffParticipant();
                $part->playoff_id            = (int) $playoff->id;
                $part->team_id               = $p['team_id'];
                $part->source_competition_id = $p['competition_id'];
                $part->seed                  = $seedIdx + 1;
                $part->regular_points        = $p['points'];
                $part->regular_gd            = $p['gd'];
                $part->regular_goals_for     = $p['goals_for'];
                $part->created_at            = $now;
                $part->save(false);
            }

            self::createBracketFixtures($playoff, $participants, (int) $playoffComp->id);

            $tx->commit();

            self::notifyQualified($playoff, $participants);

            return true;
        } catch (\Throwable $e) {
            $tx->rollBack();
            Yii::error('CrossSeriesPlayoffService::generateForGroup failed: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    /**
     * Returns participants sorted by seed (best first).
     * Winner of each competition = team ranked 1st.
     *
     * @param Competition[] $competitions
     * @return array<int, array{team_id:int, competition_id:int, points:int, gd:int, goals_for:int}>
     */
    private static function buildParticipants(array $competitions): array
    {
        $participants = [];

        foreach ($competitions as $comp) {
            $row = Yii::$app->db->createCommand(
                'SELECT team_id, points, goals_for, goals_against,
                        (goals_for - goals_against) AS gd
                 FROM {{%standing}}
                 WHERE competition_id = :cid
                 ORDER BY points DESC, (goals_for - goals_against) DESC, goals_for DESC, goals_against ASC, team_id ASC
                 LIMIT 1',
                [':cid' => (int) $comp->id]
            )->queryOne();

            if (!$row) {
                continue;
            }

            $participants[] = [
                'team_id'        => (int) $row['team_id'],
                'competition_id' => (int) $comp->id,
                'points'         => (int) $row['points'],
                'gd'             => (int) $row['gd'],
                'goals_for'      => (int) $row['goals_for'],
            ];
        }

        usort($participants, static function (array $a, array $b): int {
            if ($a['points'] !== $b['points']) {
                return $b['points'] <=> $a['points'];
            }
            if ($a['gd'] !== $b['gd']) {
                return $b['gd'] <=> $a['gd'];
            }
            if ($a['goals_for'] !== $b['goals_for']) {
                return $b['goals_for'] <=> $a['goals_for'];
            }
            return $a['team_id'] <=> $b['team_id'];
        });

        return $participants;
    }

    /**
     * Creates fixtures for the bracket.
     * Seed 1 always plays at home.
     * Format: final, semifinal_final, final_four, bracket.
     *
     * @param array<int, array{team_id:int, ...}> $participants seed-sorted (0=best)
     */
    private static function createBracketFixtures(CrossSeriesPlayoff $playoff, array $participants, int $compId): void
    {
        $matchDate = time() + 86400;
        $format    = $playoff->format;

        if ($format === CrossSeriesPlayoff::FORMAT_FINAL) {
            self::createFixture($compId, $participants[0]['team_id'], $participants[1]['team_id'], $matchDate);
            return;
        }

        if ($format === CrossSeriesPlayoff::FORMAT_SEMIFINAL_FINAL) {
            // SF: seed2 vs seed3 (+1d), Final: seed1 vs SF winner (+3d)
            self::createFixture($compId, $participants[1]['team_id'], $participants[2]['team_id'], $matchDate);
            // Final placeholder: seed1 vs TBD — we'll create it after SF resolves.
            // For now schedule it 2 days later; winner is determined by processCompletedPlayoffs.
            self::createFixture($compId, $participants[0]['team_id'], $participants[2]['team_id'], $matchDate + 2 * 86400);
            return;
        }

        if ($format === CrossSeriesPlayoff::FORMAT_FINAL_FOUR) {
            // SF1: seed1 vs seed4, SF2: seed2 vs seed3
            self::createFixture($compId, $participants[0]['team_id'], $participants[3]['team_id'], $matchDate);
            self::createFixture($compId, $participants[1]['team_id'], $participants[2]['team_id'], $matchDate);
            // Final: winners — placeholder using seed1 vs seed2, engine resolves results
            self::createFixture($compId, $participants[0]['team_id'], $participants[1]['team_id'], $matchDate + 2 * 86400);
            return;
        }

        // Generic bracket: pair highest vs lowest seed
        $seeds = $participants;
        while (count($seeds) > 1) {
            $home = array_shift($seeds);
            $away = array_pop($seeds);
            self::createFixture($compId, $home['team_id'], $away['team_id'], $matchDate);
        }
    }

    private static function createFixture(int $compId, int $homeId, int $awayId, int $matchDate): void
    {
        $f                 = new Fixture();
        $f->competition_id = $compId;
        $f->home_team_id   = $homeId;
        $f->away_team_id   = $awayId;
        $f->match_date     = $matchDate;
        $f->status         = Fixture::STATUS_SCHEDULED;
        $f->save(false);
    }

    private static function determineWinner(CrossSeriesPlayoff $playoff): ?array
    {
        $final = Fixture::find()
            ->where(['competition_id' => $playoff->playoff_competition_id, 'status' => Fixture::STATUS_FINISHED])
            ->orderBy(['match_date' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        if (!$final || $final->home_score === null) {
            return null;
        }

        if ((int) $final->home_score > (int) $final->away_score) {
            return ['winner' => (int) $final->home_team_id, 'runner_up' => (int) $final->away_team_id];
        }
        if ((int) $final->away_score > (int) $final->home_score) {
            return ['winner' => (int) $final->away_team_id, 'runner_up' => (int) $final->home_team_id];
        }

        // Draw: away team wins (seeding tiebreak — home = better seed, away advances on draw)
        return ['winner' => (int) $final->away_team_id, 'runner_up' => (int) $final->home_team_id];
    }

    private static function awardPlayoff(CrossSeriesPlayoff $playoff, array $winner): void
    {
        $playoff->winner_team_id    = $winner['winner'];
        $playoff->runner_up_team_id = $winner['runner_up'];
        $playoff->status            = CrossSeriesPlayoff::STATUS_COMPLETED;
        $playoff->save(false);

        $tierName   = Competition::TIER_NAMES[$playoff->tier] ?? "Tier {$playoff->tier}";
        $winnerTeam = Team::findOne($winner['winner']);
        $runnerTeam = Team::findOne($winner['runner_up']);

        foreach ([
            [$winner['winner'], 'cross_series_champion',    'cross_series_runner_up', true],
            [$winner['runner_up'], 'cross_series_runner_up', null, false],
        ] as [$teamId, $code, , $isWinner]) {
            $team = $isWinner ? $winnerTeam : $runnerTeam;
            if (!$team || !$team->user_id) {
                continue;
            }
            $userId = (int) $team->user_id;

            $alreadyHas = ManagerAchievement::find()
                ->where(['user_id' => $userId, 'code' => $code, 'season' => $playoff->season])
                ->exists();

            if (!$alreadyHas) {
                $ach              = new ManagerAchievement();
                $ach->user_id     = $userId;
                $ach->code        = $code;
                $ach->season      = $playoff->season;
                $ach->unlocked_at = time();
                $ach->save(false);
            }

            // Texts in the manager's language; the trophy reuses them, so build them first.
            [$title, $body] = UserLanguage::run($userId, static function () use ($isWinner, $team, $tierName, $playoff): array {
                if ($isWinner) {
                    return [
                        Yii::t('app', '{team} are absolute champions of {league}!', [
                            'team'   => $team->name,
                            'league' => $tierName,
                        ]),
                        Yii::t('app', '{team} won the Champions Playoff S{season} and are crowned absolute champions of {league}. A historic achievement!', [
                            'team'   => $team->name,
                            'season' => $playoff->season,
                            'league' => $tierName,
                        ]),
                    ];
                }

                return [
                    Yii::t('app', '{team} reached the Champions Playoff final', ['team' => $team->name]),
                    Yii::t('app', '{team} finished as runner-up in the {league} Champions Playoff S{season}. A strong season.', [
                        'team'   => $team->name,
                        'league' => $tierName,
                        'season' => $playoff->season,
                    ]),
                ];
            });

            // SIP-0128: also create a trophy with competition context
            \app\components\TrophyService::award(
                $userId,
                $isWinner ? \app\models\ManagerTrophy::TYPE_CROSS_SERIES_CHAMPION : \app\models\ManagerTrophy::TYPE_CROSS_SERIES_RUNNER,
                $playoff->season,
                $teamId,
                $playoff->playoff_competition_id,
                $isWinner ? $title : $body
            );

            NotificationService::notify($userId, NewsItem::CAT_MATCH, 'C', $title, $body, Url::to(['/site/index']), 2, null);

            $prize = $isWinner ? 1_000_000 : 400_000;
            Yii::$app->db->createCommand(
                'UPDATE {{%team}} SET budget = budget + :prize WHERE id = :id',
                [':prize' => $prize, ':id' => $teamId]
            )->execute();
            // Issue #39: every budget change shows up in the movements.
            \app\models\TeamTransaction::log($teamId, \app\models\TeamTransaction::CAT_SEASON_PRIZE, $prize, $isWinner ? 'Premio vincitore Champions Playoff' : 'Premio finalista Champions Playoff');
        }
    }

    private static function notifyQualified(CrossSeriesPlayoff $playoff, array $participants): void
    {
        $tierName = Competition::TIER_NAMES[$playoff->tier] ?? "Tier {$playoff->tier}";

        foreach ($participants as $p) {
            $team = Team::findOne($p['team_id']);
            if (!$team || !$team->user_id) {
                continue;
            }
            UserLanguage::run((int) $team->user_id, static fn (): int => NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_MATCH,
                'C',
                Yii::t('app', '{team} qualified for the {league} Champions Playoff!', [
                    'team'   => $team->name,
                    'league' => $tierName,
                ]),
                Yii::t('app', '{team} won their group and will compete in the Champions Playoff to decide the absolute champion of {league} S{season}.', [
                    'team'   => $team->name,
                    'league' => $tierName,
                    'season' => $playoff->season,
                ]),
                Url::to(['/site/index']),
                2,
                null
            ));
        }
    }

    private static function isEnabled(): bool
    {
        $val = getenv(self::ENABLED_ENV);
        return $val === false || $val === '1' || $val === 'true';
    }

    /** @return int[] */
    private static function enabledTiers(): array
    {
        $val = getenv(self::ENABLED_TIERS_ENV);
        if ($val === false || $val === '') {
            return [Competition::TIER_A];
        }
        return array_map('intval', explode(',', $val));
    }
}
