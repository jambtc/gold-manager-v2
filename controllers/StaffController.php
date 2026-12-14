<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\AuctionService;
use app\components\SeasonHelper;
use app\components\NewsService;
use Yii;
use app\models\Team;
use app\models\MarketBid;
use app\models\Staff;
use app\models\StaffHistory;
use app\models\StaffMarket;
use app\models\TeamTransaction;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;

class StaffController extends Controller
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
                    'negotiate' => ['post'],
                    'raise-offer' => ['post'],
                    'renew' => ['post'],
                    'fire' => ['post'],
                ],
            ],
        ];
    }

    /**
     * Displays current staff.
     */
    public function actionView(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $this->ensureMarketForTeam($team->id);

        $staff = Staff::find()
            ->where(['team_id' => $team->id])
            ->orderBy(['role' => SORT_ASC, 'efficiency' => SORT_DESC])
            ->all();
        $market = StaffMarket::find()
            ->where(['team_id' => $team->id])
            ->andWhere(['>', 'expires_at', time()])
            ->orderBy(['expires_at' => SORT_ASC, 'role' => SORT_ASC, 'ability' => SORT_DESC, 'id' => SORT_ASC])
            ->all();
        $history = StaffHistory::find()
            ->where(['team_id' => $team->id])
            ->orderBy(['left_season' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(30)
            ->all();
        $pendingBids = MarketBid::find()
            ->where([
                'team_id' => (int) $team->id,
                'market_type' => MarketBid::TYPE_STAFF,
                'status' => MarketBid::STATUS_PENDING,
            ])
            ->all();
        $pendingByCandidate = [];
        foreach ($pendingBids as $bid) {
            $pendingByCandidate[(int) $bid->market_ref_id] = $bid;
        }

        // SIP-0172 #4: "My offers" — active pending bids (including ones awaiting cron
        // resolution because their candidate already expired) plus recent won/lost outcomes.
        $pendingOffers = [];
        foreach ($pendingBids as $bid) {
            $pendingOffers[] = [
                'bid'       => $bid,
                'candidate' => StaffMarket::findOne((int) $bid->market_ref_id),
            ];
        }
        $resolvedBids = MarketBid::find()
            ->where([
                'team_id' => (int) $team->id,
                'market_type' => MarketBid::TYPE_STAFF,
            ])
            ->andWhere(['status' => [MarketBid::STATUS_WON, MarketBid::STATUS_LOST]])
            ->andWhere(['>=', 'resolved_at', time() - (7 * 86400)])
            ->orderBy(['resolved_at' => SORT_DESC])
            ->limit(10)
            ->all();

        return $this->render('view', [
            'team'               => $team,
            'staff'              => $staff,
            'market'             => $market,
            'history'            => $history,
            'pendingByCandidate' => $pendingByCandidate,
            'pendingOffers'      => $pendingOffers,
            'resolvedBids'       => $resolvedBids,
            'currentSeason'      => $this->currentSeason(),
        ]);
    }

    /**
     * Places/updates staff auction bid.
     */
    public function actionNegotiate(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $candidate = StaffMarket::findOne(['id' => $id, 'team_id' => $team->id]);
        if (!$candidate) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Candidate not available.'));
            return $this->redirect(['view']);
        }
        if ((int) $candidate->expires_at <= time()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Auction ended: you can no longer bid on this candidate.'));
            return $this->redirect(['view']);
        }

        // SIP-0091: contract duration choice (1–3 seasons), apply salary discount
        $contractLength = (int) Yii::$app->request->post('contract_length', $candidate->contract_length ?? 1);
        $contractLength = max(1, min(3, $contractLength));
        $discount       = Staff::durationSalaryMultiplier($contractLength);
        $baseSalary     = (int) $candidate->salary;
        $discountedSalary = (int) round($baseSalary * $discount, -2);

        $offered = (int) Yii::$app->request->post('offered_fee', 0);
        if ($offered <= 0) {
            $offered = max(1000, $discountedSalary);
        }
        if ((int) $team->budget < $offered) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget to place this bid.'));
            return $this->redirect(['view']);
        }

        // Save chosen contract_length on the candidate (per-team entry)
        $candidate->contract_length = $contractLength;
        $candidate->save(false, ['contract_length']);

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_STAFF,
            (int) $candidate->id,
            $offered,
            (int) $candidate->expires_at
        );
        $roleLabel = match ((string) $candidate->role) {
            Staff::ROLE_HEAD_COACH        => Yii::t('app', 'Coach'),
            Staff::ROLE_ASSISTANT_COACH   => Yii::t('app', 'Deputy'),
            Staff::ROLE_GOALKEEPING_COACH => Yii::t('app', 'GK Coach'),
            Staff::ROLE_FITNESS_COACH     => Yii::t('app', 'Physiotherapist'),
            Staff::ROLE_DOCTOR            => Yii::t('app', 'Doctor'),
            Staff::ROLE_SCOUT             => Yii::t('app', 'Scout'),
            Staff::ROLE_MATCH_ANALYST     => Yii::t('app', 'Match Analyst'),
            default                       => (string) $candidate->role,
        };
        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'Offer for {name} ({role}): €{amount}/season × {seasons} season(s). Expires {date}.', [
                'name'    => $candidate->name,
                'role'    => $roleLabel,
                'amount'  => number_format((int) $bid->bid_amount, 0, ',', '.'),
                'seasons' => $contractLength,
                'date'    => date('d/m H:i', (int) $bid->expires_at),
            ])
        );
        return $this->redirect(['view']);
    }

    /**
     * Quick +15% bid raise on candidate auction.
     */
    public function actionRaiseOffer(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $candidate = StaffMarket::findOne(['id' => $id, 'team_id' => $team->id]);
        if (!$candidate) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Candidate not available.'));
            return $this->redirect(['view']);
        }
        if ((int) $candidate->expires_at <= time()) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Auction ended: you can no longer raise the offer.'));
            return $this->redirect(['view']);
        }
        $existing = MarketBid::findOne([
            'team_id' => (int) $team->id,
            'market_type' => MarketBid::TYPE_STAFF,
            'market_ref_id' => (int) $candidate->id,
            'status' => MarketBid::STATUS_PENDING,
        ]);
        $base = $existing ? (int) $existing->bid_amount : max(1000, (int) $candidate->salary);
        $newBid = max($base + 1000, (int) round($base * 1.15));
        if ((int) $team->budget < $newBid) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Insufficient budget for bid raise.'));
            return $this->redirect(['view']);
        }

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_STAFF,
            (int) $candidate->id,
            $newBid,
            (int) $candidate->expires_at
        );
        Yii::$app->session->setFlash(
            'success',
            Yii::t('app', 'Staff offer raised to €{amount}.', ['amount' => number_format((int) $bid->bid_amount, 0, ',', '.')])
        );
        return $this->redirect(['view']);
    }

    /**
     * SIP-0252: renews an existing staff member's contract (in stile giocatori), extending
     * contract_ends so the season rollover no longer deletes them. Salary follows the multi-season
     * discount; budget must cover one season. Renewal gives a small motivation bump.
     */
    public function actionRenew(int $id): Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }

        $staff = Staff::findOne($id);
        if (!$staff || (int) $staff->team_id !== (int) $team->id) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Staff member not found.'));
            return $this->redirect(['view']);
        }

        $season  = $this->currentSeason();
        $seasons = max(1, min(3, (int) Yii::$app->request->post('seasons', 2)));
        $salary  = $staff->renewalSalary($seasons);

        if ((int) $team->budget < $salary) {
            Yii::$app->session->setFlash('error', Yii::t('app',
                'Insufficient budget to renew {name}: €{amount}/season needed.',
                ['name' => $staff->name, 'amount' => number_format($salary, 0, ',', '.')]
            ));
            return $this->redirect(['view']);
        }

        $staff->salary         = $salary;
        $staff->contract_start = $season;
        $staff->contract_ends  = $season + $seasons;
        $staff->motivation     = min(100, (int) $staff->motivation + 10);
        $staff->recomputeEfficiency();
        $staff->save(false);

        NewsService::create(
            (int) Yii::$app->user->id,
            'staff',
            'OK',
            Yii::t('app', 'Staff renewed'),
            Yii::t('app', '{name} renewed for {seasons} season(s) at €{salary}/season (until S{end}).', [
                'name'    => $staff->name,
                'seasons' => $seasons,
                'salary'  => number_format($salary, 0, ',', '.'),
                'end'     => $staff->contract_ends,
            ]),
            '/staff/view'
        );

        Yii::$app->session->setFlash('success', Yii::t('app',
            '{name} renewed until season {end} at €{salary}/season.',
            ['name' => $staff->name, 'end' => $staff->contract_ends, 'salary' => number_format($salary, 0, ',', '.')]
        ));
        return $this->redirect(['view']);
    }

    /**
     * Fires a staff member, deducting termination fee (SIP-0091).
     */
    public function actionFire(int $id): Response
    {
        $staff = Staff::findOne($id);
        $team  = $this->currentTeam();

        if (!$staff || !$team || $staff->team_id !== $team->id) {
            return $this->redirect(['view']);
        }

        $season  = $this->currentSeason();
        $fee     = $staff->currentTerminationFee($season);

        if ($fee > 0 && (int) $team->budget < $fee) {
            Yii::$app->session->setFlash('error', Yii::t('app',
                'Insufficient budget. Termination fee: €{amount}.',
                ['amount' => number_format($fee, 0, ',', '.')]
            ));
            return $this->redirect(['view']);
        }

        $this->archiveStaffHistory($staff, $season, 'fired');

        if ($fee > 0) {
            $team->budget -= $fee;
            $team->save(false, ['budget', 'updated_at']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_STAFF_TERMINATION, -$fee, sprintf('Esonero %s', $staff->name));
        }

        $staff->delete();

        NewsService::create(
            (int) Yii::$app->user->id,
            'staff',
            'FIN',
            Yii::t('app', 'Staff fired'),
            Yii::t('app', '{name} fired. Termination fee paid: €{amount}.', [
                'name'   => $staff->name,
                'amount' => number_format($fee, 0, ',', '.'),
            ]),
            '/staff/view'
        );

        Yii::$app->session->setFlash('success', Yii::t('app',
            'Staff member fired. Termination fee paid: €{amount}.',
            ['amount' => number_format($fee, 0, ',', '.')]
        ));

        return $this->redirect(['view']);
    }

    private function currentSeason(): int
    {
        return SeasonHelper::currentLeagueSeason();
    }

    private function ensureMarketForTeam(int $teamId): void
    {
        // SIP fix: never delete a candidate with a pending bid — it must survive
        // until economy/resolve-market-auctions resolves it, otherwise the
        // auction resolves as "Candidato non più disponibile" even on a winning
        // bid and the staff member is never hired.
        $pendingCandidateIds = MarketBid::find()
            ->select('market_ref_id')
            ->where(['market_type' => MarketBid::TYPE_STAFF, 'status' => MarketBid::STATUS_PENDING])
            ->column();

        $deleteCondition = [
            'and',
            ['team_id' => $teamId],
            ['<=', 'expires_at', time()],
        ];
        if ($pendingCandidateIds) {
            $deleteCondition[] = ['not in', 'id', $pendingCandidateIds];
        }
        StaffMarket::deleteAll($deleteCondition);

        $now = time();
        $maxTtlSeconds = max(3600, AuctionService::hoursForType(MarketBid::TYPE_STAFF) * 3600);
        $minTtlSeconds = max(3600, (int) floor($maxTtlSeconds * 0.55));
        $roles = [
            Staff::ROLE_HEAD_COACH,
            Staff::ROLE_FITNESS_COACH,
            Staff::ROLE_DOCTOR,
            Staff::ROLE_SCOUT,
            Staff::ROLE_MATCH_ANALYST,
            Staff::ROLE_ASSISTANT_COACH,
            Staff::ROLE_GOALKEEPING_COACH,
        ];
        $targetTotal = 8;

        // Ensure at least one active candidate per role.
        foreach ($roles as $role) {
            $availableRole = (int) StaffMarket::find()
                ->where(['team_id' => $teamId, 'role' => $role])
                ->andWhere(['>', 'expires_at', $now])
                ->count();
            if ($availableRole <= 0) {
                $this->createMarketCandidate($teamId, $role, $now, $minTtlSeconds, $maxTtlSeconds);
            }
        }

        $active = (int) StaffMarket::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['>', 'expires_at', $now])
            ->count();
        if ($active >= $targetTotal) {
            return;
        }

        $toCreate = $targetTotal - $active;
        for ($i = 0; $i < $toCreate; $i++) {
            $role = $roles[array_rand($roles)];
            $this->createMarketCandidate($teamId, $role, $now, $minTtlSeconds, $maxTtlSeconds);
        }
    }

    private function createMarketCandidate(int $teamId, string $role, int $now, int $minTtlSeconds, int $maxTtlSeconds): void
    {
        $ability = random_int(40, 92);
        $experience = random_int(5, 40);
        $motivation = random_int(55, 98);
        $baseSalary = [
            Staff::ROLE_HEAD_COACH => 80000,
            Staff::ROLE_ASSISTANT_COACH => 40000,
            Staff::ROLE_GOALKEEPING_COACH => 45000,
            Staff::ROLE_FITNESS_COACH => 30000,
            Staff::ROLE_DOCTOR => 42000,
            Staff::ROLE_SCOUT => 25000,
            Staff::ROLE_MATCH_ANALYST => 28000,
        ];
        $salary = (int) round(($baseSalary[$role] ?? 30000) * ($ability / 50));

        $cand = new StaffMarket();
        $cand->team_id = $teamId;
        $cand->name = $this->randomNameByRole($role);
        $cand->role = $role;
        $cand->ability = $ability;
        $cand->experience = $experience;
        $cand->motivation = $motivation;
        $cand->salary = $salary;
        $cand->contract_length = random_int(1, 3);
        $cand->negotiations = 4;
        $cand->raise_used = 0;
        $cand->generated_at = $now;
        $cand->expires_at = $now + random_int($minTtlSeconds, $maxTtlSeconds);
        $cand->save(false);
    }

    private function randomNameByRole(string $role): string
    {
        $prefix = match ($role) {
            Staff::ROLE_HEAD_COACH => 'Mister',
            Staff::ROLE_FITNESS_COACH => 'Prep.',
            Staff::ROLE_DOCTOR => 'Dott.',
            Staff::ROLE_SCOUT => 'Scout',
            Staff::ROLE_MATCH_ANALYST => 'Analista',
            Staff::ROLE_ASSISTANT_COACH => 'Vice',
            Staff::ROLE_GOALKEEPING_COACH => 'All. Portieri',
            default => 'Staff',
        };
        $first = ['Marco', 'Stefano', 'Davide', 'Luca', 'Franco', 'Paolo', 'Andrea', 'Simone'];
        $last = ['Rossi', 'Bianchi', 'Ferrari', 'Romano', 'Conti', 'Ricci', 'Lombardi', 'Gallo', 'Greco'];
        return $prefix . ' ' . $first[array_rand($first)] . ' ' . $last[array_rand($last)];
    }

    private function archiveStaffHistory(Staff $staff, int $leftSeason, string $reason): void
    {
        $history = new StaffHistory();
        $history->team_id = (int) $staff->team_id;
        $history->name = (string) $staff->name;
        $history->role = (string) $staff->role;
        $history->ability = (int) $staff->ability;
        $history->experience = (int) $staff->experience;
        $history->motivation = (int) $staff->motivation;
        $history->salary = (int) $staff->salary;
        $history->efficiency = (int) $staff->efficiency;
        $history->joined_season = max(1, (int) $staff->contract_ends - 1);
        $history->left_season = $leftSeason;
        $history->left_reason = $reason;
        $history->created_at = time();
        $history->save(false);
    }
}
