<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CompetitionHonour;
use app\models\Contract;
use app\models\Fixture;
use app\models\Standing;
use app\models\StandingArchive;
use app\models\Team;
use Yii;

/**
 * Issue #38: where a manager's league season stands, for the welcome page and the
 * dashboard. One read model so both say the same thing.
 *
 * Facts follow the real rollover: it runs daily at the economy.auto_rollover time,
 * only once every league of the country has played all its fixtures; promotion and
 * relegation move three teams and apply to group 1 of each tier; the bottom three of
 * Serie C group 1 are replaced, their manager gets a new club.
 */
final class SeasonStatusService
{
    public const OUTCOME_PROMOTED = 'promoted';
    public const OUTCOME_RELEGATED = 'relegated';
    public const OUTCOME_REPLACED = 'replaced';
    public const OUTCOME_STAYED = 'stayed';

    public const MOVE_UP = 'up';
    public const MOVE_DOWN = 'down';
    public const MOVE_OUT = 'out';

    private const ROLLOVER_JOB = 'economy.auto_rollover';

    /**
     * @return array{
     *   competition: Competition, season: int, position: int, teams: int,
     *   played: int, matches: int, ended: bool, outcome: ?string, moves: bool,
     *   restart_at: ?int, next_fixture: ?Fixture, expiring_contracts: int
     * }|null  null when the team has no league standing
     */
    public static function forTeam(Team $team, ?int $now = null): ?array
    {
        $now ??= time();
        $standing = Standing::find()
            ->alias('s')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = s.competition_id')
            ->where(['s.team_id' => (int) $team->id, 'c.type' => Competition::TYPE_LEAGUE])
            ->orderBy(['c.season' => SORT_DESC])
            ->one();
        if (!$standing instanceof Standing) {
            return null;
        }
        $competition = Competition::findOne((int) $standing->competition_id);
        if ($competition === null) {
            return null;
        }
        $season = (int) $competition->season;

        $teamFixtures = Fixture::find()
            ->where(['competition_id' => (int) $competition->id, 'season' => $season])
            ->andWhere(['or', ['home_team_id' => (int) $team->id], ['away_team_id' => (int) $team->id]]);
        $matches = (int) (clone $teamFixtures)->count();
        $played = (int) (clone $teamFixtures)->andWhere(['status' => Fixture::STATUS_FINISHED])->count();
        $ended = $matches > 0 && !Fixture::find()
            ->where(['competition_id' => (int) $competition->id, 'season' => $season])
            ->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])
            ->exists();

        $teams = (int) Standing::find()->where(['competition_id' => (int) $competition->id])->count();
        $position = StandingsHelper::rankOfStanding($standing);
        $moves = (int) $competition->group_number === 1;

        $nextFixture = Fixture::find()
            ->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->where(['or', ['f.home_team_id' => (int) $team->id], ['f.away_team_id' => (int) $team->id]])
            ->andWhere(['f.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['c.type' => [Competition::TYPE_LEAGUE, Competition::TYPE_CUP, Competition::TYPE_PLAYOFF]])
            ->andWhere(['>=', 'f.match_date', $now])
            ->with(['homeTeam', 'awayTeam', 'competition'])
            ->orderBy(['f.match_date' => SORT_ASC, 'f.id' => SORT_ASC])
            ->one();

        return [
            'competition' => $competition,
            'season' => $season,
            'position' => $position,
            'teams' => $teams,
            'played' => $played,
            'matches' => $matches,
            'ended' => $ended,
            'outcome' => $ended && $moves ? self::outcome((int) $competition->tier, $position, $teams) : null,
            'moves' => $moves,
            'restart_at' => $ended ? self::restartAt($competition, $now) : null,
            'next_fixture' => $nextFixture instanceof Fixture ? $nextFixture : null,
            'expiring_contracts' => (int) Contract::find()
                ->where(['team_id' => (int) $team->id, 'status' => Contract::STATUS_ACTIVE])
                ->andWhere(['<=', 'season_end', $season])
                ->count(),
        ];
    }

    /**
     * Review of the season just finished, shown in the first days of the new one: until
     * the team plays its first league match. Built from the snapshots the rollover
     * writes (standing_archive, competition_honour, division_movement_run).
     *
     * @return array{
     *   season: int, new_competition: Competition, outcome: ?string,
     *   position: ?int, points: ?int, previous_competition: ?Competition,
     *   tiers: list<array{tier: int, champions: list<array{name: string, group: int, is_you: bool}>,
     *     moves: list<array{kind: string, to_tier: ?int, teams: list<array{name: string, is_you: bool}>}>}>,
     *   first_match: ?Fixture
     * }|null  null in the first season, once a league match is played, or without snapshots
     */
    public static function reviewForTeam(Team $team): ?array
    {
        $teamId = (int) $team->id;
        $competition = Competition::find()
            ->alias('c')
            ->innerJoin(Standing::tableName() . ' s', 's.competition_id = c.id')
            ->where(['s.team_id' => $teamId, 'c.type' => Competition::TYPE_LEAGUE])
            ->orderBy(['c.season' => SORT_DESC])
            ->one();
        if (!$competition instanceof Competition) {
            return null;
        }
        $season = (int) $competition->season - 1;
        if ($season < 1) {
            return null;
        }
        $leagueFixtures = Fixture::find()
            ->where(['competition_id' => (int) $competition->id, 'season' => (int) $competition->season])
            ->andWhere(['or', ['home_team_id' => $teamId], ['away_team_id' => $teamId]]);
        if ((clone $leagueFixtures)->andWhere(['status' => Fixture::STATUS_FINISHED])->exists()) {
            return null;
        }

        $country = strtoupper((string) $competition->country_code);
        $details = (new \yii\db\Query())
            ->select('details_json')
            ->from('{{%division_movement_run}}')
            ->where(['country_code' => $country, 'season' => $season, 'status' => 'completed'])
            ->scalar();
        $plan = is_string($details) ? json_decode($details, true) : null;
        $plan = is_array($plan) ? $plan : [];
        $archive = StandingArchive::find()
            ->alias('a')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = a.competition_id')
            ->where(['a.team_id' => $teamId, 'a.season' => $season, 'c.type' => Competition::TYPE_LEAGUE])
            ->one();
        if ($plan === [] && !$archive instanceof StandingArchive) {
            return null;
        }

        $ids = static fn (string $key): array => array_values(array_map('intval', (array) ($plan[$key] ?? [])));
        $has = static fn (string ...$keys): bool => array_reduce(
            $keys,
            static fn (bool $carry, string $key): bool => $carry || in_array($teamId, $ids($key), true),
            false
        );
        $vacancies = array_merge([], ...array_values(array_map(
            static fn ($list): array => array_map('intval', (array) $list),
            (array) ($plan['vacancies'] ?? [])
        )));
        $outcome = match (true) {
            $has('promoted_b', 'promoted_c') => self::OUTCOME_PROMOTED,
            $has('relegated_a', 'relegated_b') => self::OUTCOME_RELEGATED,
            $has('replacement_ids') || in_array($teamId, $vacancies, true) => self::OUTCOME_REPLACED,
            $archive instanceof StandingArchive => self::OUTCOME_STAYED,
            default => null,
        };

        $moveIds = array_merge(
            $ids('relegated_a'), $ids('promoted_b'), $ids('relegated_b'), $ids('promoted_c'), $ids('retired_c')
        );
        /** @var array<int, string> $names */
        $names = $moveIds === [] ? [] : Team::find()
            ->select(['name', 'id'])
            ->where(['id' => $moveIds])
            ->indexBy('id')
            ->column();
        $teams = static fn (array $list): array => array_values(array_map(
            static fn (int $id): array => ['name' => (string) $names[$id], 'is_you' => $id === $teamId],
            array_filter($list, static fn (int $id): bool => isset($names[$id]))
        ));
        $moves = [
            Competition::TIER_A => [
                ['kind' => self::MOVE_DOWN, 'to_tier' => Competition::TIER_B, 'teams' => $teams($ids('relegated_a'))],
            ],
            Competition::TIER_B => [
                ['kind' => self::MOVE_UP, 'to_tier' => Competition::TIER_A, 'teams' => $teams($ids('promoted_b'))],
                ['kind' => self::MOVE_DOWN, 'to_tier' => Competition::TIER_C, 'teams' => $teams($ids('relegated_b'))],
            ],
            Competition::TIER_C => [
                ['kind' => self::MOVE_UP, 'to_tier' => Competition::TIER_B, 'teams' => $teams($ids('promoted_c'))],
                ['kind' => self::MOVE_OUT, 'to_tier' => null, 'teams' => $teams($ids('retired_c'))],
            ],
        ];

        $champions = [];
        $honours = CompetitionHonour::find()
            ->where(['source_kind' => 'league', 'season' => $season, 'country_code' => $country])
            ->orderBy(['tier' => SORT_ASC, 'group_number' => SORT_ASC])
            ->all();
        foreach ($honours as $honour) {
            $champions[(int) $honour->getAttribute('tier')][] = [
                'name' => (string) $honour->getAttribute('winner_name'),
                'group' => (int) $honour->getAttribute('group_number'),
                'is_you' => (int) $honour->getAttribute('winner_team_id') === $teamId,
            ];
        }
        $tiers = [];
        foreach ([Competition::TIER_A, Competition::TIER_B, Competition::TIER_C] as $tier) {
            $tierMoves = array_values(array_filter($moves[$tier], static fn (array $move): bool => $move['teams'] !== []));
            if (($champions[$tier] ?? []) === [] && $tierMoves === []) {
                continue;
            }
            $tiers[] = ['tier' => $tier, 'champions' => $champions[$tier] ?? [], 'moves' => $tierMoves];
        }

        $firstMatch = (clone $leagueFixtures)
            ->andWhere(['status' => Fixture::STATUS_SCHEDULED])
            ->with(['homeTeam', 'awayTeam'])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->one();

        return [
            'season' => $season,
            'new_competition' => $competition,
            'outcome' => $outcome,
            'position' => $archive instanceof StandingArchive ? (int) $archive->getAttribute('final_position') : null,
            'points' => $archive instanceof StandingArchive ? (int) $archive->getAttribute('points') : null,
            'previous_competition' => $archive instanceof StandingArchive
                ? Competition::findOne((int) $archive->getAttribute('competition_id'))
                : null,
            'tiers' => $tiers,
            'first_match' => $firstMatch instanceof Fixture ? $firstMatch : null,
        ];
    }

    /** Movement for a final position in group 1 of a tier (three up, three down). */
    public static function outcome(int $tier, int $position, int $teams): ?string
    {
        $count = PromotionRelegationService::MOVEMENT_COUNT;
        if ($position < 1 || $teams < 2 * $count + 1) {
            return null;
        }
        if ($position <= $count && $tier !== Competition::TIER_A) {
            return self::OUTCOME_PROMOTED;
        }
        if ($position > $teams - $count) {
            return $tier === Competition::TIER_C ? self::OUTCOME_REPLACED : self::OUTCOME_RELEGATED;
        }

        return null;
    }

    /**
     * When the next season starts: the next rollover run, once every league of the
     * country has finished. Null while other leagues are still playing.
     */
    public static function restartAt(Competition $competition, int $now): ?int
    {
        $unfinished = Fixture::find()
            ->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->where([
                'c.type' => Competition::TYPE_LEAGUE,
                'c.country_code' => $competition->country_code,
                'c.season' => (int) $competition->season,
            ])
            ->andWhere(['!=', 'f.status', Fixture::STATUS_FINISHED])
            ->exists();
        if ($unfinished) {
            return null;
        }
        $row = (new \yii\db\Query())
            ->select(['next_run_at', 'enabled'])
            ->from('{{%orchestrator_schedule}}')
            ->where(['job_name' => self::ROLLOVER_JOB])
            ->one();
        if (!is_array($row) || (int) $row['enabled'] !== 1 || (int) $row['next_run_at'] <= 0) {
            return null;
        }

        return max($now, (int) $row['next_run_at']);
    }

    /** "today at 05:00", "tomorrow at 05:00" or a date, in the manager's time zone. */
    public static function whenLabel(int $timestamp, ?int $now = null): string
    {
        $now ??= time();
        $formatter = Yii::$app->formatter;
        $day = $formatter->asDate($timestamp, 'php:Y-m-d');
        $time = $formatter->asTime($timestamp, 'php:H:i');
        if ($day === $formatter->asDate($now, 'php:Y-m-d')) {
            return Yii::t('app', 'today at {time}', ['time' => $time]);
        }
        if ($day === $formatter->asDate($now + 86400, 'php:Y-m-d')) {
            return Yii::t('app', 'tomorrow at {time}', ['time' => $time]);
        }

        return Yii::t('app', 'on {date} at {time}', ['date' => $formatter->asDate($timestamp, 'php:d/m'), 'time' => $time]);
    }
}
