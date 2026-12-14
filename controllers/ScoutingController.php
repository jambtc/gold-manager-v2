<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\ScoutingService;
use app\models\ScoutingReport;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class ScoutingController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class'   => VerbFilter::class,
                'actions' => [
                    'scout' => ['post'],
                    'dismiss' => ['post'],
                    'restore' => ['post'],
                    'dismiss-suggestion' => ['post'],
                    'refresh-ai-report' => ['post'],
                    'refresh-ai-suggestion' => ['post'],
                    'save-needs' => ['post'],
                    'refresh-ai-ranking' => ['post'],
                ],
            ],
        ];
    }

    public function actionIndex(): Response|string
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'scout_check');
        \app\components\AchievementService::checkScout((int) Yii::$app->user->id);
        \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'scout');

        $hasScout = ScoutingService::canScout((int) $team->id);

        $pending = ScoutingReport::find()
            ->where(['team_id' => $team->id, 'status' => ScoutingReport::STATUS_PENDING])
            ->with('player')->orderBy(['ready_at' => SORT_ASC])->all();

        $ready = ScoutingReport::find()
            ->where(['team_id' => $team->id, 'status' => ScoutingReport::STATUS_READY])
            ->with('player')->orderBy(['ready_at' => SORT_DESC])->all();

        $needPositions = ScoutingService::getNeedPositions((int) $team->id);
        $needPosition = $needPositions[0] ?? '';
        $minOverall = ScoutingService::getMinimumOverall((int) $team->id);
        $scoutEff = ScoutingService::getScoutEfficiency((int) $team->id);
        $scoutTier = ScoutingService::scoutDetailTier($scoutEff);
        $suggestions = ScoutingService::getProspectSuggestions((int) $team->id);

        return $this->render('index', compact(
            'team', 'hasScout', 'pending', 'ready', 'needPosition', 'minOverall',
            'scoutEff', 'scoutTier', 'suggestions'
        ));
    }

    public function actionReport(int $id): string
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }
        $report = ScoutingReport::find()
            ->where(['id' => $id, 'team_id' => $team->id])
            ->andWhere(['status' => [ScoutingReport::STATUS_READY, ScoutingReport::STATUS_ARCHIVED]])
            ->one();
        if (!$report) throw new NotFoundHttpException(Yii::t('app', 'Report not found.'));

        $data = $report->report_text ? (json_decode($report->report_text, true) ?? []) : [];
        return $this->render('report', compact('report', 'data'));
    }

    public function actionScout(): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $playerId = (int) Yii::$app->request->post('player_id');
        if (!$playerId) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Player not specified.'));
            return $this->redirect(['index']);
        }

        if (!ScoutingService::canScout((int) $team->id)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'You must hire a scout before scouting players.'));
            return $this->redirect(['/staff/view']);
        }

        if (ScoutingService::isPending((int) $team->id, $playerId)) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'This player is already under observation.'));
            return $this->redirect(['index']);
        }

        $report = ScoutingService::queueReport((int) $team->id, $playerId);
        ScoutingService::markProspectSuggestionScouted((int) $team->id, $playerId);
        $hours = max(1, (int) ceil(($report->ready_at - time()) / 3600));

        $messageKey = $hours === 1
            ? 'Player under observation. Report in {hours} hour.'
            : 'Player under observation. Report in {hours} hours.';
        Yii::$app->session->setFlash('success', Yii::t('app', $messageKey, ['hours' => $hours]));
        return $this->redirect(['index']);
    }

    public function actionDismiss(int $id): Response
    {
        $team   = $this->currentTeam();
        $report = $team ? ScoutingReport::findOne(['id' => $id, 'team_id' => $team->id]) : null;
        if ($report) {
            $report->status = ScoutingReport::STATUS_ARCHIVED;
            $report->save(false);
            Yii::$app->session->setFlash('info', Yii::t('app', 'Report archived. You can recover it from archived reports.'));
        }
        return $this->redirect(['index']);
    }

    public function actionRestore(int $id): Response
    {
        $team   = $this->currentTeam();
        $report = $team ? ScoutingReport::findOne([
            'id' => $id,
            'team_id' => $team->id,
            'status' => ScoutingReport::STATUS_ARCHIVED,
        ]) : null;
        if ($report) {
            $report->status = ScoutingReport::STATUS_READY;
            $report->save(false);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Report restored.'));
        }
        return $this->redirect(['index']);
    }

    public function actionDismissSuggestion(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        ScoutingService::dismissProspectSuggestion((int) $team->id, $id);
        Yii::$app->session->setFlash('info', Yii::t('app', 'Suggestion removed.'));
        return $this->redirect(['index']);
    }

    public function actionRefreshAiReport(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        if (!ScoutingService::canScout((int) $team->id)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'An active scout is required to rank prospects.'));
            return $this->redirect(['index']);
        }

        $report = ScoutingReport::find()
            ->where(['id' => $id, 'team_id' => $team->id])
            ->andWhere(['status' => [ScoutingReport::STATUS_READY, ScoutingReport::STATUS_ARCHIVED]])
            ->one();
        if (!$report) {
            throw new NotFoundHttpException(Yii::t('app', 'Report not found.'));
        }

        ScoutingService::rankReport((int) $team->id, $report);
        Yii::$app->session->setFlash('success', Yii::t('app', 'AI ranking completed for this report.'));
        return $this->redirect(['report', 'id' => $report->id]);
    }

    public function actionRefreshAiSuggestion(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        if (!ScoutingService::canScout((int) $team->id)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'An active scout is required to rank prospects.'));
            return $this->redirect(['index']);
        }

        $updated = ScoutingService::rankSuggestion((int) $team->id, $id);
        Yii::$app->session->setFlash(
            $updated > 0 ? 'success' : 'info',
            $updated > 0 ? Yii::t('app', 'AI ranking completed for this prospect.') : Yii::t('app', 'Prospect not available.')
        );
        return $this->redirect(['index']);
    }

    public function actionRefreshAiRanking(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        if (!ScoutingService::canScout((int) $team->id)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'An active scout is required.'));
            return $this->redirect(['index']);
        }

        ScoutingService::refreshProspectSuggestionsForTeam((int) $team->id, 20);
        $queued = ScoutingService::queueAiRankingJobForTeam((int) $team->id, 20);
        Yii::$app->session->setFlash(
            $queued ? 'success' : 'info',
            $queued
                ? Yii::t('app', 'AI scouting ranking queued. You will receive a notification when ready.')
                : Yii::t('app', 'No suitable candidates match your filters.')
        );

        return $this->redirect(['index']);
    }

    public function actionSaveNeeds(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        if (!ScoutingService::canScout((int) $team->id)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'An active scout is required to set requests.'));
            return $this->redirect(['index']);
        }

        $position = (string) Yii::$app->request->post('need_position', '');
        $minOverall = (int) Yii::$app->request->post('min_ovr', 0);
        ScoutingService::saveSearchNeed((int) $team->id, $position, $minOverall);
        Yii::$app->session->setFlash('success', Yii::t('app', 'Scout request updated.'));
        return $this->redirect(['index']);
    }
}
