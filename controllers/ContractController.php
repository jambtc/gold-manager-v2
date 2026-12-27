<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\FormationAvailabilityService;
use app\components\NewsService;
use app\components\PlayerValuator;
use app\components\SeasonHelper;
use app\models\Contract;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use app\models\Transfer;
use app\models\TeamTransaction;
use app\models\WageDemand;
use Yii;
use yii\db\Exception;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * SIP-0127: Contract Renewal UI.
 */
class ContractController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => \yii\filters\AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs'  => [
                'class'   => \yii\filters\VerbFilter::class,
                'actions' => [
                    'renew' => ['post'],
                    'offer' => ['post'],
                    'terminate' => ['post'],
                ],
            ],
        ];
    }

    public function actionIndex(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $season = $this->currentSeason();

        $contracts = Contract::find()
            ->with('player')
            ->where(['team_id' => $team->id, 'status' => Contract::STATUS_ACTIVE])
            ->all();

        usort($contracts, static function (Contract $a, Contract $b): int {
            return ($a->season_end <=> $b->season_end) ?: strcmp($a->player->name ?? '', $b->player->name ?? '');
        });

        return $this->render('index', [
            'team'      => $team,
            'contracts' => $contracts,
            'season'    => $season,
        ]);
    }

    public function actionView(int $player_id): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $season = $this->currentSeason();

        $player = Player::findOne(['id' => $player_id, 'team_id' => $team->id]);
        if (!$player) {
            throw new NotFoundHttpException();
        }

        $contract = Contract::find()
            ->where(['player_id' => $player->id, 'team_id' => $team->id, 'status' => Contract::STATUS_ACTIVE])
            ->one();

        $activeTransfer = Transfer::find()
            ->where(['player_id' => $player->id])
            ->andWhere(['status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->andWhere(['transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->one();

        return $this->render('view', [
            'team'           => $team,
            'player'         => $player,
            'contract'       => $contract,
            'season'         => $season,
            'isMyPlayer'     => (int) $player->team_id === (int) $team->id,
            'loanMarketValue' => (int) $this->playerValuator()->marketValue($player),
            'activeTransfer' => $activeTransfer,
        ]);
    }

    public function actionRenew(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $season = $this->currentSeason();

        $playerId  = (int) Yii::$app->request->post('player_id', 0);
        $seasons   = (int) Yii::$app->request->post('seasons', 2);
        $newSalary = (int) Yii::$app->request->post('new_salary', 0);

        $seasons   = max(1, min(5, $seasons));
        $newSalary = max(0, $newSalary);

        $player = Player::findOne(['id' => $playerId, 'team_id' => $team->id]);
        if (!$player) {
            throw new NotFoundHttpException();
        }

        $contract = Contract::find()
            ->where(['player_id' => $playerId, 'team_id' => $team->id, 'status' => Contract::STATUS_ACTIVE])
            ->one();

        if (!$contract) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'No active contract found.'));
            return $this->redirect(['index']);
        }

        $marketSalary = (int) ($player->general_skill * 500 + $player->experience * 100);

        $activeDemand = WageDemand::find()
            ->where(['player_id' => $player->id, 'team_id' => (int) $team->id, 'status' => WageDemand::STATUS_PENDING])
            ->andWhere(['>', 'expires_at', time()])
            ->one();
        $wageDemandSalary = $activeDemand ? (int) $activeDemand->demanded_salary : null;

        [$minAccepted, $refusalReason] = Contract::calcMinAccepted($player, $marketSalary, $wageDemandSalary);

        if ($newSalary < $minAccepted) {
            $reasonMsg = match ($refusalReason) {
                'morale_very_unhappy' => Yii::t('app', '{name} is very unhappy and demands at least €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                'morale_unhappy'      => Yii::t('app', '{name} is unhappy and will not accept less than €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                'morale_chronic'      => Yii::t('app', '{name} has been unhappy for weeks and demands at least €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                'wage_demand'         => Yii::t('app', '{name} has an active wage demand and will not accept less than €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                default               => Yii::t('app', '{name} refused the offer (€{offered}/season). Minimum acceptable: €{min}.', ['name' => $player->name, 'offered' => number_format($newSalary, 0, ',', '.'), 'min' => number_format($minAccepted, 0, ',', '.')]),
            };
            NewsService::create(
                (int) Yii::$app->user->id,
                'contract',
                'NO',
                Yii::t('app', 'Contract renewal refused'),
                $reasonMsg,
                '/player/view?id=' . $player->id
            );
            Yii::$app->session->setFlash('warning', $reasonMsg);
            return $this->redirect(['index']);
        }

        // Accepted: expire old contract, create new one
        $contract->status     = Contract::STATUS_EXPIRED;
        $contract->save(false, ['status', 'updated_at']);

        $newContract              = new Contract();
        $newContract->player_id   = $playerId;
        $newContract->team_id     = (int) $team->id;
        $newContract->salary      = $newSalary;
        $newContract->season_start = $season + 1;
        $newContract->season_end  = $season + 1 + $seasons;
        $newContract->status      = Contract::STATUS_ACTIVE;
        $newContract->release_clause = null;
        $newContract->termination_fee = Contract::calcTerminationFee($newSalary, $seasons, 0.40);
        $newContract->save(false);

        // SIP-0165: any successful renewal closes a pending wage increase demand
        WageDemand::updateAll(
            ['status' => WageDemand::STATUS_ACCEPTED, 'updated_at' => time()],
            ['player_id' => $playerId, 'team_id' => (int) $team->id, 'status' => WageDemand::STATUS_PENDING]
        );

        // SIP-0131: morale +10 on renewal
        $player->morale = min(100, (int) $player->morale + 10);
        $player->morale_low_weeks = 0;
        $player->save(false, ['morale', 'morale_low_weeks', 'updated_at']);

        NewsService::create(
            (int) Yii::$app->user->id,
            'contract',
            'OK',
            Yii::t('app', 'Contract renewed'),
            Yii::t('app', '{name} signed a new {seasons}-season contract at €{salary}/season.', [
                'name'    => $player->name,
                'seasons' => $seasons,
                'salary'  => number_format($newSalary, 0, ',', '.'),
            ]),
            '/player/view?id=' . $player->id
        );

        Yii::$app->session->setFlash('success', Yii::t('app', '{name} renewed for {seasons} season(s) at €{salary}/season.', [
            'name'    => $player->name,
            'seasons' => $seasons,
            'salary'  => number_format($newSalary, 0, ',', '.'),
        ]));

        return $this->redirect(['index']);
    }

    public function actionOffer(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $season = $this->currentSeason();

        $playerId  = (int) Yii::$app->request->post('player_id', 0);
        $seasons   = (int) Yii::$app->request->post('seasons', 2);
        $newSalary = (int) Yii::$app->request->post('new_salary', 0);

        $seasons   = max(1, min(5, $seasons));
        $newSalary = max(0, $newSalary);

        $player = Player::findOne(['id' => $playerId, 'team_id' => $team->id]);
        if (!$player) {
            throw new NotFoundHttpException();
        }

        $active = Contract::find()
            ->where(['player_id' => $playerId, 'team_id' => $team->id, 'status' => Contract::STATUS_ACTIVE])
            ->one();
        if ($active) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Contract already active.'));
            return $this->redirect(['index']);
        }

        $marketSalary = (int) ($player->general_skill * 500 + $player->experience * 100);

        $activeDemand = WageDemand::find()
            ->where(['player_id' => $player->id, 'team_id' => (int) $team->id, 'status' => WageDemand::STATUS_PENDING])
            ->andWhere(['>', 'expires_at', time()])
            ->one();
        $wageDemandSalary = $activeDemand ? (int) $activeDemand->demanded_salary : null;

        [$minAccepted, $refusalReason] = Contract::calcMinAccepted($player, $marketSalary, $wageDemandSalary);

        if ($newSalary < $minAccepted) {
            $reasonMsg = match ($refusalReason) {
                'morale_very_unhappy' => Yii::t('app', '{name} is very unhappy and demands at least €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                'morale_unhappy'      => Yii::t('app', '{name} is unhappy and will not accept less than €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                'morale_chronic'      => Yii::t('app', '{name} has been unhappy for weeks and demands at least €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                'wage_demand'         => Yii::t('app', '{name} has an active wage demand and will not accept less than €{min}/season.', ['name' => $player->name, 'min' => number_format($minAccepted, 0, ',', '.')]),
                default               => Yii::t('app', '{name} refused the offer (€{offered}/season). Minimum acceptable: €{min}.', ['name' => $player->name, 'offered' => number_format($newSalary, 0, ',', '.'), 'min' => number_format($minAccepted, 0, ',', '.')]),
            };
            NewsService::create(
                (int) Yii::$app->user->id,
                'contract',
                'NO',
                Yii::t('app', 'Contract offer refused'),
                $reasonMsg,
                '/player/view?id=' . $player->id
            );
            Yii::$app->session->setFlash('warning', $reasonMsg);
            return $this->redirect(['index']);
        }

        $newContract               = new Contract();
        $newContract->player_id    = $playerId;
        $newContract->team_id      = (int) $team->id;
        $newContract->salary       = $newSalary;
        $newContract->season_start = $season;
        $newContract->season_end   = $season + $seasons;
        $newContract->status       = Contract::STATUS_ACTIVE;
        $newContract->release_clause = null;
        $newContract->termination_fee = Contract::calcTerminationFee($newSalary, $seasons, 0.40);
        $newContract->save(false);

        $player->morale = min(100, (int) $player->morale + 10);
        $player->morale_low_weeks = 0;
        $player->save(false, ['morale', 'morale_low_weeks', 'updated_at']);

        NewsService::create(
            (int) Yii::$app->user->id,
            'contract',
            'OK',
            Yii::t('app', 'Contract offered'),
            Yii::t('app', '{name} signed a new {seasons}-season contract at €{salary}/season.', [
                'name'    => $player->name,
                'seasons' => $seasons,
                'salary'  => number_format($newSalary, 0, ',', '.'),
            ]),
            '/player/view?id=' . $player->id
        );

        Yii::$app->session->setFlash('success', Yii::t('app', '{name} signed a new {seasons}-season contract at €{salary}/season.', [
            'name'    => $player->name,
            'seasons' => $seasons,
            'salary'  => number_format($newSalary, 0, ',', '.'),
        ]));

        return $this->redirect(['index']);
    }

    public function actionTerminate(int $player_id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $player = Player::findOne(['id' => $player_id, 'team_id' => $team->id]);
        if (!$player) {
            throw new NotFoundHttpException();
        }

        $contract = Contract::find()
            ->where(['player_id' => $player->id, 'team_id' => $team->id, 'status' => Contract::STATUS_ACTIVE])
            ->one();
        if (!$contract) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'No active contract found.'));
            return $this->redirect(['view', 'player_id' => $player->id]);
        }

        $season = $this->currentSeason();
        $fee = $contract->season_end <= $season ? 0 : $contract->currentTerminationFee($season);
        if ($fee > 0 && (int) $team->budget < $fee) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget. Termination fee: €{amount}.', [
                'amount' => number_format($fee, 0, ',', '.'),
            ]));
            return $this->redirect(['view', 'player_id' => $player->id]);
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            if ($fee > 0) {
                $team->budget = (int) $team->budget - $fee;
                $team->save(false, ['budget', 'updated_at']);
                TeamTransaction::log((int) $team->id, TeamTransaction::CAT_CONTRACT_TERMINATION, -$fee, sprintf('Rescissione contratto %s', $player->name));
            }

            $contract->status = Contract::STATUS_TERMINATED;
            $contract->save(false, ['status', 'updated_at']);

            // Cancel any active sale/loan listing — player is no longer owned
            Transfer::updateAll(
                ['status' => Transfer::STATUS_CANCELLED],
                ['player_id' => $player->id, 'status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE],
                 'transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]]
            );

            $player->team_id = null;
            $player->number = null;
            $player->save(false, ['team_id', 'number', 'updated_at']);
            FormationAvailabilityService::removePlayerFromFormations((int) $player->id);

            $marketValue = max(1000, (int) $this->playerValuator()->marketValue($player));
            $salaryAsk = max(1000, (int) $this->playerValuator()->suggestedSalary($player));
            $pool = PlayerPool::findOne(['player_id' => $player->id]) ?? new PlayerPool();
            $pool->player_id = (int) $player->id;
            $pool->asking_fee = $marketValue;
            $pool->salary_ask = $salaryAsk;
            $pool->available_since = time();
            $pool->expires_at = time() + (48 * 3600);
            if ($pool->hasAttribute('is_flash')) {
                $pool->is_flash = 0;
            }
            $pool->save(false);

            NewsService::create(
                (int) Yii::$app->user->id,
                'contract',
                'FIN',
                Yii::t('app', 'Contract terminated'),
                Yii::t('app', '{name} released. Termination fee paid: €{amount}.', [
                    'name' => $player->name,
                    'amount' => number_format($fee, 0, ',', '.'),
                ]),
                '/contract/index'
            );

            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw new Exception($e->getMessage(), [], (string) $e->getCode(), $e);
        }

        Yii::$app->session->setFlash('success', Yii::t('app', '{name} released. Termination fee paid: €{amount}.', [
            'name' => $player->name,
            'amount' => number_format($fee, 0, ',', '.'),
        ]));

        return $this->redirect(['index']);
    }

    private function currentSeason(): int
    {
        return SeasonHelper::currentLeagueSeason();
    }

    private function playerValuator(): PlayerValuator
    {
        return Yii::$app->has('playerValuator') ? Yii::$app->get('playerValuator') : new PlayerValuator();
    }
}
