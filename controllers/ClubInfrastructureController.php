<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use Yii;
use app\components\NotificationService;
use app\models\Team;
use app\models\ClubInfrastructure;
use app\models\NewsItem;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;

class ClubInfrastructureController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'build' => ['post'],
                    'demolish' => ['post'],
                    'complete-demolition' => ['post'],
                    'repair' => ['post'],
                ],
            ],
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
        ];
    }

    public function actionIndex(): Response
    {
        return $this->redirect(['/stadium/view', '#' => 'club-facilities']);
    }

    /**
     * All infrastructure management now lives on the stadium campus page.
     */
    private function redirectAfterAction(string $type): Response
    {
        if (in_array($type, ClubInfrastructure::STADIUM_AMENITY_TYPES, true)) {
            return $this->redirect(['/stadium/view']);
        }
        return $this->redirect(['/stadium/view', '#' => 'club-facilities']);
    }

    public function actionBuild(string $type): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        if (!in_array($type, ClubInfrastructure::ALL_TYPES, true)) {
            throw new NotFoundHttpException();
        }

        ClubInfrastructure::ensureForTeam((int)$team->id);
        $building = ClubInfrastructure::findOne(['team_id' => $team->id, 'type' => $type]);
        if (!$building) throw new NotFoundHttpException();

        if ($building->isForeclosed()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Foreclosed by the bank: sell it to clear the debt.'));
        } elseif ($building->isUnderConstruction()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Construction already in progress.'));
        } elseif ($building->isAtMaxLevel()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Structure already at maximum level.'));
        } elseif ($team->seasonUpgradesRemaining(\app\components\SeasonHelper::currentSeason(), \app\models\Team::upgradeGroupForType($type)) <= 0) {
            $group = \app\models\Team::upgradeGroupForType($type);
            Yii::$app->session->setFlash('error', Yii::t('app', 'Season upgrade limit reached for this group (max {max} per season).', ['max' => \app\models\Team::upgradeGroupCap($group)]));
        } elseif ($building->startConstruction()) {
            Yii::$app->session->setFlash(
                'success',
                Yii::t('app', '{name} under construction. Ready in {days} days.', [
                    'name' => ClubInfrastructure::getLabel($type),
                    'days' => $building->constructionDaysLeft(),
                ])
            );
        } else {
            Yii::$app->session->setFlash(
                'error',
                Yii::t('app', 'Insufficient budget. Required: €{amount}.', [
                    'amount' => number_format($building->nextUpgradeCost(), 0, ',', '.'),
                ])
            );
        }

        return $this->redirectAfterAction($type);
    }

    public function actionDemolish(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $building = ClubInfrastructure::findOne(['id' => $id, 'team_id' => $team->id]);
        if (!$building) throw new NotFoundHttpException();

        $reason = null;
        if (!$building->canDemolish($reason)) {
            Yii::$app->session->setFlash('error', $reason ?? Yii::t('app', 'Structure cannot be demolished.'));
            return $this->redirectAfterAction((string) $building->type);
        }

        $label = ClubInfrastructure::getLabel((string) $building->type);
        $days  = $building->demolitionDays();

        if (!$building->startDemolition()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Structure cannot be demolished.'));
            return $this->redirectAfterAction((string) $building->type);
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Demolition of {name} started. Completes in {days} day(s).', [
            'name' => $label,
            'days' => $days,
        ]));
        return $this->redirectAfterAction((string) $building->type);
    }

    public function actionCompleteDemolition(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $building = ClubInfrastructure::findOne(['id' => $id, 'team_id' => $team->id]);
        if (!$building) throw new NotFoundHttpException();

        $label    = ClubInfrastructure::getLabel((string) $building->type);
        $oldLevel = (int) $building->level;
        $refund   = $building->checkAndCompleteDemolition();

        if ($refund === false) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Demolition not yet complete.'));
            return $this->redirectAfterAction((string) $building->type);
        }

        $body = Yii::t('app', '{name} downgraded from level {old} to {new}. Refund: €{amount}.', [
            'name'   => $label,
            'old'    => $oldLevel,
            'new'    => max(0, $oldLevel - 1),
            'amount' => number_format((int) $refund, 0, ',', '.'),
        ]);

        $isAmenity = in_array($building->type, ClubInfrastructure::STADIUM_AMENITY_TYPES, true);
        NotificationService::notify(
            (int) Yii::$app->user->id,
            NewsItem::CAT_FINANCE,
            'I',
            Yii::t('app', 'Infrastructure demolished'),
            $body,
            $isAmenity ? '/stadium/view' : '/stadium/view#club-facilities',
            1
        );

        Yii::$app->session->setFlash('success', $body);
        return $this->redirectAfterAction((string) $building->type);
    }

    /**
     * SIP-0164: repair an active infrastructure failure for a fee.
     */
    public function actionRepair(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $building = ClubInfrastructure::findOne(['id' => $id, 'team_id' => $team->id]);
        if (!$building) throw new NotFoundHttpException();

        if (!$building->failure_active) {
            return $this->redirectAfterAction((string) $building->type);
        } elseif ($building->isForeclosed()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Foreclosed by the bank: sell it to clear the debt.'));
        } elseif ($team->budget < $building->repairCost()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget. Required: €{amount}.', ['amount' => number_format($building->repairCost(), 0, ',', '.')]));
        } elseif ($building->repair($team)) {
            Yii::$app->session->setFlash('success', Yii::t('app', '{name} repaired.', ['name' => $building->typeLabel()]));
        }

        return $this->redirectAfterAction((string) $building->type);
    }
}
