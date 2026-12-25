<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use app\components\FixtureLiveDataService;
use app\components\FixtureMatchdayService;
use app\components\FixtureViewHelper;
use app\components\FormationStrengthHelper;
use app\components\OpponentAnalysisService;
use app\components\PostMatchAnalysisService;
use app\jobs\OpponentAnalysisJob;
use app\jobs\PostMatchAnalysisJob;
use app\models\Fixture;
use app\models\FixtureOpponentAnalysis;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Team;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class FixtureController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['matchday-scores' => ['GET']]],
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'actions' => ['index', 'matchday-scores', 'view', 'live', 'get-events', 'get-event-updates', 'replay', 'get-scorers', 'formations', 'opponent-analysis', 'request-opponent-analysis', 'post-match-analysis', 'request-post-match-analysis'],
                        'roles' => ['@'],
                    ],
                ],
            ],
        ];
    }

    public function beforeAction($action): bool
    {
        if ($action->id === 'matchday-scores') {
            Yii::$app->response->format = Response::FORMAT_JSON;
            Yii::$app->response->headers->set('Cache-Control', 'no-store');
        }
        return parent::beforeAction($action);
    }

    /**
     * List of all fixtures (schedule).
     */
    public function actionIndex(): string
    {
        [$query, $type, $myTeam, $selectedSeason, $availableSeasons] = $this->calendarScope();
        $rawRound = Yii::$app->request->get('round', 0);
        if ((!is_int($rawRound) && !is_string($rawRound)) || !preg_match('/^-?\d{1,9}$/D', (string) $rawRound)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid matchday.'));
        }
        $round = (int) $rawRound;

        // Group by timestamp in SQL, then by local day in PHP to preserve timezone/DST behavior.
        $dates = (clone $query)->select([
            'match_date' => 'fixture.match_date',
            'unfinished' => new \yii\db\Expression('MAX(CASE WHEN fixture.status = :finished THEN 0 ELSE 1 END)', [':finished' => Fixture::STATUS_FINISHED]),
        ])->groupBy('fixture.match_date')->orderBy(['fixture.match_date' => SORT_ASC])->asArray();
        $days = [];
        foreach ($dates->each(500) as $row) {
            $day = date('Y-m-d', (int) $row['match_date']);
            $days[$day] = ($days[$day] ?? false) || (bool) $row['unfinished'];
        }
        $roundKeys = array_keys($days);
        if ($round <= 0 || $round > count($roundKeys)) {
            $round = count($roundKeys);
            foreach ($roundKeys as $i => $key) {
                if ($days[$key]) {
                    $round = $i + 1;
                    break;
                }
            }
        }
        $currentKey = $roundKeys[$round - 1] ?? null;
        $currentFixtures = [];
        if ($currentKey !== null) {
            $start = new \DateTimeImmutable($currentKey);
            $currentFixtures = $query->andWhere(['>=', 'fixture.match_date', $start->getTimestamp()])
                ->andWhere(['<', 'fixture.match_date', $start->modify('+1 day')->getTimestamp()])
                ->with(['homeTeam', 'awayTeam'])->all();
        }
        return $this->render('index', [
            'fixtures' => $currentFixtures,
            'round' => $round, 'totalRounds' => count($roundKeys), 'type' => $type,
            'myTeamId' => $myTeam?->id, 'selectedSeason' => $selectedSeason,
            'availableSeasons' => $availableSeasons, 'matchday' => $currentKey,
            'scoreSnapshot' => FixtureMatchdayService::snapshot(array_map(static fn($f) => (int) $f->id, $currentFixtures)),
        ]);
    }

    public function actionMatchdayScores(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $day = Yii::$app->request->get('day');
        if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid matchday.'));
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if (!$date || $date->format('Y-m-d') !== $day) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid matchday.'));
        }
        [$query] = $this->calendarScope();
        $ids = $query->select('fixture.id')->andWhere(['>=', 'fixture.match_date', $date->getTimestamp()])
            ->andWhere(['<', 'fixture.match_date', $date->modify('+1 day')->getTimestamp()])->column();
        return FixtureMatchdayService::snapshot(array_map('intval', $ids));
    }

    /** Shared record-level scope: polling cannot select another manager's competition. */
    private function calendarScope(): array
    {
        /** @var \app\models\User|null $identity */
        $identity = Yii::$app->user->identity;
        if (!$identity) {
            throw new ForbiddenHttpException(Yii::t('app', 'Authentication required.'));
        }
        $isAdmin = $identity->isAdmin();

        // Find user's competition to filter fixtures
        $myTeam = $isAdmin ? null : $this->currentTeam();
        if (!$isAdmin && !$myTeam) {
            throw new ForbiddenHttpException(Yii::t('app', 'A team is required.'));
        }
        $myStanding = $myTeam
            ? \app\models\Standing::find()
                ->alias('s')
                ->innerJoin(\app\models\Competition::tableName() . ' c', 'c.id = s.competition_id')
                ->where(['s.team_id' => $myTeam->id, 'c.type' => 'league'])
                ->one()
            : null;
        $myCompetitionId = $myStanding?->competition_id;

        $type   = Yii::$app->request->get('type', 'league'); // legacy friendly route remains available from Friendly page
        if (!in_array($type, ['league', 'friendly'], true)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid competition type.'));
        }
        $rawSeason = Yii::$app->request->get('season', 0);
        if ((!is_int($rawSeason) && !is_string($rawSeason)) || !preg_match('/^\d{1,6}$/D', (string) $rawSeason)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid season.'));
        }
        $requestedSeason = (int) $rawSeason;
        $selectedSeason = null;
        $availableSeasons = [];

        // Base query — exclude friendly unless explicitly requested
        $query = Fixture::find()
            ->joinWith('competition', false)
            ->orderBy(['match_date' => SORT_ASC]);

        if ($type === 'friendly') {
            $query->andWhere(['competition.type' => 'friendly']);
            // SIP-0238: friendlies listed most-recent first.
            $query->orderBy(['match_date' => SORT_DESC]);
            if ($myTeam) {
                $query->andWhere(['or', ['fixture.home_team_id' => $myTeam->id], ['fixture.away_team_id' => $myTeam->id]]);
            }
        } else {
            $query->andWhere(['competition.type' => 'league']);
            if (!$isAdmin && !$myCompetitionId) {
                $query->andWhere('0=1');
            }
            if ($myCompetitionId) {
                $query->andWhere(['fixture.competition_id' => $myCompetitionId]);
                // SIP-0250: mostra solo la stagione corrente. Il rollover riusa il competition_id
                // e conserva le fixture finite delle stagioni precedenti come storico; senza
                // questo filtro il calendario le fonde (es. "Giornata 31 / 60").
                $currentSeason = (int) ($myStanding->competition->season ?? 0);
                if ($currentSeason > 0) {
                    $availableSeasons = array_map('intval', Fixture::find()
                        ->select('season')
                        ->where(['competition_id' => $myCompetitionId])
                        ->andWhere(['not', ['season' => null]])
                        ->distinct()
                        ->column());
                    $availableSeasons[] = $currentSeason;
                    $availableSeasons = array_values(array_unique($availableSeasons));
                    rsort($availableSeasons, SORT_NUMERIC);
                    $selectedSeason = in_array($requestedSeason, $availableSeasons, true)
                        ? $requestedSeason
                        : $currentSeason;
                    $query->andWhere(['fixture.season' => $selectedSeason]);
                }
            }
        }

        return [$query, $type, $myTeam, $selectedSeason, $availableSeasons];
    }

    /**
     * Match report / details (post-match or scheduled).
     */
    public function actionView(int $id): string|\yii\web\Response
    {
        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }

        // Auto-redirect to live view when match is in progress or inside the pre-match live window.
        if (FixtureViewHelper::shouldOpenLive($fixture) && !Yii::$app->user->isGuest) {
            return $this->redirect(['live', 'id' => $id]);
        }

        $state = MatchState::findOne(['fixture_id' => $id]);
        $events = MatchEvent::find()
            ->with('player')
            ->where(['fixture_id' => $id])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $homeId  = $fixture->home_team_id;
        $awayId  = $fixture->away_team_id;
        $rivalry = \app\models\ClubRivalry::findBetween((int) $homeId, (int) $awayId);

        return $this->render('view', [
            'fixture' => $fixture,
            'state'   => $state,
            'events'  => $events,
            'rivalry' => $rivalry,
        ]);
    }

    public function actionOpponentAnalysis(int $id): string|\yii\web\Response
    {
        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }

        // We scout the OPPONENT of our own match: our side decides which one, and the
        // request never gets to pick.
        [$team, $ownSide] = $this->requireOwnFixture($fixture);
        $side = $ownSide === 'home' ? 'away' : 'home';

        $request = OpponentAnalysisService::findRequest((int) $fixture->id, $side);
        $analysis = OpponentAnalysisService::build($fixture, $side, false, $team, $this->currentUserLanguage());
        $aiData = null;
        if ($request && !empty($request->ai_payload)) {
            $decoded = json_decode((string) $request->ai_payload, true);
            if (is_array($decoded)) {
                $aiData = $decoded;
            }
        }

        $opponentTeamId = $side === 'away'
            ? (int) $fixture->away_team_id
            : (int) $fixture->home_team_id;

        $userTeam = $team;
        $userActiveFormation = \app\models\Formation::activeForTeam((int) $userTeam->id);

        // SIP-0209 #13: standings rows for ONLY the two teams of this fixture,
        // in standings order, with position/points/GD and last-5 form.
        $standingsWindow = [];
        $competitionId = (int) $fixture->competition_id;
        if ($competitionId > 0) {
            $fixtureTeamIds = [(int) $fixture->home_team_id, (int) $fixture->away_team_id];
            $standingsWindow = array_values(array_filter(
                \app\components\StandingsHelper::rankedWithForm($competitionId),
                static fn(array $r): bool => in_array((int) $r['team_id'], $fixtureTeamIds, true)
            ));
        }

        return $this->render('opponent-analysis', [
            'fixture'             => $fixture,
            'side'                => $side,
            'request'             => $request,
            'analysis'            => $analysis,
            'aiData'              => $aiData,
            'opponentSlots'       => FixtureViewHelper::loadFormationSlots($opponentTeamId, null),
            'userFormationId'     => $userActiveFormation ? (int) $userActiveFormation->id : 0,
            'standingsWindow'     => $standingsWindow,
        ]);
    }

    public function actionRequestOpponentAnalysis(int $id): \yii\web\Response
    {
        if (!Yii::$app->request->isPost) {
            throw new NotFoundHttpException(Yii::t('app', 'Method not allowed.'));
        }

        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }

        [$team, $ownSide] = $this->requireOwnFixture($fixture);
        $side = $ownSide === 'home' ? 'away' : 'home';

        if (!OpponentAnalysisService::isRequestWindowOpen($fixture)) {
            Yii::$app->session->setFlash(
                'info',
                Yii::t('app', 'Opponent analysis can only be requested before kickoff.')
            );
            return $this->redirect(['opponent-analysis', 'id' => $fixture->id]);
        }

        $analysis = OpponentAnalysisService::build($fixture, $side, false, $team, $this->currentUserLanguage());
        if (empty($analysis['analyst']['present'])) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Tactical reports require a Match Analyst.'));
            return $this->redirect(['opponent-analysis', 'id' => $fixture->id, 'side' => $side]);
        }

        $request = OpponentAnalysisService::getOrCreateRequest($fixture, $side, (int) Yii::$app->user->id);
        if ((string) $request->ai_status === FixtureOpponentAnalysis::STATUS_PENDING) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Match analysis already in queue.'));
            return $this->redirect(['opponent-analysis', 'id' => $fixture->id, 'side' => $side]);
        }
        // An analysis is asked for once. Hiding the button is not enough: each report costs
        // minutes of the model's time, and the POST is reachable without it.
        if ((string) $request->ai_status === FixtureOpponentAnalysis::STATUS_READY) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'This analysis has already been done.'));
            return $this->redirect(['opponent-analysis', 'id' => $fixture->id, 'side' => $side]);
        }

        $request->ai_status = FixtureOpponentAnalysis::STATUS_PENDING;
        $request->ai_requested_at = time();
        $request->ai_completed_at = null;
        $request->ai_error = null;
        $request->ai_payload = null;
        $request->updated_at = time();
        $request->save(false, ['ai_status', 'ai_requested_at', 'ai_completed_at', 'ai_error', 'ai_payload', 'updated_at']);

        $queue = Yii::$app->get('queue');
        if (!$queue instanceof \yii\queue\Queue) {
            throw new \yii\base\InvalidConfigException('Invalid queue service.');
        }
        $queue->push(new OpponentAnalysisJob(['analysisId' => (int) $request->id]));
        Yii::$app->session->setFlash('success', Yii::t('app', 'Match analysis queued. You will get a notification when ready.'));

        return $this->redirect(['opponent-analysis', 'id' => $fixture->id, 'side' => $side]);
    }

    /**
     * SIP-0211 Part A: assistant-coach post-match analysis page (finished matches).
     */
    /**
     * Match analyses (pre and post) exist only for the logged-in manager's own match.
     *
     * The side must never come from the request: both resolveUserSide() helpers fall back
     * to 'home' when the team does not play in the fixture, so any fixture id used to
     * silently analyse someone else's match — and, on the request actions, to spend LLM
     * capacity on it.
     *
     * @return array{0:Team, 1:string} the manager's team and the side it plays on
     */
    private function requireOwnFixture(Fixture $fixture): array
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new ForbiddenHttpException(Yii::t('app', 'You do not manage a team.'));
        }

        $teamId = (int) $team->id;
        if ($teamId === (int) $fixture->home_team_id) {
            return [$team, 'home'];
        }
        if ($teamId === (int) $fixture->away_team_id) {
            return [$team, 'away'];
        }

        throw new ForbiddenHttpException(Yii::t('app', 'This match does not involve your team.'));
    }

    public function actionPostMatchAnalysis(int $id): string|Response
    {
        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }
        if ((int) $fixture->status !== Fixture::STATUS_FINISHED) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Post-match analysis is available after the match ends.'));
            return $this->redirect(['view', 'id' => $fixture->id]);
        }

        // The assistant coach debriefs OUR match: the side is ours, never the request's.
        [$team, $side] = $this->requireOwnFixture($fixture);

        // SIP-0319: youth matches keep only goals, cards, substitutions and saves, so there is
        // nothing to analyse; an old link lands on the match page instead.
        if ($fixture->competition->type === \app\models\Competition::TYPE_YOUTH) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Youth matches have no post-match analysis: goals, cards and ratings are on the match page.'));
            return $this->redirect(['view', 'id' => $fixture->id]);
        }

        $analysis = PostMatchAnalysisService::build($fixture, $side, false, $team, $this->currentUserLanguage());
        $request  = PostMatchAnalysisService::findRequest((int) $fixture->id, $side);

        return $this->render('post-match-analysis', [
            'fixture'  => $fixture,
            'side'     => $side,
            'analysis' => $analysis,
            'request'  => $request,
        ]);
    }

    /**
     * SIP-0211 Part A: queue the on-demand LLM post-match analysis job.
     */
    public function actionRequestPostMatchAnalysis(int $id): Response
    {
        if (!Yii::$app->request->isPost) {
            throw new NotFoundHttpException(Yii::t('app', 'Method not allowed.'));
        }

        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }
        if ((int) $fixture->status !== Fixture::STATUS_FINISHED) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Post-match analysis is available after the match ends.'));
            return $this->redirect(['view', 'id' => $fixture->id]);
        }

        [$team, $side] = $this->requireOwnFixture($fixture);

        // Youth matches have no assistant-coach LLM debrief: refuse the request even if a
        // stale/forged form reaches here, so no job is ever queued for a youth fixture.
        if ($fixture->competition->type === 'youth') {
            throw new NotFoundHttpException(Yii::t('app', 'Method not allowed.'));
        }

        $analysis = PostMatchAnalysisService::build($fixture, $side, false, $team, $this->currentUserLanguage());
        if (empty($analysis['assistant']['present'])) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Post-match analysis requires an Assistant Coach.'));
            return $this->redirect(['post-match-analysis', 'id' => $fixture->id, 'side' => $side]);
        }

        $request = PostMatchAnalysisService::getOrCreateRequest($fixture, $side, (int) Yii::$app->user->id);
        if ((string) $request->ai_status === FixtureOpponentAnalysis::STATUS_PENDING) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Match analysis already in queue.'));
            return $this->redirect(['post-match-analysis', 'id' => $fixture->id, 'side' => $side]);
        }
        // Current reports remain immutable; only obsolete statistical reports can be replaced.
        if (
            (string) $request->ai_status === FixtureOpponentAnalysis::STATUS_READY
            && PostMatchAnalysisService::hasCurrentStatistics($request->ai_payload)
        ) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'This analysis has already been done.'));
            return $this->redirect(['post-match-analysis', 'id' => $fixture->id, 'side' => $side]);
        }

        $request->ai_status = FixtureOpponentAnalysis::STATUS_PENDING;
        $request->ai_requested_at = time();
        $request->ai_completed_at = null;
        $request->ai_error = null;
        $request->ai_payload = null;
        $request->updated_at = time();
        $request->save(false, ['ai_status', 'ai_requested_at', 'ai_completed_at', 'ai_error', 'ai_payload', 'updated_at']);

        $queue = Yii::$app->get('queue');
        if (!$queue instanceof \yii\queue\Queue) {
            throw new \yii\base\InvalidConfigException('Invalid queue service.');
        }
        $queue->push(new PostMatchAnalysisJob(['analysisId' => (int) $request->id]));
        Yii::$app->session->setFlash('success', Yii::t('app', 'Match analysis queued. You will get a notification when ready.'));

        return $this->redirect(['post-match-analysis', 'id' => $fixture->id, 'side' => $side]);
    }

    private function currentUserLanguage(): string
    {
        $identity = Yii::$app->user->identity;
        $lang = is_object($identity) && property_exists($identity, 'language')
            ? (string) ($identity->language ?? '')
            : '';

        return $lang !== '' ? $lang : (string) (Yii::$app->language ?? 'it-IT');
    }

    /**
     * Live match view.
     */
    public function actionLive(int $id): string
    {
        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }
        FixtureViewHelper::ensureUiColors($fixture);

        $state = MatchState::findOne(['fixture_id' => $id]);
        if ($state) {
            $state->phase = strtolower($state->phase); // Go worker may write uppercase
        }
        $this->reconcileFinishedFixtureState($fixture, $state);

        /** @var \app\models\User|null $identity */
        $identity = Yii::$app->user->identity;
        $isAdmin  = $identity && $identity->isAdmin();

        $userTeam  = $isAdmin ? null : $this->currentTeam();
        $isManager = $userTeam && (
            $fixture->home_team_id === $userTeam->id ||
            $fixture->away_team_id === $userTeam->id
        );

        // SIP-0213: the daily live mission. Only a match actually in progress counts —
        // opening a scheduled fixture is not "watching live". A no-op on days it was not drawn.
        if (!$isAdmin && (int) $fixture->status === Fixture::STATUS_PLAYING) {
            \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'live_watch');
        }

        // Fallback for the few seconds before the Go worker emits the -15 milestone.
        FixtureViewHelper::ensurePreMatchEvent($fixture);

        // Load existing significant events for server-side rendering (no animation)
        $existingEvents = FixtureViewHelper::loadLiveSeedEvents($id);

        // Start JS polling from the latest event ID so refresh never replays animations
        $lastEventId = $existingEvents ? (int)$existingEvents[0]->id : 0;

        $userSide = null;
        if ($isManager) {
            $userSide = $fixture->home_team_id === $userTeam->id ? 'home' : 'away';
        }

        // SIP-0137: initial avg freshness for the manager's team (shown before SSE arrives)
        $initialAvgFreshness = null;
        if ($userTeam && $state) {
            $initialAvgFreshness = FixtureLiveDataService::avgFreshnessForSide((int) $fixture->id, $userSide ?? 'home', $state);
        } elseif ($userTeam) {
            // No match_state yet — compute from the active formation (SIP-0217 §8: same query,
            // now a single source in FixtureLiveDataService).
            $initialAvgFreshness = FixtureLiveDataService::avgFreshnessForTeamFormation((int) $userTeam->id);
        }

        $liveRivalry = \app\models\ClubRivalry::findBetween((int) $fixture->home_team_id, (int) $fixture->away_team_id);

        return $this->render('live', [
            'fixture'        => $fixture,
            'state'          => $state,
            'userTeam'       => $isManager ? $userTeam : null,
            'isAdmin'        => $isAdmin,
            'existingEvents' => $existingEvents,
            'lastEventId'    => $lastEventId,
            'userSide'           => $userSide,
            'initialAvgFreshness' => $initialAvgFreshness,
            'homeStrength'   => FormationStrengthHelper::forFixtureSideLive($fixture, $state, 'home'),
            'awayStrength'   => FormationStrengthHelper::forFixtureSideLive($fixture, $state, 'away'),
            'rivalry'        => $liveRivalry,
        ]);
    }

    private function reconcileFinishedFixtureState(Fixture $fixture, ?MatchState $state): void
    {
        $phaseFinished = $state && strtolower((string) $state->phase) === MatchState::PHASE_FINISHED;
        $hasFullTimeEvent = MatchEvent::find()
            ->where(['fixture_id' => (int) $fixture->id, 'type' => 'full_time'])
            ->exists();

        if (!$phaseFinished && !$hasFullTimeEvent) {
            return;
        }

        $dirty = false;
        if ((int) $fixture->status !== Fixture::STATUS_FINISHED) {
            $fixture->status = Fixture::STATUS_FINISHED;
            $dirty = true;
        }

        if ($state) {
            if ((int) $fixture->home_score !== (int) $state->home_score) {
                $fixture->home_score = (int) $state->home_score;
                $dirty = true;
            }
            if ((int) $fixture->away_score !== (int) $state->away_score) {
                $fixture->away_score = (int) $state->away_score;
                $dirty = true;
            }
        }

        if ($dirty) {
            $fixture->save(false, ['status', 'home_score', 'away_score', 'updated_at']);
        }
    }

    /**
     * Match replay: plays back all events with animated clock.
     */
    public function actionReplay(int $id): string|Response
    {
        $fixture = Fixture::findOne($id);
        if (!$fixture) {
            throw new NotFoundHttpException(Yii::t('app', 'Match not found.'));
        }
        if ($fixture->competition->type === \app\models\Competition::TYPE_YOUTH) {
            return $this->redirect(['/fixture/view', 'id' => $id]);
        }
        FixtureViewHelper::ensureUiColors($fixture);

        $existingEvents = MatchEvent::find()
            ->where(['fixture_id' => $id])
            ->orderBy(['minute' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $state = MatchState::findOne(['fixture_id' => $id]);
        if ($state) {
            $state->phase = strtolower($state->phase); // Go worker may write uppercase
        }

        $userSide = null;
        /** @var \app\models\User|null $identity */
        $identity = Yii::$app->user->identity;
        $isAdmin  = $identity && $identity->isAdmin();
        if (!$isAdmin && !Yii::$app->user->isGuest) {
            $userTeam = $this->currentTeam();
            if ($userTeam) {
                if ((int)$fixture->home_team_id === (int)$userTeam->id) {
                    $userSide = 'home';
                } elseif ((int)$fixture->away_team_id === (int)$userTeam->id) {
                    $userSide = 'away';
                }
            }
        }

        return $this->render('replay', [
            'fixture'        => $fixture,
            'existingEvents' => $existingEvents,
            'state'          => $state,
            'homeStrength'   => FormationStrengthHelper::forFixtureSideLive($fixture, $state, 'home'),
            'awayStrength'   => FormationStrengthHelper::forFixtureSideLive($fixture, $state, 'away'),
            'userSide'       => $userSide,
            'homeSlots'      => FixtureViewHelper::loadFormationSlots((int)$fixture->home_team_id, $state?->home_formation_id, (int)$fixture->id, 'home'),
            'awaySlots'      => FixtureViewHelper::loadFormationSlots((int)$fixture->away_team_id, $state?->away_formation_id, (int)$fixture->id, 'away'),
        ]);
    }

    /**
     * API: Get latest events for polling.
     */
    public function actionGetEvents(int $fixtureId, int $lastEventId = 0): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return $this->asJson(FixtureLiveDataService::getEventsPayload($fixtureId, $lastEventId));
    }

    /**
     * API: Get refreshed descriptions for events already visible in the live page.
     */
    public function actionGetEventUpdates(int $fixtureId, string $ids = ''): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $eventIds = array_values(array_filter(array_unique(array_map(
            static fn($id) => (int) trim($id),
            explode(',', $ids)
        ))));

        return $this->asJson(FixtureLiveDataService::getEventUpdatesPayload($fixtureId, $eventIds));
    }

    public function actionFormations(int $fixtureId): Response
    {
        return $this->asJson(FixtureLiveDataService::getFormationsPayload($fixtureId));
    }

    public function actionGetScorers(int $fixtureId, int $upToMinute = 999): Response
    {
        return $this->asJson([
            'success' => true,
            'sheet'   => \app\components\ScorerSheetService::buildForFixture($fixtureId, $upToMinute),
            'events'  => \app\components\ScorerSheetService::buildEventsForFixture($fixtureId, $upToMinute),
        ]);
    }
}
