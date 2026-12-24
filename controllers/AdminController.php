<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\AdminActivityFeedService;
use app\components\ContentModerationService;
use app\components\CountryContext;
use app\components\MatchdayRunner;
use app\components\OrchestratorHealthService;
use DateTimeImmutable;
use DateTimeZone;
use app\components\WorldSeeder;
use app\models\Competition;
use app\models\Fixture;
use app\models\ManagerMessage;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\ModerationEvent;
use app\components\SeasonHelper;
use app\components\LeagueCalendarRepairService;
use app\components\LeagueIntegrity;
use app\components\FixtureRecoveryService;
use app\components\StandingRebuildService;
use app\components\CupAdminFastForwardService;
use app\components\OrchestratorTaskBridge;
use app\models\CupTournament;
use app\models\Standing;
use app\models\Stadium;
use app\models\Team;
use app\models\User;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class AdminController extends Controller
{
    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class'   => VerbFilter::class,
                'actions' => [
                    'delete-user'          => ['post'],
                    'play-friendly'        => ['post'],
                    'play-matchday'        => ['post'],
                    'repair-league-calendar' => ['post'],
                    'recover-live-fixture'  => ['post'],
                    'rebuild-standing'      => ['post'],
                    'complete-cup'          => ['post'],
                    'run-rollover-now'      => ['post'],
                    'simulate-fixture'     => ['post'],
                    'seed-country'         => ['post'],
                    'delete-message'       => ['post'],
                    'orchestrator-save'    => ['post'],
                    'prizes-save'          => ['post'],
                ],
            ],
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                        'matchCallback' => function () {
                            /** @var User|null $user */
                            $user = Yii::$app->user->identity;
                            return $user !== null && $user->isAdmin();
                        },
                    ],
                ],
                'denyCallback' => function () {
                    if (Yii::$app->user->isGuest) {
                        return $this->redirect(['/site/login']);
                    }
                    throw new ForbiddenHttpException('Admin only.');
                },
            ],
        ];
    }

    /**
     * Admin dashboard: summary cards, drill-down via dedicated pages.
     */
    public function actionIndex(): string
    {
        return $this->render('index', [
            'stats' => $this->buildStats(),
        ]);
    }

    /**
     * SIP-0220: unified, read-only operational activity monitor.
     */
    public function actionActivity(): string
    {
        $filters = $this->activityFilters();
        $feed = (new AdminActivityFeedService())->fetch($filters);
        $teams = Team::find()
            ->select(['id', 'name'])
            ->orderBy(['name' => SORT_ASC])
            ->asArray()
            ->all();

        return $this->render('activity', [
            'feed' => $feed,
            'filters' => $filters,
            'teams' => $teams,
        ]);
    }

    public function actionActivityFeed(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        return $this->asJson((new AdminActivityFeedService())->fetch($this->activityFilters()));
    }

    /** @return array<string,mixed> */
    private function activityFilters(): array
    {
        $request = Yii::$app->request;
        return [
            'category' => (string) $request->get('category', ''),
            'severity' => (string) $request->get('severity', ''),
            'team_id' => (int) $request->get('team_id', 0),
            'search' => trim((string) $request->get('search', '')),
            'after' => (int) $request->get('after', 0),
            'before' => (int) $request->get('before', 0),
            'limit' => (int) $request->get('limit', 100),
        ];
    }

    /**
     * SIP-0170: detailed read-only platform statistics drill-down.
     */
    public function actionStats(): string
    {
        return $this->render('stats', [
            'stats' => $this->buildDeepStats(),
        ]);
    }

    /**
     * Manager list with delete action (drill-down from "Active managers" card).
     */
    public function actionUsers(): string
    {
        $managers = User::find()
            ->where(['role' => User::ROLE_MANAGER])
            ->orderBy(['created_at' => SORT_ASC])
            ->all();

        // Two queries for the whole list instead of two per manager (the view used to load each standing).
        $managerIds = array_map(static fn (User $u): int => (int) $u->id, $managers);
        $teamsByUser = $managerIds === [] ? [] : Team::find()
            ->where(['user_id' => $managerIds])
            ->indexBy('user_id')
            ->all();
        $teamIds = array_map(static fn (Team $t): int => (int) $t->id, array_values($teamsByUser));
        $leagueByTeam = [];
        if ($teamIds !== []) {
            foreach (Standing::find()->with('competition')->where(['team_id' => $teamIds])->orderBy(['id' => SORT_ASC])->all() as $standing) {
                $leagueByTeam[(int) $standing->team_id] ??= $standing->competition?->getLabel();
            }
        }

        return $this->render('users', [
            'managers'     => $managers,
            'teamsByUser'  => $teamsByUser,
            'leagueByTeam' => $leagueByTeam,
        ]);
    }

    /**
     * Live fixtures list (drill-down from "In progress" card).
     */
    public function actionLive(): string
    {
        $fixtures = Fixture::find()
            ->with(['homeTeam', 'awayTeam', 'competition'])
            ->where(['status' => Fixture::STATUS_PLAYING])
            ->orderBy(['match_date' => SORT_ASC])
            ->all();

        $fixtureIds = array_map(static fn (Fixture $fixture): int => (int) $fixture->id, $fixtures);
        $states = $fixtureIds === [] ? [] : MatchState::find()
            ->where(['fixture_id' => $fixtureIds])
            ->indexBy('fixture_id')
            ->all();
        $lastEvents = $fixtureIds === [] ? [] : MatchEvent::find()
            ->select(['fixture_id', 'last_event_at' => new \yii\db\Expression('MAX(created_at)')])
            ->where(['fixture_id' => $fixtureIds])
            ->groupBy('fixture_id')
            ->indexBy('fixture_id')
            ->asArray()
            ->all();

        return $this->render('live', [
            'fixtures' => $fixtures,
            'states' => $states,
            'lastEvents' => $lastEvents,
            'recoveryEnabled' => MatchdayRunner::enabled(),
        ]);
    }

    public function actionRecoverLiveFixture(): Response
    {
        if (!MatchdayRunner::enabled()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Match tools are disabled in production.'));
            return $this->redirect(['/admin/live']);
        }

        $fixtureId = (int) Yii::$app->request->post('fixture_id', 0);
        try {
            $result = FixtureRecoveryService::reconcileTerminal($fixtureId);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Fixture #{id} reconciled: {home}-{away}.', [
                'id' => $result['fixture_id'],
                'home' => $result['home_score'],
                'away' => $result['away_score'],
            ]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Fixture recovery failed: {error}', [
                'error' => $e->getMessage(),
            ]));
        }

        return $this->redirect(['/admin/live']);
    }

    public function actionStandingHealth(): string
    {
        $report = LeagueIntegrity::scan();
        $competitions = LeagueIntegrity::competitions();
        $rows = [];
        foreach ($competitions as $competition) {
            $finished = (int) Fixture::find()->where([
                'competition_id' => $competition->id,
                'season' => $competition->season,
                'status' => Fixture::STATUS_FINISHED,
            ])->count();
            $standingPlayed = (int) Standing::find()
                ->where(['competition_id' => $competition->id])
                ->sum('played');
            $expectedTeams = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(DISTINCT team_id) FROM ('
                . ' SELECT home_team_id AS team_id FROM {{%fixture}} WHERE competition_id = :competition_home AND season = :season_home'
                . ' UNION ALL'
                . ' SELECT away_team_id AS team_id FROM {{%fixture}} WHERE competition_id = :competition_away AND season = :season_away'
                . ') current_participants',
                [
                    ':competition_home' => (int) $competition->id,
                    ':season_home' => (int) $competition->season,
                    ':competition_away' => (int) $competition->id,
                    ':season_away' => (int) $competition->season,
                ]
            )->queryScalar();
            $standingTeams = (int) Standing::find()->where(['competition_id' => $competition->id])->count();
            $issues = $report['issues'][$competition->id] ?? [];
            $missingYouth = isset($issues['youth']) && !(new \app\components\YouthLeagueService())->findYouthCompetition($competition);
            $rows[] = [
                'competition' => $competition,
                'finished' => $finished,
                'standing_played' => $standingPlayed,
                'expected_played' => $finished * 2,
                'standing_teams' => $standingTeams,
                'expected_teams' => LeagueIntegrity::SIZE,
                'calendar_teams' => $expectedTeams,
                'missing_youth' => $missingYouth,
                'issues' => $issues,
                'repairable' => LeagueIntegrity::canRebuild($issues),
                'healthy' => !$issues && $standingPlayed === $finished * 2 && $standingTeams === $expectedTeams,
            ];
        }

        return $this->render('standing-health', [
            'missing' => $report['missing'],
            'alerts' => LeagueIntegrity::rosterAlerts(),
            'rows' => $rows,
            'recoveryEnabled' => MatchdayRunner::enabled(),
        ]);
    }

    public function actionRebuildStanding(): Response
    {
        if (!MatchdayRunner::enabled()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Match tools are disabled in production.'));
            return $this->redirect(['/admin/standing-health']);
        }

        try {
            $id = filter_var(Yii::$app->request->post('competition_id'), FILTER_VALIDATE_INT);
            if (!$id || !LeagueIntegrity::canRebuild(LeagueIntegrity::scan()['issues'][$id] ?? [])) {
                throw new \RuntimeException(Yii::t('app', 'Unsafe standings rebuild.'));
            }
            $result = StandingRebuildService::rebuildCurrentSeason($id);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Standing rebuilt for season {season}: {teams} teams, {matches} completed matches.', [
                'season' => $result['season'],
                'teams' => $result['teams'],
                'matches' => $result['matches'],
            ]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Standing rebuild failed: {error}', ['error' => $e->getMessage()]));
        }

        return $this->redirect(['/admin/standing-health']);
    }

    public function actionCupTools(): string
    {
        $cups = CupTournament::find()
            ->with('competition')
            ->orderBy(['season' => SORT_ASC, 'country_code' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $canFastForward = [];
        foreach ($cups as $cup) {
            $canFastForward[(int) $cup->id] = CupAdminFastForwardService::sourceLeaguesComplete($cup);
        }

        return $this->render('cup-tools', [
            'cups' => $cups,
            'canFastForward' => $canFastForward,
            'toolsEnabled' => MatchdayRunner::enabled(),
        ]);
    }

    public function actionCompleteCup(): Response
    {
        if (!MatchdayRunner::enabled()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Match tools are disabled in production.'));
            return $this->redirect(['/admin/cup-tools']);
        }
        try {
            $result = CupAdminFastForwardService::complete((int) Yii::$app->request->post('cup_id', 0));
            Yii::$app->session->setFlash('success', Yii::t('app', 'Cup completed: {rounds} rounds and {matches} matches resolved.', [
                'rounds' => $result['rounds'],
                'matches' => $result['matches'],
            ]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Cup fast-forward failed: {error}', ['error' => $e->getMessage()]));
        }
        return $this->redirect(['/admin/cup-tools']);
    }

    public function actionRunRolloverNow(): Response
    {
        if (!MatchdayRunner::enabled()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Match tools are disabled in production.'));
            return $this->redirect(['/admin/cup-tools']);
        }
        // Il rollover fa molte query in un'unica richiesta: senza igiene memoria i 128M del
        // container (col debug che accumula) si esauriscono.
        $result = \app\components\HeavyRequestGuard::run(static fn () => OrchestratorTaskBridge::autoRollover());
        $ok = (int) ($result['exit_code'] ?? 1) === 0;
        Yii::$app->session->setFlash($ok ? 'success' : 'error', $ok
            ? Yii::t('app', 'Season rollover completed. Check competition calendars.')
            : Yii::t('app', 'Season rollover failed. Check orchestrator logs.'));
        return $this->redirect(['/admin/competitions']);
    }

    /**
     * Country/tier/group standings drill-down (from "Leagues"/"Countries" cards).
     */
    /**
     * The world at a glance: one card per league, plus the countries still to open.
     *
     * The standings and the country/tier pickers used to live here too — they are the same
     * ones the managers read on /standing/index, so this screen kept a second copy of them
     * for no reason. What an admin needs is the shape of the world: how far each league has
     * got, whether it is well formed, and what is still missing.
     */
    public function actionCompetitions(): string
    {
        $catalog = CountryContext::catalog();
        $cards = $this->buildLeagueCards();

        $withLeagues = array_unique(array_column($cards, 'country'));
        $pending = [];
        foreach ($catalog as $code => $meta) {
            if (!in_array($code, $withLeagues, true)) {
                // Teams without a league would mean a half-seeded country: say so rather than
                // offer a button that would refuse the job.
                $pending[$code] = [
                    'label' => (string) $meta['label'],
                    'has_teams' => Team::find()->where(['country_code' => $code])->exists(),
                ];
            }
        }

        // Dettaglio per tipo (admin_test escluso: è una competizione di servizio senza valore).
        $typeCounts = Yii::$app->db->createCommand(
            "SELECT type, COUNT(*) AS n FROM {{%competition}} WHERE type <> 'admin_test' GROUP BY type ORDER BY n DESC"
        )->queryAll();

        return $this->render('competitions', [
            'integrity' => LeagueIntegrity::scan(),
            'leagueCards' => $cards,
            'countries'   => $catalog,
            'pending'     => $pending,
            'typeCounts'  => $typeCounts,
        ]);
    }

    public function actionSeedCountry(): Response
    {
        $country = CountryContext::normalize((string) Yii::$app->request->post('country', ''));

        $exists = Team::find()->where(['country_code' => $country])->exists();
        if ($exists) {
            Yii::$app->session->setFlash('error', Yii::t('app', '{country} is already initialized.', ['country' => $country]));
        } elseif (!$this->canSeedNewLeague()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'A new league can only be added between seasons, never while a championship is in progress. Wait for the current season to restart.'));
        } else {
            (new WorldSeeder())->run(null, $country);
            Yii::$app->session->setFlash('success', Yii::t('app', '{country} initialized: Serie A, B and C created.', ['country' => $country]));
        }

        return $this->redirect(['/admin/competitions', 'country' => $country, 'tier' => Competition::TIER_A]);
    }

    /**
     * A new league may be seeded only BETWEEN seasons — never mid-championship.
     *
     * A league is mid-season when it has both finished AND still-to-play fixtures. Seeding a
     * country during a live championship would start it at round 1 while the world is at, say,
     * round 10 — permanently behind, the very misalignment this rule prevents. IT (the
     * reference world) is never modified: adding is simply blocked until every league is
     * either unstarted or finished, i.e. at a season boundary, where a fresh league lines up
     * from the same first matchday.
     */
    private function canSeedNewLeague(): bool
    {
        $midSeason = Competition::find()
            ->alias('c')
            ->innerJoin(Fixture::tableName() . ' f', 'f.competition_id = c.id AND f.season = c.season')
            ->where(['c.type' => 'league'])
            ->groupBy('c.id')
            ->having(
                'SUM(f.status = :done) > 0 AND SUM(f.status = :todo) > 0',
                [':done' => Fixture::STATUS_FINISHED, ':todo' => Fixture::STATUS_SCHEDULED]
            )
            ->exists();

        return !$midSeason;
    }

    /**
     * One row per league: how far it has got, and whether it is well formed.
     *
     * This exists because a defect hid in plain sight for two months. The Italian world was
     * seeded with 29 rounds instead of 30 — every team a match short, home/away split 14/15 —
     * and nothing on any screen said so: the standings looked perfectly normal. A league is
     * healthy only if it holds every ordered pairing of a double round-robin,
     * `teams * (teams - 1)`, so the card computes that and shows when it does not add up.
     *
     * It also surfaces the alignment: leagues that share a cadence but sit on different
     * matchdays finish at different times, which is invisible one competition at a time.
     *
     * @return array<int,array<string,mixed>>
     */
    private function buildLeagueCards(): array
    {
        $rows = Yii::$app->db->createCommand("
            SELECT c.id, c.country_code, c.tier, c.name, c.season, c.group_number,
                   COUNT(f.id) AS fixtures,
                   SUM(f.status = 2) AS played,
                   SUM(f.status = 1) AS live,
                   SUM(f.status = 0) AS scheduled,
                   COUNT(DISTINCT DATE(FROM_UNIXTIME(f.match_date))) AS rounds,
                   COUNT(DISTINCT CASE WHEN f.status = 2 THEN DATE(FROM_UNIXTIME(f.match_date)) END) AS rounds_played,
                   MIN(CASE WHEN f.status <> 2 THEN f.match_date END) AS next_date,
                   MAX(f.match_date) AS last_date,
                   (SELECT COUNT(*) FROM {{%standing}} st WHERE st.competition_id = c.id) AS teams
            FROM {{%competition}} c
            LEFT JOIN {{%fixture}} f ON f.competition_id = c.id AND f.season = c.season
            WHERE c.type = 'league'
            GROUP BY c.id
            ORDER BY c.country_code, c.tier, c.group_number
        ")->queryAll();

        $cards = [];
        foreach ($rows as $r) {
            $teams = (int) $r['teams'];
            $fixtures = (int) $r['fixtures'];
            // A double round-robin owes every ordered pair exactly once.
            $expected = $teams > 1 ? $teams * ($teams - 1) : 0;
            $rounds = (int) $r['rounds'];
            $expectedRounds = $teams > 1 ? ($teams - 1) * 2 : 0;

            $cards[] = [
                'id'              => (int) $r['id'],
                'country'         => (string) $r['country_code'],
                'tier'            => (int) $r['tier'],
                'group'           => (int) $r['group_number'],
                'name'            => (string) $r['name'],
                'season'          => (int) $r['season'],
                'teams'           => $teams,
                'fixtures'        => $fixtures,
                'expected'        => $expected,
                'played'          => (int) $r['played'],
                'live'            => (int) $r['live'],
                'scheduled'       => (int) $r['scheduled'],
                'rounds'          => $rounds,
                'rounds_played'   => (int) $r['rounds_played'],
                'expected_rounds' => $expectedRounds,
                'next_date'       => $r['next_date'] !== null ? (int) $r['next_date'] : null,
                'last_date'       => $r['last_date'] !== null ? (int) $r['last_date'] : null,
                // Two different things, deliberately not merged. STRUCTURE is the tournament
                // itself: a double round-robin owes every ordered pairing, and IT was missing
                // eight — a whole round, with teams a match short and home/away 14/15. CALENDAR
                // is only how the rounds fall on dates: GB Serie C is structurally perfect but
                // once played a matchday split over two days. Flagging that in red would send
                // someone hunting a defect that is not there.
                'structural_ok'   => $expected > 0 && $fixtures === $expected,
                'calendar_ok'     => $expectedRounds > 0 && $rounds === $expectedRounds,
                'started'         => (int) $r['played'] > 0 || (int) $r['live'] > 0,
            ];
        }

        return $cards;
    }

    private function buildStats(): array
    {
        $db = Yii::$app->db;

        $serieC = Competition::find()
            ->select('id')
            ->where(['tier' => Competition::TIER_C])
            ->column();

        $freeSlotsC = $serieC
            ? (int) Team::find()
                ->innerJoin(Standing::tableName() . ' s', 's.team_id = ' . Team::tableName() . '.id')
                ->where([Team::tableName() . '.is_cpu' => 1, Team::tableName() . '.is_active' => 1, Team::tableName() . '.user_id' => null, 's.competition_id' => $serieC])
                ->count()
            : 0;

        return [
            'managers'              => (int) User::find()->where(['role' => User::ROLE_MANAGER])->count(),
            'free_slots'            => $freeSlotsC,
            // La tile è etichettata "Leagues": conta solo i campionati, non coppe/youth/amichevoli/admin_test.
            'competitions'          => (int) $db->createCommand("SELECT COUNT(*) FROM {{%competition}} WHERE type = 'league'")->queryScalar(),
            'playing'               => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status = 1')->queryScalar(),
            'scheduled'             => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status = 0')->queryScalar(),
            'finished'              => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status = 2')->queryScalar(),
            'season'                => (int) $db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar(),
            'total_players'         => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}}')->queryScalar(),
            'countries_total'       => count(CountryContext::catalog()),
            'countries_initialized' => (int) Team::find()->select('country_code')->distinct()->count('country_code'),
            'flagged_messages'      => (int) ManagerMessage::find()->where(['is_flagged' => 1])->count(),
            'moderation_pending'    => (int) ModerationEvent::find()->where(['status' => ModerationEvent::STATUS_PENDING])->count(),
        ];
    }

    /**
     * Builds read-only aggregate statistics for the admin stats drill-down page.
     *
     * @return array<string,mixed>
     */
    private function buildDeepStats(): array
    {
        $db = Yii::$app->db;
        $now = time();

        $fixtureCounts = $this->indexRows(
            $db->createCommand('SELECT status, COUNT(*) AS total FROM {{%fixture}} GROUP BY status')->queryAll(),
            'status',
            'total'
        );

        return [
            'users' => [
                'total' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}}')->queryScalar(),
                'admins' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE role = :role', [':role' => User::ROLE_ADMIN])->queryScalar(),
                'managers' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE role = :role', [':role' => User::ROLE_MANAGER])->queryScalar(),
                'active' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE status = :status', [':status' => User::STATUS_ACTIVE])->queryScalar(),
                'pending' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE status = :status', [':status' => User::STATUS_PENDING])->queryScalar(),
                'error' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE status = :status', [':status' => User::STATUS_ERROR])->queryScalar(),
                'retention_exempt' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE retention_exempt = 1 OR is_system = 1 OR role = :role', [':role' => User::ROLE_ADMIN])->queryScalar(),
                'scheduled_deletion' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE scheduled_deletion_at IS NOT NULL')->queryScalar(),
            ],
            'teams' => [
                'total' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%team}} WHERE is_active = 1')->queryScalar(),
                'manager_controlled' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%team}} WHERE is_active = 1 AND is_cpu = 0 AND user_id IS NOT NULL')->queryScalar(),
                'cpu' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%team}} WHERE is_active = 1 AND (is_cpu = 1 OR user_id IS NULL)')->queryScalar(),
                'countries_initialized' => (int) $db->createCommand('SELECT COUNT(DISTINCT country_code) FROM {{%team}} WHERE is_active = 1')->queryScalar(),
                'total_budget' => (int) $db->createCommand('SELECT COALESCE(SUM(budget), 0) FROM {{%team}} WHERE is_active = 1')->queryScalar(),
                'academy_budget' => (int) $db->createCommand('SELECT COALESCE(SUM(academy_budget), 0) FROM {{%team}} WHERE is_active = 1')->queryScalar(),
            ],
            'players' => [
                'total' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}}')->queryScalar(),
                'first_team' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}} WHERE is_youth = 0')->queryScalar(),
                'youth' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}} WHERE is_youth = 1')->queryScalar(),
                'free_agents' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}} WHERE team_id IS NULL')->queryScalar(),
                'injured' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}} WHERE injury_weeks > 0')->queryScalar(),
                'suspended' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%player}} WHERE suspended_matches > 0')->queryScalar(),
                'avg_age' => round((float) $db->createCommand('SELECT COALESCE(AVG(age), 0) FROM {{%player}}')->queryScalar(), 1),
                'avg_ovr' => round((float) $db->createCommand('SELECT COALESCE(AVG(general_skill), 0) FROM {{%player}}')->queryScalar(), 1),
                'avg_form' => round((float) $db->createCommand('SELECT COALESCE(AVG(form), 0) FROM {{%player}}')->queryScalar(), 1),
                'avg_freshness' => round((float) $db->createCommand('SELECT COALESCE(AVG(freshness), 0) FROM {{%player}}')->queryScalar(), 1),
                'avg_condition' => round((float) $db->createCommand('SELECT COALESCE(AVG(`condition`), 0) FROM {{%player}}')->queryScalar(), 1),
            ],
            'competitions' => [
                // admin_test è una competizione di servizio: esclusa dai conteggi.
                'total' => (int) $db->createCommand("SELECT COUNT(*) FROM {{%competition}} WHERE type <> 'admin_test'")->queryScalar(),
                'by_type' => $db->createCommand("SELECT type, COUNT(*) AS total FROM {{%competition}} WHERE type <> 'admin_test' GROUP BY type ORDER BY total DESC")->queryAll(),
                'by_tier' => $db->createCommand("SELECT tier, COUNT(*) AS total FROM {{%competition}} WHERE type <> 'admin_test' GROUP BY tier ORDER BY tier ASC")->queryAll(),
                'by_country' => $db->createCommand("SELECT country_code, COUNT(*) AS total FROM {{%competition}} WHERE type <> 'admin_test' GROUP BY country_code ORDER BY total DESC, country_code ASC")->queryAll(),
                'free_slots_by_tier' => $db->createCommand(
                    'SELECT c.tier, COUNT(*) AS total
                     FROM {{%team}} t
                     INNER JOIN {{%standing}} s ON s.team_id = t.id
                     INNER JOIN {{%competition}} c ON c.id = s.competition_id
                     WHERE t.is_active = 1 AND (t.is_cpu = 1 OR t.user_id IS NULL)
                     GROUP BY c.tier
                     ORDER BY c.tier ASC'
                )->queryAll(),
            ],
            'fixtures' => [
                'scheduled' => (int) ($fixtureCounts[(string) Fixture::STATUS_SCHEDULED] ?? 0),
                'playing' => (int) ($fixtureCounts[(string) Fixture::STATUS_PLAYING] ?? 0),
                'finished' => (int) ($fixtureCounts[(string) Fixture::STATUS_FINISHED] ?? 0),
                'overdue' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status = :status AND match_date <= :now', [':status' => Fixture::STATUS_SCHEDULED, ':now' => $now])->queryScalar(),
                'next_24h' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status = :status AND match_date > :now AND match_date <= :to', [':status' => Fixture::STATUS_SCHEDULED, ':now' => $now, ':to' => $now + 86400])->queryScalar(),
                'by_competition_type' => $db->createCommand(
                    'SELECT c.type, COUNT(*) AS total
                     FROM {{%fixture}} f
                     INNER JOIN {{%competition}} c ON c.id = f.competition_id
                     GROUP BY c.type
                     ORDER BY total DESC, c.type ASC'
                )->queryAll(),
                'recent' => Fixture::find()->with(['homeTeam', 'awayTeam', 'competition'])->orderBy(['match_date' => SORT_DESC])->limit(10)->all(),
            ],
            'queue' => $this->buildQueueStats(),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int|string,int>
     */
    private function indexRows(array $rows, string $keyColumn, string $valueColumn): array
    {
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row[$keyColumn]] = (int) $row[$valueColumn];
        }
        return $map;
    }

    /**
     * @return array{waiting:int,reserved:int,failed:int,available:bool}
     */
    private function buildQueueStats(): array
    {
        try {
            /** @var \yii\queue\redis\Queue $queue */
            $queue = Yii::$app->get('queue');
            /** @var \yii\redis\Connection $redis */
            $redis = Yii::$app->get('redis');
            $channel = $queue->channel;

            return [
                'waiting' => (int) $redis->llen("$channel.waiting"),
                'reserved' => (int) $redis->zcard("$channel.reserved"),
                'failed' => (int) $redis->llen("$channel.failed"),
                'available' => true,
            ];
        } catch (\Throwable) {
            return [
                'waiting' => 0,
                'reserved' => 0,
                'failed' => 0,
                'available' => false,
            ];
        }
    }

    /**
     * Deletes a manager. Their team (if any) is returned to CPU control.
     * POST only, CSRF protected.
     */
    public function actionDeleteUser(): Response
    {
        $id   = (int) Yii::$app->request->post('id', 0);
        $user = $id > 0 ? User::findOne($id) : null;

        if ($user === null) {
            throw new NotFoundHttpException("User #$id not found.");
        }

        if ($user->isAdmin()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Cannot delete an admin account.'));
            return $this->redirect(['/admin/users']);
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $team = Team::findOne(['user_id' => $id]);
            if ($team !== null) {
                $team->is_cpu  = 1;
                $team->user_id = null;
                if (!$team->save(false)) {
                    throw new \RuntimeException('Failed to release team: ' . json_encode($team->errors));
                }
            }

            $username = $user->username;
            $user->delete();

            $transaction->commit();

            Yii::$app->session->setFlash('success', Yii::t('app', 'Manager "{username}" deleted.', ['username' => $username]) .
                ($team ? ' ' . Yii::t('app', 'Team "{name}" has been returned to CPU control.', ['name' => $team->name]) : ''));
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::$app->session->setFlash('error', Yii::t('app', 'Error: {message}', ['message' => $e->getMessage()]));
        }

        return $this->redirect(['/admin/users']);
    }

    /**
     * SIP-0129: flagged direct messages (reported >= ManagerMessage::FLAG_THRESHOLD times).
     */
    public function actionMessages(): string
    {
        $messages = ManagerMessage::find()
            ->with(['fromUser', 'toUser'])
            ->where(['is_flagged' => 1])
            ->orderBy(['report_count' => SORT_DESC, 'created_at' => SORT_DESC])
            ->all();

        return $this->render('messages', [
            'messages' => $messages,
        ]);
    }

    /**
     * Delete a flagged direct message (drill-down from "Reported messages" card).
     */
    public function actionDeleteMessage(): Response
    {
        $id  = (int) Yii::$app->request->post('id', 0);
        $msg = $id > 0 ? ManagerMessage::findOne($id) : null;

        if ($msg === null) {
            throw new NotFoundHttpException("Message #$id not found.");
        }

        $msg->delete();
        Yii::$app->session->setFlash('success', Yii::t('app', 'Message deleted.'));

        return $this->redirect(['/admin/messages']);
    }

    /**
     * Queue jobs monitor: waiting, reserved, recent failed.
     */
    public function actionJobs(): string
    {
        /** @var \yii\queue\redis\Queue $queue */
        $queue   = Yii::$app->get('queue');
        /** @var \yii\redis\Connection $redis */
        $redis   = Yii::$app->get('redis');
        $channel = $queue->channel;

        $waitingIds   = $redis->lrange("$channel.waiting", 0, -1)   ?? [];
        $reservedIds  = $redis->zrange("$channel.reserved", 0, -1)  ?? [];
        $failedIds    = $redis->lrange("$channel.failed", 0, 49)     ?? [];

        $load = function (array $ids) use ($channel, $redis): array {
            $jobs = [];
            foreach ($ids as $id) {
                $info = $redis->hgetall("$channel.$id");
                if ($info) {
                    $jobs[] = array_merge(['id' => $id], $info);
                }
            }
            return $jobs;
        };

        $recentRuns = Yii::$app->db->createCommand('
            SELECT job_name, status, started_at, finished_at, error_text
            FROM {{%orchestrator_run}}
            WHERE started_at >= UNIX_TIMESTAMP() - 86400
            ORDER BY started_at DESC
            LIMIT 100
        ')->queryAll();

        return $this->render('jobs', [
            'waiting'     => $load($waitingIds),
            'reserved'    => $load($reservedIds),
            'failed'      => $load($failedIds),
            'channel'     => $channel,
            'recentRuns'  => $recentRuns,
        ]);
    }

    public function actionOrchestrator(): string
    {
        $db = Yii::$app->db;

        $schedules = $db->createCommand('
            SELECT id, job_name, enabled, schedule_type,
                   interval_seconds, run_weekday, run_hour, run_minute, timezone,
                   last_run_at, next_run_at, created_at
            FROM {{%orchestrator_schedule}}
            ORDER BY job_name
        ')->queryAll();

        $lastRuns = $db->createCommand('
            SELECT r.job_name, r.status, r.started_at, r.finished_at, r.error_text, r.metrics_json
            FROM {{%orchestrator_run}} r
            INNER JOIN (
                SELECT job_name, MAX(started_at) AS started_at
                FROM {{%orchestrator_run}}
                GROUP BY job_name
            ) x ON x.job_name = r.job_name AND x.started_at = r.started_at
            ORDER BY r.started_at DESC
        ')->queryAll();

        // Index last run per job_name.
        $lastRunByJob = [];
        foreach ($lastRuns as $run) {
            $jn = (string) $run['job_name'];
            if (!isset($lastRunByJob[$jn])) {
                $lastRunByJob[$jn] = $run;
            }
        }

        $health = OrchestratorHealthService::snapshot($schedules, $lastRunByJob);

        return $this->render('orchestrator', [
            'schedules'    => $schedules,
            'lastRunByJob' => $lastRunByJob,
            'health'       => $health,
        ]);
    }

    public function actionOrchestratorSave(): \yii\web\Response
    {
        $req = Yii::$app->request;
        $id  = (int) $req->post('id', 0);
        if ($id <= 0) {
            Yii::$app->session->addFlash('error', 'Invalid id.');
            return $this->redirect(['/admin/orchestrator']);
        }

        $type            = (string) $req->post('schedule_type', 'interval');
        $intervalSeconds = max(30, (int) $req->post('interval_seconds', 300));
        $runHour         = min(23, max(0, (int) $req->post('run_hour', 0)));
        $runMinute       = min(59, max(0, (int) $req->post('run_minute', 0)));
        $runWeekday      = min(7, max(1, (int) $req->post('run_weekday', 1)));
        $timezone        = trim((string) $req->post('timezone', 'Europe/Rome')) ?: 'Europe/Rome';
        // Missing field (older form): keep the current state.
        $enabledPost     = $req->post('enabled');
        $enabled         = $enabledPost === null ? null : ((string) $enabledPost === '1' ? 1 : 0);

        if (!in_array($type, ['interval', 'daily_at', 'weekly_at'], true)) {
            $type = 'interval';
        }

        // Recompute next_run_at in PHP mirroring the Go logic.
        $tz     = new DateTimeZone($timezone);
        $now    = new DateTimeImmutable('now', $tz);
        $nextRun = match ($type) {
            'daily_at'  => $this->nextDailyAt($now, $runHour, $runMinute, $tz),
            'weekly_at' => $this->nextWeeklyAt($now, $runWeekday, $runHour, $runMinute, $tz),
            default     => time() + max(30, $intervalSeconds),
        };

        Yii::$app->db->createCommand('
            UPDATE {{%orchestrator_schedule}}
            SET enabled          = COALESCE(:enabled, enabled),
                schedule_type    = :type,
                interval_seconds = :interval,
                run_hour         = :hour,
                run_minute       = :minute,
                run_weekday      = :weekday,
                timezone         = :tz,
                next_run_at      = :nr,
                updated_at       = UNIX_TIMESTAMP()
            WHERE id = :id
        ', [
            ':enabled'  => $enabled,
            ':type'     => $type,
            ':interval' => $intervalSeconds,
            ':hour'     => $type !== 'interval' ? $runHour   : null,
            ':minute'   => $type !== 'interval' ? $runMinute : null,
            ':weekday'  => $type === 'weekly_at' ? $runWeekday : null,
            ':tz'       => $timezone,
            ':nr'       => $nextRun,
            ':id'       => $id,
        ])->execute();

        Yii::$app->session->addFlash('success', 'Schedule updated.');
        return $this->redirect(['/admin/orchestrator']);
    }

    /** SIP-0224: admin page to edit league prize amounts. */
    public function actionPrizes(): string
    {
        return $this->render('prizes', [
            'model' => \app\models\LeaguePrizeSettingsForm::fromCurrentSettings(),
        ]);
    }

    /**
     * SIP-0224: persist prize changes and, if anything changed, announce it to every manager.
     */
    public function actionPrizesSave(): string|\yii\web\Response
    {
        $req = Yii::$app->request;
        $model = new \app\models\LeaguePrizeSettingsForm();
        if (!$model->load($req->post()) || !$model->validate()) {
            Yii::$app->response->statusCode = 422;
            return $this->render('prizes', ['model' => $model]);
        }

        $result = \app\components\LeaguePrizeService::updateSettings($model, (int) Yii::$app->user->id);
        if ($result['changed'] === 0) {
            Yii::$app->session->addFlash('info', Yii::t('app', 'No changes were made.'));
            return $this->redirect(['/admin/prizes']);
        }

        Yii::$app->session->addFlash('success', Yii::t('app', '{count} amount(s) updated. {managers} manager(s) notified.', [
            'count' => $result['changed'],
            'managers' => $result['notified'],
        ]));
        return $this->redirect(['/admin/prizes']);
    }

    private function nextDailyAt(DateTimeImmutable $now, int $hour, int $minute, DateTimeZone $tz): int
    {
        $target = $now->setTime($hour, $minute, 0);
        if ($target <= $now) {
            $target = $target->modify('+1 day');
        }
        return $target->getTimestamp();
    }

    private function nextWeeklyAt(DateTimeImmutable $now, int $isoWeekday, int $hour, int $minute, DateTimeZone $tz): int
    {
        $target     = $now->setTime($hour, $minute, 0);
        $currentDay = (int) $now->format('N');
        $diff       = ($isoWeekday - $currentDay + 7) % 7;
        if ($diff === 0 && $target <= $now) {
            $diff = 7;
        }
        if ($diff > 0) {
            $target = $target->modify("+{$diff} days");
        }
        return $target->getTimestamp();
    }

    /**
     * POST /admin/simulate-fixture — simulates an existing fixture instantly.
     */
    public function actionSimulateFixture(): Response
    {
        $fixtureId = (int) Yii::$app->request->post('fixture_id');
        $fixture   = Fixture::findOne($fixtureId);

        if (!$fixture) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Fixture #{id} not found.', ['id' => $fixtureId]));
            return $this->redirect(['/fixture/index']);
        }

        if ($fixture->status === Fixture::STATUS_FINISHED) {
            return $this->redirect(['/fixture/view', 'id' => $fixtureId]);
        }

        // Reset and let the Go live worker simulate it.
        MatchState::deleteAll(['fixture_id' => $fixtureId]);
        MatchEvent::deleteAll(['fixture_id' => $fixtureId]);

        $fixture->status     = Fixture::STATUS_PLAYING;
        $fixture->home_score = 0;
        $fixture->away_score = 0;
        $fixture->save(false);

        return $this->redirect(['/fixture/live', 'id' => $fixtureId]);
    }

    /**
     * SIP-0251: POST /admin/play-matchday — gioca N giornate di una lega (o di tutte) in modo
     * sincrono, in modalità 'simulate' (motore PHP) o 'zero' (0-0). Strumento dev/test.
     */
    public function actionPlayMatchday(): Response
    {
        if (!MatchdayRunner::enabled()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Match tools are disabled in production.'));
            return $this->redirect(['/admin/competitions']);
        }
        if (Fixture::find()->where(['status' => Fixture::STATUS_PLAYING])->exists()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'A match is in progress: try again in a moment.'));
            return $this->redirect(['/admin/competitions']);
        }

        $competitionId = (int) Yii::$app->request->post('competition_id', 0);
        $mode  = Yii::$app->request->post('mode') === 'zero' ? 'zero' : 'simulate';
        $count = max(1, min(60, (int) Yii::$app->request->post('count', 1)));

        // Simulare più partite in una sola richiesta è pesante: alziamo il limite per questo tool
        // dev/test (il servizio disattiva comunque il logging DB e libera memoria per partita).
        if ($mode === 'simulate') {
            \app\components\MemoryLimit::raiseTo('512M');
        }

        $result = MatchdayRunner::runMatchdays($competitionId, $mode, $count);

        Yii::$app->session->setFlash('success', Yii::t('app', 'Played {days} matchday(s), {m} match(es) in {mode} mode.', [
            'days'  => $result['days'],
            'm'     => $result['matches'],
            'mode'  => $mode,
        ]));
        return $this->redirect(['/admin/competitions']);
    }

    /** Repairs a structurally incomplete league before its current season starts. */
    public function actionRepairLeagueCalendar(): Response
    {
        $competitionId = (int) Yii::$app->request->post('competition_id', 0);
        try {
            $result = LeagueCalendarRepairService::repairUnstarted($competitionId);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Calendar repaired: {added} missing fixtures added ({total}/{expected}).', [
                'added' => $result['added'],
                'total' => $result['total'],
                'expected' => $result['expected'],
            ]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Calendar repair failed: {error}', [
                'error' => $e->getMessage(),
            ]));
        }

        return $this->redirect(['/admin/competitions']);
    }

    /**
     * GET /admin/friendly — form to create a quick friendly match.
     */
    public function actionFriendly(): string
    {
        // Load teams with their competition tier via standing join
        $teams = Team::find()->orderBy(['name' => SORT_ASC])->all();

        // Build a map team_id → competition label
        $teamLeague = [];
        foreach ($teams as $team) {
            $standing = \app\models\Standing::find()
                ->with('competition')
                ->where(['team_id' => $team->id])
                ->one();
            $teamLeague[$team->id] = $standing ? $standing->competition->getLabel() : '—';
        }

        return $this->render('friendly', ['teams' => $teams, 'teamLeague' => $teamLeague]);
    }

    /**
     * POST /admin/play-friendly — creates a friendly fixture and simulates it instantly.
     */
    public function actionPlayFriendly(): Response
    {
        $homeId = (int) Yii::$app->request->post('home_team_id');
        $awayId = (int) Yii::$app->request->post('away_team_id');

        if (!$homeId || !$awayId || $homeId === $awayId) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Select two different teams.'));
            return $this->redirect(['/admin/friendly']);
        }

        // Get or create the "Admin Test" competition
        $comp = Competition::findOne(['type' => 'admin_test']);
        if (!$comp) {
            $comp = new Competition();
            $comp->name         = 'Admin Test';
            $comp->type         = 'admin_test';
            $comp->season       = 1;
            $comp->tier         = Competition::TIER_C;
            $comp->group_number = 0;
            $comp->country_code = CountryContext::DEFAULT_COUNTRY;
            $comp->save(false);
        }

        // SIP-0138: find free slot for both teams
        $freeSlot = \app\components\FriendlyChallengeService::findFreeSlot($homeId, $awayId, time());
        if ($freeSlot === null) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'No friendly slot available for these teams.'));
            return $this->redirect(['/admin/friendly']);
        }

        $fixture = new Fixture();
        $fixture->competition_id = $comp->id;
        $fixture->home_team_id   = $homeId;
        $fixture->away_team_id   = $awayId;
        $fixture->match_date     = $freeSlot;
        $fixture->status         = $freeSlot <= time() ? Fixture::STATUS_PLAYING : Fixture::STATUS_SCHEDULED;
        $fixture->home_score     = 0;
        $fixture->away_score     = 0;
        $fixture->pre_match_notified = 1;

        if (!$fixture->save()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Match creation error: {errors}', ['errors' => json_encode($fixture->errors)]));
            return $this->redirect(['/admin/friendly']);
        }

        return $this->redirect(['/fixture/live', 'id' => $fixture->id]);
    }

    /**
     * SIP-0231: read-only roster of any club, reusing the same tables managers see
     * (team/view for the first team, academy/roster for youth) minus the action menus.
     * Admin-only (guarded by behaviors()). Reached from the "View roster" button on club/<id>.
     */
    public function actionTeamRoster(int $id): string
    {
        $team = Team::findOne($id);
        if ($team === null) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $players = \app\models\Player::find()
            ->where(['team_id' => $team->id, 'is_youth' => 0])
            ->orderBy(['position' => SORT_ASC, 'general_skill' => SORT_DESC])
            ->all();

        $youths = \app\models\Player::find()
            ->where(['team_id' => $team->id, 'is_youth' => 1])
            ->orderBy(['general_skill' => SORT_DESC])
            ->all();

        $season = SeasonHelper::currentLeagueSeason();

        // Season goals/assists (same query team/view relies on).
        $seasonStatsMap = [];
        $seasonStatsRows = Yii::$app->db->createCommand(
            'SELECT ps.player_id,
                    COALESCE(SUM(ps.goals), 0)   AS goals,
                    COALESCE(SUM(ps.assists), 0) AS assists
             FROM {{%player_stat}} ps
             JOIN {{%fixture}} f     ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE ps.team_id = :teamId AND c.type = "league" AND c.season = :season
             GROUP BY ps.player_id',
            [':teamId' => $team->id, ':season' => $season]
        )->queryAll();
        foreach ($seasonStatsRows as $row) {
            $seasonStatsMap[(int) $row['player_id']] = [
                'goals'   => (int) $row['goals'],
                'assists' => (int) $row['assists'],
            ];
        }

        // Previous-day skill snapshot for the up/down trend arrows.
        $skillPreviousMap = [];
        $playerIds = array_values(array_filter(
            array_map(static fn($p): int => (int) $p->id, $players),
            static fn(int $pid): bool => $pid > 0
        ));
        if (!empty($playerIds)) {
            $placeholders = [];
            $params = [':teamId' => (int) $team->id, ':teamIdPrev' => (int) $team->id];
            foreach ($playerIds as $idx => $pid) {
                $ph = ':playerId' . $idx;
                $placeholders[] = $ph;
                $params[$ph] = $pid;
            }
            $snapshotRows = Yii::$app->db->createCommand(
                'SELECT ts.player_id, ts.skill_po, ts.skill_df, ts.skill_cn, ts.skill_pa,
                        ts.skill_rg, ts.skill_cr, ts.skill_tc, ts.skill_tr,
                        ts.form, ts.freshness, ts.condition_val
                 FROM {{%training_snapshot}} ts
                 JOIN (
                    SELECT player_id, MAX(snapshot_date) AS snapshot_date
                    FROM {{%training_snapshot}}
                    WHERE team_id = :teamIdPrev AND snapshot_date < CURDATE()
                      AND player_id IN (' . implode(',', $placeholders) . ')
                    GROUP BY player_id
                 ) prev ON prev.player_id = ts.player_id AND prev.snapshot_date = ts.snapshot_date
                 WHERE ts.team_id = :teamId',
                $params
            )->queryAll();
            foreach ($snapshotRows as $row) {
                $skillPreviousMap[(int) $row['player_id']] = [
                    'skill_po' => (int) $row['skill_po'], 'skill_df' => (int) $row['skill_df'],
                    'skill_cn' => (int) $row['skill_cn'], 'skill_pa' => (int) $row['skill_pa'],
                    'skill_rg' => (int) $row['skill_rg'], 'skill_cr' => (int) $row['skill_cr'],
                    'skill_tc' => (int) $row['skill_tc'], 'skill_tr' => (int) $row['skill_tr'],
                    'form' => (int) $row['form'], 'freshness' => (int) $row['freshness'],
                    'condition_val' => (int) $row['condition_val'],
                ];
            }
        }

        return $this->render('team-roster', [
            'team'             => $team,
            'players'          => $players,
            'youths'           => $youths,
            'valuator'         => Yii::$app->get('playerValuator'),
            'seasonStatsMap'   => $seasonStatsMap,
            'season'           => $season,
            'skillPreviousMap' => $skillPreviousMap,
        ]);
    }

    /**
     * SIP-0207 Phase 1b: moderation queue. Lists deduplicated blocked attempts pending
     * review, plus a tail of recently resolved ones. Admin-only (guarded by behaviors()).
     */
    public function actionModeration(): string
    {
        $pending = ModerationEvent::find()
            ->where(['status' => ModerationEvent::STATUS_PENDING])
            ->with(['user', 'team'])
            ->orderBy(['updated_at' => SORT_DESC])
            ->limit(200)
            ->all();

        $recent = ModerationEvent::find()
            ->where(['!=', 'status', ModerationEvent::STATUS_PENDING])
            ->with(['user', 'team'])
            ->orderBy(['resolved_at' => SORT_DESC])
            ->limit(50)
            ->all();

        return $this->render('moderation', [
            'pending' => $pending,
            'recent'  => $recent,
        ]);
    }

    /**
     * SIP-0207 Phase 1b: resolve one moderation event.
     * op ∈ {confirm, dismiss, ban, force_rename}.
     */
    public function actionModerationResolve(): Response
    {
        $this->request->isPost or throw new BadRequestHttpException();

        $event = ModerationEvent::findOne((int) $this->request->post('id'));
        if ($event === null) {
            throw new NotFoundHttpException(Yii::t('app', 'Moderation event not found.'));
        }

        $op = (string) $this->request->post('op');
        $adminId = (int) Yii::$app->user->id;
        $now = time();

        switch ($op) {
            case 'confirm':
                $this->resolveModerationEvent($event, ModerationEvent::STATUS_CONFIRMED, $adminId, $now);
                $flash = Yii::t('app', 'Report confirmed.');
                break;

            case 'dismiss':
                $this->resolveModerationEvent($event, ModerationEvent::STATUS_DISMISSED, $adminId, $now);
                $flash = Yii::t('app', 'Report dismissed (false positive).');
                break;

            case 'ban':
                if ($event->user_id !== null) {
                    $user = User::findOne((int) $event->user_id);
                    if ($user !== null && $user->role !== User::ROLE_ADMIN) {
                        $user->status = User::STATUS_BANNED;
                        $user->save(false, ['status', 'updated_at']);
                    }
                }
                $this->resolveModerationEvent($event, ModerationEvent::STATUS_CONFIRMED, $adminId, $now);
                $flash = Yii::t('app', 'User suspended.');
                break;

            case 'force_rename':
                $this->forceModerationRename($event);
                $this->resolveModerationEvent($event, ModerationEvent::STATUS_CONFIRMED, $adminId, $now);
                $flash = Yii::t('app', 'Name reset; the user must choose a new one.');
                break;

            default:
                throw new BadRequestHttpException(Yii::t('app', 'Unknown action.'));
        }

        Yii::$app->session->setFlash('success', $flash);

        return $this->redirect(['/admin/moderation']);
    }

    private function resolveModerationEvent(ModerationEvent $event, string $status, int $adminId, int $now): void
    {
        $event->status = $status;
        $event->resolved_by = $adminId;
        $event->resolved_at = $now;
        $event->save(false, ['status', 'resolved_by', 'resolved_at', 'updated_at']);
    }

    /** Reset the offending team/stadium name to a neutral placeholder. */
    private function forceModerationRename(ModerationEvent $event): void
    {
        $teamId = (int) $event->team_id;
        if ($teamId <= 0) {
            return;
        }

        if ($event->field === ContentModerationService::FIELD_STADIUM_NAME) {
            $stadium = Stadium::findOne(['team_id' => $teamId]);
            if ($stadium !== null) {
                $stadium->name = 'Stadium #' . $teamId;
                $stadium->save(false, ['name', 'updated_at']);
            }

            return;
        }

        $team = Team::findOne($teamId);
        if ($team !== null) {
            $team->name = 'Club #' . $teamId;
            $team->save(false, ['name', 'updated_at']);
        }
    }
}
