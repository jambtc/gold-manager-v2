<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Fixture;
use app\models\MatchEvent;
use app\models\Standing;
use Yii;

final class StandingRebuildService
{
    /** @return array{competition_id:int,season:int,teams:int,matches:int} */
    public static function rebuildCurrentSeason(int $competitionId): array
    {
        $competition = Competition::findOne($competitionId);
        if ($competition === null || !in_array($competition->type, [Competition::TYPE_LEAGUE, Competition::TYPE_YOUTH], true)) {
            throw new \RuntimeException(Yii::t('app', 'League or youth competition not found.'));
        }

        $season = (int) $competition->season;
        $allFixtures = Fixture::find()
            ->where(['competition_id' => $competitionId, 'season' => $season])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        if ($allFixtures === []) {
            throw new \RuntimeException(Yii::t('app', 'Current season has no fixtures; standing rebuild is unsafe.'));
        }

        $teamIds = [];
        $finished = [];
        foreach ($allFixtures as $fixture) {
            $teamIds[(int) $fixture->home_team_id] = true;
            $teamIds[(int) $fixture->away_team_id] = true;
            if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
                $finished[] = $fixture;
            }
        }
        $teamIds = array_keys($teamIds);
        sort($teamIds, SORT_NUMERIC);

        $rows = [];
        foreach ($teamIds as $teamId) {
            $rows[$teamId] = self::blankRow();
        }
        $rows = array_replace($rows, self::summarizeFixtures($finished)[$competitionId] ?? []);

        $transaction = Yii::$app->db->beginTransaction();
        try {
            Standing::deleteAll(['and', ['competition_id' => $competitionId], ['not in', 'team_id', $teamIds]]);
            foreach ($rows as $teamId => $values) {
                $standing = Standing::findOne(['competition_id' => $competitionId, 'team_id' => $teamId]) ?? new Standing();
                $standing->competition_id = $competitionId;
                $standing->team_id = $teamId;
                $standing->setAttributes($values, false);
                if (!$standing->save()) {
                    throw new \RuntimeException(implode('; ', $standing->getFirstErrors()));
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return ['competition_id' => $competitionId, 'season' => $season, 'teams' => count($teamIds), 'matches' => count($finished)];
    }

    /** Read-only statistics, keyed by competition then team (a club can change division).
     * @param Fixture[] $fixtures
     * @return array<int,array<int,array<string,int>>>
     */
    public static function summarizeFixtures(array $fixtures, bool $includePenalties = true): array
    {
        $finished = array_values(array_filter($fixtures, static fn(Fixture $fixture): bool =>
            (int) $fixture->status === Fixture::STATUS_FINISHED && $fixture->home_score !== null && $fixture->away_score !== null));
        $penaltyGoals = $includePenalties ? self::penaltyGoalsByFixture($finished) : [];
        $rows = [];
        foreach ($finished as $fixture) {
            $competitionId = (int) $fixture->competition_id;
            $homeId = (int) $fixture->home_team_id;
            $awayId = (int) $fixture->away_team_id;
            $rows[$competitionId][$homeId] ??= self::blankRow();
            $rows[$competitionId][$awayId] ??= self::blankRow();
            $homeScore = (int) $fixture->home_score;
            $awayScore = (int) $fixture->away_score;
            self::applyResult(
                $rows[$competitionId][$homeId],
                $homeScore,
                $awayScore,
                true,
                $penaltyGoals[(int) $fixture->id]['home'] ?? 0,
                $penaltyGoals[(int) $fixture->id]['away'] ?? 0
            );
            self::applyResult(
                $rows[$competitionId][$awayId],
                $awayScore,
                $homeScore,
                false,
                $penaltyGoals[(int) $fixture->id]['away'] ?? 0,
                $penaltyGoals[(int) $fixture->id]['home'] ?? 0
            );
        }

        return $rows;
    }

    /** @return array<string,int> */
    private static function blankRow(): array
    {
        return [
            'points' => 0,
            'played' => 0,
            'won' => 0,
            'drawn' => 0,
            'lost' => 0,
            'goals_for' => 0,
            'goals_against' => 0,
            'penalties_for' => 0,
            'penalties_against' => 0,
            'clean_sheets' => 0,
            'biggest_win_home' => 0,
            'biggest_win_away' => 0,
        ];
    }

    /** @param array<string,int> $row */
    private static function applyResult(array &$row, int $goalsFor, int $goalsAgainst, bool $home, int $penaltiesFor, int $penaltiesAgainst): void
    {
        $row['played']++;
        $row['goals_for'] += $goalsFor;
        $row['goals_against'] += $goalsAgainst;
        $row['penalties_for'] += $penaltiesFor;
        $row['penalties_against'] += $penaltiesAgainst;
        if ($goalsAgainst === 0) {
            $row['clean_sheets']++;
        }
        if ($goalsFor > $goalsAgainst) {
            $row['won']++;
            $row['points'] += 3;
            $key = $home ? 'biggest_win_home' : 'biggest_win_away';
            $row[$key] = max($row[$key], $goalsFor - $goalsAgainst);
        } elseif ($goalsFor === $goalsAgainst) {
            $row['drawn']++;
            $row['points']++;
        } else {
            $row['lost']++;
        }
    }

    /**
     * @param Fixture[] $fixtures
     * @return array<int,array{home:int,away:int}>
     */
    private static function penaltyGoalsByFixture(array $fixtures): array
    {
        $fixtureIds = array_map(static fn (Fixture $fixture): int => (int) $fixture->id, $fixtures);
        if ($fixtureIds === []) {
            return [];
        }

        $result = [];
        $events = MatchEvent::find()
            ->where(['fixture_id' => $fixtureIds, 'type' => 'goal'])
            ->all();
        foreach ($events as $event) {
            if (!in_array($event->team_side, ['home', 'away'], true)) {
                continue;
            }
            $detail = $event->detail ? (json_decode((string) $event->detail, true) ?: []) : [];
            $origin = strtolower((string) ($detail['origin'] ?? ''));
            $reason = strtolower((string) ($detail['reason'] ?? ''));
            if ($origin !== 'penalty' && $reason !== 'penalty' && ($detail['is_penalty'] ?? false) !== true) {
                continue;
            }
            $fixtureId = (int) $event->fixture_id;
            $side = $event->team_side === 'away' ? 'away' : 'home';
            $result[$fixtureId] ??= ['home' => 0, 'away' => 0];
            $result[$fixtureId][$side]++;
        }

        return $result;
    }
}
