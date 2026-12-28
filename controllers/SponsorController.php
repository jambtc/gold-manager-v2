<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\AuctionService;
use app\components\NewsService;
use app\components\SponsorService;
use app\models\MarketBid;
use app\models\NewsItem;
use app\models\Sponsor;
use Yii;
use app\models\Team;
use app\models\TeamSponsor;
use app\models\TeamTransaction;
use yii\data\Pagination;
use yii\filters\VerbFilter;
use yii\web\NotFoundHttpException;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\AccessControl;

class SponsorController extends Controller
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
                    'accept' => ['post'],
                    'sign' => ['post'],
                    'renew' => ['post'],
                    'terminate' => ['post'],
                ],
            ],
        ];
    }

    /**
     * Displays available and active sponsors.
     */
    public function actionIndex(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $activeSponsor = SponsorService::getActiveContractForTeam((int) $team->id);
        $offers = [];
        if (!$activeSponsor) {
            SponsorService::ensureOffersForTeam($team, 5);
            $offers = SponsorService::getActiveOffers((int) $team->id);
        }

        $prestige = SponsorService::computeTeamPrestige($team);

        // Issue #79: signed contracts and lapsed proposals in separate, paginated tabs.
        $historyTab = Yii::$app->request->get('history') === 'lapsed' ? 'lapsed' : 'contracts';
        $historyBase = TeamSponsor::find()
            ->where(['team_id' => $team->id])
            ->andWhere(['not in', 'status', [TeamSponsor::STATUS_OFFERED]]);
        $lapsed = TeamSponsor::lapsedOfferCondition();
        $historyCounts = [
            'contracts' => (int) (clone $historyBase)->andWhere(['not', $lapsed])->count(),
            'lapsed' => (int) (clone $historyBase)->andWhere($lapsed)->count(),
        ];
        $historyPagination = new Pagination([
            'totalCount' => $historyCounts[$historyTab],
            'pageSize' => 20,
            'pageSizeParam' => false,
        ]);
        $history = (clone $historyBase)
            ->andWhere($historyTab === 'lapsed' ? $lapsed : ['not', $lapsed])
            ->with('sponsor')
            ->orderBy(['signed_at' => SORT_DESC, 'id' => SORT_DESC])
            ->offset($historyPagination->offset)
            ->limit($historyPagination->limit)
            ->all();

        return $this->render('index', [
            'team' => $team,
            'activeSponsor' => $activeSponsor,
            'offers' => $offers,
            'history' => $history,
            'historyTab' => $historyTab,
            'historyCounts' => $historyCounts,
            'historyPagination' => $historyPagination,
            'prestige' => $prestige,
        ]);
    }

    public function actionAccept(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $result = SponsorService::acceptOffer((int) $team->id, $id);
        if (!$result) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Offer expired or not available.'));
            return $this->redirect(['index']);
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Sponsor contract signed: {name}', ['name' => $result->sponsor->name ?? '?']));
        return $this->redirect(['index']);
    }

    /**
     * Places/updates sponsor auction bid.
     */
    public function actionSign(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }
        $sponsor = Sponsor::findOne($id);
        if (!$sponsor) {
            throw new NotFoundHttpException();
        }

        $allowed = false;
        foreach (SponsorService::findAvailableSponsorsForTeam($team) as $offer) {
            if ((int) $offer->id === (int) $sponsor->id) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Sponsor not available for the current club level.'));
            return $this->redirect(['index']);
        }

        $offered = (int) Yii::$app->request->post('offered_fee', 0);
        if ($offered <= 0) {
            $offered = max(1000, (int) round((int) $sponsor->base_payment * 0.10));
        }
        if ((int) $team->budget < $offered) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget to place this sponsor offer.'));
            return $this->redirect(['index']);
        }

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_SPONSOR,
            (int) $sponsor->id,
            $offered
        );
        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'Sponsor offer sent: €{amount} (expires {date}).', [
                'amount' => number_format((int) $bid->bid_amount, 0, ',', '.'),
                'date'   => date('d/m H:i', (int) $bid->expires_at),
            ])
        );
        return $this->redirect(['index']);
    }

    public function actionRaiseOffer(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $sponsor = Sponsor::findOne($id);
        if (!$sponsor) throw new NotFoundHttpException();

        $existing = MarketBid::findOne([
            'team_id'       => (int) $team->id,
            'market_type'   => MarketBid::TYPE_SPONSOR,
            'market_ref_id' => (int) $sponsor->id,
            'status'        => MarketBid::STATUS_PENDING,
        ]);
        if (!$existing) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'No active bid to raise.'));
            return $this->redirect(['index']);
        }
        $base   = (int) $existing->bid_amount;
        $newBid = max($base + 1000, (int) round($base * 1.15));
        if ((int) $team->budget < $newBid) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget for bid raise.'));
            return $this->redirect(['index']);
        }

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_SPONSOR,
            (int) $sponsor->id,
            $newBid
        );
        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'Sponsor offer raised to €{amount}.', ['amount' => number_format((int) $bid->bid_amount, 0, ',', '.')])
        );
        return $this->redirect(['index']);
    }

    public function actionRenew(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        SponsorService::expireContracts(false);
        $active = SponsorService::getActiveContractForTeam((int) $team->id);
        if (!$active || !$active->sponsor) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'No active sponsor contract to renew.'));
            return $this->redirect(['index']);
        }

        $offered = (int) Yii::$app->request->post('offered_fee', 0);
        if ($offered <= 0) {
            $offered = max(1000, (int) round((int) $active->sponsor->base_payment * 0.10));
        }
        if ((int) $team->budget < $offered) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget to place this renewal offer.'));
            return $this->redirect(['index']);
        }

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_SPONSOR,
            (int) $active->sponsor_id,
            $offered
        );

        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'Sponsor renewal offer sent: €{amount} (expires {date}).', [
                'amount' => number_format((int) $bid->bid_amount, 0, ',', '.'),
                'date'   => date('d/m H:i', (int) $bid->expires_at),
            ])
        );
        return $this->redirect(['index']);
    }

    public function actionTerminate(): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        SponsorService::expireContracts(false);
        $active = SponsorService::getActiveContractForTeam((int) $team->id);
        if (!$active || !$active->sponsor) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'No active sponsor contract to terminate.'));
            return $this->redirect(['index']);
        }

        $name = $active->sponsor->name;
        $penalty = (int) round($active->sponsor->base_payment * 0.08);

        $active->status = TeamSponsor::STATUS_TERMINATED;
        $active->ends_at = time();
        $active->save(false, ['status', 'ends_at']);

        $team->budget -= $penalty;
        $team->save(false);
        TeamTransaction::log((int) $team->id, TeamTransaction::CAT_SPONSOR_PENALTY, -$penalty, sprintf('Penale rescissione sponsor %s', $name));

        NewsService::create(
            (int) $team->user_id,
            NewsItem::CAT_FINANCE,
            'X',
            Yii::t('app', 'Sponsor termination: {name}', ['name' => $name]),
            Yii::t('app', 'Contract ended early. Penalty €{amount}.', [
                'amount' => number_format($penalty, 0, ',', '.'),
            ]),
            Yii::$app->urlManager->createUrl(['/sponsor/index']),
            1
        );

        Yii::$app->session->setFlash('warning', Yii::t('app', 'Contract with {name} terminated. Penalty €{amount}', [
            'name'   => $name,
            'amount' => number_format($penalty, 0, ',', '.'),
        ]));
        return $this->redirect(['index']);
    }
}
