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

        // Issue #78: the page shows the same minimum the renewal enforces.
        $demands = $this->activeWageDemands((int) $team->id, array_map(static fn (Contract $c): int => (int) $c->player_id, $contracts));
        $terms = [];
        foreach ($contracts as $contract) {
            if ($contract->player !== null) {
                $terms[(int) $contract->player_id] = Contract::renewalTerms(
                    $contract->player,
                    (int) $contract->salary,
                    $demands[(int) $contract->player_id] ?? null
                );
            }
        }

        return $this->render('index', [
            'team'      => $team,
            'contracts' => $contracts,
            'season'    => $season,
            'terms'     => $terms,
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

        // Issue #78: renewal caps the raise on the current salary, a new offer on the last one.
        $previousSalary = $contract !== null
            ? (int) $contract->salary
            : Contract::lastSalaryFor((int) $player->id, (int) $team->id);
        $demand = $this->activeWageDemands((int) $team->id, [(int) $player->id])[(int) $player->id] ?? null;
        $terms = Contract::renewalTerms($player, $previousSalary, $demand);

        return $this->render('view', [
            'team'           => $team,
            'player'         => $player,
            'contract'       => $contract,
            'season'         => $season,
            'terms'          => $terms,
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

        $wageDemandSalary = $this->activeWageDemands((int) $team->id, [(int) $player->id])[(int) $player->id] ?? null;

        // Issue #78: same terms as the renewal page, raise capped on the current salary.
        $terms = Contract::renewalTerms($player, (int) $contract->salary, $wageDemandSalary);
        $minAccepted = $terms['min'];

        if ($newSalary < $minAccepted) {
            $reasonMsg = $this->refusalMessage($terms['reason'], $player->name, $newSalary, $minAccepted);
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
        // Issue #108: from next season, for exactly $seasons seasons.
        $newContract->season_start = $season + 1;
        $newContract->season_end  = Contract::endSeasonFor($season + 1, $seasons);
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

        $wageDemandSalary = $this->activeWageDemands((int) $team->id, [(int) $player->id])[(int) $player->id] ?? null;

        // Issue #78: an expired contract still caps the raise on its last salary.
        $terms = Contract::renewalTerms($player, Contract::lastSalaryFor((int) $player->id, (int) $team->id), $wageDemandSalary);
        $minAccepted = $terms['min'];

        if ($newSalary < $minAccepted) {
            $reasonMsg = $this->refusalMessage($terms['reason'], $player->name, $newSalary, $minAccepted);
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
        // Issue #108: from the current season, counted, for exactly $seasons seasons.
        $newContract->season_start = $season;
        $newContract->season_end   = Contract::endSeasonFor($season, $seasons);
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
        // Issue #112: the last season pays its share too (no longer free).
        $fee = $contract->currentTerminationFee($season);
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

    /** Refusal text for a salary below Contract::renewalTerms()['min'], by reason. */
    private function refusalMessage(string $reason, string $name, int $offered, int $min): string
    {
        $params = ['name' => $name, 'offered' => number_format($offered, 0, ',', '.'), 'min' => number_format($min, 0, ',', '.')];

        return match ($reason) {
            'morale_very_unhappy' => Yii::t('app', '{name} is very unhappy and demands at least €{min}/season.', $params),
            'morale_unhappy'      => Yii::t('app', '{name} is unhappy and will not accept less than €{min}/season.', $params),
            'morale_chronic'      => Yii::t('app', '{name} has been unhappy for weeks and demands at least €{min}/season.', $params),
            'wage_demand'         => Yii::t('app', '{name} has an active wage demand and will not accept less than €{min}/season.', $params),
            'raise_cap'           => Yii::t('app', '{name} refused the offer (€{offered}/season). This time the minimum is €{min}/season (at most {factor}× the previous salary).', $params + ['factor' => Contract::maxRaiseFactorLabel()]),
            default               => Yii::t('app', '{name} refused the offer (€{offered}/season). Minimum acceptable: €{min}.', $params),
        };
    }

    /**
     * Issue #78: this used to be MIN(season) over every competition (including friendly and
     * admin_test rows stuck at season 1), so renewals and offers stamped season_start/season_end
     * from a season behind the real one. SeasonHelper::currentLeagueSeason() is the single source
     * of truth the rest of the app already uses (StaffController, TransferController).
     */
    private function currentSeason(): int
    {
        return SeasonHelper::currentLeagueSeason();
    }

    /**
     * Pending, unexpired wage demands of these players towards this team.
     *
     * @param int[] $playerIds
     * @return array<int, int> player_id => demanded salary
     */
    private function activeWageDemands(int $teamId, array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }

        return array_map('intval', WageDemand::find()
            ->select(['demanded_salary', 'player_id'])
            ->where(['player_id' => $playerIds, 'team_id' => $teamId, 'status' => WageDemand::STATUS_PENDING])
            ->andWhere(['>', 'expires_at', time()])
            ->indexBy('player_id')
            ->column());
    }

    private function playerValuator(): PlayerValuator
    {
        return Yii::$app->has('playerValuator') ? Yii::$app->get('playerValuator') : new PlayerValuator();
    }
}
