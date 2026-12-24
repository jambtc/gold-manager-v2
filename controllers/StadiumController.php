<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use Yii;
use app\components\ContentModerationService;
use app\components\ClubInfrastructureIncidentService;
use app\components\ForeclosureService;
use app\components\StadiumDamageService;
use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\ClubInfrastructure;
use app\models\ClubInfrastructureIncident;
use app\models\Team;
use app\models\Stadium;
use app\models\StadiumDamageIncident;
use yii\web\Controller;
use yii\web\Response;
use yii\web\NotFoundHttpException;
use yii\web\BadRequestHttpException;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;

class StadiumController extends Controller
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
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'upgrade' => ['POST'],
                    'choose-expansion-size' => ['POST'],
                    'update-price' => ['POST'],
                    'rename' => ['POST'],
                    'repair' => ['POST'],
                    'start-damage-repair' => ['POST'],
                    'start-building-repair' => ['POST'],
                    'sell-foreclosed' => ['POST'],
                ],
            ],
        ];
    }

    /**
     * Displays stadium management page for the user's team.
     */
    public function actionView(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $stadium = Stadium::findOne(['team_id' => $team->id]);
        if (!$stadium) {
            // Create default stadium if missing
            $stadium = new Stadium();
            $stadium->team_id = $team->id;
            $stadium->name = $team->name . ' Stadium';
            $stadium->save();
        }

        // SIP-0121: auto-complete construction if timer elapsed
        if ($stadium->checkAndCompleteConstruction()) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Construction complete! Stadium capacity: {capacity} seats.', ['capacity' => number_format($stadium->capacity, 0, ',', '.')]));
        }

        // The campus shows both technical facilities and stadium amenities for this team.
        ClubInfrastructure::ensureForTeam((int) $team->id);
        $buildings = ClubInfrastructure::find()
            ->where(['team_id' => $team->id, 'type' => ClubInfrastructure::ALL_TYPES])
            ->orderBy(['type' => SORT_ASC])
            ->all();
        $completedAmenities = [];
        foreach ($buildings as $amenity) {
            if ($amenity->checkAndCompleteConstruction()) {
                $completedAmenities[] = ClubInfrastructure::getLabel((string) $amenity->type);
            }
        }
        $amenities = array_values(array_filter($buildings, static fn($building) => in_array($building->type, ClubInfrastructure::STADIUM_AMENITY_TYPES, true)));
        $infrastructure = array_values(array_filter($buildings, static fn($building) => !in_array($building->type, ClubInfrastructure::STADIUM_AMENITY_TYPES, true)));
        if ($completedAmenities) {
            Yii::$app->session->setFlash(
                'success',
                Yii::t('app', 'Construction completed: {names}', ['names' => implode(', ', $completedAmenities)])
            );
            return $this->refresh();
        }
        $amenityOrder = array_flip(ClubInfrastructure::STADIUM_AMENITY_TYPES);
        usort($amenities, fn($a, $b) => ($amenityOrder[$a->type] ?? 99) <=> ($amenityOrder[$b->type] ?? 99));
        $facilityOrder = array_flip(ClubInfrastructure::ALL_TYPES);
        usort($infrastructure, fn($a, $b) => ($facilityOrder[$a->type] ?? 99) <=> ($facilityOrder[$b->type] ?? 99));

        // SIP-0289 DEP-10: lazy-complete any seat repair whose timer has elapsed.
        $damageIncidents = StadiumDamageIncident::findUnresolvedForTeam((int) $team->id);
        $seatsReturned = 0;
        foreach ($damageIncidents as $incident) {
            if ($incident->status === StadiumDamageIncident::STATUS_REPAIRING && StadiumDamageService::checkAndCompleteRepair($incident)) {
                $seatsReturned += (int) $incident->seats_damaged;
            }
        }
        if ($seatsReturned > 0) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Repair complete: {seats} seats back in service.', ['seats' => number_format($seatsReturned, 0, ',', '.')]));
            return $this->refresh();
        }

        // SIP-0289 DEP-11.B: lazy-complete any building repair whose timer has elapsed.
        $buildingIncidents = ClubInfrastructureIncident::findUnresolvedForTeam((int) $team->id);
        $buildingsRepaired = [];
        foreach ($buildingIncidents as $incident) {
            if ($incident->status === ClubInfrastructureIncident::STATUS_REPAIRING && ClubInfrastructureIncidentService::checkAndCompleteRepair($incident)) {
                $buildingsRepaired[] = $incident->building->typeLabel();
            }
        }
        if ($buildingsRepaired) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Repair complete: {names} back in service.', ['names' => implode(', ', $buildingsRepaired)]));
            return $this->refresh();
        }
        $buildingIncidentsByBuilding = [];
        foreach ($buildingIncidents as $incident) {
            $buildingIncidentsByBuilding[(int) $incident->club_infrastructure_id] = $incident;
        }

        // SIP-0318: assets foreclosed after a loan default, each with its sale quote.
        $foreclosures = [];
        foreach (BankLoanCollateral::foreclosedForTeam((int) $team->id) as $collateral) {
            $foreclosures[] = [
                'collateral' => $collateral,
                'value' => ForeclosureService::saleValue($collateral),
                'debt' => (int) (BankLoan::find()->select('remaining_principal')->where(['id' => (int) $collateral->loan_id])->scalar() ?: 0),
            ];
        }

        return $this->render('view', [
            'team' => $team,
            'stadium' => $stadium,
            'amenities' => $amenities,
            'infrastructure' => $infrastructure,
            'damageIncidents' => $damageIncidents,
            'buildingIncidentsByBuilding' => $buildingIncidentsByBuilding,
            'foreclosures' => $foreclosures,
        ]);
    }

    /**
     * Upgrade stadium action.
     */
    public function actionUpgrade(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $stadium = Stadium::findOne(['team_id' => $team->id]);
        if (!$stadium) {
            throw new NotFoundHttpException(Yii::t('app', 'Stadium not found.'));
        }

        if ($stadium->isForeclosed()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Foreclosed by the bank: sell it to clear the debt.'));
        } elseif ($stadium->isUnderConstruction()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Construction already in progress. Completes in {days} days.', ['days' => $stadium->constructionDaysLeft()]));
        } elseif ($team->seasonUpgradesRemaining(\app\components\SeasonHelper::currentSeason(), Team::UPGRADE_GROUP_STADIUM) <= 0) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Season stadium upgrade limit reached (max {max} per season).', ['max' => Team::MAX_STADIUM_UPGRADES]));
        } elseif ($stadium->startConstruction()) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Construction started! Capacity will increase in {days} days.', ['days' => $stadium->constructionDaysLeft()]));
        } else {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget for upgrade. €{amount} required.', ['amount' => number_format($stadium->pendingUpgradeCost(), 0, ',', '.')]));
        }

        return $this->redirect(['view']);
    }

    /**
     * SIP-0293: pick between the standard (+5,000) and large (+10,000, randomly
     * discounted) expansion size for the next upgrade step. Does not spend
     * budget or start construction, only records the choice.
     */
    public function actionChooseExpansionSize(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $stadium = Stadium::findOne(['team_id' => $team->id]);
        if (!$stadium) {
            throw new NotFoundHttpException(Yii::t('app', 'Stadium not found.'));
        }

        $size = (int) Yii::$app->request->post('size');
        if (!in_array($size, [Stadium::EXPANSION_SIZE_STANDARD, Stadium::EXPANSION_SIZE_LARGE], true)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid expansion size.'));
        }

        if ($stadium->isUnderConstruction()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Construction already in progress. Completes in {days} days.', ['days' => $stadium->constructionDaysLeft()]));
        } elseif (!$stadium->chooseExpansionSize($size)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Unable to update expansion choice.'));
        }

        return $this->redirect(['view']);
    }

    /**
     * Update ticket price via AJAX or Form.
     */
    public function actionUpdatePrice(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['view']);
        }

        $stadium = Stadium::findOne(['team_id' => $team->id]);
        if (!$stadium) {
            return $this->redirect(['view']);
        }

        $prices = [];
        foreach (['ticket_price', 'friendly_ticket_price'] as $field) {
            $raw = Yii::$app->request->post($field, $stadium->$field);
            if ((!is_int($raw) && !is_string($raw)) || filter_var($raw, FILTER_VALIDATE_INT) === false) {
                throw new BadRequestHttpException(Yii::t('app', 'Invalid ticket price.'));
            }
            $prices[$field] = (int) $raw;
        }

        $stadium->ticket_price          = max(5, min(200, $prices['ticket_price']));
        $stadium->friendly_ticket_price = max(0, min(100, $prices['friendly_ticket_price']));
        if (!$stadium->save(false, ['ticket_price', 'friendly_ticket_price', 'updated_at'])) {
            throw new \RuntimeException('Unable to persist stadium ticket prices.');
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Prices updated: league €{comp} · friendly €{friendly}.', [
            'comp'     => $stadium->ticket_price,
            'friendly' => $stadium->friendly_ticket_price,
        ]));
        return $this->redirect(['view']);
    }

    /**
     * SIP-0163: rename the stadium for a fee, subject to a cooldown.
     */
    public function actionRename(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $stadium = Stadium::findOne(['team_id' => $team->id]);
        if (!$stadium) {
            throw new NotFoundHttpException(Yii::t('app', 'Stadium not found.'));
        }

        $rawName = $this->request->post('name', '');
        if (!is_string($rawName)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid stadium name.'));
        }
        $name = trim($rawName);

        if (mb_strlen($name) < 3 || mb_strlen($name) > 40 || !preg_match('/^[\p{L}\p{N}\s.\'\-&]+$/u', $name)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Stadium name must be between 3 and 40 characters.'));
        } elseif (($term = ContentModerationService::findBlockedTerm($name)) !== null) {
            // SIP-0207 Level 2: reject offensive stadium names and alert the admin.
            ContentModerationService::reportBlock(
                ['ok' => false, 'reason' => 'blocklist', 'category' => 'offensive', 'matched' => $term],
                ContentModerationService::FIELD_STADIUM_NAME,
                $name,
                (int) Yii::$app->user->id,
                (int) $team->id
            );
            Yii::$app->session->setFlash('error', Yii::t('app', 'Contains language that is not allowed.'));
        } elseif (!$stadium->canRename()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'You can rename your stadium again in {days} days.', ['days' => $stadium->renameCooldownRemainingDays()]));
        } elseif ($team->budget < $stadium->renameCost()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget. Required: €{amount}.', ['amount' => number_format($stadium->renameCost(), 0, ',', '.')]));
        } elseif ($stadium->rename($name, $team)) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Stadium renamed to {name}.', ['name' => $name]));
        }

        return $this->redirect(['view']);
    }

    /**
     * SIP-0164: repair an active stadium failure for a fee.
     */
    public function actionRepair(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $stadium = Stadium::findOne(['team_id' => $team->id]);
        if (!$stadium) {
            throw new NotFoundHttpException(Yii::t('app', 'Stadium not found.'));
        }

        if (!$stadium->failure_active) {
            return $this->redirect(['view']);
        } elseif ($stadium->isForeclosed()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Foreclosed by the bank: sell it to clear the debt.'));
        } elseif ($team->budget < $stadium->repairCost()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget. Required: €{amount}.', ['amount' => number_format($stadium->repairCost(), 0, ',', '.')]));
        } elseif ($stadium->repair($team)) {
            Yii::$app->session->setFlash('success', Yii::t('app', '{name} repaired.', ['name' => $stadium->typeLabel()]));
        }

        return $this->redirect(['view']);
    }

    /**
     * SIP-0289 DEP-10: start repairing a post-match seat damage incident.
     */
    public function actionStartDamageRepair(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $incident = StadiumDamageIncident::findOne([
            'id' => (int) Yii::$app->request->post('incident_id'),
            'team_id' => $team->id,
        ]);
        if ($incident === null) {
            throw new NotFoundHttpException(Yii::t('app', 'Damage incident not found.'));
        }

        $mode = (string) Yii::$app->request->post('mode', '');
        $quote = StadiumDamageService::quoteRepair($incident, $mode);

        if ($incident->status !== StadiumDamageIncident::STATUS_ACTIVE || $quote['cost'] <= 0) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Unable to start repair.'));
        } elseif ($team->budget < $quote['cost']) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget. Required: €{amount}.', ['amount' => number_format($quote['cost'], 0, ',', '.')]));
        } elseif (StadiumDamageService::startRepair($incident, $mode)) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Repair started: {seats} seats, back in {days} days.', ['seats' => $incident->seats_damaged, 'days' => $quote['days']]));
        } else {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Unable to start repair.'));
        }

        return $this->redirect(['view']);
    }

    /**
     * SIP-0289 DEP-11.B: start repairing an extraordinary building incident
     * (weather/equipment/water infiltration).
     */
    public function actionStartBuildingRepair(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $incident = ClubInfrastructureIncident::findOne([
            'id' => (int) Yii::$app->request->post('incident_id'),
            'team_id' => $team->id,
        ]);
        if ($incident === null) {
            throw new NotFoundHttpException(Yii::t('app', 'Building incident not found.'));
        }

        $mode = (string) Yii::$app->request->post('mode', '');
        $quote = ClubInfrastructureIncidentService::quoteRepair($incident, $mode);

        if ($incident->status !== ClubInfrastructureIncident::STATUS_ACTIVE || $quote['cost'] <= 0) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Unable to start repair.'));
        } elseif ($team->budget < $quote['cost']) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget. Required: €{amount}.', ['amount' => number_format($quote['cost'], 0, ',', '.')]));
        } elseif (ClubInfrastructureIncidentService::startRepair($incident, $mode)) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Repair started: {name}, back in {days} days.', ['name' => $incident->building->typeLabel(), 'days' => $quote['days']]));
        } else {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Unable to start repair.'));
        }

        return $this->redirect(['view']);
    }

    /**
     * SIP-0318: one-shot sale of an asset foreclosed after a loan default.
     */
    public function actionSellForeclosed(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $result = ForeclosureService::sell((int) $team->id, (int) Yii::$app->request->post('collateral_id'));
        Yii::$app->session->setFlash($result['ok'] ? 'success' : 'error', $result['message']);

        return $this->redirect(['view']);
    }
}
