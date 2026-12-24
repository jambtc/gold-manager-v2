<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\AuctionService;
use app\components\FreeAgentAuctionService;
use app\components\SeasonHelper;
use app\components\MultiplayerSyncService;
use app\components\ScoutingService;
use app\components\NotificationService;
use app\components\TelegramService;
use app\components\TransferNotificationService;
use app\components\TransferOfferBudgetService;
use app\components\TransferWindowService;
use app\models\MarketBid;
use app\models\NewsItem;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class TransferController extends Controller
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
                'class' => VerbFilter::class,
                'actions' => [
                    'list-player' => ['post'],
                    'bid' => ['post'],
                    'make-offer' => ['post'],
                    'accept-offer' => ['post'],
                    'reject-offer' => ['post'],
                    'delist' => ['post'],
                    'sign-free-agent' => ['post'],
                    'withdraw-bid'    => ['post'],
                ],
            ],
        ];
    }

    /**
     * Transfer market listing (single list: listed players + free agents).
     */
    public function actionMarket(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        // SIP-0251 pattern: this page runs a dozen+ queries (listings, pool, offers sent/received,
        // bid history, auction history, listing history) — in dev, yii2-debug logs every one of
        // them for the toolbar until the request ends, which exhausts the 128M memory_limit even
        // though the actual data volume here is small. Same fix already used for admin heavy ops.
        return \app\components\HeavyRequestGuard::run(function () use ($team) {
        \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'market_check');
        \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'market');
        $this->expireStaleOffers();
        (new TransferOfferBudgetService())->reconcileForTeam((int) $team->id);

        $search      = (string) Yii::$app->request->get('q', '');
        $pos         = strtoupper((string) Yii::$app->request->get('pos', ''));
        $minOverall  = max(0, min(99, (int) Yii::$app->request->get('min_ovr', 0)));
        $listingType = in_array(Yii::$app->request->get('type'), ['free', 'sale', 'loan'], true)
            ? Yii::$app->request->get('type') : 'all';
        $perPage  = 20;
        $activeTab = in_array(Yii::$app->request->get('tab'), ['listed','offers','mine'], true)
            ? Yii::$app->request->get('tab')
            : 'listed';

        $listedQuery = Transfer::find()
            ->alias('t')
            ->where(['t.status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->andWhere(['t.transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->innerJoin(['p' => Player::tableName()], 'p.id = t.player_id')
            ->with(['player', 'fromTeam']);

        if ($search !== '') {
            $listedQuery->andWhere(['like', 'p.name', $search]);
        }
        if ($pos !== '') {
            $listedQuery->andWhere(['p.position' => $pos]);
        }
        if ($listingType === 'sale') {
            $listedQuery->andWhere(['t.transfer_type' => Transfer::TYPE_SALE]);
        } elseif ($listingType === 'loan') {
            $listedQuery->andWhere(['t.transfer_type' => Transfer::TYPE_LOAN]);
        }
        // Safety cap: the active listed/bid market keeps growing with the league and has no
        // retention job yet (SIP-0299 only covers account data, not expired transfers/offers).
        // Without a cap this eager ->with() fetch is unbounded and repeats actionLoans()'s crash
        // once the active count outgrows HeavyRequestGuard's 512M ceiling.
        $queryCap = 10000;
        $transfers = $listingType === 'free' ? [] : $listedQuery->orderBy(['t.listed_at' => SORT_DESC])->limit($queryCap)->all();
        if ($minOverall > 0) {
            $transfers = array_values(array_filter(
                $transfers,
                static fn(Transfer $transfer): bool => $transfer->player->getNaturalOverall() >= $minOverall
            ));
        }
        $poolQuery = PlayerPool::find()
            ->alias('pp')
            ->innerJoin(['p' => Player::tableName()], 'p.id = pp.player_id')
            ->where(['p.team_id' => null])
            ->andWhere(['>', 'pp.expires_at', time()])
            ->with(['player']);
        if ($search !== '') {
            $poolQuery->andWhere(['like', 'p.name', $search]);
        }
        if ($pos !== '') {
            $poolQuery->andWhere(['p.position' => $pos]);
        }
        $poolPlayers = in_array($listingType, ['sale', 'loan'], true) ? [] : $poolQuery->orderBy([
            'pp.expires_at' => SORT_ASC,
            'pp.id' => SORT_ASC,
        ])->all();
        if ($minOverall > 0) {
            $poolPlayers = array_values(array_filter(
                $poolPlayers,
                static fn(PlayerPool $entry): bool => $entry->player->getNaturalOverall() >= $minOverall
            ));
        }
        usort($poolPlayers, static function (PlayerPool $a, PlayerPool $b): int {
            $ea = (int) ($a->expires_at ?? 0);
            $eb = (int) ($b->expires_at ?? 0);
            if ($ea !== $eb) {
                return $ea <=> $eb;
            }
            $oa = $a->player ? (int) $a->player->getNaturalOverall() : 0;
            $ob = $b->player ? (int) $b->player->getNaturalOverall() : 0;
            if ($oa !== $ob) {
                return $ob <=> $oa;
            }
            return ((int) $a->id) <=> ((int) $b->id);
        });
        $marketBidRows = MarketBid::find()
            ->where([
                'team_id' => (int) $team->id,
                'status' => MarketBid::STATUS_PENDING,
            ])
            ->andWhere(['market_type' => MarketBid::transferMarketTypes()])
            ->all();
        $marketBidMap = [];
        foreach ($marketBidRows as $row) {
            $marketBidMap[(int) $row->market_ref_id] = $row;
        }

        $resolvedAuctionBidsQuery = MarketBid::find()
            ->where(['team_id' => (int) $team->id])
            ->andWhere(['market_type' => MarketBid::transferMarketTypes()])
            ->andWhere(['status' => [MarketBid::STATUS_WON, MarketBid::STATUS_LOST, MarketBid::STATUS_CANCELLED]])
            ->orderBy(['resolved_at' => SORT_DESC, 'updated_at' => SORT_DESC]);
        $auctionHistoryPerPage = 20;
        $auctionHistoryTotal = (int) (clone $resolvedAuctionBidsQuery)->count();
        $auctionHistoryPages = max(1, (int) ceil($auctionHistoryTotal / $auctionHistoryPerPage));
        $auctionHistoryPage = max(1, min($auctionHistoryPages, (int) Yii::$app->request->get('auction-history-page', 1)));
        $resolvedAuctionBids = $resolvedAuctionBidsQuery
            ->limit($auctionHistoryPerPage)
            ->offset(($auctionHistoryPage - 1) * $auctionHistoryPerPage)
            ->all();

        $marketRows = [];
        foreach ($transfers as $transfer) {
            $player = $transfer->player;
            if (!$player) {
                continue;
            }
            $marketRows[] = [
                'kind' => 'listed',
                'player' => $player,
                'transfer' => $transfer,
                'marketEntry' => null,
                'isOwn' => (bool) ($team && (int) $transfer->from_team_id === (int) $team->id),
                'team' => $transfer->fromTeam,
                'askingFee' => (int) ($transfer->asking_fee ?: $transfer->fee),
                'salaryAsk' => null,
                'expiresAt' => (int) ($transfer->expires_at ?: 0),
                'interestedClubs' => (int) $transfer->interested_clubs,
                'rivalBidAmount' => $transfer->rival_bid_amount !== null ? (int) $transfer->rival_bid_amount : null,
                'isFlash' => false,
                'sortGroup' => 1,
                'sortTs' => (int) ($transfer->listed_at ?? 0),
            ];
        }
        foreach ($poolPlayers as $marketEntry) {
            $player = $marketEntry->player;
            if (!$player) {
                continue;
            }
            $marketRows[] = [
                'kind' => 'market',
                'player' => $player,
                'transfer' => null,
                'marketEntry' => $marketEntry,
                'isOwn' => false,
                'team' => null,
                'askingFee' => (int) $marketEntry->asking_fee,
                'salaryAsk' => (int) $marketEntry->salary_ask,
                'expiresAt' => (int) $marketEntry->expires_at,
                'interestedClubs' => 0,
                'rivalBidAmount' => null,
                'isFlash' => (bool) $marketEntry->is_flash,
                'sortGroup' => (bool) $marketEntry->is_flash ? -1 : 0, // flash floats to top
                'sortTs' => (int) $marketEntry->expires_at,
            ];
        }
        // Rows the user already bid on float to the top within their group.
        $bidRefIds = array_keys($marketBidMap);
        usort($marketRows, static function (array $a, array $b) use ($bidRefIds): int {
            $ga = (int) ($a['sortGroup'] ?? 99);
            $gb = (int) ($b['sortGroup'] ?? 99);
            if ($ga !== $gb) {
                return $ga <=> $gb;
            }
            $hasBidA = (int) in_array((int) ($a['marketEntry']?->id ?? 0), $bidRefIds, true);
            $hasBidB = (int) in_array((int) ($b['marketEntry']?->id ?? 0), $bidRefIds, true);
            if ($hasBidA !== $hasBidB) {
                return $hasBidB <=> $hasBidA; // bid rows first
            }
            $tsa = (int) ($a['sortTs'] ?? 0);
            $tsb = (int) ($b['sortTs'] ?? 0);
            if ($ga === 0) {
                return $tsa <=> $tsb; // free-agent auctions: earliest expiry first
            }
            return $tsb <=> $tsa; // listed transfers: newest first
        });

        $marketTotal = count($marketRows);
        $marketPage = max(1, (int) Yii::$app->request->get('page', 1));
        $marketPages = max(1, (int) ceil($marketTotal / $perPage));
        if ($marketPage > $marketPages) {
            $marketPage = $marketPages;
        }
        $marketRows = array_slice($marketRows, ($marketPage - 1) * $perPage, $perPage);

        // SIP-0302: current highest bid of the visible free agents and of the club's own auctions.
        $auctionPoolIds = array_keys($marketBidMap);
        foreach ($marketRows as $row) {
            if ($row['marketEntry'] !== null) {
                $auctionPoolIds[] = (int) $row['marketEntry']->id;
            }
        }
        $auctionHighestBids = FreeAgentAuctionService::highestAmounts(array_values(array_unique($auctionPoolIds)));

        $myOffersSent = TransferOffer::find()
            ->where(['from_team_id' => $team->id])
            ->andWhere(['status' => TransferOffer::STATUS_PENDING])
            ->with(['player', 'transfer', 'toTeam'])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(50)
            ->all();

        $myOfferHistoryQuery = TransferOffer::find()
            ->where(['from_team_id' => (int) $team->id])
            ->andWhere(['status' => [
                TransferOffer::STATUS_ACCEPTED,
                TransferOffer::STATUS_REJECTED,
                TransferOffer::STATUS_WITHDRAWN,
            ]])
            ->with(['player', 'transfer', 'toTeam'])
            ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC]);
        $offerHistoryPerPage = 20;
        $offerHistoryTotal = (int) (clone $myOfferHistoryQuery)->count();
        $offerHistoryPages = max(1, (int) ceil($offerHistoryTotal / $offerHistoryPerPage));
        $offerHistoryPage = max(1, min($offerHistoryPages, (int) Yii::$app->request->get('offer-history-page', 1)));
        $myOfferHistory = $myOfferHistoryQuery
            ->limit($offerHistoryPerPage)
            ->offset(($offerHistoryPage - 1) * $offerHistoryPerPage)
            ->all();

        // Map transfer_id → my pending TransferOffer (for in-list bid state display)
        $myTransferOfferMap = [];
        foreach ($myOffersSent as $o) {
            if ($o->transfer_id && $o->status === TransferOffer::STATUS_PENDING) {
                $myTransferOfferMap[(int) $o->transfer_id] = $o;
            }
        }

        $incomingOffers = TransferOffer::find()
            ->where(['to_team_id' => $team->id, 'status' => TransferOffer::STATUS_PENDING])
            ->with(['player', 'transfer', 'fromTeam'])
            ->orderBy(['expires_at' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $incomingOfferCountByTransfer = [];
        foreach ($incomingOffers as $incomingOffer) {
            $transferId = (int) $incomingOffer->transfer_id;
            $incomingOfferCountByTransfer[$transferId] = ($incomingOfferCountByTransfer[$transferId] ?? 0) + 1;
        }

        $myListings = Transfer::find()
            ->alias('t')
            ->where(['t.from_team_id' => (int) $team->id])
            ->andWhere(['t.transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->andWhere(['t.status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->with(['player'])
            ->orderBy(['t.listed_at' => SORT_DESC])
            ->all();

        $myListingsHistoryQuery = Transfer::find()
            ->alias('t')
            ->where(['t.from_team_id' => (int) $team->id])
            ->andWhere(['t.transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->andWhere(['t.status' => [Transfer::STATUS_EXPIRED, Transfer::STATUS_COMPLETED, Transfer::STATUS_CANCELLED]])
            ->with(['player'])
            ->orderBy(['t.resolved_at' => SORT_DESC, 't.listed_at' => SORT_DESC]);
        $historyPerPage = 20;
        $historyTotal = (int) (clone $myListingsHistoryQuery)->count();
        $historyPages = max(1, (int) ceil($historyTotal / $historyPerPage));
        $historyPage = max(1, min($historyPages, (int) Yii::$app->request->get('history-page', 1)));
        $myListingsHistory = $myListingsHistoryQuery
            ->limit($historyPerPage)
            ->offset(($historyPage - 1) * $historyPerPage)
            ->all();

        // Minimum days for a scout report (worst-case scout efficiency = 0 → 7 days)
        $scoutEff = ScoutingService::getScoutEfficiency((int) $team->id);
        $scoutMinDays = (int) ceil(7 - $scoutEff / 20); // same formula as ScoutingService::queueReport

        return $this->render('market', [
            'team'           => $team,
            'marketRows'     => $marketRows,
            'myOffersSent'   => $myOffersSent,
            'myOfferHistory' => $myOfferHistory,
            'offerHistoryTotal' => $offerHistoryTotal,
            'offerHistoryPage' => $offerHistoryPage,
            'offerHistoryPages' => $offerHistoryPages,
            'incomingOffers' => $incomingOffers,
            'incomingOfferCountByTransfer' => $incomingOfferCountByTransfer,
            'pendingCount'   => count($incomingOffers),
            'valuator'       => Yii::$app->playerValuator,
            'q'              => $search,
            'pos'            => $pos,
            'minOverall'     => $minOverall,
            'listingType'    => $listingType,
            'windowOpen'     => TransferWindowService::isOpen(null, (int) $team->id),
            'nextOpenAt'     => TransferWindowService::nextOpeningTimestamp(null, (int) $team->id),
            'windowBounds'   => TransferWindowService::getActiveWindowBounds(null, (int) $team->id),
            'activeTab'      => $activeTab,
            'marketBidMap'   => $marketBidMap,
            'auctionHighestBids' => $auctionHighestBids,
            'myAuctionBids'        => $marketBidRows,
            'resolvedAuctionBids'  => $resolvedAuctionBids,
            'auctionHistoryTotal'  => $auctionHistoryTotal,
            'auctionHistoryPage'   => $auctionHistoryPage,
            'auctionHistoryPages'  => $auctionHistoryPages,
            'myTransferOfferMap'   => $myTransferOfferMap,
            'myListings'           => $myListings,
            'myListingsHistory'    => $myListingsHistory,
            'historyTotal'         => $historyTotal,
            'historyPage'          => $historyPage,
            'historyPages'         => $historyPages,
            'scoutMinDays'         => $scoutMinDays,
            'perPage'              => $perPage,
            'marketTotal'    => $marketTotal,
            'marketPage'     => $marketPage,
            'marketPages'    => $marketPages,
        ]);
        });
    }

    /**
     * Manager-owned listing detail with all concrete offers received.
     */
    public function actionListing(int $id): string
    {
        $team = $this->currentTeam();
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $this->expireStaleOffers();
        $transfer = Transfer::find()
            ->where(['id' => $id, 'from_team_id' => (int) $team->id])
            ->andWhere(['transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->with(['player'])
            ->one();
        if (!$transfer || !$transfer->player) {
            throw new NotFoundHttpException(Yii::t('app', 'Listing not found.'));
        }
        (new TransferOfferBudgetService())->reconcileTransfer((int) $transfer->id);

        $offers = TransferOffer::find()
            ->where(['transfer_id' => (int) $transfer->id])
            ->with(['fromTeam'])
            ->all();
        usort($offers, static function (TransferOffer $a, TransferOffer $b): int {
            $aPending = $a->status === TransferOffer::STATUS_PENDING ? 1 : 0;
            $bPending = $b->status === TransferOffer::STATUS_PENDING ? 1 : 0;
            if ($aPending !== $bPending) {
                return $bPending <=> $aPending;
            }
            if ((int) $a->offered_fee !== (int) $b->offered_fee) {
                return (int) $b->offered_fee <=> (int) $a->offered_fee;
            }
            return (int) $b->created_at <=> (int) $a->created_at;
        });

        $pendingOffers = array_values(array_filter(
            $offers,
            static fn(TransferOffer $offer): bool =>
                $offer->status === TransferOffer::STATUS_PENDING
                && (int) $offer->expires_at > time()
        ));

        return $this->render('listing', [
            'team' => $team,
            'transfer' => $transfer,
            'player' => $transfer->player,
            'offers' => $offers,
            'pendingOffers' => $pendingOffers,
            'windowOpen' => TransferWindowService::isOpen(null, (int) $team->id),
        ]);
    }

    /**
     * Dedicated loan market.
     */
    public function actionLoans(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'market_check');
        \app\components\WeeklyMissionService::increment((int) Yii::$app->user->id, 'market');
        $this->expireStaleOffers();

        $search   = (string) Yii::$app->request->get('q', '');
        $pos      = strtoupper((string) Yii::$app->request->get('pos', ''));
        $minSkill = (int) Yii::$app->request->get('min_skill', 0);
        $maxFee   = (int) Yii::$app->request->get('max_fee', 0);
        $maxAge   = (int) Yii::$app->request->get('max_age', 0);
        $perPage  = 20;
        // Le inserzioni scadute si accumulano (SIP-0299, non ancora applicata): senza un tetto
        // la query carica in memoria ogni riga attiva (migliaia) ed esaurisce il memory_limit.
        $queryCap = 500;

        $loanQuery = Transfer::find()
            ->alias('t')
            ->where(['t.status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->andWhere(['t.transfer_type' => Transfer::TYPE_LOAN])
            ->andWhere(['<>', 't.from_team_id', (int) $team->id])
            ->innerJoin(['p' => Player::tableName()], 'p.id = t.player_id');

        if ($search !== '') {
            $loanQuery->andWhere(['like', 'p.name', $search]);
        }
        if ($pos !== '') {
            $loanQuery->andWhere(['p.position' => $pos]);
        }
        if ($maxFee > 0) {
            $loanQuery->andWhere(['<=', 'COALESCE(t.asking_fee, t.fee)', $maxFee]);
        }
        if ($maxAge > 0) {
            $loanQuery->andWhere(['<=', 'p.age', $maxAge]);
        }

        $loanTotal = (int) (clone $loanQuery)->count();

        $loanTransfers = (clone $loanQuery)
            ->with(['player', 'fromTeam'])
            ->orderBy(['t.listed_at' => SORT_DESC])
            ->limit($queryCap)
            ->all();
        if ($minSkill > 0) {
            $loanTransfers = array_values(array_filter($loanTransfers, static function (Transfer $t) use ($minSkill): bool {
                return $t->player !== null && (int) $t->player->getNaturalOverall() >= $minSkill;
            }));
        }

        $loanRows = [];
        foreach ($loanTransfers as $transfer) {
            $player = $transfer->player;
            if (!$player) {
                continue;
            }
            $loanRows[] = [
                'player' => $player,
                'transfer' => $transfer,
                'team' => $transfer->fromTeam,
                'askingFee' => (int) ($transfer->asking_fee ?: $transfer->fee),
                'salaryAsk' => (int) $transfer->proposed_salary,
                'expiresAt' => (int) ($transfer->loan_ends_at ?: 0),
                'sortTs' => (int) ($transfer->listed_at ?? 0),
            ];
        }
        $loanRows = array_slice($loanRows, 0, $perPage);

        // SIP-0172 #8: the loan market must never permanently show zero
        // results. Top it up from CPU squad surplus and rebuild the rows.
        $minResults = max(0, (int) (getenv('GM_LOAN_MARKET_MIN_RESULTS') ?: 5));
        if (count($loanRows) < $minResults) {
            $generated = \app\components\LoanMarketScoutingService::generateCandidates($minResults - count($loanRows));
            if ($generated > 0) {
                $loanTotal = (int) (clone $loanQuery)->count();
                $loanTransfers = (clone $loanQuery)
                    ->with(['player', 'fromTeam'])
                    ->orderBy(['t.listed_at' => SORT_DESC])
                    ->limit($queryCap)
                    ->all();
                if ($minSkill > 0) {
                    $loanTransfers = array_values(array_filter($loanTransfers, static function (Transfer $t) use ($minSkill): bool {
                        return $t->player !== null && (int) $t->player->getNaturalOverall() >= $minSkill;
                    }));
                }

                $loanRows = [];
                foreach ($loanTransfers as $transfer) {
                    $player = $transfer->player;
                    if (!$player) {
                        continue;
                    }
                    $loanRows[] = [
                        'player' => $player,
                        'transfer' => $transfer,
                        'team' => $transfer->fromTeam,
                        'askingFee' => (int) ($transfer->asking_fee ?: $transfer->fee),
                        'salaryAsk' => (int) $transfer->proposed_salary,
                        'expiresAt' => (int) ($transfer->loan_ends_at ?: 0),
                        'sortTs' => (int) ($transfer->listed_at ?? 0),
                    ];
                }
                $loanRows = array_slice($loanRows, 0, $perPage);
            }
        }

        $myLoanListings = Transfer::find()
            ->alias('t')
            ->where(['t.from_team_id' => (int) $team->id, 't.transfer_type' => Transfer::TYPE_LOAN])
            ->andWhere(['t.status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->innerJoin(['p' => Player::tableName()], 'p.id = t.player_id')
            ->with(['player', 'fromTeam'])
            ->orderBy(['t.listed_at' => SORT_DESC])
            ->all();

        $incomingLoanOffers = TransferOffer::find()
            ->alias('o')
            ->innerJoin(['t' => Transfer::tableName()], 't.id = o.transfer_id')
            ->where(['o.to_team_id' => (int) $team->id, 'o.status' => TransferOffer::STATUS_PENDING, 't.transfer_type' => Transfer::TYPE_LOAN])
            ->with(['player', 'transfer', 'fromTeam'])
            ->orderBy(['o.expires_at' => SORT_ASC, 'o.id' => SORT_ASC])
            ->all();

        $borrowedTransfers = Transfer::find()
            ->alias('t')
            ->where(['t.transfer_type' => Transfer::TYPE_LOAN, 't.status' => Transfer::STATUS_COMPLETED, 't.to_team_id' => (int) $team->id])
            ->andWhere(['>', 't.loan_ends_at', time()])
            ->with(['player', 'fromTeam', 'toTeam'])
            ->orderBy(['t.loan_ends_at' => SORT_ASC, 't.id' => SORT_ASC])
            ->all();

        $myLoanOffersSent = TransferOffer::find()
            ->alias('o')
            ->innerJoin(['t' => Transfer::tableName()], 't.id = o.transfer_id')
            ->where(['o.from_team_id' => (int) $team->id, 't.transfer_type' => Transfer::TYPE_LOAN])
            ->with(['player', 'transfer', 'toTeam'])
            ->orderBy(['o.created_at' => SORT_DESC])
            ->limit(20)
            ->all();

        return $this->render('loans', [
            'team' => $team,
            'loanRows' => $loanRows,
            'myLoanListings' => $myLoanListings,
            'incomingLoanOffers' => $incomingLoanOffers,
            'borrowedTransfers' => $borrowedTransfers,
            'myLoanOffersSent' => $myLoanOffersSent,
            'valuator' => Yii::$app->playerValuator,
            'q' => $search,
            'pos' => $pos,
            'minSkill' => $minSkill,
            'maxFee' => $maxFee,
            'maxAge' => $maxAge,
            'loanTotal' => $loanTotal,
            'pendingCount' => count($incomingLoanOffers),
        ]);
    }

    /**
     * Lists a player from your squad on the market.
     */
    public function actionListPlayer(): Response
    {
        $id = (int) (Yii::$app->request->post('id') ?: Yii::$app->request->get('id'));
        $transferType = (string) Yii::$app->request->post('transfer_type', Transfer::TYPE_SALE);
        if (!in_array($transferType, [Transfer::TYPE_SALE, Transfer::TYPE_LOAN], true)) {
            $transferType = Transfer::TYPE_SALE;
        }

        if ($transferType === Transfer::TYPE_SALE && !$this->assertWindowOpen()) {
            return $this->redirect(['market']);
        }

        $team = $this->currentTeam();
        $player = Player::findOne($id);
        if (!$team || !$player) {
            throw new NotFoundHttpException(Yii::t('app', 'Player not found.'));
        }
        if ((int) $player->team_id !== (int) $team->id) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'You cannot sell a player who does not belong to you.'));
            return $this->redirect(['/team/view']);
        }

        $alreadyListed = Transfer::find()
            ->where(['player_id' => $player->id])
            ->andWhere(['status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->exists();
        if ($alreadyListed) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Player already on the market.'));
            return $this->redirect(['market']);
        }

        // 48h cooldown after manual delist without sale
        $cooldown = Yii::$app->db->createCommand(
            'SELECT unlocks_at FROM {{%transfer_cooldown}} WHERE player_id=:pid',
            [':pid' => $player->id]
        )->queryScalar();
        if ($cooldown && strtotime($cooldown) > time()) {
            $remaining = ceil((strtotime($cooldown) - time()) / 3600);
            Yii::$app->session->setFlash('error', Yii::t('app', 'Player in cooldown: you can re-list in {hours}h.', ['hours' => $remaining]));
            return $this->redirect(['market']);
        }

        $askingFee = (int) Yii::$app->request->post('asking_fee', 0);
        if ($askingFee <= 0) {
            $askingFee = (int) Yii::$app->playerValuator->marketValue($player);
        }

        // SIP-0078: loan-specific validation
        $loanEndsAt = null;
        $loanSeasons = 1;
        if ($transferType === Transfer::TYPE_LOAN) {
            $loanSeasons = (int) Yii::$app->request->post('loan_seasons', 1);
            if ($loanSeasons < 1 || $loanSeasons > 2) {
                Yii::$app->session->setFlash('error', Yii::t('app', 'Loan duration must be 1 or 2 seasons.'));
                return $this->redirect(['market']);
            }
            $loanDays = $loanSeasons * \app\components\SeasonHelper::seasonDays();
            $loanEndsAt = time() + $loanDays * 86400;

            // Fee must be 5–50% of market value
            $marketValue = (int) Yii::$app->playerValuator->marketValue($player);
            if ($marketValue > 0) {
                $feePercent = $askingFee / $marketValue * 100;
                if ($feePercent < 5 || $feePercent > 50) {
                    Yii::$app->session->setFlash('error', Yii::t('app', 'Loan fee must be between 5% and 50% of market value (€{min}–€{max}).', [
                        'min' => number_format((int) ($marketValue * 0.05), 0, ',', '.'),
                        'max' => number_format((int) ($marketValue * 0.50), 0, ',', '.'),
                    ]));
                    return $this->redirect(['market']);
                }
            }
        }

        $transfer = new Transfer();
        $transfer->player_id = (int) $player->id;
        $transfer->from_team_id = (int) $team->id;
        $transfer->fee = $askingFee;
        $transfer->asking_fee = $askingFee;
        $transfer->proposed_salary = (int) Yii::$app->playerValuator->suggestedSalary($player);
        $transfer->status = Transfer::STATUS_LISTED;
        $transfer->transfer_type = $transferType;
        $transfer->loan_return_season = $transferType === Transfer::TYPE_LOAN ? $this->currentSeason() + $loanSeasons : null;
        $transfer->loan_ends_at = $loanEndsAt;
        $transfer->listed_at = time();
        $listingDays = Transfer::listingDays();
        $transfer->expires_at = time() + $listingDays * 86400;
        $transfer->save(false);

        // SIP-0104: simulate rival interest when player hits the market
        \app\components\RivalBidService::onPlayerListed($transfer);

        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', '{name} is on the market at €{fee}.', [
                'name' => $player->name,
                'fee'  => number_format($askingFee, 0, ',', '.'),
            ])
        );
        return $this->redirect(['market']);
    }

    /**
     * Legacy buy button: mapped to offer flow with asking price.
     */
    public function actionBid(int $id): Response
    {
        $transfer = Transfer::findOne($id);
        if (!$transfer) {
            throw new NotFoundHttpException(Yii::t('app', 'Offer invalid or expired.'));
        }
        $offered = (int) ($transfer->asking_fee ?: $transfer->fee);
        return $this->createOrUpdateOffer($transfer, $offered);
    }

    /**
     * Creates/updates an offer for listed transfer.
     */
    public function actionMakeOffer(int $id): Response
    {
        $transfer = Transfer::findOne($id);
        if (!$transfer) {
            throw new NotFoundHttpException(Yii::t('app', 'Transfer not found.'));
        }
        $offered = (int) Yii::$app->request->post('offered_fee', 0);
        if ($offered <= 0) {
            $offered = (int) ($transfer->asking_fee ?: $transfer->fee);
        }
        return $this->createOrUpdateOffer($transfer, $offered);
    }

    /**
     * Seller accepts one pending offer.
     */
    public function actionAcceptOffer(int $id): Response
    {
        $team = $this->currentTeam();
        $offer = TransferOffer::findOne($id);
        if (!$team || !$offer) {
            throw new NotFoundHttpException(Yii::t('app', 'Offer not found.'));
        }
        $detailRoute = ['listing', 'id' => (int) $offer->transfer_id];

        if ((int) $offer->to_team_id !== (int) $team->id) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Offer not within your jurisdiction.'));
            return $this->redirect(['market']);
        }
        if ($offer->status !== TransferOffer::STATUS_PENDING || (int) $offer->expires_at <= time()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Offer no longer valid.'));
            return $this->redirect($detailRoute);
        }

        $transfer = $offer->transfer;
        if (!$transfer || !in_array($transfer->status, [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE], true)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Transfer not acceptable.'));
            return $this->redirect($detailRoute);
        }
        if ($transfer->transfer_type === Transfer::TYPE_SALE && !$this->assertWindowOpen()) {
            return $this->redirect($detailRoute);
        }
        if (!MultiplayerSyncService::ensureOnce('transfer.accept-offer.' . $id, 45)) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Request already processed.'));
            return $this->redirect($detailRoute);
        }

        $lockToken = MultiplayerSyncService::acquireLock('transfer.accept.' . (int) $offer->transfer_id, 20);
        if ($lockToken === null) {
            Yii::$app->session->setFlash('warning', Yii::t('app', 'Concurrent operation in progress. Retry in a few seconds.'));
            return $this->redirect($detailRoute);
        }

        try {
        $requestId = MultiplayerSyncService::currentRequestId('transfer.accept-offer.' . $id);
        $requestSource = MultiplayerSyncService::currentRequestSource();
        $buyer = Team::findOne((int) $offer->from_team_id);
        if (!$buyer) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Bidding team not found.'));
            return $this->redirect($detailRoute);
        }
        $budgetState = (new TransferOfferBudgetService())->reconcileOffer($offer);
        if ($budgetState === TransferOfferBudgetService::RESULT_REDUCED) {
            Yii::$app->session->setFlash(
                'warning',
                Yii::t('app', 'The CPU offer was reduced to its available budget: €{amount}. Review it before accepting.', [
                    'amount' => number_format((int) $offer->offered_fee, 0, ',', '.'),
                ])
            );
            return $this->redirect($detailRoute);
        }
        if ($budgetState === TransferOfferBudgetService::RESULT_WITHDRAWN) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'The offer was withdrawn because the bidder no longer has enough budget.'));
            return $this->redirect($detailRoute);
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            $now = time();
            $lockedBudget = Yii::$app->db->createCommand(
                'SELECT budget FROM {{%team}} WHERE id=:id FOR UPDATE',
                [':id' => (int) $buyer->id]
            )->queryScalar();
            if (
                $lockedBudget === false
                || (
                    $transfer->transfer_type !== Transfer::TYPE_FREE
                    && (int) $lockedBudget < (int) $offer->offered_fee
                )
            ) {
                $tx->rollBack();
                $buyer->refresh();
                $state = (new TransferOfferBudgetService())->reconcileOffer($offer);
                $message = $state === TransferOfferBudgetService::RESULT_REDUCED
                    ? Yii::t('app', 'The CPU offer changed because its budget decreased. Review the new amount.')
                    : Yii::t('app', 'The offer was withdrawn because the bidder no longer has enough budget.');
                Yii::$app->session->setFlash('warning', $message);
                return $this->redirect($detailRoute);
            }
            $losingOffers = TransferOffer::find()
                ->where(['transfer_id' => (int) $transfer->id, 'status' => TransferOffer::STATUS_PENDING])
                ->andWhere(['!=', 'id', (int) $offer->id])
                ->with(['fromTeam'])
                ->all();
            $rows = TransferOffer::updateAll(
                [
                    'status' => TransferOffer::STATUS_ACCEPTED,
                    'updated_at' => $now,
                    'request_id' => $requestId,
                    'request_source' => $requestSource,
                ],
                [
                    'id' => (int) $offer->id,
                    'status' => TransferOffer::STATUS_PENDING,
                    'to_team_id' => (int) $team->id,
                ]
            );
            if ($rows !== 1) {
                $tx->rollBack();
                Yii::$app->session->setFlash('info', Yii::t('app', 'Offer already resolved by another process.'));
                return $this->redirect($detailRoute);
            }

            $transferRows = Transfer::updateAll(
                [
                    'to_team_id' => (int) $buyer->id,
                    'offered_by_team' => (int) $buyer->id,
                    'fee' => (int) $offer->offered_fee,
                    'status' => Transfer::STATUS_ACCEPTED,
                    'loan_return_season' => ($transfer->transfer_type === Transfer::TYPE_LOAN && !$transfer->loan_return_season)
                        ? $this->currentSeason() + 1
                        : $transfer->loan_return_season,
                ],
                ['id' => (int) $transfer->id, 'status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]]
            );
            if ($transferRows !== 1) {
                $tx->rollBack();
                Yii::$app->session->setFlash('error', Yii::t('app', 'Transfer no longer acceptable.'));
                return $this->redirect($detailRoute);
            }

        TransferOffer::updateAll(
            [
                'status' => TransferOffer::STATUS_REJECTED,
                'updated_at' => $now,
                'request_id' => $requestId,
                'request_source' => $requestSource,
            ],
            [
                'and',
                ['transfer_id' => $transfer->id],
                ['status' => TransferOffer::STATUS_PENDING],
                ['!=', 'id', $offer->id],
            ]
        );

            $transfer->refresh();

            if ($transfer->complete($this->currentSeason())) {
                $tx->commit();
                \app\components\AchievementService::checkTransfer((int) Yii::$app->user->id, (int) $team->id);
                Yii::$app->session->setFlash('success', Yii::t('app', 'Offer accepted and transfer completed.'));
                $playerName = Player::findOne($transfer->player_id)?->name ?? Yii::t('app', 'the player');
                $fmtFee = number_format((int) $offer->offered_fee, 0, ',', '.');
                if ($buyer->user_id) {
                    NotificationService::notify(
                        (int) $buyer->user_id,
                        NewsItem::CAT_TRANSFER,
                        '✅',
                        Yii::t('app', 'Offer accepted: {name}', ['name' => $playerName]),
                        Yii::t('app', '{team} accepted your offer of €{amount}.', [
                            'team' => $team->name,
                            'amount' => $fmtFee,
                        ]),
                        Yii::$app->urlManager->createUrl(['/transfer/market', 'tab' => 'offers']),
                        1,
                        Yii::t('app', '✅ Offer accepted! {name} signed for €{amount}.', [
                            'name' => $playerName,
                            'amount' => $fmtFee,
                        ])
                    );
                }
                foreach ($losingOffers as $losingOffer) {
                    $losingBuyer = $losingOffer->fromTeam;
                    if (!$losingBuyer?->user_id) {
                        continue;
                    }
                    NotificationService::notify(
                        (int) $losingBuyer->user_id,
                        NewsItem::CAT_TRANSFER,
                        '❌',
                        Yii::t('app', 'Offer not selected: {name}', ['name' => $playerName]),
                        Yii::t('app', 'Another offer was accepted for {name}.', ['name' => $playerName]),
                        Yii::$app->urlManager->createUrl(['/transfer/market', 'tab' => 'offers']),
                        0,
                        Yii::t('app', '❌ Another offer was accepted for {name}.', ['name' => $playerName])
                    );
                }
            } else {
                $tx->rollBack();
                Yii::$app->session->setFlash('error', Yii::t('app', 'Error during transfer finalisation.'));
            }
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Yii::error('Transfer accept failed: ' . $e->getMessage(), 'sync');
            Yii::$app->session->setFlash('error', Yii::t('app', 'Concurrent error during offer acceptance.'));
        }

        return $this->redirect(['market', 'tab' => 'mine']);
        } finally {
            MultiplayerSyncService::releaseLock('transfer.accept.' . (int) $offer->transfer_id, $lockToken);
        }
    }

    public function actionRejectOffer(int $id): Response
    {
        if (!MultiplayerSyncService::ensureOnce('transfer.reject-offer.' . $id, 20)) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Request already processed.'));
            return $this->redirect(['market']);
        }

        $team = $this->currentTeam();
        $offer = TransferOffer::findOne($id);
        if (!$team || !$offer) {
            throw new NotFoundHttpException(Yii::t('app', 'Offer not found.'));
        }
        if ((int) $offer->to_team_id !== (int) $team->id) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Offer not within your jurisdiction.'));
            return $this->redirect(['market']);
        }
        if ($offer->status !== TransferOffer::STATUS_PENDING) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Offer already resolved.'));
            return $this->redirect(['market']);
        }

        $offer->status = TransferOffer::STATUS_REJECTED;
        $offer->request_id = MultiplayerSyncService::currentRequestId('transfer.reject-offer.' . $id);
        $offer->request_source = MultiplayerSyncService::currentRequestSource();
        $offer->save(false, ['status', 'updated_at', 'request_id', 'request_source']);
        Yii::$app->session->setFlash('success', Yii::t('app', 'Offer rejected.'));

        // News al compratore
        $buyerTeam = Team::findOne((int) $offer->from_team_id);
        if ($buyerTeam?->user_id) {
            $playerName = Player::findOne($offer->player_id)?->name ?? 'giocatore';
            $fmtFee = number_format((int) $offer->offered_fee, 0, ',', '.');
            NotificationService::notify(
                (int) $buyerTeam->user_id, NewsItem::CAT_TRANSFER, '❌',
                "Offerta rifiutata: {$playerName}",
                "{$team->name} ha rifiutato la tua offerta di €{$fmtFee}",
                Yii::$app->urlManager->createUrl(['/transfer/market']), 0,
                "❌ <b>Offerta rifiutata</b> per " . NotificationService::tgEscape($playerName) . "\n" . NotificationService::tgEscape($team->name) . " ha rifiutato €{$fmtFee}"
            );
        }

        return $this->redirect(['market']);
    }

    public function actionDelist(int $id): Response
    {
        if (!MultiplayerSyncService::ensureOnce('transfer.delist.' . $id, 20)) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Request already processed.'));
            return $this->redirect(['market']);
        }

        $team = $this->currentTeam();
        $transfer = Transfer::findOne($id);
        if (!$team || !$transfer) {
            throw new NotFoundHttpException(Yii::t('app', 'Transfer not found.'));
        }
        if ((int) $transfer->from_team_id !== (int) $team->id) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'You cannot withdraw this listing.'));
            return $this->redirect(['market']);
        }
        if (!in_array($transfer->status, [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE], true)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Listing can no longer be withdrawn.'));
            return $this->redirect(['market']);
        }

        $transfer->status = Transfer::STATUS_CANCELLED;
        $transfer->resolved_at = time();
        $transfer->save(false, ['status', 'resolved_at', 'updated_at']);

        // Insert/update 48h cooldown so player cannot be re-listed immediately
        $unlocksAt = date('Y-m-d H:i:s', time() + 48 * 3600);
        Yii::$app->db->createCommand(
            'INSERT INTO {{%transfer_cooldown}} (player_id, team_id, unlocks_at)
             VALUES (:pid, :tid, :ua)
             ON DUPLICATE KEY UPDATE team_id=:tid, unlocks_at=:ua',
            [':pid' => $transfer->player_id, ':tid' => $team->id, ':ua' => $unlocksAt]
        )->execute();
        $requestId = MultiplayerSyncService::currentRequestId('transfer.delist.' . $id);
        $requestSource = MultiplayerSyncService::currentRequestSource();
        TransferOffer::updateAll(
            [
                'status' => TransferOffer::STATUS_WITHDRAWN,
                'updated_at' => time(),
                'request_id' => $requestId,
                'request_source' => $requestSource,
            ],
            ['transfer_id' => $transfer->id, 'status' => TransferOffer::STATUS_PENDING]
        );
        Yii::$app->session->setFlash('success', Yii::t('app', 'Player withdrawn from market.'));
        return $this->redirect(['market']);
    }

    /**
     * Places/updates free-agent auction bid from unified transfer market.
     */
    public function actionSignFreeAgent(int $id): Response
    {
        if (!$this->assertWindowOpen()) {
            return $this->redirect(['market']);
        }

        if (!MultiplayerSyncService::ensureOnce('transfer.sign-free-agent.' . $id, 45)) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Request already processed.'));
            return $this->redirect(['/team/view']);
        }

        $lockToken = MultiplayerSyncService::acquireLock('transfer.market.' . $id, 15);
        if ($lockToken === null) {
            Yii::$app->session->setFlash('warning', Yii::t('app', 'Concurrent operation in progress. Please retry.'));
            return $this->redirect(['market']);
        }

        try {
        $team = $this->currentTeam();
        $marketEntry = PlayerPool::findOne($id);
        if (!$team || !$marketEntry) {
            throw new NotFoundHttpException(Yii::t('app', 'Player not available on the market.'));
        }
        if ((int) $marketEntry->expires_at <= time()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Auction ended: you can no longer place this bid.'));
            return $this->redirect(['market', 'tab' => 'listed']);
        }

        $player = $marketEntry->player;
        if (!$player || $player->team_id !== null) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Player no longer available.'));
            return $this->redirect(['market']);
        }

        $minimumBid = $marketEntry->minimumBid();
        $offered = (int) Yii::$app->request->post('offered_fee', 0);
        if ($offered <= 0) {
            $offered = $minimumBid;
        }
        if ($offered < $minimumBid) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'The minimum bid for {name} is €{amount}.', [
                'name' => $player->name,
                'amount' => number_format($minimumBid, 0, ',', '.'),
            ]));
            return $this->redirect(['market']);
        }
        if ((int) $team->budget < $offered) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget to place this bid.'));
            return $this->redirect(['market']);
        }

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_TRANSFER_MARKET,
            (int) $marketEntry->id,
            $offered,
            (int) $marketEntry->expires_at
        );
        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'Bid placed on {name}: €{amount} (expires {date}).', [
                'name'   => $player->name,
                'amount' => number_format((int) $bid->bid_amount, 0, ',', '.'),
                'date'   => date('d/m H:i', (int) $bid->expires_at),
            ])
        );
        return $this->redirect(['market', 'tab' => 'listed']);
        } finally {
            MultiplayerSyncService::releaseLock('transfer.market.' . $id, $lockToken);
        }
    }

    public function actionWithdrawBid(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $bid = MarketBid::findOne([
            'id'      => $id,
            'team_id' => (int) $team->id,
            'status'  => MarketBid::STATUS_PENDING,
        ]);

        if (!$bid) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Offer not found or already concluded.'));
            return $this->redirect(['market', 'tab' => 'offers']);
        }

        // SIP-0172 #1/#3: an expired auction is pending resolution by the market cron
        // and can no longer be modified or withdrawn.
        if (MarketBid::normalizeMarketType($bid->market_type) === MarketBid::TYPE_TRANSFER_MARKET) {
            $marketEntry = PlayerPool::findOne((int) $bid->market_ref_id);
            if ($marketEntry && (int) $marketEntry->expires_at <= time()) {
                Yii::$app->session->setFlash('error', Yii::t('app', 'Auction ended: the result is being processed and this offer can no longer be withdrawn.'));
                return $this->redirect(['market', 'tab' => 'offers']);
            }
        }

        $bid->status = MarketBid::STATUS_CANCELLED;
        $bid->resolved_at = time();
        $bid->result_note = 'withdrawn';
        $bid->save(false, ['status', 'resolved_at', 'result_note', 'updated_at']);

        Yii::$app->session->setFlash('success', Yii::t('app', 'Offer withdrawn.'));
        return $this->redirect(['market', 'tab' => 'offers']);
    }

    private function createOrUpdateOffer(Transfer $transfer, int $offered): Response
    {
        if (!$this->assertWindowOpen()) {
            return $this->redirect(['market']);
        }

        if (!MultiplayerSyncService::ensureOnce('transfer.make-offer.' . (int) $transfer->id, 12)) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'Duplicate offer request ignored.'));
            return $this->redirect(['market']);
        }

        if (!in_array($transfer->status, [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE], true)) {
            throw new NotFoundHttpException(Yii::t('app', 'Offer invalid or expired.'));
        }

        $now = time();
        if ((int) $transfer->expires_at <= $now) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Listing expired: you can no longer submit an offer.'));
            return $this->redirect(['market', 'tab' => 'listed']);
        }

        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }
        if ((int) $transfer->from_team_id === (int) $team->id) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'You cannot bid on your own player.'));
            return $this->redirect(['market']);
        }

        $offered = max(1, $offered);
        if ($transfer->transfer_type !== Transfer::TYPE_FREE && (int) $team->budget < $offered) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget for the proposed offer.'));
            return $this->redirect(['market']);
        }

        $expiresAt = min($now + 48 * 3600, (int) $transfer->expires_at);
        $requestId = MultiplayerSyncService::currentRequestId('transfer.make-offer.' . (int) $transfer->id);
        $requestSource = MultiplayerSyncService::currentRequestSource();
        $offer = TransferOffer::findOne([
            'transfer_id' => (int) $transfer->id,
            'from_team_id' => (int) $team->id,
            'status' => TransferOffer::STATUS_PENDING,
        ]);

        $isUpdate = $offer !== null;
        $rivalAmount = max(0, (int) $transfer->rival_bid_amount);
        if ($offer && $rivalAmount > (int) $offer->offered_fee && $offered <= $rivalAmount) {
            Yii::$app->session->setFlash(
                'error',
                Yii::t('app', 'Your new offer must exceed the rival bid of €{amount}.', [
                    'amount' => number_format($rivalAmount, 0, ',', '.'),
                ])
            );
            return $this->redirect(['market', 'tab' => 'offers']);
        }

        if ($offer) {
            $offer->offered_fee = $offered;
            $offer->expires_at = $expiresAt;
            $offer->request_id = $requestId;
            $offer->request_source = $requestSource;
            $offer->save(false, ['offered_fee', 'expires_at', 'updated_at', 'request_id', 'request_source']);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Offer updated.'));
        } else {
            $offer = new TransferOffer();
            $offer->transfer_id = (int) $transfer->id;
            $offer->from_team_id = (int) $team->id;
            $offer->to_team_id = (int) $transfer->from_team_id;
            $offer->player_id = (int) $transfer->player_id;
            $offer->offered_fee = $offered;
            $offer->status = TransferOffer::STATUS_PENDING;
            $offer->expires_at = $expiresAt;
            $offer->request_id = $requestId;
            $offer->request_source = $requestSource;
            $offer->save(false);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Offer sent.'));

        }

        TransferNotificationService::notifySellerOffer($transfer, $team, $offered, $isUpdate);

        if ($transfer->status === Transfer::STATUS_LISTED) {
            $transfer->status = Transfer::STATUS_BID_MADE;
            $transfer->save(false, ['status', 'updated_at']);
        }

        // SIP-0104: maybe trigger AI counter-bid after human offer
        \app\components\RivalBidService::maybeCounterBid($transfer, $offered, (int) Yii::$app->user->id);

        return $this->redirect(['market', 'tab' => 'offers']);
    }

    private function assertWindowOpen(): bool
    {
        $identity = Yii::$app->user->identity;
        if ($identity && method_exists($identity, 'isAdmin') && $identity->isAdmin()) {
            return true;
        }

        $team = $this->currentTeam();
        $teamId = $team ? (int) $team->id : null;

        if (TransferWindowService::isOpen(null, $teamId)) {
            return true;
        }

        Yii::$app->session->setFlash(
            'error',
            Yii::t('app', 'Transfer window closed. Next opening: {date}', [
                'date' => date('d/m/Y H:i', TransferWindowService::nextOpeningTimestamp(null, $teamId)),
            ])
        );
        return false;
    }

    private function currentSeason(): int
    {
        return SeasonHelper::currentLeagueSeason();
    }

    private function expireStaleOffers(): void
    {
        $now = time();

        // SIP-0172 #2: notify bidders whose individual offer expired (the listing may still be
        // active) before withdrawing it. The bulk update below makes this idempotent: once an
        // offer is no longer PENDING, it won't be picked up again on the next page load.
        $expiredOffers = TransferOffer::find()
            ->where(['status' => TransferOffer::STATUS_PENDING])
            ->andWhere(['<', 'expires_at', $now])
            ->with(['player', 'fromTeam'])
            ->all();
        foreach ($expiredOffers as $offer) {
            $this->notifyOfferExpired($offer);
        }
        TransferOffer::updateAll(
            ['status' => TransferOffer::STATUS_WITHDRAWN, 'updated_at' => $now],
            [
                'and',
                ['status' => TransferOffer::STATUS_PENDING],
                ['<', 'expires_at', $now],
            ]
        );

        // Expire transfer listings whose expires_at has passed (when set), notifying any
        // still-pending bidders that their offer fell through before cancelling the listing.
        $expiredTransfers = Transfer::find()
            ->where(['status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->andWhere(['not', ['expires_at' => null]])
            ->andWhere(['<', 'expires_at', $now])
            ->with(['player', 'offers.fromTeam'])
            ->all();
        foreach ($expiredTransfers as $transfer) {
            foreach ($transfer->offers as $offer) {
                if ($offer->status === TransferOffer::STATUS_PENDING) {
                    $this->notifyOfferExpired($offer, $transfer->player);
                }
            }
            TransferOffer::updateAll(
                ['status' => TransferOffer::STATUS_WITHDRAWN, 'updated_at' => $now],
                ['transfer_id' => $transfer->id, 'status' => TransferOffer::STATUS_PENDING]
            );
            $transfer->status = Transfer::STATUS_EXPIRED;
            $transfer->resolved_at = $now;
            $transfer->save(false, ['status', 'resolved_at', 'updated_at']);
            TransferNotificationService::notifySellerExpired($transfer);
        }
    }

    /**
     * SIP-0172 #2: notify a bidder that their pending offer expired without a response,
     * so the UI does not leave a stale "active offer" state.
     */
    private function notifyOfferExpired(TransferOffer $offer, ?Player $player = null): void
    {
        $buyer = $offer->fromTeam;
        if (!$buyer || !$buyer->user_id) {
            return;
        }
        $playerName = ($player ?? $offer->player)->name ?? Yii::t('app', 'the player');
        NotificationService::notify(
            (int) $buyer->user_id,
            NewsItem::CAT_TRANSFER,
            '⌛',
            Yii::t('app', 'Offer expired'),
            Yii::t('app', 'Your offer for {name} has expired without a response.', ['name' => $playerName]),
            Yii::$app->urlManager->createUrl(['/transfer/market']),
            1,
            Yii::t('app', '⌛ Your offer for {name} has expired without a response.', ['name' => $playerName])
        );
    }
}
