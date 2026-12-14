<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Fixture;
use app\models\MatchEvent;
use Yii;

/**
 * SIP-0287 slice 1 — "Risultati" and "Conclusioni" team comparison metrics.
 *
 * Aggregates over a window of real, finished league fixtures for one team.
 * Every rate is reported with its sample size; below MIN_SAMPLE_FOR_RATE no
 * aggregate rate is published (raw per-fixture rows remain available via
 * `fixtures`), per SIP-0287's reliability rules. Shot facts additionally
 * track event coverage separately from the fixture window, because
 * `match_event` coverage is historically incomplete (verified locally:
 * ~14.7% of finished fixtures have zero match_event rows at all) — a
 * fixture with no logged events is "not covered", never "zero shots".
 */
final class TeamComparisonStatsService
{
    public const WINDOW_LAST_5 = 'last5';
    public const WINDOW_LAST_10 = 'last10';
    public const WINDOW_LAST_20 = 'last20';
    public const WINDOW_SEASON = 'season';

    public const WINDOWS = [self::WINDOW_LAST_5, self::WINDOW_LAST_10, self::WINDOW_LAST_20, self::WINDOW_SEASON];

    public const VENUE_HOME = 'home';
    public const VENUE_AWAY = 'away';
    public const VENUE_BOTH = 'both';

    public const VENUES = [self::VENUE_HOME, self::VENUE_AWAY, self::VENUE_BOTH];

    /** Below this many fixtures, no aggregate rate/percentage is published. */
    public const MIN_SAMPLE_FOR_RATE = 3;

    /** Samples of 3-9 are labelled "limited", 10+ "extended" — numerosity only, not significance. */
    public const MIN_SAMPLE_EXTENDED = 10;

    /**
     * @return array{
     *   sample: array{requested:int, used:int, label:?string, reliable:bool},
     *   fixtures: array<int, array{id:int, match_date:int, opponent:string, venue:string, goals_for:int, goals_against:int}>,
     *   results: ?array<string, mixed>,
     *   shots: ?array<string, mixed>,
     * }
     */
    public static function build(int $teamId, int $season, string $window, string $venue): array
    {
        $window = in_array($window, self::WINDOWS, true) ? $window : self::WINDOW_LAST_10;
        $venue  = in_array($venue, self::VENUES, true) ? $venue : self::VENUE_BOTH;

        $query = Fixture::find()
            ->alias('f')
            ->innerJoinWith('competition c', false)
            ->where(['c.type' => Competition::TYPE_LEAGUE])
            ->andWhere(['f.season' => $season])
            ->andWhere(['f.status' => Fixture::STATUS_FINISHED])
            ->andWhere(['not', ['f.home_score' => null]])
            ->andWhere(['not', ['f.away_score' => null]]);

        if ($venue === self::VENUE_HOME) {
            $query->andWhere(['f.home_team_id' => $teamId]);
        } elseif ($venue === self::VENUE_AWAY) {
            $query->andWhere(['f.away_team_id' => $teamId]);
        } else {
            $query->andWhere(['or', ['f.home_team_id' => $teamId], ['f.away_team_id' => $teamId]]);
        }

        // Stable chronological order (date then id), never matchday number.
        $allMatching = $query->orderBy(['f.match_date' => SORT_DESC, 'f.id' => SORT_DESC])->all();

        $requested = match ($window) {
            self::WINDOW_LAST_5 => 5,
            self::WINDOW_LAST_10 => 10,
            self::WINDOW_LAST_20 => 20,
            default => count($allMatching),
        };

        $fixtures = $window === self::WINDOW_SEASON ? $allMatching : array_slice($allMatching, 0, $requested);
        $used = count($fixtures);
        $reliable = $used >= self::MIN_SAMPLE_FOR_RATE;
        $label = $used < self::MIN_SAMPLE_FOR_RATE
            ? null
            : ($used < self::MIN_SAMPLE_EXTENDED ? 'limited' : 'extended');

        $fixtureRows = [];
        foreach ($fixtures as $fixture) {
            /** @var Fixture $fixture */
            $isHome = (int) $fixture->home_team_id === $teamId;
            $opponentId = $isHome ? (int) $fixture->away_team_id : (int) $fixture->home_team_id;
            $fixtureRows[] = [
                'id' => (int) $fixture->id,
                'match_date' => (int) $fixture->match_date,
                'opponent_id' => $opponentId,
                'venue' => $isHome ? self::VENUE_HOME : self::VENUE_AWAY,
                'goals_for' => $isHome ? (int) $fixture->home_score : (int) $fixture->away_score,
                'goals_against' => $isHome ? (int) $fixture->away_score : (int) $fixture->home_score,
            ];
        }

        return [
            'sample' => ['requested' => $requested, 'used' => $used, 'label' => $label, 'reliable' => $reliable],
            'fixtures' => $fixtureRows,
            'results' => self::buildResults($fixtureRows, $reliable),
            'shots' => self::buildShots($fixtures, $teamId, $reliable),
        ];
    }

    /**
     * @param array<int, array{goals_for:int, goals_against:int}> $fixtureRows
     * @return ?array<string, mixed>
     */
    private static function buildResults(array $fixtureRows, bool $reliable): ?array
    {
        if (!$reliable) {
            return null;
        }

        $played = count($fixtureRows);
        $points = 0;
        $goalsFor = 0;
        $goalsAgainst = 0;
        $cleanSheets = 0;
        $scoreless = 0;

        foreach ($fixtureRows as $row) {
            $goalsFor += $row['goals_for'];
            $goalsAgainst += $row['goals_against'];
            if ($row['goals_against'] === 0) {
                $cleanSheets++;
            }
            if ($row['goals_for'] === 0) {
                $scoreless++;
            }
            if ($row['goals_for'] > $row['goals_against']) {
                $points += 3;
            } elseif ($row['goals_for'] === $row['goals_against']) {
                $points += 1;
            }
        }

        return [
            'played' => $played,
            'points_per_game' => round($points / $played, 2),
            'goals_for' => $goalsFor,
            'goals_for_per_game' => round($goalsFor / $played, 2),
            'goals_against' => $goalsAgainst,
            'goals_against_per_game' => round($goalsAgainst / $played, 2),
            'clean_sheets' => $cleanSheets,
            'clean_sheet_rate' => round($cleanSheets / $played, 3),
            'scoreless_games' => $scoreless,
            'scoreless_rate' => round($scoreless / $played, 3),
        ];
    }

    /**
     * @param Fixture[] $fixtures
     * @return ?array<string, mixed>
     */
    private static function buildShots(array $fixtures, int $teamId, bool $reliable): ?array
    {
        if (!$reliable || $fixtures === []) {
            return null;
        }

        $fixtureIds = array_map(static fn(Fixture $f): int => (int) $f->id, $fixtures);

        // Which of these fixtures have ANY logged match_event row at all —
        // event logging coverage is historically incomplete; a fixture with
        // zero rows is "not covered", never "zero shots".
        $coveredFixtureIds = array_map('intval', MatchEvent::find()
            ->select('fixture_id')
            ->where(['fixture_id' => $fixtureIds])
            ->distinct()
            ->column());
        $coveredCount = count($coveredFixtureIds);

        if ($coveredCount === 0) {
            return [
                'coverage' => ['covered' => 0, 'total' => count($fixtures)],
                'attempts' => null,
                'on_target' => null,
                'near_misses' => null,
                'saved' => null,
                'precision' => null,
                'conversion' => null,
            ];
        }

        $goalsForCovered = 0;
        $totalAttempts = 0;
        $totalOnTarget = 0;
        $totalNearMisses = 0;
        $totalSaved = 0;

        $coveredSet = array_flip($coveredFixtureIds);
        foreach ($fixtures as $fixture) {
            $fixtureId = (int) $fixture->id;
            if (!isset($coveredSet[$fixtureId])) {
                continue;
            }
            $isHome = (int) $fixture->home_team_id === $teamId;
            $side = $isHome ? 'home' : 'away';
            $goalsForCovered += $isHome ? (int) $fixture->home_score : (int) $fixture->away_score;

            $counts = MatchEvent::find()
                ->select(['type', 'c' => 'COUNT(*)'])
                ->where(['fixture_id' => $fixtureId, 'team_side' => $side])
                ->groupBy('type')
                ->asArray()
                ->all();
            $countsByType = [];
            foreach ($counts as $row) {
                $countsByType[(string) $row['type']] = (int) $row['c'];
            }

            $facts = PostMatchAnalysisService::resolvedShotFacts($countsByType);
            $totalAttempts += $facts['total'];
            $totalOnTarget += $facts['on_target'];
            $totalNearMisses += $facts['near_misses'];
            $totalSaved += $facts['saved'];
        }

        return [
            'coverage' => ['covered' => $coveredCount, 'total' => count($fixtures)],
            'attempts' => $totalAttempts,
            'on_target' => $totalOnTarget,
            'near_misses' => $totalNearMisses,
            'saved' => $totalSaved,
            // Precision/conversion share the same denominator (total valid attempts),
            // per SIP-0287: "usando lo stesso insieme di conclusioni valide". A zero
            // denominator yields null ("not available"), never a 0% value.
            'precision' => $totalAttempts > 0 ? round($totalOnTarget / $totalAttempts, 3) : null,
            'conversion' => $totalAttempts > 0 ? round($goalsForCovered / $totalAttempts, 3) : null,
        ];
    }
}
