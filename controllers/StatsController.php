<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\SeasonHelper;
use app\components\TeamComparisonStatsService;
use app\models\Competition;
use app\models\Standing;
use app\models\StandingArchive;
use app\models\Team;
use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;

class StatsController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
        ];
    }

    public function actionScorers(): string|Response
    {
        return $this->renderRanking('scorers');
    }

    public function actionAssists(): string|Response
    {
        return $this->renderRanking('assists');
    }

    public function actionKeepers(): string|Response
    {
        [$season, $tier, $allSeasons, $country] = $this->resolveFilters();
        $tierOptions = Competition::TIER_NAMES;

        $params = [':season' => $season];
        $extraSql = '';
        if ($tier !== null) {
            $extraSql .= ' AND c.tier = :tier ';
            $params[':tier'] = $tier;
        }
        if ($country !== 'ALL') {
            $extraSql .= ' AND c.country_code = :cc ';
            $params[':cc'] = $country;
        }

        $rows = Yii::$app->db->createCommand(
            'SELECT
                p.id AS player_id,
                p.name AS player_name,
                t.name AS team_name,
                SUM(ps.minutes_played) AS minutes_played,
                COUNT(ps.id) AS matches,
                SUM(
                    CASE
                      WHEN t.id = f.home_team_id THEN f.away_score
                      WHEN t.id = f.away_team_id THEN f.home_score
                      ELSE 0
                    END
                ) AS goals_conceded,
                SUM(ps.saves) AS saves,
                SUM(ps.clean_sheet) AS clean_sheets
             FROM {{%player_stat}} ps
             JOIN {{%player}} p ON p.id = ps.player_id
             JOIN {{%team}} t ON t.id = ps.team_id
             JOIN {{%fixture}} f ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE c.type = "league"
               AND f.season = :season
               AND p.position = "GK"
               ' . $extraSql . '
             GROUP BY p.id, p.name, t.name
             HAVING minutes_played > 0
             ORDER BY clean_sheets DESC, saves DESC, goals_conceded ASC, minutes_played DESC'
            ,
            $params
        )->queryAll();

        if (count($rows) > 20) {
            $cutoff = (int) ($rows[19]['clean_sheets'] ?? 0);
            $rows = array_values(array_filter($rows, fn($r) => (int)$r['clean_sheets'] >= $cutoff));
        }

        return $this->render('keepers', [
            'rows' => $rows,
            'season' => $season,
            'tier' => $tier,
            'tierOptions' => $tierOptions,
            'allSeasons' => $allSeasons,
            'country' => $country,
        ]);
    }

    public function actionTeams(): string|Response
    {
        [$season, $tier, $allSeasons, $country] = $this->resolveFilters();
        $tierOptions = Competition::TIER_NAMES;

        // SIP-0250: le classifiche vive (tabella standing) contengono solo la stagione corrente
        // (resettata a ogni rollover). Per le stagioni passate si legge lo storico archiviato.
        $isPastSeason = $season < SeasonHelper::currentLeagueSeason();
        if ($isPastSeason) {
            $query = StandingArchive::find()
                ->alias('s')
                ->joinWith(['competition c', 'team t'])
                ->where(['s.season' => $season])
                ->andWhere(['c.type' => 'league']);
        } else {
            $query = Standing::find()
                ->alias('s')
                ->joinWith(['competition c', 'team t'])
                ->where(['c.season' => $season])
                ->andWhere(['c.type' => 'league']);
        }

        if ($tier !== null) {
            $query->andWhere(['c.tier' => $tier]);
        }
        if ($country !== 'ALL') {
            $query->andWhere(['c.country_code' => $country]);
        }

        $rows = $isPastSeason
            ? $query->orderBy(['s.final_position' => SORT_ASC])->all()
            : $query->orderBy([
                's.points' => SORT_DESC,
                's.goals_for' => SORT_DESC,
                's.goals_against' => SORT_ASC,
            ])->all();
        // Highlight my team
        $myTeam = $this->currentTeam();
        // Standing counters are incomplete in Go and absent in archives; derive without mutating either.
        $competitionIds = array_values(array_unique(array_map(static fn($row): int => (int) $row->competition_id, $rows)));
        $fixtures = \app\models\Fixture::find()->where(['competition_id' => $competitionIds, 'season' => $season,
            'status' => \app\models\Fixture::STATUS_FINISHED])->all();
        $teamStatistics = \app\components\StandingRebuildService::summarizeFixtures($fixtures);

        return $this->render('teams', [
            'rows' => $rows,
            'season' => $season,
            'tier' => $tier,
            'tierOptions' => $tierOptions,
            'allSeasons' => $allSeasons,
            'country' => $country,
            'myTeamId' => $myTeam?->id,
            'teamStatistics' => $teamStatistics,
        ]);
    }

    /**
     * SIP-0287 slice 1: "Risultati" and "Conclusioni" team-vs-team comparison.
     */
    public function actionCompare(): string|Response
    {
        [$season, $tier, $allSeasons, $country] = $this->resolveFilters();
        $tierOptions = Competition::TIER_NAMES;

        $window = (string) Yii::$app->request->get('window', TeamComparisonStatsService::WINDOW_LAST_10);
        if (!in_array($window, TeamComparisonStatsService::WINDOWS, true)) {
            $window = TeamComparisonStatsService::WINDOW_LAST_10;
        }
        $venue = (string) Yii::$app->request->get('venue', TeamComparisonStatsService::VENUE_BOTH);
        if (!in_array($venue, TeamComparisonStatsService::VENUES, true)) {
            $venue = TeamComparisonStatsService::VENUE_BOTH;
        }

        $myTeam = $this->currentTeam();
        $teamAId = (int) Yii::$app->request->get('team_a', $myTeam?->id ?? 0);
        $teamA = $teamAId > 0 ? Team::findOne($teamAId) : null;
        if ($teamA === null) {
            $teamA = $myTeam;
        }

        $teamBId = (int) Yii::$app->request->get('team_b', 0);
        $teamB = $teamBId > 0 ? Team::findOne($teamBId) : null;

        // Allowlisted candidate list: teams in the same league/tier/country/season as team A.
        $teamOptions = [];
        if ($teamA !== null) {
            $competitionIds = Competition::find()
                ->select('id')
                ->where(['type' => Competition::TYPE_LEAGUE, 'season' => $season])
                ->andFilterWhere(['tier' => $tier])
                ->andFilterWhere(['country_code' => $country !== 'ALL' ? $country : null])
                ->column();
            if ($competitionIds !== []) {
                $teamOptions = Team::find()
                    ->alias('t')
                    ->innerJoin(
                        ['s' => \app\models\Standing::tableName()],
                        's.team_id = t.id AND s.competition_id IN (' . implode(',', array_map('intval', $competitionIds)) . ')'
                    )
                    ->select(['t.id', 't.name'])
                    ->distinct()
                    ->orderBy(['t.name' => SORT_ASC])
                    ->asArray()
                    ->all();
            }
        }

        $comparisonA = $teamA !== null
            ? TeamComparisonStatsService::build((int) $teamA->id, $season, $window, $venue)
            : null;
        $comparisonB = $teamB !== null
            ? TeamComparisonStatsService::build((int) $teamB->id, $season, $window, $venue)
            : null;

        return $this->render('compare', [
            'season' => $season,
            'tier' => $tier,
            'tierOptions' => $tierOptions,
            'allSeasons' => $allSeasons,
            'country' => $country,
            'window' => $window,
            'venue' => $venue,
            'teamA' => $teamA,
            'teamB' => $teamB,
            'teamOptions' => $teamOptions,
            'comparisonA' => $comparisonA,
            'comparisonB' => $comparisonB,
        ]);
    }

    private function renderRanking(string $mode): string
    {
        [$season, $tier, $allSeasons, $country] = $this->resolveFilters();
        $tierOptions = Competition::TIER_NAMES;
        $sortField = $mode === 'assists' ? 'assists' : 'goals';

        $params = [':season' => $season];
        $extraSql = '';
        if ($tier !== null) {
            $extraSql .= ' AND c.tier = :tier ';
            $params[':tier'] = $tier;
        }
        if ($country !== 'ALL') {
            $extraSql .= ' AND c.country_code = :cc ';
            $params[':cc'] = $country;
        }

        $rows = Yii::$app->db->createCommand(
            'SELECT
                p.id AS player_id,
                p.name AS player_name,
                p.position AS position,
                t.name AS team_name,
                SUM(ps.goals) AS goals,
                SUM(ps.assists) AS assists,
                SUM(ps.yellow_cards) AS yellow_cards,
                SUM(ps.red_cards) AS red_cards,
                COUNT(ps.id) AS matches
             FROM {{%player_stat}} ps
             JOIN {{%player}} p ON p.id = ps.player_id
             JOIN {{%team}} t ON t.id = ps.team_id
             JOIN {{%fixture}} f ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE c.type = "league"
               AND f.season = :season
               ' . $extraSql . '
             GROUP BY p.id, p.name, p.position, t.name
             HAVING ' . $sortField . ' > 0
             ORDER BY ' . $sortField . ' DESC, goals DESC, assists DESC, matches ASC'
            ,
            $params
        )->queryAll();

        if (count($rows) > 20) {
            $cutoff = (int) ($rows[19][$sortField] ?? 0);
            $rows = array_values(array_filter($rows, fn($r) => (int)$r[$sortField] >= $cutoff));
        }

        return $this->render($mode === 'assists' ? 'assists' : 'scorers', [
            'rows' => $rows,
            'season' => $season,
            'tier' => $tier,
            'tierOptions' => $tierOptions,
            'allSeasons' => $allSeasons,
            'country' => $country,
        ]);
    }

    /**
     * SIP-0118: return the competition tier of the logged-in manager's team
     * for the given season/country, or null if not determinable.
     */
    private function resolveManagerTier(int $season, string $country): ?int
    {
        if (Yii::$app->user->isGuest) {
            return null;
        }
        $teamId = Yii::$app->db->createCommand(
            'SELECT id FROM {{%team}} WHERE user_id = :u LIMIT 1',
            [':u' => (int) Yii::$app->user->id]
        )->queryScalar();
        if (!$teamId) {
            return null;
        }
        $sql = 'SELECT c.tier FROM {{%competition}} c
                JOIN {{%standing}} s ON s.competition_id = c.id
                WHERE s.team_id = :t AND c.season = :s AND c.type = "league"';
        $params = [':t' => (int) $teamId, ':s' => $season];
        if ($country !== 'ALL') {
            $sql .= ' AND c.country_code = :cc';
            $params[':cc'] = $country;
        }
        $sql .= ' LIMIT 1';
        $tier = Yii::$app->db->createCommand($sql, $params)->queryScalar();
        return ($tier !== false && $tier !== null) ? (int) $tier : null;
    }

    /**
     * Returns the country_code filter to apply to stats queries.
     * Defaults to the logged-in user's country; 'ALL' shows every country.
     */
    private function resolveCountry(): string
    {
        $req = Yii::$app->request->get('country', '');
        if ($req === 'ALL') {
            return 'ALL';
        }
        if ($req !== '' && \app\components\CountryContext::normalize($req) === $req) {
            return $req;
        }
        if (!Yii::$app->user->isGuest) {
            /** @var \app\models\User $identity */
            $identity = Yii::$app->user->identity;
            return \app\components\CountryContext::normalize((string) ($identity->country_code ?? 'IT'));
        }
        return 'ALL';
    }

    /**
     * @return array{0:int,1:int|null,2:int[],3:string}
     */
    private function resolveFilters(): array
    {
        $country = $this->resolveCountry();

        // SIP-0250: le stagioni disponibili derivano da fixture.season (la competizione riusa lo
        // stesso id tra stagioni, quindi competition.season indica solo quella corrente). Così il
        // selettore mostra anche le stagioni passate con dati reali.
        $query = \app\models\Fixture::find()
            ->alias('f')
            ->select('f.season')
            ->innerJoinWith('competition c', false)
            ->where(['c.type' => 'league'])
            ->andWhere(['not', ['f.season' => null]])
            ->distinct()
            ->orderBy(['f.season' => SORT_DESC]);
        if ($country !== 'ALL') {
            $query->andWhere(['c.country_code' => $country]);
        }
        $allSeasons = $query->column();

        $latestSeason = !empty($allSeasons) ? (int) $allSeasons[0] : 1;
        $season = (int) Yii::$app->request->get('season', $latestSeason);
        if (!in_array($season, array_map('intval', $allSeasons), true)) {
            $season = $latestSeason;
        }

        // SIP-0118: null = tier not in URL (default to manager's division)
        //           ''   = tier explicitly set to empty (user chose "All divisions")
        $tierRaw = Yii::$app->request->get('tier', null);
        if ($tierRaw === null) {
            $tier = $this->resolveManagerTier($season, $country);
        } elseif ($tierRaw === '') {
            $tier = null;
        } else {
            $tier = (int) $tierRaw;
            if (!array_key_exists($tier, Competition::TIER_NAMES)) {
                $tier = null;
            }
        }

        return [$season, $tier, array_map('intval', $allSeasons), $country];
    }
}
