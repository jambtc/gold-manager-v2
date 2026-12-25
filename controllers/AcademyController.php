<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\FormationAvailabilityService;
use app\components\YouthAcademyService;
use app\components\YouthLeagueService;
use app\components\NotificationService;
use app\components\ScoutingService;
use app\jobs\AcademyScoutJob;
use app\models\Competition;
use app\models\AcademyScoutRequest;
use app\models\Fixture;
use app\models\NewsItem;
use app\models\Player;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class AcademyController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'promote' => ['post'],
                    'fund-academy' => ['post'],
                    'request-scout' => ['post'],
                    'rank-youth-candidates' => ['post'],
                    'sign-talent' => ['post'],
                    'dismiss-candidate' => ['post'],
                    'release' => ['post'],
                ],
            ],
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    ['allow' => true, 'roles' => ['@']],
                ],
            ],
        ];
    }

    public function actionIndex(): string
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        // SIP-0213: the daily academy mission. A no-op on days it was not drawn.
        \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'academy_check');

        YouthAcademyService::ensureSeeded((int) $team->id, 8);
        AcademyScoutRequest::deleteExpired();

        $youthCount  = Player::find()->where(['team_id' => $team->id, 'is_youth' => 1])->count();
        $readyScouts = AcademyScoutRequest::find()
            ->where(['team_id' => $team->id, 'status' => AcademyScoutRequest::STATUS_READY])
            ->count();

        return $this->render('index', [
            'team'        => $team,
            'youthCount'  => (int) $youthCount,
            'readyScouts' => (int) $readyScouts,
        ]);
    }

    public function actionRoster(): string
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $youths = Player::find()
            ->where(['team_id' => $team->id, 'is_youth' => 1])
            ->orderBy(new \yii\db\Expression("FIELD(position,'GK','DF','MF','WG','FW'), number ASC, general_skill DESC, name ASC"))
            ->all();

        return $this->render('roster', [
            'team'   => $team,
            'youths' => $youths,
        ]);
    }

    public function actionScouting(): string
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        AcademyScoutRequest::deleteExpired();
        // SIP-0235: self-heal — mature any overdue PENDING request whose delayed job was lost,
        // so it never stays stuck (and never blocks new requests) indefinitely.
        YouthAcademyService::reconcileOverdueScoutRequests((int) $team->id);

        $position = strtoupper(trim((string) Yii::$app->request->get('position', '')));
        if (!in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            $position = '';
        }
        $minOverall = max(0, min(99, (int) Yii::$app->request->get('min_ovr', 0)));
        $minPotential = max(0, min(99, (int) Yii::$app->request->get('min_potential', 0)));
        $requests = AcademyScoutRequest::find()
            ->where([
                'team_id' => $team->id,
                'status' => [AcademyScoutRequest::STATUS_PENDING, AcademyScoutRequest::STATUS_READY],
            ])
            ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $pendingRequests = [];
        $allCandidates = [];
        foreach ($requests as $request) {
            if ((string) $request->status === AcademyScoutRequest::STATUS_PENDING) {
                $pendingRequests[] = $request;
                continue;
            }
            $candidateRows = json_decode((string) $request->candidates_json, true);
            if (!is_array($candidateRows)) {
                continue;
            }
            foreach (YouthAcademyService::filterRecruitmentCandidates($candidateRows) as $index => $candidate) {
                $allCandidates[] = [
                    'request' => $request,
                    'index' => $index,
                    'candidate' => $candidate,
                ];
            }
        }

        $selectedCandidates = array_values(array_filter(
            $allCandidates,
            static fn(array $row): bool => (int) ($row['candidate']['ai_rank'] ?? 0) > 0
        ));
        usort($selectedCandidates, static fn(array $a, array $b): int =>
            ((int) ($a['candidate']['ai_rank'] ?? 999)) <=> ((int) ($b['candidate']['ai_rank'] ?? 999))
        );

        $candidateRows = array_values(array_filter($allCandidates, static function (array $row) use ($position, $minOverall, $minPotential): bool {
            $candidate = $row['candidate'];
            if ($position !== '' && strtoupper((string) ($candidate['position'] ?? '')) !== $position) {
                return false;
            }
            return (int) ($candidate['natural_overall'] ?? 0) >= $minOverall
                && (int) ($candidate['potential'] ?? 0) >= $minPotential;
        }));
        usort($candidateRows, static function (array $a, array $b): int {
            $aCandidate = $a['candidate'];
            $bCandidate = $b['candidate'];
            $potential = (int) ($bCandidate['potential'] ?? 0) <=> (int) ($aCandidate['potential'] ?? 0);
            return $potential !== 0
                ? $potential
                : (int) ($bCandidate['natural_overall'] ?? 0) <=> (int) ($aCandidate['natural_overall'] ?? 0);
        });

        $perPage = 20;
        $candidateTotal = count($candidateRows);
        $candidatePages = max(1, (int) ceil($candidateTotal / $perPage));
        $candidatePage = max(1, min($candidatePages, (int) Yii::$app->request->get('candidate-page', 1)));
        $candidateRows = array_slice($candidateRows, ($candidatePage - 1) * $perPage, $perPage);
        $scoutEfficiency = ScoutingService::getScoutEfficiency((int) $team->id);

        return $this->render('scouting', [
            'team' => $team,
            'pendingRequests' => $pendingRequests,
            'selectedCandidates' => $selectedCandidates,
            'candidateRows' => $candidateRows,
            'candidateTotal' => $candidateTotal,
            'candidatePage' => $candidatePage,
            'candidatePages' => $candidatePages,
            'position' => $position,
            'minOverall' => $minOverall,
            'minPotential' => $minPotential,
            'scoutEfficiency' => $scoutEfficiency,
            'scoutTier' => ScoutingService::scoutDetailTier($scoutEfficiency),
        ]);
    }

    public function actionMatches(): string
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $service = new YouthLeagueService();
        $competition = $service->ensureForTeam($team);
        if (!$competition) {
            return $this->render('matches', [
                'team'            => $team,
                'competition'     => null,
                'rounds'          => [],
                'currentRound'    => 0,
                'totalRounds'     => 0,
                'currentFixtures' => [],
            ]);
        }

        // SIP-0256/0250: solo la stagione corrente della competizione youth (il calendario può
        // contenere fixture di stagioni precedenti sotto lo stesso competition_id).
        $allFixtures = Fixture::find()
            ->with(['homeTeam', 'awayTeam'])
            ->where(['competition_id' => $competition->id, 'season' => (int) $competition->season])
            ->orderBy(['match_date' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        // Group by calendar date (same logic as FixtureController)
        $rounds = [];
        foreach ($allFixtures as $f) {
            $dayKey = date('Y-m-d', (int) $f->match_date);
            $rounds[$dayKey][] = $f;
        }
        ksort($rounds);
        $roundKeys   = array_keys($rounds);
        $totalRounds = count($roundKeys);

        $round = (int) Yii::$app->request->get('round', 0);
        if ($round <= 0 || $round > $totalRounds) {
            $round = 1;
            $foundRound = false;

            // Default to next matchday not yet played.
            foreach ($roundKeys as $i => $key) {
                $hasScheduled = array_filter($rounds[$key], static fn($f) => (int) $f->status === Fixture::STATUS_SCHEDULED);
                if ($hasScheduled) {
                    $round = $i + 1;
                    $foundRound = true;
                    break;
                }
            }

            // Fallback: if every future round already started, use first round not fully finished.
            if (!$foundRound) {
                foreach ($roundKeys as $i => $key) {
                    $hasUpcoming = array_filter($rounds[$key], static fn($f) => (int) $f->status !== Fixture::STATUS_FINISHED);
                    if ($hasUpcoming) {
                        $round = $i + 1;
                        $foundRound = true;
                        break;
                    }
                }
            }

            // All matchdays finished: show the latest (final) matchday.
            if (!$foundRound && $totalRounds > 0) {
                $round = $totalRounds;
            }
        }

        $currentKey      = $roundKeys[$round - 1] ?? null;
        $currentFixtures = $currentKey ? ($rounds[$currentKey] ?? []) : [];

        return $this->render('matches', [
            'team'            => $team,
            'competition'     => $competition,
            'rounds'          => $rounds,
            'currentRound'    => $round,
            'totalRounds'     => $totalRounds,
            'currentFixtures' => $currentFixtures,
        ]);
    }

    public function actionPromote(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException();
        }

        $ok = YouthAcademyService::promotePlayer($id, (int) $team->id);
        if ($ok) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Player promoted to the first team.'));
            return $this->redirect(['/team/view']);
        }

        Yii::$app->session->setFlash('error', Yii::t('app', 'Promotion failed.'));
        return $this->redirect(['/academy/roster']);
    }

    public function actionFundAcademy(): Response
    {
        if (!Yii::$app->request->isPost) {
            throw new NotFoundHttpException(Yii::t('app', 'Method not allowed.'));
        }

        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $amount = (int) Yii::$app->request->post('amount', 0);
        if ($amount <= 0) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid amount.'));
            return $this->redirect(['/academy/scouting']);
        }

        if ((int) $team->budget < $amount) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Academy budget not enough.'));
            return $this->redirect(['/academy/scouting']);
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $team->budget -= $amount;
            $team->academy_budget += $amount;
            $team->save(false, ['budget', 'academy_budget', 'updated_at']);

            $now = time();
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_ACADEMY_FUNDING, -$amount, Yii::t('app', 'Transfer to academy'), TeamTransaction::WALLET_BUDGET, $now);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_ACADEMY_FUNDING, $amount, Yii::t('app', 'Transfer from club budget'), TeamTransaction::WALLET_ACADEMY, $now);

            $amountFmt = '€' . number_format($amount, 0, ',', '.');
            NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_FINANCE,
                '🎓',
                Yii::t('app', 'Academy budget funded'),
                Yii::t('app', 'Transferred {amount} from club budget to academy budget.', ['amount' => $amountFmt]),
                '/academy/scouting',
                1,
                "💰 <b>" . Yii::t('app', 'Academy budget funded') . "</b>\n" . Yii::t('app', 'Transferred {amount} from club budget to academy budget.', ['amount' => $amountFmt])
            );

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::$app->session->setFlash('error', Yii::t('app', 'Academy funding failed.'));
            return $this->redirect(['/academy/scouting']);
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Academy budget increased: {amount}.', [
            'amount' => '€' . number_format($amount, 0, ',', '.'),
        ]));
        return $this->redirect(['/academy/scouting']);
    }

    public function actionRequestScout(): Response
    {
        if (!Yii::$app->request->isPost) {
            throw new NotFoundHttpException(Yii::t('app', 'Method not allowed.'));
        }

        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $budget = (int) Yii::$app->request->post('budget', 10000);
        $budget = max(10000, min(50000, $budget));
        $role = (string) Yii::$app->request->post('position', '');
        if (!in_array($role, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            $role = '';
        }

        if ((int) $team->academy_budget < $budget) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Academy budget not enough.'));
            return $this->redirect(['/academy/scouting']);
        }

        $pending = AcademyScoutRequest::find()
            ->where(['team_id' => $team->id, 'status' => AcademyScoutRequest::STATUS_PENDING])
            ->exists();
        if ($pending) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'A scout request is already in progress.'));
            return $this->redirect(['/academy/scouting']);
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $team->academy_budget -= $budget;
            $team->save(false, ['academy_budget', 'updated_at']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_ACADEMY_SCOUTING, -$budget, Yii::t('app', 'Youth scouting request'), TeamTransaction::WALLET_ACADEMY);

            $request = YouthAcademyService::requestRecruitment((int) $team->id, (int) Yii::$app->user->id, $budget, $role);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::$app->session->setFlash('error', Yii::t('app', 'Could not queue the scout request.'));
            return $this->redirect(['/academy/scouting']);
        }

        $delay = max(0, (int) $request->ready_at - time());
        $queue = Yii::$app->get('queue');
        if ($queue instanceof \yii\queue\Queue) {
            $queue->delay($delay)->push(new AcademyScoutJob(['requestId' => (int) $request->id]));
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Youth scouting request sent. Results will arrive within 8 hours.'));
        return $this->redirect(['/academy/scouting']);
    }

    public function actionRankYouthCandidates(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }
        if (!ScoutingService::canScout((int) $team->id)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'An active scout is required to rank prospects.'));
            return $this->redirect(['/academy/scouting']);
        }

        $position = strtoupper(trim((string) Yii::$app->request->post('position', '')));
        $minOverall = max(0, min(99, (int) Yii::$app->request->post('min_ovr', 0)));
        $minPotential = max(0, min(99, (int) Yii::$app->request->post('min_potential', 0)));
        $queued = YouthAcademyService::queueYouthAiRankingJob(
            (int) $team->id,
            $position,
            $minOverall,
            $minPotential
        );
        Yii::$app->session->setFlash(
            $queued ? 'success' : 'info',
            $queued
                ? Yii::t('app', 'Youth AI selection queued. You will receive a notification when ready.')
                : Yii::t('app', 'No suitable academy candidates match your filters.')
        );

        return $this->redirect([
            '/academy/scouting',
            'position' => $position,
            'min_ovr' => $minOverall,
            'min_potential' => $minPotential,
        ]);
    }

    public function actionSignTalent(int $requestId, int $index): Response
    {
        if (!Yii::$app->request->isPost) {
            throw new NotFoundHttpException(Yii::t('app', 'Method not allowed.'));
        }

        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $request = AcademyScoutRequest::findOne([
            'id' => $requestId,
            'team_id' => $team->id,
            'user_id' => Yii::$app->user->id,
        ]);
        if (!$request || (string) $request->status !== AcademyScoutRequest::STATUS_READY) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Talent request not ready.'));
            return $this->redirect(['/academy/scouting']);
        }

        if ((int) ($request->expires_at ?? 0) > 0 && (int) $request->expires_at <= time()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Scout request expired.'));
            return $this->redirect(['/academy/scouting']);
        }

        $candidates = json_decode((string) $request->candidates_json, true);
        if (!is_array($candidates) || !isset($candidates[$index]) || !is_array($candidates[$index])) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Candidate not found.'));
            return $this->redirect(['/academy/scouting']);
        }

        $candidate = $candidates[$index];
        if (!empty($candidate['bought'])) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Candidate already signed.'));
            return $this->redirect(['/academy/scouting']);
        }

        $youthCount = (int) Player::find()->where(['team_id' => $team->id, 'is_youth' => 1])->count();
        if ($youthCount >= 18) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Youth roster full (max 18). Release a player first.'));
            return $this->redirect(['/academy/scouting']);
        }

        $cost = (int) ($candidate['cost'] ?? 0);
        if ((int) $team->budget < $cost) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget.'));
            return $this->redirect(['/academy/scouting']);
        }

        $player = YouthAcademyService::signCandidate((int) $team->id, $candidate);
        if (!$player) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Could not sign candidate.'));
            return $this->redirect(['/academy/scouting']);
        }

        $team->budget -= $cost;
        $team->save(false, ['budget', 'updated_at']);
        TeamTransaction::log((int) $team->id, TeamTransaction::CAT_ACADEMY_SIGNING, -$cost, Yii::t('app', 'Youth signing: {name}', ['name' => $player->name]));

        $candidates[$index]['bought'] = true;
        if (YouthAcademyService::allRecruitmentCandidatesResolved($candidates)) {
            $request->delete();
        } else {
            $request->candidates_json = json_encode($candidates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $request->save(false, ['candidates_json', 'updated_at']);
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Youth talent signed.'));
        return $this->redirect(['/academy/scouting']);
    }

    public function actionDismissCandidate(int $requestId, int $index): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException();
        }

        $request = AcademyScoutRequest::findOne(['id' => $requestId, 'team_id' => $team->id]);
        if (!$request || (string) $request->status !== AcademyScoutRequest::STATUS_READY) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Request not found.'));
            return $this->redirect(['/academy/scouting']);
        }

        $candidates = json_decode((string) $request->candidates_json, true);
        if (!is_array($candidates) || !isset($candidates[$index])) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Candidate not found.'));
            return $this->redirect(['/academy/scouting']);
        }

        $candidates[$index]['dismissed'] = true;

        if (YouthAcademyService::allRecruitmentCandidatesResolved($candidates)) {
            $request->delete();
        } else {
            $request->candidates_json = json_encode($candidates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $request->save(false, ['candidates_json', 'updated_at']);
        }

        Yii::$app->session->setFlash('info', Yii::t('app', 'Candidate dismissed.'));
        return $this->redirect(['/academy/scouting']);
    }

    public function actionRelease(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException();
        }

        $player = Player::findOne(['id' => $id, 'team_id' => $team->id, 'is_youth' => 1]);
        if (!$player) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Player not found.'));
            return $this->redirect(['/academy/roster']);
        }

        $name = (string) $player->name;
        FormationAvailabilityService::removePlayerFromFormations((int) $player->id);
        $player->delete();

        Yii::$app->session->setFlash('success', Yii::t('app', '{name} released from academy.', ['name' => $name]));
        return $this->redirect(['/academy/roster']);
    }
}
