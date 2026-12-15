<?php

declare(strict_types=1);

namespace app\commands;

use app\components\seeders\FixtureSeeder;
use app\components\AuctionService;
use app\components\CpuTransferOfferService;
use app\components\CpuCoachReviewService;
use app\components\CharacterTraitHelper;
use app\components\CpuAiClient;
use app\components\CpuAiDecisionParser;
use app\models\CpuAiDecision;
use app\components\LoanMarketScoutingService;
use app\components\PhysicalHelper;
use app\components\FriendlyChallengeService;
use app\components\FormationAutoHelper;
use app\components\PlayerAttributeHelper;
use app\components\YouthAcademyService;
use app\components\ScoutingService;
use app\components\SeasonHelper;
use app\components\TrainingRoleHelper;
use app\components\TrainingPlayerHelper;
use app\components\TacticalTrainingHelper;
use app\components\TransferWindowService;
use app\components\TransferNotificationService;
use app\components\TransferOfferBudgetService;
use app\components\seeders\PlayerSeeder;
use app\components\WorldData;
use app\components\WorldSeeder;
use app\components\NewsService;
use app\components\NotificationService;
use app\components\MatchRevenueService;
use app\components\SponsorService;
use app\components\TelegramService;
use app\models\AcademyScoutRequest;
use app\models\Competition;
use app\models\Contract;
use app\models\CpuCoachReview;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\FriendlyChallenge;
use app\models\MarketBid;
use app\models\NewsItem;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Staff;
use app\models\StaffHistory;
use app\models\StaffMarket;
use app\models\Standing;
use app\models\ClubInfrastructure;
use app\models\Stadium;
use app\models\Sponsor;
use app\models\Team;
use app\models\TeamSponsor;
use app\models\TeamTransaction;
use app\models\Transfer;
use app\models\TransferOffer;
use app\models\WageDemand;
use app\components\StaffProgressionService;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Economy engine console commands.
 *
 * Legacy cron example only. Orchestrator is point of truth.
 * Weekly pay-wages is handled by Go orchestrator, not by cron.
 *
 * Run at end of each match day:
 *   economy/credit-match-revenue <fixture_id>
 *
 * Run at season end:
 *   economy/season-rollover <competition_id>
 */
class EconomyController extends Controller
{
    private const BASE_SEASON_GRANT = 500000;
    private const POSITION_BONUS = 50000;
    private const DEFAULT_TRANSFER_POOL_MIN_PLAYERS = 80;
    private const DEFAULT_TRANSFER_POOL_MAX_PLAYERS = 140;
    // SIP-0292: share of newly generated free agents that are "luxury" (veteran,
    // higher-OVR) entries instead of the usual 17-21yo rookie, so a persistent
    // scouting request with a high min_ovr can actually find something.
    private const DEFAULT_TRANSFER_POOL_LUXURY_PERCENT = 15;
    private const ALL_SKILL_STATS = [
        'skill_po', 'skill_df', 'skill_cn', 'skill_pa',
        'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr', 'skill_cp',
    ];

    /** The 8 technical skills used to compute general_skill (excludes skill_cp). */
    private const GENERAL_SKILL_STATS = [
        'skill_po', 'skill_df', 'skill_cn', 'skill_pa',
        'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr',
    ];
    private const SPONSOR_NAME_PREFIXES = [
        'Aurora', 'Nordic', 'Linea', 'Vetta', 'Orion', 'Borgo', 'Alpina', 'Nuova',
        'Prime', 'Sigma', 'Vector', 'Atlas', 'Solaris', 'Titan', 'Mercurio', 'Zenit',
    ];
    private const SPONSOR_NAME_SUFFIXES = [
        'Energy', 'Foods', 'Motors', 'Steel', 'Digital', 'Group', 'Holding', 'Logistica',
        'Pay', 'Cloud', 'Finance', 'Lab', 'Systems', 'Build', 'Media', 'Partners',
    ];

    /**
     * SIP-0209 #17: when set, the CPU maintenance cycles operate on this single
     * team only, so `pay_wages` can dispatch one economy tick per team instead of
     * processing all teams in one request. Null = all CPU teams (unchanged).
     */
    private ?int $cpuTickOnlyTeamId = null;

    /**
     * SIP-0209 #17: base query for CPU teams in a maintenance cycle, honoring the
     * optional per-team scope. Cycles use this instead of querying teams directly.
     */
    private function cpuTeamsQuery(): \yii\db\ActiveQuery
    {
        return Team::find()
            ->where(['is_cpu' => 1, 'is_active' => 1])
            ->andFilterWhere(['id' => $this->cpuTickOnlyTeamId]);
    }

    /**
     * Weekly financial tick: wages out, match revenues + sponsor in.
     * Run once per week (orchestrator: economy.pay_wages, interval 604800s).
     *
     * Wages settle weekly, not daily: Contract::salary / Staff::salary are
     * season totals. Each Monday (SeasonHelper::isWagePaymentDay()),
     * player and staff wages are deducted separately from their respective
     * season totals by SeasonHelper::periodicWage(); on other days they are 0.
     *
     * Usage: ./yii economy/pay-wages
     */
    public function actionPayWages(): int
    {
        // SIP-0174 #9: retry-storm guard (same pattern as actionApplyWeeklyTraining()).
        // This tick has no per-step idempotency: wages/sponsor/academy bonus are
        // logged unconditionally, loan installments advance to the next
        // installment_number, and maintenance charges/decays the structure again.
        // A re-run within the cooldown (e.g. an orchestrator retry after a slow
        // pass times out) would double-charge all of these. Skip if a pass
        // already started recently.
        $cooldownKey = 'economy_pay_wages_cooldown';
        if (Yii::$app->cache->get($cooldownKey)) {
            $this->stdout("⏭ Pay-wages già eseguito di recente, skip.\n");
            return ExitCode::OK;
        }
        Yii::$app->cache->set($cooldownKey, true, 3600);

        $teams = Team::find()->with(['stadium', 'contracts'])->all();

        // Pre-load pending home fixtures (finished, not yet credited)
        $pendingFixtures = Fixture::find()
            ->where(['status' => Fixture::STATUS_FINISHED, 'revenue_credited' => 0])
            ->all();

        // Index by home_team_id for quick lookup
        $revenueByTeam = [];
        foreach ($pendingFixtures as $fixture) {
            $revenueByTeam[$fixture->home_team_id][] = $fixture;
        }

        $now = time();
        $isWageDay = SeasonHelper::isWagePaymentDay($now);

        foreach ($teams as $team) {
            // Wages settle once per weekly pay period, not daily.
            $playerWages = $isWageDay ? SeasonHelper::periodicWage($team->playerWageBill()) : 0;
            $staffWages  = $isWageDay ? SeasonHelper::periodicWage($team->staffWageBill()) : 0;
            $matchRev = 0;
            $sponsorRev = 0;
            $academyBonus = 0;
            $delta   = 0;

            // ── Wages out ────────────────────────────────────────────────
            $delta -= ($playerWages + $staffWages);

            // ── Match revenues (home fixtures) ───────────────────────────
            if (!empty($revenueByTeam[$team->id])) {
                foreach ($revenueByTeam[$team->id] as $fixture) {
                    $matchRev += MatchRevenueService::creditFixture($fixture, $now);
                }
                $team->refresh();
            }

            // ── Weekly sponsor installment (only active contract) ───────
            $activeSponsor = SponsorService::getActiveContractForTeam((int) $team->id);
            $sponsorRev = SponsorService::weeklyInstallment($activeSponsor);
            if ($sponsorRev > 0) {
                $delta += (int) $sponsorRev;
                if ((int) $team->user_id > 0) {
                    $academyBonus = max(0, (int) round($sponsorRev * 0.05));
                    if ($academyBonus > 0) {
                        $team->academy_budget = (int) $team->academy_budget + $academyBonus;
                    }
                }
            }

            // ── Weekly TV rights installment ──────────────────────────
            $tvRev = \app\components\TvRightsService::weeklyInstallment((int) $team->id);
            if ($tvRev > 0) {
                $delta += $tvRev;
            }

            // ── SIP-0279: weekly stadium amenity revenue (parking/museum/shopping mall) ──
            $amenityRev = \app\components\StadiumAmenityService::weeklyInstallment((int) $team->id);
            if ($amenityRev > 0) {
                $delta += $amenityRev;
            }

            if ((int) $team->user_id > 0) {
                $seededYouth = YouthAcademyService::ensureSeeded((int) $team->id, 8);
                if ($seededYouth > 0) {
                    $this->stdout("🎓 {$team->name}: +{$seededYouth} youth seeded to keep academy at minimum.\n");
                }
            }

            if ($delta === 0 && $matchRev === 0) {
                continue;
            }

            $team->budget += $delta;
            $team->save(false);

            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_PLAYER_WAGES, -$playerWages, 'Stipendi giocatori settimanali', TeamTransaction::WALLET_BUDGET, $now);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_STAFF_WAGES, -$staffWages, 'Stipendi staff settimanali', TeamTransaction::WALLET_BUDGET, $now);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_SPONSOR_INSTALLMENT, $sponsorRev, 'Rata sponsor settimanale', TeamTransaction::WALLET_BUDGET, $now);
            if ($tvRev > 0) {
                TeamTransaction::log((int) $team->id, TeamTransaction::CAT_TV_RIGHTS, $tvRev, 'Rata diritti TV', TeamTransaction::WALLET_BUDGET, $now);
            }
            if ($amenityRev > 0) {
                TeamTransaction::log((int) $team->id, TeamTransaction::CAT_STADIUM_AMENITY_REVENUE, $amenityRev, 'Ricavo settimanale ampliamenti stadio', TeamTransaction::WALLET_BUDGET, $now);
            }
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_ACADEMY_FUNDING, $academyBonus, 'Bonus sponsor per settore giovanile', TeamTransaction::WALLET_ACADEMY, $now);

            // SIP-0050: finance news for human managers
            if ($team->user_id) {
                \app\components\NewsService::create(
                    (int)$team->user_id,
                    \app\models\NewsItem::CAT_FINANCE,
                    $delta >= 0 ? '$' : '!',
                    $delta >= 0
                        ? sprintf('Bilancio settimanale: +€%s', number_format($delta, 0, ',', '.'))
                        : sprintf('Bilancio settimanale: −€%s', number_format(abs($delta), 0, ',', '.')),
                    sprintf(
                        'Giocatori −€%s | Staff −€%s | Biglietti +€%s | Sponsor +€%s | TV +€%s | Ampliamenti +€%s',
                        number_format($playerWages, 0, ',', '.'),
                        number_format($staffWages, 0, ',', '.'),
                        number_format($matchRev, 0, ',', '.'),
                        number_format($sponsorRev, 0, ',', '.'),
                        number_format($tvRev, 0, ',', '.'),
                        number_format($amenityRev, 0, ',', '.')
                    )
                );
            }

            $sign = $delta >= 0 ? '+' : '';
            $this->stdout(sprintf(
                "%s %s: giocatori −€%s | staff −€%s | biglietti +€%s | sponsor +€%s → %s€%s | budget €%s\n",
                $delta >= 0 ? '💰' : '⚠️ ',
                $team->name,
                number_format($playerWages, 0, ',', '.'),
                number_format($staffWages, 0, ',', '.'),
                number_format($matchRev, 0, ',', '.'),
                number_format($sponsorRev, 0, ',', '.'),
                $sign,
                number_format($delta, 0, ',', '.'),
                number_format($team->budget, 0, ',', '.')
            ));
        }

        // ── SIP-0164: Stadium/infrastructure maintenance, condition decay & failures ──
        $maintenanceCount = 0;
        $unpaidCount      = 0;
        $newFailureCount  = 0;
        foreach ($teams as $team) {
            $stadium = $team->stadium;
            if ($stadium) {
                $tick = $this->tickMaintenance($stadium, $team);
                $maintenanceCount++;
                $unpaidCount     += $tick['unpaid'] ? 1 : 0;
                $newFailureCount += $tick['newFailure'] ? 1 : 0;
            }

            $buildings = ClubInfrastructure::find()
                ->where(['team_id' => $team->id])
                ->andWhere(['>', 'level', 0])
                ->all();
            foreach ($buildings as $building) {
                $tick = $this->tickMaintenance($building, $team);
                $maintenanceCount++;
                $unpaidCount     += $tick['unpaid'] ? 1 : 0;
                $newFailureCount += $tick['newFailure'] ? 1 : 0;
            }
        }
        $this->stdout("🔧 Manutenzione: {$maintenanceCount} strutture · non pagate {$unpaidCount} · nuovi guasti {$newFailureCount}\n");

        // ── SIP-0165: expire pending wage demands past their 14-day TTL ────────
        $expiredDemands = WageDemand::find()
            ->where(['status' => WageDemand::STATUS_PENDING])
            ->andWhere(['<', 'expires_at', time()])
            ->all();

        foreach ($expiredDemands as $demand) {
            $player = Player::findOne($demand->player_id);
            if ($player) {
                $player->morale = max(0, (int) $player->morale - 15);
                $player->morale_low_weeks = (int) $player->morale_low_weeks + 1;
                $player->save(false, ['morale', 'morale_low_weeks', 'updated_at']);
            }
            $demand->status = WageDemand::STATUS_EXPIRED;
            $demand->save(false, ['status', 'updated_at']);
        }
        if ($expiredDemands) {
            $this->stdout('💸 Richieste aumento scadute: ' . count($expiredDemands) . "\n");
        }

        // ── Loan installments (weekly only, same cadence as wages) ─────────
        if ($isWageDay) {
            $loanStats = \app\components\LoanPaymentService::processAll();
            if ($loanStats['paid'] + $loanStats['missed'] + $loanStats['defaulted'] > 0) {
                $this->stdout(sprintf(
                    "🏦 Loan installments — paid: %d | missed: %d | defaulted: %d\n",
                    $loanStats['paid'],
                    $loanStats['missed'],
                    $loanStats['defaulted']
                ));
            }

            // SIP-0209: CPU clubs pick a tier/level-appropriate league ticket price
            // instead of sitting on the static seed default (weekly, prices are stable).
            $repriced = \app\components\CpuStadiumPricingService::run();
            if ($repriced > 0) {
                $this->stdout("🎟️  CPU ticket prices adjusted: {$repriced}\n");
            }
        }

        $season = $this->currentSeasonForGeneration();
        $now    = time();
        ['generated' => $generated, 'pool' => $poolCount] = $this->maintainPlayerPool();
        $sponsorRotated = SponsorService::processExpiredOffers();
        // Cross-team behaviour stays inline (pairs CPU teams; not per-team).
        $cpuFriendlies = $this->runCpuFriendlyBehavior();
        // SIP-0209 #17: the per-team CPU maintenance cycles (roster, staff, sponsor,
        // renewal, rescue, infra, stadium, youth, captain) are dispatched one event
        // per team (cpu.economy_tick) instead of running all-at-once here — constant
        // memory and fault isolation as leagues grow. Wage payment stays inline above.
        $cpuEconomyScheduled = $this->scheduleCpuEconomyEvents($now);
        // SIP-0176: schedule one async LLM event per CPU team. Decision application is
        // handled by its own five-minute orchestrator job (SIP-0225), not this weekly job.
        $aiScheduled = $this->scheduleAiStrategyEvents($now);
        $staffRestocked = $this->restockStaffMarketForManagers();
        $auctionResult = $this->resolveExpiredMarketBids();
        $this->stdout("🌱 Pool giovani: +{$generated}, totale {$poolCount}\n");
        $this->stdout("🤖 Sponsor: offerte ruotate {$sponsorRotated}\n");
        $this->stdout("🤖 Amichevoli CPU: lanciate {$cpuFriendlies['initiated']} · accettate {$cpuFriendlies['accepted']} · rifiutate {$cpuFriendlies['declined']}\n");
        $this->stdout("🏦 Economia CPU: eventi per-team schedulati {$cpuEconomyScheduled}\n");
        $this->stdout("🧠 AI Manager: eventi schedulati {$aiScheduled}\n");
        $this->stdout("🧑‍💼 Staff market restock: {$staffRestocked}\n");
        $this->stdout("🔨 Aste risolte: {$auctionResult['resolved']} · vinte {$auctionResult['won']} · perse {$auctionResult['lost']}\n");

        return ExitCode::OK;
    }

    /**
     * SIP-0164: applies the weekly maintenance tick to a stadium or infrastructure row
     * and sends NewsItem notifications for unpaid maintenance / newly-active failures.
     *
     * @return array{unpaid: bool, newFailure: bool}
     */
    private function tickMaintenance(Stadium|ClubInfrastructure $structure, Team $team): array
    {
        $wasFailure = (bool) $structure->failure_active;
        $label      = $structure->typeLabel();

        // SIP-0174 #10: applyWeeklyMaintenance() is a no-op while under
        // construction — don't report stale unpaid/failure state for this tick.
        if ($structure->isUnderConstruction()) {
            $structure->applyWeeklyMaintenance($team);
            return ['unpaid' => false, 'newFailure' => false];
        }

        $structure->applyWeeklyMaintenance($team);

        $unpaid     = (int) $structure->maintenance_unpaid_weeks > 0;
        $newFailure = !$wasFailure && (bool) $structure->failure_active;

        if ((int) $team->user_id > 0) {
            if ($unpaid) {
                NewsService::create(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '⚠️',
                    Yii::t('app', 'Maintenance unpaid: condition is dropping.'),
                    $label
                );
            }

            if ($newFailure) {
                NewsService::create(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '🚨',
                    Yii::t('app', 'Failure! {name} is damaged and underperforming until repaired.', ['name' => $label]),
                    '',
                    '',
                    1
                );
            }
        }

        return ['unpaid' => $unpaid, 'newFailure' => $newFailure];
    }

    /**
     * Manual sponsor market rebalance (useful for one-shot tests).
     * Keeps sponsor catalog between 10% and 25% of total teams.
     *
     * Usage: ./yii economy/refresh-sponsor-pool [season]
     */
    public function actionRefreshSponsorPool(int $season = 0): int
    {
        $season = $season > 0 ? $season : $this->currentSeasonForGeneration();
        $result = $this->refreshSponsorMarketForSeason($season);

        $this->stdout(sprintf(
            "🤝 Sponsor pool (stagione %d): team=%d min=%d target=%d cap=%d | creati=%d rimossi=%d attivi_scaduti=%d offerte=%d tot_sponsor=%d\n",
            $season,
            $result['teams'],
            $result['min'],
            $result['target'],
            $result['max'],
            $result['created'],
            $result['deleted'],
            $result['expiredContracts'],
            $result['offersCreated'],
            $result['current']
        ));

        return ExitCode::OK;
    }

    /**
     * Resolves expired market auctions (players/staff/sponsors).
     * Can be scheduled frequently (recommended: every 1 minute).
     *
     * Usage: ./yii economy/resolve-market-auctions
     */
    public function actionResolveMarketAuctions(): int
    {
        $result = $this->resolveExpiredMarketBids();
        $this->stdout("🔨 Aste risolte: {$result['resolved']} · vinte {$result['won']} · perse {$result['lost']}\n");
        return ExitCode::OK;
    }

    /**
     * SIP-0104: Refresh flash opportunities in the player pool.
     * Should run every 2–4 hours via orchestrator.
     *
     * Usage: ./yii economy/refresh-flash-opportunities
     */
    public function actionRefreshFlashOpportunities(): int
    {
        \app\components\RivalBidService::generateFlashOpportunities();
        $this->stdout("⚡ Flash opportunities refreshed.\n");
        return ExitCode::OK;
    }

    /**
     * SIP-0081: Send daily digest to all human managers (runs once at noon).
     * Idempotent — double-run on same day sends a second digest (acceptable).
     *
     * Usage: ./yii economy/send-daily-digest
     */
    public function actionSendDailyDigest(): int
    {
        $teams = \app\models\Team::find()
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->with(['user'])
            ->all();

        $sent = 0;
        foreach ($teams as $team) {
            if (!$team->user_id) {
                continue;
            }
            try {
                $digest = \app\components\DigestBuilder::build($team);
                NotificationService::notify(
                    (int) $team->user_id,
                    \app\models\NewsItem::CAT_SYSTEM,
                    '📊',
                    $digest->title,
                    $digest->body,
                    '',
                    0,
                    $digest->telegramText
                );
                $sent++;
            } catch (\Throwable $e) {
                Yii::warning("DigestBuilder failed for team#{$team->id}: " . $e->getMessage(), 'digest');
            }
        }

        // SIP-0252: avvisa i contratti staff in scadenza (una volta a stagione per squadra).
        try {
            $staffNotified = \app\components\StaffExpiryNotifier::run();
            if ($staffNotified > 0) {
                $this->stdout("📄 Avvisi scadenza staff: {$staffNotified} manager\n");
            }
        } catch (\Throwable $e) {
            Yii::warning('StaffExpiryNotifier failed: ' . $e->getMessage(), 'staff');
        }

        $this->stdout("📊 Daily digest inviato: {$sent} manager\n");
        return ExitCode::OK;
    }

    /**
     * SIP-0078: Return expired loans to their original club.
     * Run every 5 minutes via orchestrator. Legacy cron reference only.
     * Idempotent — double-run is safe.
     *
     * Usage: ./yii economy/process-loan-returns
     */
    public function actionProcessLoanReturns(): int
    {
        $returned = $this->processLoanReturnsTimestamp();
        $this->stdout("↩️  Prestiti rientrati: {$returned}\n");
        return ExitCode::OK;
    }

    /**
     * Expires pending friendly challenges older than 24h.
     *
     * Usage: ./yii economy/expire-friendly-challenges
     */
    public function actionExpireFriendlyChallenges(): int
    {
        $expired = FriendlyChallengeService::expirePendingChallenges();
        $played = FriendlyChallengeService::syncPlayedStatus();
        $this->stdout("🤝 Amichevoli: scadute {$expired} · chiuse come giocate {$played}\n");
        return ExitCode::OK;
    }

    /**
     * Expires overdue transfer listings and runs the CPU transfer cycle.
     * Should run every 1–4 h (orchestrator: economy.expire_transfers).
     *
     * Usage: ./yii economy/expire-transfers
     */
    public function actionExpireTransfers(): int
    {
        $now  = time();
        $budgetReconciliation = (new TransferOfferBudgetService())->reconcileAll($now);
        $this->stdout(
            "💶 Offerte/budget: {$budgetReconciliation['checked']} controllate"
            . " · {$budgetReconciliation['reduced']} ridotte"
            . " · {$budgetReconciliation['withdrawn']} ritirate\n"
        );
        $rows = Yii::$app->db->createCommand(
            'SELECT id FROM {{%transfer}}
             WHERE status IN (:listed, :bid)
               AND expires_at IS NOT NULL AND expires_at > 0 AND expires_at <= :now',
            [':listed' => Transfer::STATUS_LISTED, ':bid' => Transfer::STATUS_BID_MADE, ':now' => $now]
        )->queryColumn();

        $expiredCount = 0;
        foreach ($rows as $tid) {
            $t = Transfer::findOne((int) $tid);
            if (!$t) {
                continue;
            }
            $t->status      = Transfer::STATUS_EXPIRED;
            $t->resolved_at = $now;
            $t->save(false, ['status', 'resolved_at', 'updated_at']);
            TransferNotificationService::notifySellerExpired($t);
            // Reject all pending offers on this listing
            TransferOffer::updateAll(
                ['status' => TransferOffer::STATUS_REJECTED, 'updated_at' => $now],
                ['transfer_id' => (int) $t->id, 'status' => TransferOffer::STATUS_PENDING]
            );
            $expiredCount++;
        }

        $this->stdout("⏱ Trasferimenti scaduti: {$expiredCount}\n");

        // Run CPU buy/sell cycle now that market may have changed
        $cpuTransfers = $this->runCpuTransferMarketCycle();
        $this->stdout("🤖 Mercato CPU: risposte {$cpuTransfers['offersHandled']} · nuove offerte {$cpuTransfers['offersCreated']} · cessioni {$cpuTransfers['listed']} · prestiti offerti {$cpuTransfers['loaned']}\n");

        return ExitCode::OK;
    }

    /**
     * Applies DAILY training effects to all players.
     * Reads training_skill allocation for each team and updates individual stats.
     *
     * Usage: ./yii economy/apply-daily-training
     */
    public function actionApplyDailyTraining(): int
    {
        return $this->actionApplyWeeklyTraining();
    }

    /**
     * Legacy alias kept for backward compatibility.
     * Internally it now executes daily-scaled training logic.
     *
     * Usage: ./yii economy/apply-weekly-training
     */
    public function actionApplyWeeklyTraining(): int
    {
        // Retry-storm guard: this job runs on an 86400s schedule, but a slow
        // full-world pass can exceed the orchestrator's HTTP timeout. That marks
        // the run "failed" and retries every 30s, re-running this (slow) pass
        // each time and flooding training_log with duplicate entries. Skip if
        // a pass already started recently — the fast no-op response restores
        // the normal daily cadence.
        $cooldownKey = 'economy_daily_training_cooldown';
        if (Yii::$app->cache->get($cooldownKey)) {
            $this->stdout("⏭ Daily training già eseguito di recente, skip.\n");
            return ExitCode::OK;
        }
        Yii::$app->cache->set($cooldownKey, true, 3600);

        $season = (int) Yii::$app->db->createCommand(
            'SELECT MIN(season) FROM {{%competition}}'
        )->queryScalar() ?: 1;
        $week = (int) date('W');
        $now = time();
        $dailyScale = $this->dailyTrainingScale();
        $seasonDaysForTactic = $this->seasonDaysForTacticTraining();
        $tacticSeasonGainCap = 75;
        $tacticSeasonDecayAtZero = 50;
        $hasSetPieceAlloc = $this->hasSetPiecePhysicalAllocColumn();

        $statMap = [
            'alloc_po' => 'skill_po', 'alloc_df' => 'skill_df',
            'alloc_cn' => 'skill_cn', 'alloc_pa' => 'skill_pa',
            'alloc_rg' => 'skill_rg', 'alloc_cr' => 'skill_cr',
            'alloc_tc' => 'skill_tc', 'alloc_tr' => 'skill_tr',
            'alloc_calci_piazzati' => 'skill_cp',
        ];
        $tacticFields = TacticalTrainingHelper::FIELDS;

        $cpuTrainingRebalanced = $this->rebalanceCpuTrainingAllocations($season, $now);
        if ($cpuTrainingRebalanced > 0) {
            $this->stdout("🤖 Training CPU auto-bilanciato: {$cpuTrainingRebalanced} squadre\n");
        }

        $teams = Team::find()->all();

        foreach ($teams as $team) {
            $skillRow = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_skill}} WHERE team_id=:t AND season=:s',
                [':t' => $team->id, ':s' => $season]
            )->queryOne();
            $tacticRow = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_tactic}} WHERE team_id=:t AND season=:s',
                [':t' => $team->id, ':s' => $season]
            )->queryOne();
            $tacticPlan = null;
            try {
                $tacticPlan = Yii::$app->db->createCommand(
                    'SELECT * FROM {{%training_tactic_plan}} WHERE team_id=:t AND season=:s',
                    [':t' => $team->id, ':s' => $season]
                )->queryOne();
            } catch (\Throwable) {
                $tacticPlan = null;
            }

            if (!$skillRow) {
                $skillRow = TrainingPlayerHelper::defaultLegacyRow();
            }
            if (!$tacticRow) {
                $tacticRow = TacticalTrainingHelper::DEFAULT_LEVELS;
            }
            if (!$tacticPlan) {
                $tacticPlan = TacticalTrainingHelper::DEFAULT_PLAN;
            }

            $players  = Player::find()->where(['team_id' => $team->id])->all();
            if (TrainingPlayerHelper::hasTable()) {
                TrainingPlayerHelper::ensureTeamRows((int) $team->id, $season, $players);
            }
            $playerTrainingRows = TrainingPlayerHelper::loadTeamRows((int) $team->id, $season);

            // Staff physical bonus
            $staffRows = Yii::$app->db->createCommand(
                'SELECT role, efficiency FROM {{%staff}} WHERE team_id=:t',
                [':t' => $team->id]
            )->queryAll();
            $staffMod = 1.0;
            $headCoachEff = 0.0;
            $assistantCoachEff = 0.0;
            $gkCoachEff = 0.0;
            $fitnessCoachEff = 0.0;
            $youthCoachEff = 0.0;
            $doctorEff = 0.0;
            foreach ($staffRows as $s) {
                $role = (string) ($s['role'] ?? '');
                $eff  = max(0.0, (float) ($s['efficiency'] ?? 0));
                if (in_array($role, ['head_coach', 'assistant_coach', 'fitness_coach'], true)) {
                    $staffMod += $eff / 1000;
                }
                switch ($role) {
                    case Staff::ROLE_HEAD_COACH:
                        $headCoachEff = max($headCoachEff, $eff);
                        break;
                    case Staff::ROLE_ASSISTANT_COACH:
                        $assistantCoachEff = max($assistantCoachEff, $eff);
                        break;
                    case Staff::ROLE_GOALKEEPING_COACH:
                        $gkCoachEff = max($gkCoachEff, $eff);
                        break;
                    case Staff::ROLE_FITNESS_COACH:
                        $fitnessCoachEff = max($fitnessCoachEff, $eff);
                        break;
                    case Staff::ROLE_YOUTH_COACH:
                        $youthCoachEff = max($youthCoachEff, $eff);
                        break;
                    case Staff::ROLE_DOCTOR:
                        $doctorEff = max($doctorEff, $eff);
                        break;
                }
            }
            // SIP-0122: infrastructure bonuses for this team
            $infraBonuses = ClubInfrastructure::getTeamBonuses((int) $team->id);
            $staffMod += (float) $infraBonuses['staffMod'];
            $infraFreshBonus = (float) $infraBonuses['freshBonus'];
            $infraTalentGrowthMod = (float) $infraBonuses['talentGrowthMod'];
            // SIP-0209 #4: physio room mitigates training injury risk for this team.
            $infraInjuryPrevention = (float) ($infraBonuses['injuryPreventionMod'] ?? 0.0);
            // SIP-0211 Part B: head-coach trait (passive effects apply to CPU too).
            $coachTrait = \app\components\CoachTraitService::teamTrait((int) $team->id);

            // SIP-0211: "Rest Day" bypass — if the coach granted a rest, the players who
            // played the referenced match get gym treated as 0 THIS cycle only (freshness
            // recovery), without touching their stored gym plan. Consumed after this pass.
            $restPlayerIds = [];
            if ((int) $team->coach_rest_pending === 1) {
                $restFixtureId = (int) ($team->coach_rest_fixture_id ?? 0);
                if ($restFixtureId > 0) {
                    $ids = Yii::$app->db->createCommand(
                        'SELECT player_id FROM {{%player_stat}} WHERE fixture_id = :f AND minutes_played > 0',
                        [':f' => $restFixtureId]
                    )->queryColumn();
                    foreach ($ids as $rid) {
                        $restPlayerIds[(int) $rid] = true;
                    }
                }
                $team->coach_rest_pending = 0;
                $team->coach_rest_fixture_id = null;
                $team->save(false, ['coach_rest_pending', 'coach_rest_fixture_id']);
            }

            // Tactician speeds up tactical training.
            $tacticalStaffMod = (1 + (($headCoachEff * 0.10) / 100))
                * \app\components\CoachTraitService::tacticTrainingMultiplier($coachTrait);
            $assistantSkillMod = 1 + (($assistantCoachEff * 0.05) / 100);
            $gkSkillMod = 1 + (($gkCoachEff * 0.15) / 100);
            $tacticSeasonBaseline = $this->loadTacticSeasonBaseline(
                (int) $team->id,
                $season,
                $tacticFields,
                $tacticRow
            );

            // Tactical LEVEL progression/decay from daily training plan.
            $tacticChanged = false;
            $tacticUpdate = ['updated_at' => $now];
            $tacticLogRows = [];
            foreach ($tacticFields as $field) {
                $value = max(0, min(100, (int) ($tacticRow[$field] ?? 0)));
                $alloc = max(0, min(100, (int) ($tacticPlan[$field] ?? 0)));
                $baseline = max(0, min(100, (int) ($tacticSeasonBaseline[$field] ?? $value)));
                $seasonCap = min(100, $baseline + $tacticSeasonGainCap);
                $original = $value;
                $rawDelta = 0.0;

                if (in_array($field, TacticalTrainingHelper::ORGANIZATION_FIELDS, true)) {
                    $progress = TacticalTrainingHelper::organizationDailyProgress(
                        $value,
                        $alloc,
                        $seasonDaysForTactic,
                        $tacticalStaffMod,
                        $tacticSeasonDecayAtZero
                    );
                    $rawDelta = (float) $progress['delta'];
                    if ($rawDelta < -0.001) {
                        $delta = $this->rollScaledPositive(abs($rawDelta), 1.0);
                        if ($delta > 0) {
                            $value = max(0, $value - $delta);
                        }
                    } elseif ($rawDelta > 0.001) {
                        $delta = $this->rollScaledPositive($rawDelta, 1.0);
                        if ($delta > 0) {
                            $value = min((int) $progress['limit'], $seasonCap, $value + $delta);
                        }
                    }
                } elseif ($alloc <= 5) {
                    $decayFactor = 1.0 - ($alloc / 5.0);
                    $expectedDecay = ($tacticSeasonDecayAtZero / max(1, $seasonDaysForTactic)) * $decayFactor;
                    if ($expectedDecay > 0.01) {
                        $delta = $this->rollScaledPositive($expectedDecay, 1.0);
                        $rawDelta = -$expectedDecay;
                        if ($delta > 0) {
                            $value = max(0, $value - $delta);
                        }
                    }
                } else {
                    $progress = $this->tacticExpectedDailyGain($value, $alloc, $seasonDaysForTactic, $tacticalStaffMod);
                    $expectedGain = (float) $progress['gain'];
                    $phaseLimit = (int) $progress['limit'];

                    if ($expectedGain > 0.001) {
                        $delta = $this->rollScaledPositive($expectedGain, 1.0);
                        $rawDelta = $expectedGain;
                        if ($delta > 0) {
                            $value = min($phaseLimit, $value + $delta);
                        }
                    }
                }

                if ($value !== $original) {
                    $tacticChanged = true;
                }
                $tacticRow[$field] = $value;
                $tacticUpdate[$field] = $value;

                if ($rawDelta !== 0.0) {
                    $tacticLogRows[] = [(int) $team->id, $season, $field, round($rawDelta, 4), (int) $value, $now];
                }
            }
            if (!empty($tacticLogRows)) {
                Yii::$app->db->createCommand()->batchInsert(
                    '{{%training_tactic_log}}',
                    ['team_id', 'season', 'stat', 'xp_gained', 'new_value', 'created_at'],
                    $tacticLogRows
                )->execute();
            }
            if ($tacticChanged && !empty($tacticRow['id'])) {
                Yii::$app->db->createCommand()->update(
                    '{{%training_tactic}}',
                    $tacticUpdate,
                    ['id' => (int) $tacticRow['id']]
                )->execute();
            }
            try {
                $snapshotDate = date('Y-m-d', $now);
                $snapshotValues = [];
                foreach ($tacticFields as $field) {
                    $snapshotValues[$field] = (int) $tacticRow[$field];
                }
                Yii::$app->db->createCommand()->upsert('{{%training_tactic_snapshot}}', array_merge([
                    'team_id' => (int) $team->id,
                    'season' => $season,
                    'snapshot_date' => $snapshotDate,
                    'created_at' => $now,
                ], $snapshotValues), array_merge($snapshotValues, [
                    'created_at' => $now,
                ]))->execute();
            } catch (\Throwable) {
                // Snapshot table may not be migrated yet.
            }

            $matchSoon = Fixture::find()
                ->where(['status' => Fixture::STATUS_SCHEDULED])
                ->andWhere(['between', 'match_date', $now, $now + (3 * 86400)])
                ->andWhere(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
                ->exists();

            $players  = Player::find()->where(['team_id' => $team->id])->all();
            $teamAverageForm = 50;
            if (!empty($players)) {
                $teamAverageForm = (int) round(array_sum(array_map(
                    static fn(Player $p): int => (int) $p->form,
                    $players
                )) / count($players));
            }

            // SIP-0232: minutes played in the rhythm window (any match type — league, friendly,
            // youth), used to drive the condition-as-match-rhythm model below.
            $recentMinutes = [];
            if (!empty($players)) {
                $pidList = array_map(static fn(Player $p): int => (int) $p->id, $players);
                $rhythmSince = $now - (\app\components\ConditionRhythmHelper::RHYTHM_WINDOW_DAYS * 86400);
                $mrows = Yii::$app->db->createCommand(
                    'SELECT ps.player_id, COALESCE(SUM(ps.minutes_played), 0) AS m
                     FROM {{%player_stat}} ps
                     JOIN {{%fixture}} f ON f.id = ps.fixture_id
                     WHERE ps.player_id IN (' . implode(',', $pidList) . ')
                       AND f.match_date >= ' . (int) $rhythmSince . '
                     GROUP BY ps.player_id'
                )->queryAll();
                foreach ($mrows as $mr) {
                    $recentMinutes[(int) $mr['player_id']] = (int) $mr['m'];
                }
            }

            $activeFormation = Formation::find()
                ->where(['team_id' => $team->id, 'is_active' => 1])
                ->with('slots')
                ->one();
            $starterIds = [];
            $captainId = 0;
            if ($activeFormation) {
                $captainId = (int) ($activeFormation->captain_player_id ?? 0);
                foreach ($activeFormation->slots as $slot) {
                    if ((int) ($slot->zone ?? 0) > 63) {
                        continue;
                    }
                    $pid = (int) ($slot->player_id ?? 0);
                    if ($pid > 0) {
                        $starterIds[$pid] = true;
                    }
                }
            }
            $playersById = [];
            foreach ($players as $p) {
                $playersById[(int) $p->id] = $p;
            }
            $captainCharacter = $captainId > 0 && isset($playersById[$captainId])
                ? CharacterTraitHelper::normalize((string) $playersById[$captainId]->character)
                : '';
            $teamCaptainAura = $captainCharacter === 'carismatico' ? 1.05 : 1.00;

            // SIP-0107: load XP accumulators for deterministic skill training
            $playerIds = array_map(fn(Player $p) => (int) $p->id, $players);
            $xpAccum = [];
            if (!empty($playerIds)) {
                $xpRows = Yii::$app->db->createCommand(
                    'SELECT * FROM {{%player_skill_xp}} WHERE player_id IN (' . implode(',', $playerIds) . ')'
                )->queryAll();
                foreach ($xpRows as $row) {
                    $xpAccum[(int) $row['player_id']] = $row;
                }
            }
            $xpCols = ['xp_po','xp_df','xp_cn','xp_pa','xp_rg','xp_cr','xp_tc','xp_tr','xp_cp','xp_form','xp_cond'];
            foreach ($playerIds as $pid) {
                if (!isset($xpAccum[$pid])) {
                    $xpAccum[$pid] = array_fill_keys($xpCols, 0.0);
                }
            }

            $improved = 0;
            $talentLevelUps = 0;
            $freshnessAdjusted = 0;
            $formPenalties = 0.0;
            $trainingInjuries = 0;
            $loadSum = 0;
            $loadCount = 0;
            $trainingLogRows = [];

            foreach ($players as $player) {
                // Skip injured players — no training effect
                if ($player->injury_weeks > 0) {
                    continue;
                }

                $ageMod  = TrainingPlayerHelper::ageGrowthModifier((int) $player->age);
                $changed = false;
                $pid = (int) $player->id;
                $playerTrainingRow = $playerTrainingRows[$pid] ?? TrainingPlayerHelper::seedFromLegacy($skillRow);
                if ((int) ($player->is_youth ?? 0) === 1) {
                    $playerTrainingRow = TrainingPlayerHelper::automaticRolePreset(
                        (string) ($player->position ?? 'MF'),
                        (int) ($player->freshness ?? 100)
                    );
                }

                // ── Skill stats (SIP-0107: deterministic XP accumulation) ───
                // net = alloc - 5: stable at 5, decay below, growth above.
                // Growth rate: alloc=100 → +1/week. Decay rate: alloc=0 → -0.5/week.
                foreach ($statMap as $alloc => $stat) {
                    $pts     = (int)($playerTrainingRow[$alloc] ?? 0);
                    $isCaptain = $captainId > 0 && $pid === $captainId;
                    $benchedStreak = isset($starterIds[$pid]) ? 0 : 2;
                    $charMod = CharacterTraitHelper::trainingModifier(
                        $player->character ?? '',
                        $stat,
                        $player->position ?? '',
                        $isCaptain,
                        $teamAverageForm,
                        $benchedStreak
                    );
                    if ($teamCaptainAura > 1.0 && !$isCaptain) {
                        $charMod *= $teamCaptainAura;
                    }
                    $playerStaffMod = $staffMod;
                    if ((int) ($player->is_youth ?? 0) === 1 && $youthCoachEff > 0) {
                        $playerStaffMod += $youthCoachEff / 1000;
                    }
                    $skillMod = $assistantSkillMod;
                    if ($stat === 'skill_po') {
                        $skillMod *= $gkSkillMod;
                    }
                    // Off-role skills train/decay only at MIN_RELEVANCE rate, so a
                    // high team-wide "Saves" allocation doesn't grow an outfield
                    // player's skill_po as fast as the goalkeeper's.
                    $roleMod = TrainingRoleHelper::relevance($stat, $player->position ?? '');

                    $net = $pts - 5;
                    if ($net > 0) {
                        $skillPhaseMod = $this->technicalSkillPhaseModifier((int) $player->$stat);
                        // Physical build biases which skills grow faster (e.g. tall → heading/defence).
                        $physMod = PhysicalHelper::physicalSkillGrowthMod(
                            (int) ($player->height_cm ?? 180),
                            (int) ($player->weight_kg ?? 75),
                            $stat
                        );
                        $rawDelta = ($net / 95.0) * $ageMod * $charMod * $playerStaffMod * $skillMod * $roleMod * $skillPhaseMod * $physMod * $dailyScale;
                    } elseif ($net < 0) {
                        // Decay: no charMod/staffMod — neglected skills decay regardless of coaching
                        $rawDelta = ($net / 5.0) * 0.5 * $roleMod * $dailyScale;
                    } else {
                        $rawDelta = 0.0;
                    }

                    $xpCol = str_replace('skill_', 'xp_', $stat);
                    $xpAccum[$pid][$xpCol] = (float)($xpAccum[$pid][$xpCol] ?? 0.0) + $rawDelta;
                    $acc = $xpAccum[$pid][$xpCol];

                    if ($acc >= 1.0) {
                        $apply = (int) floor($acc);
                        $player->$stat = min(99, $player->$stat + $apply);
                        $xpAccum[$pid][$xpCol] -= $apply;
                        $changed = true;
                    } elseif ($acc <= -1.0 && $player->$stat > 30) {
                        $apply = (int) floor(abs($acc));
                        $player->$stat = max(1, $player->$stat - $apply);
                        $xpAccum[$pid][$xpCol] += $apply;
                        $changed = true;
                    }

                    if ($rawDelta !== 0.0) {
                        $trainingLogRows[] = [(int) $team->id, $pid, $week, $season, $stat, round($rawDelta, 4), (int) $player->$stat, $now];
                    }
                }

                // ── Forma and condition — faster recovery than technical skills ──
                // Form/condition use 10x multiplier so full recovery (0→70) takes ~7 weeks
                // at max allocation. With zero allocation: passive drift toward natural
                // baseline (60) so players always recover if left to rest.
                $formAlloc = (int)($skillRow['alloc_forma'] ?? 0);
                $condAlloc = (int)($skillRow['alloc_cond']  ?? 0);
                $formNatural = 60;
                $condNatural = 60;
                // alloc=50 → +1/day, alloc=100 → +2/day, alloc=0 → -1/day
                $formCondScale = 19.0 / 3.0; // ≈ 6.333: (45/95)*(1/3)*scale=1.0 at alloc=50

                $formNet  = $formAlloc - 5;
                $formDelta = $formNet >= 0
                    ? ($formNet / 95.0) * $assistantSkillMod * $dailyScale * $formCondScale
                    : ($formNet / 5.0) * 3.0 * $dailyScale;
                if ((int) $player->form < $formNatural) {
                    $formDelta = max($formDelta, 0.5 * $dailyScale * $formCondScale);
                }

                // SIP-0232: condition = match rhythm. The old training-driven delta survives only
                // as a reduced RESIDUAL; the dominant driver is recent match minutes — a fast gain
                // if the player has played (scaled by minutes), a slow decay if benched.
                $condNet  = $condAlloc - 5;
                $condTraining = $condNet >= 0
                    ? ($condNet / 95.0) * $assistantSkillMod * $dailyScale * $formCondScale
                    : ($condNet / 5.0) * 3.0 * $dailyScale;
                $condDelta = $condTraining * \app\components\ConditionRhythmHelper::trainingResidualWeight()
                    + \app\components\ConditionRhythmHelper::rhythmDelta((int) ($recentMinutes[$pid] ?? 0));

                $xpAccum[$pid]['xp_form'] = (float) ($xpAccum[$pid]['xp_form'] ?? 0.0) + $formDelta;
                $xpAccum[$pid]['xp_cond'] = (float) ($xpAccum[$pid]['xp_cond'] ?? 0.0) + $condDelta;

                $formAcc = (float) $xpAccum[$pid]['xp_form'];
                if ($formAcc >= 1.0) {
                    $apply = (int) floor($formAcc);
                    $player->form = min(99, (int) $player->form + $apply);
                    $xpAccum[$pid]['xp_form'] -= $apply;
                    $changed = true;
                } elseif ($formAcc <= -1.0) {
                    $apply = (int) floor(abs($formAcc));
                    $player->form = max(0, (int) $player->form - $apply);
                    $xpAccum[$pid]['xp_form'] += $apply;
                    $changed = true;
                }

                $condAcc = (float) $xpAccum[$pid]['xp_cond'];
                if ($condAcc >= 1.0) {
                    $apply = (int) floor($condAcc);
                    // SIP-0232: the full ceiling is reached only by playing.
                    $player->condition = min(\app\components\ConditionRhythmHelper::CEILING, (int) $player->condition + $apply);
                    $xpAccum[$pid]['xp_cond'] -= $apply;
                    $changed = true;
                } elseif ($condAcc <= -1.0) {
                    $apply = (int) floor(abs($condAcc));
                    // SIP-0232: bench decay does not fall below the floor from above it.
                    $player->condition = \app\components\ConditionRhythmHelper::clampDecay(
                        (int) $player->condition,
                        (int) $player->condition - $apply
                    );
                    $xpAccum[$pid]['xp_cond'] += $apply;
                    $changed = true;
                }

                if ($formDelta !== 0.0) {
                    $trainingLogRows[] = [(int) $team->id, (int) $player->id, $week, $season, 'form', round($formDelta, 4), (int) $player->form, $now];
                }
                if ($condDelta !== 0.0) {
                    $trainingLogRows[] = [(int) $team->id, (int) $player->id, $week, $season, 'condition', round($condDelta, 4), (int) $player->condition, $now];
                }

                $playerTrainingRow = $playerTrainingRows[$pid] ?? TrainingPlayerHelper::seedFromLegacy($skillRow);
                $gymLoad = 0;
                if (isset($restPlayerIds[$pid])) {
                    // SIP-0211 rest-day bypass: this player rests → gym treated as 0.
                    $gymLoad = 0;
                } else {
                    foreach (TrainingPlayerHelper::GYM_FIELDS as $allocKey) {
                        $gymLoad += max(0, min(100, (int) ($playerTrainingRow[$allocKey] ?? 0)));
                    }
                }
                $physicalLoad = PhysicalHelper::physicalTrainingLoad($gymLoad);
                $loadSum += $physicalLoad;
                $loadCount++;

                // Freshness delta depends only on the GYM allocation (forma+cond).
                // Tactics, coach, morale, character and BMI do not affect it (design rule).
                $playerFreshDelta = PhysicalHelper::dailyFreshnessDelta((int) $gymLoad);
                if ($playerFreshDelta !== 0) {
                    $player->freshness = max(0, min(100, (int) $player->freshness + $playerFreshDelta));
                    $changed = true;
                    $freshnessAdjusted++;
                    $trainingLogRows[] = [(int) $team->id, (int) $player->id, $week, $season, 'freshness', (float) $playerFreshDelta, (int) $player->freshness, $now];
                }

                // SIP-0209 #4: heavy GYM training can cause an injury; risk scales
                // with physical load and is mitigated by the physio room.
                if ($physicalLoad > 50) {
                    $injuryChance = PhysicalHelper::trainingInjuryRisk($physicalLoad, $infraInjuryPrevention)
                        * \app\components\CoachTraitService::trainingInjuryMultiplier($coachTrait);
                    if ($injuryChance > 0.0 && mt_rand(1, 100000) <= (int) round($injuryChance * 100000)) {
                        $roll = mt_rand(1, 100);
                        $injType = match (true) {
                            $roll <= 75 => 'lieve',
                            $roll <= 95 => 'medio',
                            default     => 'grave',
                        };
                        $player->injury_weeks = match ($injType) {
                            'lieve' => mt_rand(1, 2),
                            'medio' => mt_rand(3, 4),
                            'grave' => mt_rand(5, 6),
                        };
                        $player->injury_type = $injType;
                        $player->condition   = 0;
                        $changed = true;
                        $trainingInjuries++;
                        $trainingLogRows[] = [(int) $team->id, (int) $player->id, $week, $season, 'training_injury', (float) $player->injury_weeks, (int) $player->injury_weeks, $now];
                        if ($team->user_id) {
                            NotificationService::injury((int) $team->user_id, (string) $player->name, $injType, (int) $player->injury_weeks);
                        }
                    }
                }

                // SIP-0039: match-week penalty on heavy GYM load only — tactical
                // training must not penalise player form (design rule).
                if ($matchSoon && $physicalLoad > 60) {
                    $formPenalty = (($physicalLoad - 60) * 0.1) * $dailyScale;
                    $newForm = max(0, (int) round($player->form - $formPenalty));
                    if ($newForm !== (int) $player->form) {
                        $player->form = $newForm;
                        $changed = true;
                        $formPenalties += $formPenalty;
                        $trainingLogRows[] = [(int) $team->id, (int) $player->id, $week, $season, 'form_match_penalty', round(-$formPenalty, 3), (int) $player->form, $now];
                    }
                }

                if ($changed) {
                    // Recalculate general_skill as average of 8 skills
                    $player->general_skill = (int) round(
                        ($player->skill_po + $player->skill_df + $player->skill_cn
                        + $player->skill_pa + $player->skill_rg + $player->skill_cr
                        + $player->skill_tc + $player->skill_tr) / 8
                    );
                    $player->save(false);
                    $improved++;
                }

                $talentLevelUps += PlayerAttributeHelper::progressTalentsDaily(
                    $player,
                    $playerTrainingRow,
                    $infraTalentGrowthMod
                );
            }

            if (!empty($trainingLogRows)) {
                Yii::$app->db->createCommand()->batchInsert(
                    '{{%training_log}}',
                    ['team_id', 'player_id', 'week', 'season', 'stat', 'xp_gained', 'new_value', 'created_at'],
                    $trainingLogRows
                )->execute();
            }

            // SIP-0107: persist XP accumulators for all players in this team
            foreach ($xpAccum as $pid => $xpData) {
                $row = [
                    'player_id'  => $pid,
                    'xp_po'      => round((float)($xpData['xp_po'] ?? 0.0), 4),
                    'xp_df'      => round((float)($xpData['xp_df'] ?? 0.0), 4),
                    'xp_cn'      => round((float)($xpData['xp_cn'] ?? 0.0), 4),
                    'xp_pa'      => round((float)($xpData['xp_pa'] ?? 0.0), 4),
                    'xp_rg'      => round((float)($xpData['xp_rg'] ?? 0.0), 4),
                    'xp_cr'      => round((float)($xpData['xp_cr'] ?? 0.0), 4),
                    'xp_tc'      => round((float)($xpData['xp_tc'] ?? 0.0), 4),
                    'xp_tr'      => round((float)($xpData['xp_tr'] ?? 0.0), 4),
                    'xp_cp'      => round((float)($xpData['xp_cp'] ?? 0.0), 4),
                    'xp_form'    => round((float)($xpData['xp_form'] ?? 0.0), 4),
                    'xp_cond'    => round((float)($xpData['xp_cond'] ?? 0.0), 4),
                    'updated_at' => $now,
                ];
                Yii::$app->db->createCommand()->upsert('{{%player_skill_xp}}', $row, [
                    'xp_po' => $row['xp_po'], 'xp_df' => $row['xp_df'],
                    'xp_cn' => $row['xp_cn'], 'xp_pa' => $row['xp_pa'],
                    'xp_rg' => $row['xp_rg'], 'xp_cr' => $row['xp_cr'],
                    'xp_tc' => $row['xp_tc'], 'xp_tr' => $row['xp_tr'],
                    'xp_cp' => $row['xp_cp'], 'xp_form' => $row['xp_form'],
                    'xp_cond' => $row['xp_cond'], 'updated_at' => $row['updated_at'],
                ])->execute();
            }

            // SIP-0061: write snapshot for progress charts (daily cadence)
            foreach ($players as $player) {
                \app\models\TrainingSnapshot::writeSnapshot($team->id, (int)$player->id, $player);
            }

            // SIP-0131 + SIP-0197: morale update — idempotent per fixture
            $lastFixture = Fixture::find()
                ->where(['status' => Fixture::STATUS_FINISHED])
                ->andWhere(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
                ->orderBy(['match_date' => SORT_DESC])
                ->one();

            $teamWon = false;
            $teamLost = false;
            $moraleFixtureId = $lastFixture ? (int) $lastFixture->id : 0;
            $competitionWeight = 1.0;
            $lastWasFriendly = false;
            if ($lastFixture && $lastFixture->home_score !== null && $lastFixture->away_score !== null) {
                $isHome   = (int) $lastFixture->home_team_id === (int) $team->id;
                $teamScore = $isHome ? (int) $lastFixture->home_score : (int) $lastFixture->away_score;
                $oppScore  = $isHome ? (int) $lastFixture->away_score : (int) $lastFixture->home_score;
                if ($teamScore > $oppScore) {
                    $teamWon  = true;
                } elseif ($teamScore < $oppScore) {
                    $teamLost = true;
                }
                if ($lastFixture->competition && $lastFixture->competition->type === 'friendly') {
                    $competitionWeight = 0.35;
                    $lastWasFriendly = true;
                }
            }

            $moraleAlreadyProcessed = $moraleFixtureId > 0 && (bool) Yii::$app->db->createCommand(
                'SELECT 1 FROM {{%training_log}} WHERE team_id = :t AND stat = :s AND new_value = :f LIMIT 1',
                [':t' => (int) $team->id, ':s' => 'morale_fixture', ':f' => $moraleFixtureId]
            )->queryScalar();

            // SIP-0211 Part B: active-trait state, once per newly-processed fixture.
            if (!$moraleAlreadyProcessed && $moraleFixtureId > 0) {
                $traitStateChanged = false;
                if (
                    \app\components\CoachTraitService::earnsRestDay($coachTrait, $teamWon, $lastWasFriendly)
                    && (int) $team->coach_rest_available !== 1
                ) {
                    $team->coach_rest_available = 1;
                    $traitStateChanged = true;
                }
                if ((int) $team->coach_motivator_cd > 0) {
                    $team->coach_motivator_cd = max(0, (int) $team->coach_motivator_cd - 1);
                    $traitStateChanged = true;
                }
                if ($traitStateChanged) {
                    $team->save(false, ['coach_rest_available', 'coach_motivator_cd']);
                }
            }

            $playerIdList = array_map(fn(Player $p) => (int) $p->id, $players);
            $activeContracts = !empty($playerIdList) ? Contract::find()
                ->where(['player_id' => $playerIdList, 'status' => 'active'])
                ->indexBy('player_id')
                ->all() : [];

            $moraleUpdated = 0;
            foreach ($players as $player) {
                $pid = (int) $player->id;
                $moraleDelta = 0;

                if (!$moraleAlreadyProcessed && $moraleFixtureId > 0) {
                    if ($teamWon) {
                        $moraleDelta += isset($starterIds[$pid]) ? 5 : 2;
                    }
                    if ($teamLost) {
                        $moraleDelta -= 2;
                    }
                    // SIP-0211 Part B: Dressing-room Leader cancels the bench penalty.
                    if (
                        !isset($starterIds[$pid]) && !$teamWon
                        && !\app\components\CoachTraitService::keepsBenchMorale($coachTrait)
                    ) {
                        $moraleDelta -= 1;
                    }
                }
                if ($player->injury_weeks > 0) {
                    $moraleDelta -= 8;
                }

                /** @var Contract|null $contract */
                $contract = $activeContracts[$pid] ?? null;
                if ($contract && (int) $contract->season_end <= $season) {
                    $moraleDelta -= 5;
                }

                $moraleDelta = (int) round($moraleDelta * $competitionWeight);

                if ($moraleDelta === 0) {
                    continue;
                }

                $player->morale = max(0, min(100, (int) $player->morale + $moraleDelta));

                if ($player->morale < 25) {
                    $player->morale_low_weeks = (int) $player->morale_low_weeks + 1;
                    if ((int) $player->morale_low_weeks >= 3 && (int) $team->user_id > 0) {
                        NewsService::create(
                            (int) $team->user_id,
                            'transfer',
                            '😠',
                            Yii::t('app', 'Transfer request'),
                            Yii::t('app', '{name} is very unhappy and wants to leave.', ['name' => $player->name]),
                            '/player/view?id=' . $player->id
                        );
                        $player->morale_low_weeks = 0;
                    }
                } else {
                    $player->morale_low_weeks = 0;
                }

                $player->save(false);
                $moraleUpdated++;
            }
            if ($moraleUpdated > 0) {
                $this->stdout("😊 {$team->name}: morale aggiornato {$moraleUpdated} giocatori\n");
            }
            if (!$moraleAlreadyProcessed && $moraleFixtureId > 0) {
                Yii::$app->db->createCommand()->insert('{{%training_log}}', [
                    'team_id' => (int) $team->id,
                    'player_id' => 0,
                    'week' => $week,
                    'season' => $season,
                    'stat' => 'morale_fixture',
                    'xp_gained' => 0,
                    'new_value' => $moraleFixtureId,
                    'created_at' => $now,
                ])->execute();
            }

            $avgLoad = $loadCount > 0 ? (int) round($loadSum / $loadCount) : 0;
            $this->stdout(
                "📈 {$team->name}: training={$improved} · talenti +lvl {$talentLevelUps} · "
                . "fatica(load {$avgLoad}) freshnessAdj={$freshnessAdjusted} · "
                . 'matchSoon=' . ($matchSoon ? 'yes' : 'no') . ' formPenalty=' . round($formPenalties, 2)
                . " injuries={$trainingInjuries}\n"
            );
        }

        // SIP-0068: daily decay of quadrant + cell experience
        try {
            (new \app\components\PlayerExperienceService())->applyDailyDecay();
            $this->stdout("🎯 SIP-0068: exp decay applied\n");
        } catch (\Throwable $e) {
            $this->stdout("⚠️ SIP-0068 decay error: {$e->getMessage()}\n");
        }

        $auctionResult = $this->resolveExpiredMarketBids();
        $this->stdout("🔨 Aste risolte: {$auctionResult['resolved']} · vinte {$auctionResult['won']} · perse {$auctionResult['lost']}\n");

        // SIP-0121: complete any stadium construction whose timer has elapsed
        $completed = 0;
        $stadiums = Stadium::find()->where(['IS NOT', 'construction_ends_at', null])->all();
        foreach ($stadiums as $s) {
            if ($s->checkAndCompleteConstruction()) {
                $completed++;
                $this->stdout("🏗️ Stadium {$s->name}: costruzione completata (cap {$s->capacity})\n");
            }
        }
        if ($completed > 0) {
            $this->stdout("🏟️ Costruzioni stadio completate: {$completed}\n");
        }

        // SIP-0122: complete any club infrastructure construction
        $infraCompleted = 0;
        $infraBuildings = ClubInfrastructure::find()->where(['IS NOT', 'build_ends_at', null])->all();
        foreach ($infraBuildings as $b) {
            if ($b->checkAndCompleteConstruction()) {
                $infraCompleted++;
                $label = ClubInfrastructure::getLabel((string) $b->type);
                $this->stdout("🏛️ Infrastruttura {$label} (team {$b->team_id}): Lv {$b->level} completato\n");
            }
        }
        if ($infraCompleted > 0) {
            $this->stdout("🏛️ Infrastrutture completate: {$infraCompleted}\n");
        }

        return ExitCode::OK;
    }

    /**
     * Reduces injury_weeks by 1 for all injured players.
     * Run once per game-week (Monday orchestrator tick).
     *
     * Usage: ./yii economy/apply-weekly-recovery
     */
    public function actionApplyWeeklyRecovery(): int
    {
        $injured = Player::find()->where(['>', 'injury_weeks', 0])->all();
        $doctorEff = Yii::$app->db->createCommand(
            'SELECT team_id, MAX(efficiency) AS eff FROM {{%staff}} WHERE role=:role GROUP BY team_id',
            [':role' => Staff::ROLE_DOCTOR]
        )->queryAll();
        $doctorMap = [];
        foreach ($doctorEff as $row) {
            $doctorMap[(int) $row['team_id']] = max(0.0, (float) ($row['eff'] ?? 0));
        }

        // SIP-0289 DEP-09: medical center bonus — load once per unique team.
        // Percentage of remaining weeks (capped 0.90), not a flat weekly count:
        // a flat +N weeks/level saturated well before level 10 since injuries
        // never exceed 4 weeks of severity.
        $infraMedicalMap = [];
        foreach ($injured as $player) {
            $tid = (int) $player->team_id;
            if ($tid && !isset($infraMedicalMap[$tid])) {
                $b = ClubInfrastructure::getTeamBonuses($tid);
                $infraMedicalMap[$tid] = (float) $b['medicalRecoveryPct'];
            }
        }

        foreach ($injured as $player) {
            $tid = (int) $player->team_id;
            $reduction = 1;
            if ($tid && isset($doctorMap[$tid])) {
                $reduction = 2;
            }
            $weeks = (int) $player->injury_weeks;
            // SIP-0289: the medical center's percentage cut applies to the
            // remaining weeks first; the existing flat doctor/base reduction
            // then applies on top, so severity still matters at level 10.
            if ($tid && isset($infraMedicalMap[$tid]) && $infraMedicalMap[$tid] > 0) {
                $weeks = (int) ceil($weeks * (1 - $infraMedicalMap[$tid]));
            }
            $player->injury_weeks = max(0, $weeks - $reduction);
            if ($player->injury_weeks === 0) {
                $player->injury_type = null;
                $player->condition   = 50;
                $this->stdout("✅ {$player->name} è guarito — torna disponibile.\n");
            }
            $player->save(false);
        }

        $this->stdout('Recovery applicato a ' . count($injured) . " giocatori.\n");

        $staffUpdated = (new StaffProgressionService())->applyWeeklyProgression();
        $this->stdout("🧑‍💼 Staff progression: {$staffUpdated} aggiornati.\n");

        return ExitCode::OK;
    }

    /**
     * Credits match-day revenue to a team's stadium after a home fixture.
     *
     * Usage: ./yii economy/credit-match-revenue <fixture_id> [attendanceFactor]
     *
     * @param int   $fixtureId
     * @param float $attendanceFactor  0.0–1.0 (default 0.70)
     */
    public function actionCreditMatchRevenue(int $fixtureId, float $attendanceFactor = 0.70): int
    {
        $fixture = Fixture::findOne($fixtureId);
        if (!$fixture) {
            $this->stderr("Fixture #$fixtureId non trovata.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $stadium = Stadium::findOne(['team_id' => $fixture->home_team_id]);
        if (!$stadium) {
            $this->stderr("Nessuno stadio per la squadra #{$fixture->home_team_id}.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $revenue = MatchRevenueService::creditFixture($fixture, time(), $attendanceFactor);

        $this->stdout(sprintf(
            "🏟  %s: +€%s di incasso (%.0f%% di occupazione, %d posti)\n",
            $fixture->homeTeam->name,
            number_format($revenue, 0, ',', '.'),
            $attendanceFactor * 100,
            $stadium->capacity
        ));

        return ExitCode::OK;
    }

    /**
     * Season rollover (SIP-0027): archive standings, expire contracts, budget grants,
     * reset standings, generate next season fixtures, increment competition season.
     *
     * Usage: ./yii economy/season-rollover <competition_id> <new_season>
     */
    public function actionSeasonRollover(int $competitionId, int $newSeason): int
    {
        $competition = Competition::findOne($competitionId);
        if (!$competition) {
            $this->stderr("Competizione #$competitionId non trovata.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($competition->type === 'friendly') {
            $this->stderr("Rollover non supportato per competizioni amichevoli.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($newSeason <= $competition->season) {
            $this->stderr("Nuova stagione non valida: attuale={$competition->season}, richiesta={$newSeason}.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        \app\components\CupCompetitionService::progressAll();
        $cupBlock = \app\components\CupCompetitionService::rolloverBlockReason($competition);
        if ($cupBlock !== null) {
            $this->stderr("Rollover bloccato dalle coppe: {$cupBlock}.\n");
            return ExitCode::TEMPFAIL;
        }

        $pendingFixtures = (int) Fixture::find()
            ->where(['competition_id' => $competitionId, 'season' => (int) $competition->season])
            ->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])
            ->count();

        if ($pendingFixtures > 0) {
            $this->stderr("Rollover bloccato: $pendingFixtures fixture non finite nella competizione #$competitionId.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        // SIP-0253: freeze and move the whole domestic A/B/C pyramid before any one league is
        // reset. Rankings come from immutable archives, therefore CPU and human teams follow the
        // same top-three/bottom-three rule without rollover-order contamination.
        if ($competition->type === Competition::TYPE_LEAGUE) {
            try {
                $movement = \app\components\PromotionRelegationService::prepareCountry(
                    (string) $competition->country_code,
                    (int) $competition->season
                );
                if ($movement['applied']) {
                    $this->stdout("Coordinated division movement: {$movement['moves']} moves, {$movement['replacements']} Serie C replacements.\n");
                }
            } catch (\Throwable $e) {
                $this->stderr("Coordinated division movement failed: {$e->getMessage()}\n");
                return ExitCode::UNSPECIFIED_ERROR;
            }
        }

        $isFirstRolloverForSeason = !$this->competitionSeasonAlreadyExists($newSeason);
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();

        try {
            [$rankedTeamIds, $archivedRows] = $this->archiveCompetitionStandings($competition, $newSeason);
            \app\components\CompetitionHonourService::record(
                \app\components\CompetitionHonourService::leagueTitle($competition, $newSeason - 1)
            );
            $this->stdout("🗂  Classifica archiviata: {$archivedRows} righe\n");

            // SIP-0165: Top Scorer / Top Assist season award (league competitions only)
            if ($competition->type === 'league') {
                $topScorer = $db->createCommand(
                    'SELECT ps.player_id, SUM(ps.goals) AS total
                     FROM {{%player_stat}} ps
                     JOIN {{%fixture}} f ON f.id = ps.fixture_id
                     WHERE f.competition_id = :c AND f.season = :season
                     GROUP BY ps.player_id
                     HAVING total > 0
                     ORDER BY total DESC, ps.player_id ASC
                     LIMIT 1',
                    [':c' => $competition->id, ':season' => (int) $competition->season]
                )->queryOne();

                $topAssist = $db->createCommand(
                    'SELECT ps.player_id, SUM(ps.assists) AS total
                     FROM {{%player_stat}} ps
                     JOIN {{%fixture}} f ON f.id = ps.fixture_id
                     WHERE f.competition_id = :c AND f.season = :season
                     GROUP BY ps.player_id
                     HAVING total > 0
                     ORDER BY total DESC, ps.player_id ASC
                     LIMIT 1',
                    [':c' => $competition->id, ':season' => (int) $competition->season]
                )->queryOne();

                if ($topScorer) {
                    $this->grantSeasonAward($competition, $newSeason - 1, (int) $topScorer['player_id'], WageDemand::AWARD_TOP_SCORER);
                }
                if ($topAssist) {
                    $this->grantSeasonAward($competition, $newSeason - 1, (int) $topAssist['player_id'], WageDemand::AWARD_TOP_ASSIST);
                }
                $this->stdout('🥇 Premi capocannoniere/assist man: ' . (($topScorer ? 1 : 0) + ($topAssist ? 1 : 0)) . "\n");
            }

            // SIP-0150: evaluate board mandates for the season just ended
            $mandateEval = 0;
            foreach ($rankedTeamIds as $tid) {
                try {
                    $isHuman = (bool) \app\models\Team::find()->select('id')->where(['id' => $tid, 'is_cpu' => 0])->scalar();
                    if ($isHuman) {
                        \app\components\BoardMandateService::evaluate((int) $tid, (int) $newSeason - 1, $rankedTeamIds);
                        $mandateEval++;
                    }
                } catch (\Throwable) {
                }
            }
            $this->stdout("📋 Board mandate valutati: {$mandateEval}\n");

            $promotionMoves = \app\components\PromotionRelegationService::wasApplied(
                (string) $competition->country_code,
                (int) $competition->season
            ) ? 0 : $this->applyPromotionRelegationHook($competition);
            $this->stdout("↕️  Promozioni/retrocessioni applicate: {$promotionMoves}\n");

            // SIP-0100: seasonal objectives and promotion achievements
            // SIP-0128: award champion/promotion trophies with competition context
            foreach ($rankedTeamIds as $idx => $tid) {
                try {
                    $uid = \app\models\Team::find()->select('user_id')->where(['id' => $tid, 'is_cpu' => 0])->scalar();
                    if ($uid) {
                        \app\components\AchievementService::checkPromotion((int) $uid, (int) $tid);
                        \app\components\AchievementService::checkSeasonalObjectives(
                            (int) $uid,
                            (int) $tid,
                            (int) $competition->id,
                            (int) $newSeason - 1
                        );

                        // Champion trophy for position 1 (rankedTeamIds[0] = first place)
                        if ($idx === 0) {
                            \app\components\TrophyService::award(
                                (int) $uid,
                                \app\models\ManagerTrophy::TYPE_CHAMPION,
                                (int) $newSeason - 1,
                                (int) $tid,
                                (int) $competition->id,
                                \Yii::t('app', 'League champion of {comp} in season {season}.', [
                                    'comp'   => $competition->name,
                                    'season' => $newSeason - 1,
                                ])
                            );
                        }
                    }
                } catch (\Throwable) {
                }
            }

            // SIP-0224: pay the configurable position prizes for the concluded season.
            // Idempotent via league_prize_payout, humans only, league competitions only.
            try {
                $prizesPaid = \app\components\LeaguePrizeService::payForCompetitionSeason($competition, $rankedTeamIds, (int) $newSeason - 1);
                if ($prizesPaid > 0) {
                    $this->stdout(Yii::t('app', 'League prizes paid: {count}', ['count' => $prizesPaid]) . "\n");
                }
            } catch (\Throwable $e) {
                $this->stdout(Yii::t('app', 'League prizes skipped: {error}', ['error' => $e->getMessage()]) . "\n");
            }

            ['expired' => $expired, 'released' => $released] = $this->expireContractsAndReleaseFreeAgents($rankedTeamIds, $newSeason);
            $this->stdout("📋 Contratti scaduti: {$expired} · svincolati: {$released}\n");

            ['expired' => $expiredStaff, 'motivated' => $motivatedDrop] = $this->expireStaffContractsForCompetitionTeams($rankedTeamIds, $newSeason);
            $this->stdout("🧑‍💼 Staff: contratti scaduti {$expiredStaff} · motivazione ridotta {$motivatedDrop}\n");

            $loanReturns = $this->processLoanReturns($newSeason);
            $this->stdout("↩️  Prestiti rientrati: {$loanReturns}\n");

            if ($isFirstRolloverForSeason) {
                $db->createCommand('UPDATE {{%player}} SET age = age + 1')->execute();
                $this->stdout("🎂 Età giocatori aggiornata (+1, eseguito una sola volta per stagione)\n");

                ['evolved' => $evolved, 'retired' => $retired] = $this->applySeasonPlayerEvolutionAndRetirement($newSeason);
                $this->stdout("📈 Progressione skill: {$evolved} · ritirati: {$retired}\n");

                $sponsorRefresh = $this->refreshSponsorMarketForSeason($newSeason);
                $this->stdout(sprintf(
                    "🤝 Sponsor pool: team=%d min=%d target=%d cap=%d | creati=%d rimossi=%d attivi_scaduti=%d offerte=%d tot_sponsor=%d\n",
                    $sponsorRefresh['teams'],
                    $sponsorRefresh['min'],
                    $sponsorRefresh['target'],
                    $sponsorRefresh['max'],
                    $sponsorRefresh['created'],
                    $sponsorRefresh['deleted'],
                    $sponsorRefresh['expiredContracts'],
                    $sponsorRefresh['offersCreated'],
                    $sponsorRefresh['current']
                ));
            }

            $retiredVeterans = $this->retireVeteransWithProbability($newSeason);
            $this->stdout("🛑 Ritiri veterani (35+): {$retiredVeterans}\n");

            $this->applySeasonBudgetGrants($rankedTeamIds);
            $this->stdout("💰 Budget stagionale allocato alle {$this->countTeams($rankedTeamIds)} squadre del campionato\n");

            // SIP-0150: assign new board mandates for the incoming season
            $mandateAssigned = 0;
            foreach ($rankedTeamIds as $tid) {
                try {
                    $isHuman = (bool) \app\models\Team::find()->select('id')->where(['id' => $tid, 'is_cpu' => 0])->scalar();
                    if ($isHuman) {
                        \app\components\BoardMandateService::assignForTeam((int) $tid, $competitionId, $newSeason);
                        $mandateAssigned++;
                    }
                } catch (\Throwable) {
                }
            }
            $this->stdout("📋 Board mandate assegnati: {$mandateAssigned}\n");

            $this->resetSeasonRevenueForTeams($rankedTeamIds);
            $this->stdout("🏟  Incassi stadio azzerati per le squadre del campionato\n");

            $nextSeasonTeamIds = $this->currentCompetitionTeamIds($competitionId);
            if (empty($nextSeasonTeamIds)) {
                $nextSeasonTeamIds = $rankedTeamIds;
            }

            Standing::deleteAll(['competition_id' => $competitionId]);
            $this->recreateZeroStandings($competitionId, $nextSeasonTeamIds);
            $this->stdout("📊 Classifica resettata e ricreata per stagione $newSeason\n");

            Fixture::deleteAll([
                'and',
                ['competition_id' => $competitionId],
                ['!=', 'status', Fixture::STATUS_FINISHED],
            ]);
            $fixturesCreated = $this->generateNextSeasonFixtures($competition, $nextSeasonTeamIds, $newSeason);
            $this->stdout("📅 Nuovo calendario generato: {$fixturesCreated} fixture (stagione {$newSeason})\n");

            \app\models\Player::updateAll(
                ['yellow_cards' => 0, 'red_cards' => 0],
                ['team_id' => $nextSeasonTeamIds]
            );
            $this->stdout('🟨 Cartellini stagionali azzerati per ' . count($nextSeasonTeamIds) . " squadre\n");

            ['generated' => $generatedYouth, 'pool' => $poolCount] = $this->maintainPlayerPool();
            $cpuFilled = $this->maintainCpuRostersFromPool(18);
            $staffRestocked = $this->restockStaffMarketForManagers();
            $this->stdout("🌱 Post-rollover pool: +{$generatedYouth}, totale {$poolCount}\n");
            $this->stdout("🤖 Post-rollover roster CPU: {$cpuFilled}\n");
            $this->stdout("🧑‍💼 Post-rollover staff market: {$staffRestocked}\n");

            $competition->season = $newSeason;
            $competition->save(false);

            // SIP-0256: la lega giovanile segue il senior. Ora che la competizione è alla nuova
            // stagione, crea/allinea il girone youth (calendario pulito + classifica azzerata).
            if ($competition->type === 'league') {
                try {
                    (new \app\components\YouthLeagueService())->ensureYouthCompetition($competition);
                    $this->stdout("🧒 Lega giovanile allineata alla stagione {$newSeason}\n");
                } catch (\Throwable $e) {
                    $this->stderr("⚠️  Allineamento youth rinviato: {$e->getMessage()}\n");
                }
            }

            $tx->commit();
            $this->stdout("✅ Rollover completato: {$competition->name} → stagione {$newSeason}\n");
        } catch (\Throwable $e) {
            $tx->rollBack();
            $this->stderr("❌ Rollover fallito: {$e->getMessage()}\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        try {
            $cupResult = \app\components\CupCompetitionService::progressAll();
            $this->stdout('🏆 Calendario coppe nuova stagione: ' . json_encode($cupResult, JSON_UNESCAPED_SLASHES) . "\n");
        } catch (\Throwable $e) {
            $this->stderr("⚠️  Calendario coppe rinviato al prossimo tick orchestrator: {$e->getMessage()}\n");
        }

        return ExitCode::OK;
    }

    /**
     * SIP-0165: bonus skill + richiesta aumento ingaggio per il vincitore di un award di fine stagione
     * (capocannoniere/assist man) di una competizione di tipo 'league'.
     */
    private function grantSeasonAward(Competition $competition, int $season, int $playerId, string $awardType): void
    {
        $player = Player::findOne($playerId);
        if (!$player) {
            return;
        }

        // 1) Bonus skill permanente (+1, cap 99)
        $skillKey = Player::AWARD_SKILL_BONUS[$awardType];
        $player->$skillKey = min(99, (int) $player->$skillKey + 1);
        $player->save(false, [$skillKey, 'updated_at']);

        // 2) Richiesta aumento ingaggio
        $contract = Contract::find()
            ->where(['player_id' => $playerId, 'status' => Contract::STATUS_ACTIVE])
            ->one();
        if (!$contract) {
            return;
        }

        $marketSalary = (int) round(($player->general_skill * 500 + $player->experience * 100) * 1.10);
        if ($marketSalary <= $contract->salary) {
            return; // già pagato a sufficienza, nessuna richiesta
        }

        $exists = WageDemand::find()->where([
            'player_id' => $playerId, 'competition_id' => $competition->id,
            'season' => $season, 'award_type' => $awardType,
        ])->exists();
        if ($exists) {
            return;
        }

        $team = Team::findOne($contract->team_id);

        $demand = new WageDemand();
        $demand->player_id       = $playerId;
        $demand->team_id         = (int) $contract->team_id;
        $demand->competition_id  = (int) $competition->id;
        $demand->season          = $season;
        $demand->award_type      = $awardType;
        $demand->demanded_salary = $marketSalary;
        $demand->expires_at      = time() + WageDemand::TTL_SECONDS;

        if ($team && $team->user_id) {
            $demand->status = WageDemand::STATUS_PENDING;
            $demand->save(false);

            $awardLabel = $awardType === WageDemand::AWARD_TOP_SCORER
                ? Yii::t('app', 'Top Scorer')
                : Yii::t('app', 'Top Assist');

            NewsService::create(
                (int) $team->user_id,
                'contract',
                '🏆',
                Yii::t('app', 'Wage increase request'),
                Yii::t('app', '{name} was {award} of {comp} and wants a new contract at €{amount}/season. Renew within 14 days or morale will drop.', [
                    'name'   => $player->name,
                    'award'  => $awardLabel,
                    'comp'   => $competition->getLabel(),
                    'amount' => number_format($marketSalary, 0, ',', '.'),
                ]),
                '/player/view?id=' . $playerId
            );
        } else {
            $demand->status = WageDemand::STATUS_ACCEPTED;
            $demand->save(false);
            $this->autoRenewCpuContract($contract, $marketSalary, $season);
        }
    }

    /**
     * SIP-0165: rinnovo automatico e silenzioso del contratto per le squadre CPU dopo un award di fine stagione.
     */
    private function autoRenewCpuContract(Contract $contract, int $newSalary, int $season): void
    {
        $contract->status = Contract::STATUS_EXPIRED;
        $contract->save(false, ['status', 'updated_at']);

        $new                  = new Contract();
        $new->player_id       = $contract->player_id;
        $new->team_id         = $contract->team_id;
        $new->salary          = $newSalary;
        $new->season_start    = $season + 1;
        $new->season_end      = $season + 1 + 2; // 2 stagioni, in linea col default di actionRenew
        $new->status          = Contract::STATUS_ACTIVE;
        $new->release_clause  = null;
        $new->termination_fee = Contract::calcTerminationFee($newSalary, 2, 0.40);
        $new->save(false);
    }

    /**
     * Shows the financial summary of all teams.
     *
     * Usage: ./yii economy/summary
     */
    public function actionSummary(): int
    {
        $teams = Team::find()->with(['contracts', 'staff', 'stadium'])->all();

        $this->stdout(sprintf("\n%-25s %12s %12s %12s\n", 'Team', 'Budget', 'Wage Bill', 'Stadium Rev.'));
        $this->stdout(str_repeat('─', 65) . "\n");

        foreach ($teams as $team) {
            $stadium = $team->stadium;
            $this->stdout(sprintf(
                "%-25s %12s %12s %12s\n",
                $team->name,
                '€' . number_format($team->budget, 0, ',', '.'),
                '€' . number_format($team->totalWageBill(), 0, ',', '.'),
                $stadium ? '€' . number_format($stadium->season_revenue, 0, ',', '.') : '  n/a'
            ));
        }

        return ExitCode::OK;
    }

    /**
     * SIP-0080: Send pre-match notifications for fixtures starting within 15 minutes.
     * Run every minute: * * * * * php yii economy/send-pre-match-notifications
     *
     * Usage: ./yii economy/send-pre-match-notifications
     */
    public function actionSendPreMatchNotifications(): int
    {
        $now     = time();
        $horizon = $now + 900; // 15 minutes
        $grace   = $now - 300; // tolerate short orchestrator drift/restart gaps

        $fixtures = Fixture::find()
            ->alias('f')
            ->with(['homeTeam', 'awayTeam', 'competition'])
            ->innerJoin('{{%competition}} c', 'c.id = f.competition_id')
            ->where(['f.pre_match_notified' => 0])
            ->andWhere(['<>', 'c.type', 'admin_test'])
            ->andWhere(['in', 'f.status', [Fixture::STATUS_SCHEDULED, Fixture::STATUS_PLAYING]])
            ->andWhere(['between', 'f.match_date', $grace, $horizon])
            ->all();

        $sent = 0;
        foreach ($fixtures as $fixture) {
            $homeName = (string) ($fixture->homeTeam->name ?? 'Home');
            $awayName = (string) ($fixture->awayTeam->name ?? 'Away');
            $linkUrl  = $this->safeUrl('/fixture/view', ['id' => $fixture->id]);
            $scope    = \app\models\User::telegramMatchScopeForCompetition($fixture->competition?->type ?? null);

            // Notify home manager
            if ($fixture->homeTeam?->user_id) {
                NotificationService::preMatch(
                    (int) $fixture->homeTeam->user_id,
                    $homeName,
                    $awayName,
                    (int) $fixture->id,
                    $linkUrl,
                    $scope
                );
                $sent++;
            }

            // Notify away manager
            if (
                $fixture->awayTeam?->user_id
                && $fixture->awayTeam->user_id !== $fixture->homeTeam?->user_id
            ) {
                NotificationService::preMatch(
                    (int) $fixture->awayTeam->user_id,
                    $homeName,
                    $awayName,
                    (int) $fixture->id,
                    $linkUrl,
                    $scope
                );
                $sent++;
            }

            // Mark as notified
            Fixture::updateAll(['pre_match_notified' => 1], ['id' => $fixture->id]);
        }

        $this->stdout("⏰ Pre-match notifications sent: {$sent} (for " . count($fixtures) . " fixtures)\n");
        return ExitCode::OK;
    }

    /**
     * Manual trigger for SIP-0047 generation cycle.
     *
     * Usage: ./yii economy/generate-youth [targetPool=50]
     */
    public function actionGenerateYouth(int $targetPool = 50): int
    {
        ['generated' => $generated, 'pool' => $poolCount] = $this->maintainPlayerPool(max(1, $targetPool));
        $cpuFilled = $this->maintainCpuRostersFromPool(18);
        $staffRestocked = $this->restockStaffMarketForManagers();

        $this->stdout("🌱 Pool giovani: +{$generated}, totale {$poolCount}\n");
        $this->stdout("🤖 Roster CPU reintegrati: {$cpuFilled}\n");
        $this->stdout("🧑‍💼 Staff market restock: {$staffRestocked}\n");

        return ExitCode::OK;
    }

    /**
     * SIP-0103: Weekly youth development tick.
     * Grows youth player stats and emits milestone news.
     */
    public function actionWeeklyAcademy(): int
    {
        $topUp = 0;
        foreach (Team::find()->where(['not', ['user_id' => null]])->all() as $team) {
            $topUp += YouthAcademyService::ensureSeeded((int) $team->id, 8);
        }

        // SIP-0233: CPU clubs are never reached by the human-only seeding above, so their
        // youth squads starve and cannot field a youth XI. Guarantee a fieldable floor
        // (>=11 with a GK and one per role) for every CPU club.
        $cpuTopUp = 0;
        foreach (Team::find()->where(['is_cpu' => 1, 'is_active' => 1])->all() as $cpu) {
            $cpuTopUp += YouthAcademyService::ensureRosterFloor((int) $cpu->id);
        }

        $developed = YouthAcademyService::developPlayers();
        // SIP-0235: global self-heal for orphaned overdue scout requests (lost delayed jobs).
        $healedScouts = YouthAcademyService::reconcileOverdueScoutRequests();
        $expiredScouts = AcademyScoutRequest::deleteExpired();
        $this->stdout("🎓 Youth seeded (human): {$topUp} · CPU floor: {$cpuTopUp} · developed: {$developed} · scout requests healed: {$healedScouts} · expired removed: {$expiredScouts}\n");
        return ExitCode::OK;
    }

    /**
     * @return array{generated:int,pool:int}
     */
    private function maintainPlayerPool(?int $forcedTarget = null): array
    {
        $now = time();
        $auctionHours = max(1, AuctionService::hoursForType(MarketBid::TYPE_TRANSFER_MARKET));
        $ttlSeconds = $auctionHours * 3600;
        ['min' => $minPool, 'max' => $maxPool, 'target' => $targetPool] = $this->transferPoolBounds($forcedTarget);
        $pendingPoolIds = MarketBid::find()
            ->select('market_ref_id')
            ->where(['status' => MarketBid::STATUS_PENDING])
            ->andWhere(['market_type' => MarketBid::transferMarketTypes()])
            ->column();
        $pendingPoolIds = array_values(array_unique(array_map('intval', $pendingPoolIds)));

        // Expired pool rows leave the market; corresponding free agents are removed.
        $expiredRowsQuery = PlayerPool::find()
            ->where(['<', 'expires_at', $now])
            ;
        if (!empty($pendingPoolIds)) {
            $expiredRowsQuery->andWhere(['not in', 'id', $pendingPoolIds]);
        }
        $expiredRows = $expiredRowsQuery->all();
        if (!empty($expiredRows)) {
            $expiredPoolIds = [];
            $expiredPlayerIds = [];
            foreach ($expiredRows as $row) {
                $expiredPoolIds[] = (int) $row->id;
                if ((int) $row->player_id > 0) {
                    $expiredPlayerIds[] = (int) $row->player_id;
                }
            }
            PlayerPool::deleteAll(['id' => $expiredPoolIds]);
            if (!empty($expiredPlayerIds)) {
                Player::deleteAll(['and', ['id' => array_unique($expiredPlayerIds)], ['team_id' => null]]);
            }
        }

        $invalidPool = PlayerPool::find()
            ->alias('pp')
            ->leftJoin(['p' => Player::tableName()], 'p.id = pp.player_id')
            ->where(['or', ['p.id' => null], ['not', ['p.team_id' => null]]])
            ->select('pp.id')
            ->column();
        if (!empty($pendingPoolIds)) {
            $invalidPool = array_values(array_diff(array_map('intval', $invalidPool), $pendingPoolIds));
        }
        if (!empty($invalidPool)) {
            PlayerPool::deleteAll(['id' => $invalidPool]);
        }

        // Normalize very old/legacy far future expiries to current auction horizon.
        Yii::$app->db->createCommand(
            'UPDATE {{%player_pool}} SET expires_at = :expiresAt WHERE expires_at > :maxAllowed',
            [
                ':expiresAt' => $now + $ttlSeconds,
                ':maxAllowed' => $now + $ttlSeconds,
            ]
        )->execute();

        $current = (int) PlayerPool::find()
            ->alias('pp')
            ->innerJoin(['p' => Player::tableName()], 'p.id = pp.player_id')
            ->where(['p.team_id' => null])
            ->andWhere(['>', 'pp.expires_at', $now])
            ->count();

        if ($current > $maxPool) {
            $overflow = $current - $maxPool;
            $overflowRows = PlayerPool::find()
                ->alias('pp')
                ->innerJoin(['p' => Player::tableName()], 'p.id = pp.player_id')
                ->where(['p.team_id' => null])
                ->andFilterWhere(['not in', 'pp.id', $pendingPoolIds])
                ->orderBy(['pp.expires_at' => SORT_DESC, 'pp.id' => SORT_DESC])
                ->limit($overflow)
                ->all();
            $overflowPoolIds = [];
            $overflowPlayerIds = [];
            foreach ($overflowRows as $row) {
                $overflowPoolIds[] = (int) $row->id;
                if ((int) $row->player_id > 0) {
                    $overflowPlayerIds[] = (int) $row->player_id;
                }
            }
            if (!empty($overflowPoolIds)) {
                PlayerPool::deleteAll(['id' => $overflowPoolIds]);
            }
            if (!empty($overflowPlayerIds)) {
                Player::deleteAll(['and', ['id' => array_unique($overflowPlayerIds)], ['team_id' => null]]);
            }
            $current = max(0, $current - count($overflowPoolIds));
        }

        if ($current < $minPool) {
            $targetPool = max($targetPool, $minPool);
        }

        // Stagger entries evenly across the full TTL window so they don't all expire at once.
        // Each new entry is assigned to a slice of the [10%, 100%] TTL range,
        // plus small jitter, so the market rotates gradually instead of emptying all at once.
        $toGenerate = max(0, $targetPool - $current);
        $minExpiry  = max(3600, (int) floor($ttlSeconds * 0.10));

        // SIP-0292: reserve a share of this batch as "luxury" free agents
        // (higher OVR, veteran age) instead of all of them being 17-21yo
        // rookies capped at general_skill 60. Slots picked at random so they
        // don't all land in the same expiry slice.
        // Not envInt(): unlike pool size bounds, 0 is a valid, meaningful
        // value here (disable the luxury quota entirely), not "unset".
        $luxuryPercentRaw = getenv('GM_TRANSFER_POOL_LUXURY_PERCENT');
        $luxuryPercent = ($luxuryPercentRaw !== false && $luxuryPercentRaw !== '' && is_numeric($luxuryPercentRaw))
            ? (int) $luxuryPercentRaw
            : self::DEFAULT_TRANSFER_POOL_LUXURY_PERCENT;
        $luxuryPercent = min(100, max(0, $luxuryPercent));
        $luxuryCount   = (int) round($toGenerate * $luxuryPercent / 100);
        $luxurySlots   = [];
        if ($luxuryCount > 0 && $toGenerate > 0) {
            $indices = range(0, $toGenerate - 1);
            shuffle($indices);
            $luxurySlots = array_flip(array_slice($indices, 0, $luxuryCount));
        }

        for ($i = 0; $i < $toGenerate; $i++) {
            if ($toGenerate > 1) {
                // Spread: entry i gets a proportional slice across [minExpiry, ttlSeconds]
                $fraction  = $i / ($toGenerate - 1);
                $base      = (int) ($minExpiry + ($ttlSeconds - $minExpiry) * $fraction);
                $jitter    = random_int(0, (int) max(1, ($ttlSeconds - $minExpiry) / max(1, $toGenerate)));
                $expiresAt = $now + min($ttlSeconds, $base + $jitter);
            } else {
                $expiresAt = $now + random_int($minExpiry, $ttlSeconds);
            }
            $this->createGeneratedFreeAgentIntoPool($expiresAt, isset($luxurySlots[$i]));
        }

        $total = (int) PlayerPool::find()->count();
        return ['generated' => $toGenerate, 'pool' => $total];
    }

    private function createGeneratedFreeAgentIntoPool(?int $expiresAt = null, bool $luxury = false): void
    {
        $position = $this->randomPositionForPool();
        $profile  = WorldData::statProfile($position);

        // Base: all low stats start flat. Luxury entries (SIP-0292) use wider,
        // higher ranges throughout so the pool can occasionally produce a
        // genuinely high-OVR free agent instead of always capping at 60.
        $stats = $luxury ? [
            'skill_po' => random_int(30, 50),
            'skill_df' => random_int(30, 50),
            'skill_cn' => random_int(30, 50),
            'skill_pa' => random_int(30, 50),
            'skill_rg' => random_int(30, 50),
            'skill_cr' => random_int(30, 50),
            'skill_tc' => random_int(30, 50),
            'skill_tr' => random_int(30, 50),
            'skill_cp' => random_int(15, 40),
        ] : [
            'skill_po' => random_int(15, 35),
            'skill_df' => random_int(15, 35),
            'skill_cn' => random_int(15, 35),
            'skill_pa' => random_int(15, 35),
            'skill_rg' => random_int(15, 35),
            'skill_cr' => random_int(15, 35),
            'skill_tc' => random_int(15, 35),
            'skill_tr' => random_int(15, 35),
            'skill_cp' => random_int(5, 30),
        ];

        // Override by role profile
        foreach ($profile['primary'] as $s) {
            $stats[$s] = $luxury ? random_int(60, 82) : random_int(45, 68);
        }
        foreach ($profile['secondary'] as $s) {
            $stats[$s] = $luxury ? random_int(45, 68) : random_int(30, 55);
        }
        foreach ($profile['low'] as $s) {
            $stats[$s] = $luxury ? random_int(25, 48) : random_int(10, 35);
        }

        // general_skill from 8 technical stats only (skill_cp excluded)
        $sum = 0;
        foreach (self::GENERAL_SKILL_STATS as $k) {
            $sum += (int) $stats[$k];
        }
        $general = (int) round($sum / count(self::GENERAL_SKILL_STATS));
        $general = $luxury ? max(58, min(80, $general)) : max(30, min(60, $general));

        $foot = WorldData::randomFoot();
        $nationality = WorldData::pickNationality();
        $name = WorldData::randomFirstName($nationality) . ' ' . WorldData::randomLastName($nationality);
        // Luxury entries read as released veterans, not academy-age rookies.
        $age = $luxury ? random_int(24, 33) : random_int(17, 21);

        $player = new Player();
        $player->team_id = null;
        $player->number = random_int(1, 99);
        $player->name = $name;
        $player->nationality = $nationality;
        $player->age = $age;
        $player->height_cm = PhysicalHelper::randomHeight($position);
        $player->weight_kg = PhysicalHelper::randomWeight($position);
        $player->position = $position;
        $player->foot = $foot;
        $player->skill_po = $stats['skill_po'];
        $player->skill_df = $stats['skill_df'];
        $player->skill_cn = $stats['skill_cn'];
        $player->skill_pa = $stats['skill_pa'];
        $player->skill_rg = $stats['skill_rg'];
        $player->skill_cr = $stats['skill_cr'];
        $player->skill_tc = $stats['skill_tc'];
        $player->skill_tr = $stats['skill_tr'];
        $player->skill_cp = $stats['skill_cp'];
        $player->experience = random_int(1, 20);
        $player->general_skill = $general;
        $player->form = random_int(78, 100);
        $player->freshness = random_int(80, 100);
        $player->condition = random_int(80, 100);
        $player->character = WorldData::CHARACTERS[array_rand(WorldData::CHARACTERS)];
        $player->save(false);
        PlayerAttributeHelper::ensureInitialTalents($player);

        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new \app\components\PlayerValuator();
        $asking = max(0, (int) round($valuator->marketValue($player) * 0.8, -3));
        $salaryAsk = max(10000, (int) round($valuator->suggestedSalary($player) * 0.7, -2));

        $pool = new PlayerPool();
        $pool->player_id = (int) $player->id;
        $pool->asking_fee = $asking;
        $pool->salary_ask = $salaryAsk;
        $pool->available_since = time();
        $pool->expires_at = $expiresAt ?? (time() + (AuctionService::hoursForType(MarketBid::TYPE_TRANSFER_MARKET) * 3600));
        $pool->save(false);

        ScoutingService::notifyTeamsForNewMarketPlayer($player, $pool);
    }

    /**
     * @return array{min:int,max:int,target:int}
     */
    private function transferPoolBounds(?int $forcedTarget = null): array
    {
        if ($forcedTarget !== null) {
            $forced = max(1, (int) $forcedTarget);
            return ['min' => $forced, 'max' => $forced, 'target' => $forced];
        }

        $min = $this->envInt('GM_TRANSFER_POOL_MIN_PLAYERS', self::DEFAULT_TRANSFER_POOL_MIN_PLAYERS);
        $max = $this->envInt('GM_TRANSFER_POOL_MAX_PLAYERS', self::DEFAULT_TRANSFER_POOL_MAX_PLAYERS);
        if ($max < $min) {
            $max = $min;
        }
        $defaultTarget = (int) round(($min + $max) / 2);
        $target = $this->envInt('GM_TRANSFER_POOL_TARGET_PLAYERS', $defaultTarget);
        if ($target < $min) {
            $target = $min;
        } elseif ($target > $max) {
            $target = $max;
        }

        return ['min' => $min, 'max' => $max, 'target' => $target];
    }

    private function envInt(string $key, int $default): int
    {
        $raw = trim((string) getenv($key));
        if ($raw === '' || !is_numeric($raw)) {
            return $default;
        }
        $value = (int) $raw;
        return $value > 0 ? $value : $default;
    }

    private function randomPositionForPool(): string
    {
        $roll = random_int(1, 100);
        if ($roll <= 12) {
            return 'GK';
        }
        if ($roll <= 42) {
            return 'DF';
        }
        if ($roll <= 74) {
            return 'MF';
        }
        if ($roll <= 82) {
            return 'WG';
        }
        return 'FW';
    }

    private function maintainCpuRostersFromPool(int $minimumRoster): int
    {
        $cpuTeams = $this->cpuTeamsQuery()->all();
        $filled = 0;
        $season = $this->currentSeasonForGeneration();

        foreach ($cpuTeams as $team) {
            $roster = Player::find()->where(['team_id' => $team->id, 'is_youth' => 0])->all();
            $count = count($roster);
            $guard = 0;

            while ($count < $minimumRoster && $guard < 30) {
                $guard++;
                $position = $this->pickNeededPositionForCpu((int) $team->id);
                $pool = PlayerPool::findBestForPosition($position);

                if ($pool && $pool->player) {
                    $player = $pool->player;
                    if ($player->team_id !== null) {
                        $pool->delete();
                        continue;
                    }
                    $player->team_id = (int) $team->id;
                    $player->save(false);

                    $contract = new Contract();
                    $contract->player_id = (int) $player->id;
                    $contract->team_id = (int) $team->id;
                    $contract->salary = (int) $pool->salary_ask;
                    $contract->season_start = $season;
                    $contract->season_end = $season + 2;
                    $contract->status = Contract::STATUS_ACTIVE;
                    $contract->termination_fee = Contract::calcTerminationFee((int) $pool->salary_ask, 2, round(random_int(30, 60) / 100, 2));
                    $contract->save(false);

                    $pool->delete();
                } else {
                    $this->generatePlayerForCpuTeam((int) $team->id, $position, $season);
                }

                $count++;
                $filled++;
            }
        }

        return $filled;
    }

    private function rebalanceCpuTrainingAllocations(int $season, int $now): int
    {
        $cpuTeams = $this->cpuTeamsQuery()->all();
        $updated = 0;

        foreach ($cpuTeams as $team) {
            $players = Player::find()->where(['team_id' => (int) $team->id])->all();
            if (empty($players)) {
                continue;
            }

            $skillPlan = $this->buildCpuSkillTrainingPlan((int) $team->id, $players);
            $tacticPlan = $this->buildCpuTacticTrainingPlan((int) $team->id, $season);

            Yii::$app->db->createCommand()->upsert('{{%training_skill}}', array_merge([
                'team_id' => (int) $team->id,
                'season' => $season,
                'updated_at' => $now,
            ], $skillPlan), array_merge($skillPlan, [
                'updated_at' => $now,
            ]))->execute();

            Yii::$app->db->createCommand()->upsert('{{%training_tactic_plan}}', array_merge([
                'team_id' => (int) $team->id,
                'season' => $season,
                'updated_at' => $now,
            ], $tacticPlan), array_merge($tacticPlan, [
                'updated_at' => $now,
            ]))->execute();

            if (TrainingPlayerHelper::hasTable()) {
                foreach ($players as $player) {
                    $preset = TrainingPlayerHelper::automaticRolePreset(
                        (string) ($player->position ?? 'MF'),
                        (int) ($player->freshness ?? 100)
                    );
                    TrainingPlayerHelper::saveRow(
                        (int) $team->id,
                        $season,
                        (int) $player->id,
                        $preset
                    );
                }
            }

            $updated++;
        }

        return $updated;
    }

    /**
     * @param Player[] $players
     * @return array<string,int>
     */
    private function buildCpuSkillTrainingPlan(int $teamId, array $players): array
    {
        $statMap = [
            'alloc_po' => 'skill_po',
            'alloc_df' => 'skill_df',
            'alloc_cn' => 'skill_cn',
            'alloc_pa' => 'skill_pa',
            'alloc_rg' => 'skill_rg',
            'alloc_cr' => 'skill_cr',
            'alloc_tc' => 'skill_tc',
            'alloc_tr' => 'skill_tr',
            'alloc_calci_piazzati' => 'skill_cp',
        ];
        $weights = [];

        foreach ($statMap as $alloc => $stat) {
            $sum = 0;
            foreach ($players as $p) {
                $sum += (int) ($p->{$stat} ?? 0);
            }
            $avg = (int) round($sum / max(1, count($players)));
            $weights[$alloc] = max(1, 105 - $avg);
        }

        $sumForm = 0;
        $sumCond = 0;
        foreach ($players as $p) {
            $sumForm += (int) ($p->form ?? 0);
            $sumCond += (int) ($p->condition ?? 0);
        }
        $avgForm = (int) round($sumForm / max(1, count($players)));
        $avgCond = (int) round($sumCond / max(1, count($players)));
        $weights['alloc_forma'] = max(4, 100 - $avgForm);
        $weights['alloc_cond'] = max(4, 100 - $avgCond);

        $needed = $this->cpuNeededPosition((int) $teamId);
        if ($needed !== null) {
            if ($needed === 'GK') {
                $weights['alloc_po'] += 24;
            } elseif ($needed === 'DF') {
                $weights['alloc_df'] += 14;
                $weights['alloc_cn'] += 10;
            } elseif ($needed === 'MF') {
                $weights['alloc_cn'] += 12;
                $weights['alloc_pa'] += 12;
                $weights['alloc_rg'] += 8;
            } elseif ($needed === 'WG') {
                $weights['alloc_cr'] += 14;
                $weights['alloc_tc'] += 12;
                $weights['alloc_tr'] += 8;
            } elseif ($needed === 'FW') {
                $weights['alloc_tr'] += 14;
                $weights['alloc_tc'] += 12;
                $weights['alloc_cr'] += 10;
            }
        }
        return $this->normalizeToTotal($weights, 100);
    }

    /**
     * @return array<string,int>
     */
    private function buildCpuTacticTrainingPlan(int $teamId, int $season): array
    {
        $fields = TacticalTrainingHelper::FIELDS;
        $row = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_tactic}} WHERE team_id=:t AND season=:s',
            [':t' => $teamId, ':s' => $season]
        )->queryOne();
        if (!$row) {
            $row = TacticalTrainingHelper::DEFAULT_LEVELS;
        }

        $weights = [];
        foreach ($fields as $field) {
            $value = max(0, min(100, (int) ($row[$field] ?? 0)));
            $weights[$field] = max(1, 110 - $value);
        }

        $formation = Formation::find()->where(['team_id' => $teamId, 'is_active' => 1])->one();
        $style = (string) ($formation->tactic ?? 'balanced');
        $marking = (string) ($formation->marking ?? 'zone');
        $weights[$marking === 'man' ? 'marcatura_uomo' : 'marcatura_zona'] += 12;
        if ((int) ($formation->offside_trap ?? 0) === 1) {
            $weights['fuorigioco'] += 8;
        }
        if ($style === 'all_out_attack') {
            $weights['pressing'] += 10;
            $weights['contropiede'] += 10;
            $weights['possesso'] += 8;
        } elseif ($style === 'ultra_defensive') {
            $weights['catenaccio'] += 12;
        } else {
            $weights['possesso'] += 8;
            $weights['palla_bassa'] += 8;
        }

        $focusWeights = array_intersect_key($weights, array_flip(TacticalTrainingHelper::FOCUS_FIELDS));
        $organizationWeights = array_intersect_key($weights, array_flip(TacticalTrainingHelper::ORGANIZATION_FIELDS));

        return array_merge(
            $this->normalizeToTotal($focusWeights, TacticalTrainingHelper::GROUP_CAP),
            $this->normalizeToTotal($organizationWeights, TacticalTrainingHelper::GROUP_CAP)
        );
    }

    private function cpuNeededPosition(int $teamId): ?string
    {
        $desired = ['GK' => 2, 'DF' => 6, 'MF' => 6, 'WG' => 2, 'FW' => 4];
        $rows = Player::find()
            ->select(['position', 'COUNT(*) AS c'])
            ->where(['team_id' => $teamId, 'is_youth' => 0])
            ->groupBy(['position'])
            ->asArray()
            ->all();
        $have = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach ($rows as $row) {
            $pos = strtoupper((string) ($row['position'] ?? ''));
            if (isset($have[$pos])) {
                $have[$pos] = (int) $row['c'];
            }
        }
        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $pos) {
            if ($have[$pos] < $desired[$pos]) {
                return $pos;
            }
        }
        return null;
    }

    /**
     * @param array<string,int|float> $weights
     * @return array<string,int>
     */
    private function normalizeToTotal(array $weights, int $total): array
    {
        $total = max(1, $total);
        $sum = 0.0;
        foreach ($weights as $w) {
            $sum += max(0.0, (float) $w);
        }

        if ($sum <= 0.0) {
            $keys = array_keys($weights);
            $base = intdiv($total, max(1, count($keys)));
            $rem = $total - ($base * count($keys));
            $out = [];
            foreach ($keys as $i => $k) {
                $out[$k] = $base + ($i < $rem ? 1 : 0);
            }
            return $out;
        }

        $floors = [];
        $fracs = [];
        $acc = 0;
        foreach ($weights as $k => $w) {
            $raw = (max(0.0, (float) $w) / $sum) * $total;
            $floor = (int) floor($raw);
            $floors[$k] = $floor;
            $fracs[$k] = $raw - $floor;
            $acc += $floor;
        }
        $remaining = $total - $acc;
        arsort($fracs);
        foreach (array_keys($fracs) as $k) {
            if ($remaining <= 0) {
                break;
            }
            $floors[$k]++;
            $remaining--;
        }

        return $floors;
    }

    /**
     * @return array{offersHandled:int,offersCreated:int,listed:int,loaned:int}
     */
    private function runCpuTransferMarketCycle(): array
    {
        $now = time();
        $season = $this->currentSeasonForGeneration();
        $offersHandled = 0;
        $listed = 0;
        $saleWindowCpuTeams = [];

        $cpuTeams = $this->cpuTeamsQuery()->all();
        // Phase 1: CPU sellers answer offers that existed before this run and
        // maintain their outgoing listings.
        foreach ($cpuTeams as $team) {
            $offersHandled += $this->cpuRespondToPendingOffers($team, $season, $now);
            if (!TransferWindowService::isOpen($now, (int) $team->id)) {
                continue;
            }

            $saleWindowCpuTeams[] = $team;
            $listed += $this->cpuListSurplusPlayer($team, $now);
        }

        // Phase 2: fill free-agent needs, then create real TransferOffer rows.
        // Offers created here can only be answered on the next hourly run.
        foreach ($saleWindowCpuTeams as $team) {
            if ($this->cpuTrySignFromPool($team, $season)) {
                continue;
            }
        }
        // Service receives every CPU club: it applies the transfer-window gate
        // to sales, while loans remain available throughout the season.
        $offerResult = (new CpuTransferOfferService())->run($now, null, $cpuTeams);

        // SIP-0172 #8: organic weekly top-up of the loan market from CPU
        // squad surplus, regardless of transfer-window status (loans are
        // not gated by the window, same as actionListPlayer).
        $loaned = LoanMarketScoutingService::generateCandidates(count($cpuTeams));

        return [
            'offersHandled' => $offersHandled,
            'offersCreated' => $offerResult['created'],
            'listed' => $listed,
            'loaned' => $loaned,
        ];
    }

    private function cpuRespondToPendingOffers(Team $team, int $season, int $now): int
    {
        $handled = 0;
        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new \app\components\PlayerValuator();

        $offers = TransferOffer::find()
            ->where([
                'to_team_id' => (int) $team->id,
                'status' => TransferOffer::STATUS_PENDING,
            ])
            ->andWhere(['>', 'expires_at', $now])
            ->with(['transfer', 'player'])
            ->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        foreach ($offers as $offer) {
            $transfer = $offer->transfer;
            if (!$transfer || !in_array((string) $transfer->status, [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE], true)) {
                $offer->status = TransferOffer::STATUS_REJECTED;
                $offer->save(false, ['status', 'updated_at']);
                $handled++;
                continue;
            }

            $player = $offer->player ?: Player::findOne((int) $offer->player_id);
            if (!$player || (int) $player->team_id !== (int) $team->id) {
                $offer->status = TransferOffer::STATUS_REJECTED;
                $offer->save(false, ['status', 'updated_at']);
                $handled++;
                continue;
            }

            $market = max(1, (int) $valuator->marketValue($player));
            $asking = max(1, (int) ($transfer->asking_fee ?: $transfer->fee ?: $market));
            $offered = max(0, (int) $offer->offered_fee);

            if ($transfer->transfer_type === Transfer::TYPE_LOAN) {
                $thresholds = LoanMarketScoutingService::loanThresholds(
                    $market,
                    $asking,
                    $this->teamTier((int) $team->id),
                    $this->teamTier((int) $offer->from_team_id)
                );
                $acceptThreshold = $thresholds['accept'];
                $rejectThreshold = $thresholds['reject'];
            } else {
                $acceptThreshold = max((int) round($asking * 0.85), (int) round($market * 0.80));
                $rejectThreshold = (int) round($market * 0.70);
            }

            if ($offered >= $acceptThreshold) {
                $buyer = Team::findOne((int) $offer->from_team_id);
                if (!$buyer || (int) $buyer->budget < $offered) {
                    $offer->status = TransferOffer::STATUS_REJECTED;
                    $offer->save(false, ['status', 'updated_at']);
                    $handled++;
                    continue;
                }

                $offer->status = TransferOffer::STATUS_ACCEPTED;
                $offer->save(false, ['status', 'updated_at']);
                TransferOffer::updateAll(
                    ['status' => TransferOffer::STATUS_REJECTED, 'updated_at' => $now],
                    [
                        'and',
                        ['transfer_id' => (int) $transfer->id],
                        ['status' => TransferOffer::STATUS_PENDING],
                        ['!=', 'id', (int) $offer->id],
                    ]
                );

                $transfer->to_team_id = (int) $buyer->id;
                $transfer->offered_by_team = (int) $buyer->id;
                $transfer->fee = $offered;
                $transfer->status = Transfer::STATUS_ACCEPTED;
                if ($transfer->transfer_type === Transfer::TYPE_LOAN && !$transfer->loan_return_season) {
                    $transfer->loan_return_season = $season + 1;
                }
                $transfer->save(false);
                $transfer->complete($season);
                $handled++;
                continue;
            }

            if ($offered <= $rejectThreshold || ((int) $offer->expires_at - $now) < 86400) {
                $offer->status = TransferOffer::STATUS_REJECTED;
                $offer->save(false, ['status', 'updated_at']);
                $handled++;

                if ($transfer->transfer_type === Transfer::TYPE_LOAN && $offered <= $rejectThreshold) {
                    $this->notifyLoanRefused($offer, $team, $player);
                }
            }
        }

        return $handled;
    }

    /**
     * SIP-0172 #8: tell a human bidder why a CPU club refused their loan
     * request, instead of leaving the offer silently rejected.
     */
    private function notifyLoanRefused(TransferOffer $offer, Team $lendingTeam, Player $player): void
    {
        $buyer = Team::findOne((int) $offer->from_team_id);
        if (!$buyer || !$buyer->user_id) {
            return;
        }

        NotificationService::notify(
            (int) $buyer->user_id,
            NewsItem::CAT_TRANSFER,
            '🚫',
            Yii::t('app', 'Loan request refused'),
            Yii::t('app', '{team} turned down your loan offer for {player}: the terms were not attractive enough.', [
                'team' => $lendingTeam->name,
                'player' => $player->name,
            ]),
            $this->safeUrl('/transfer/loans'),
            1,
            Yii::t('app', '🚫 {team} turned down your loan offer for {player}.', [
                'team' => $lendingTeam->name,
                'player' => $player->name,
            ])
        );
    }

    /**
     * SIP-0172 #8: a team's current league tier (Competition::TIER_*), used
     * to scale loan-offer accept/reject thresholds by division mismatch.
     * Defaults to TIER_B when the team has no current league standing.
     */
    private function teamTier(int $teamId): int
    {
        $tier = Standing::find()
            ->alias('s')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = s.competition_id')
            ->where(['s.team_id' => $teamId, 'c.type' => 'league'])
            ->orderBy(['c.season' => SORT_DESC])
            ->select('c.tier')
            ->scalar();

        return $tier !== false ? (int) $tier : Competition::TIER_B;
    }

    private function cpuListSurplusPlayer(Team $team, int $now): int
    {
        $activeListingMax = max(1, min(10, (int) (getenv('GM_CPU_TRANSFER_ACTIVE_LISTING_MAX') ?: 3)));
        $activeListings = (int) Transfer::find()
            ->where([
                'from_team_id' => (int) $team->id,
                'transfer_type' => Transfer::TYPE_SALE,
                'status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE],
            ])
            ->count();
        if ($activeListings >= $activeListingMax) {
            return 0;
        }

        $players = Player::find()->where(['team_id' => (int) $team->id, 'is_youth' => 0])->all();
        if (empty($players)) {
            return 0;
        }
        $rosterCount = count($players);
        $budgetStress = (int) $team->budget < ((int) $team->totalWageBill() * 4);
        if ($rosterCount <= 22 && !$budgetStress) {
            return 0;
        }

        $listedPlayerIds = Transfer::find()
            ->select('player_id')
            ->where([
                'from_team_id' => (int) $team->id,
                'status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE],
            ])
            ->column();
        $listedMap = array_fill_keys(array_map('intval', $listedPlayerIds), true);

        $counts = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach ($players as $p) {
            $pos = strtoupper((string) ($p->position ?? ''));
            if (isset($counts[$pos])) {
                $counts[$pos]++;
            }
        }
        $minKeep = ['GK' => 2, 'DF' => 5, 'MF' => 5, 'WG' => 1, 'FW' => 3];

        $candidates = [];
        foreach ($players as $p) {
            $pid = (int) $p->id;
            if (isset($listedMap[$pid])) {
                continue;
            }
            $pos = strtoupper((string) ($p->position ?? ''));
            if (isset($minKeep[$pos]) && $counts[$pos] <= $minKeep[$pos]) {
                continue;
            }
            $candidates[] = $p;
        }
        if (empty($candidates)) {
            return 0;
        }

        usort($candidates, static function (Player $a, Player $b): int {
            $sa = (int) $a->getNaturalOverall();
            $sb = (int) $b->getNaturalOverall();
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            $aa = (int) ($a->age ?? 0);
            $ab = (int) ($b->age ?? 0);
            if ($aa !== $ab) {
                return $ab <=> $aa;
            }
            return ((int) ($a->form ?? 0)) <=> ((int) ($b->form ?? 0));
        });
        $player = $candidates[0];

        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new \app\components\PlayerValuator();
        $market = max(10000, (int) $valuator->marketValue($player));
        $asking = max(10000, (int) round($market * 0.90, -3));

        $transfer = new Transfer();
        $transfer->player_id = (int) $player->id;
        $transfer->from_team_id = (int) $team->id;
        $transfer->fee = $asking;
        $transfer->asking_fee = $asking;
        $transfer->proposed_salary = max(10000, (int) $valuator->suggestedSalary($player));
        $transfer->status = Transfer::STATUS_LISTED;
        $transfer->transfer_type = Transfer::TYPE_SALE;
        $transfer->loan_return_season = null;
        $transfer->listed_at = $now;
        $transfer->expires_at = $now + Transfer::listingDays() * 86400;
        $transfer->save(false);
        \app\components\RivalBidService::onPlayerListed($transfer);

        return 1;
    }

    /**
     * CPU roster cap: 20–26 based on how many months of wages the team can cover.
     * More financial headroom → larger allowed squad.
     */
    private function cpuDynamicRosterCap(Team $team): int
    {
        $weeklyWages = (int) Yii::$app->db->createCommand(
            'SELECT COALESCE(SUM(c.salary),0) FROM {{%contract}} c
             WHERE c.team_id = :t AND c.status = :s',
            [':t' => (int) $team->id, ':s' => \app\models\Contract::STATUS_ACTIVE]
        )->queryScalar();
        $monthlyWages = (int) round($weeklyWages * 4.33);
        if ($monthlyWages <= 0) {
            return 24;
        }
        $months = (int) floor((int) $team->budget / $monthlyWages);
        return min(26, max(20, 18 + $months));
    }

    private function cpuTrySignFromPool(Team $team, int $season): bool
    {
        $players = Player::find()->where(['team_id' => (int) $team->id, 'is_youth' => 0])->all();
        $rosterCount = count($players);
        $rosterCap = $this->cpuDynamicRosterCap($team);
        if ($rosterCount >= $rosterCap) {
            return false;
        }

        $position = $this->cpuNeededPosition((int) $team->id) ?? $this->pickNeededPositionForCpu((int) $team->id);
        $pool = PlayerPool::findBestForPosition($position);
        if (!$pool || !$pool->player) {
            return false;
        }
        $player = $pool->player;
        if ($player->team_id !== null) {
            $pool->delete();
            return false;
        }

        $fee = max(0, (int) $pool->asking_fee);
        if ((int) $team->budget < $fee && $rosterCount >= 18) {
            return false;
        }

        $player->team_id = (int) $team->id;
        $player->save(false);

        $contractSalary2 = (int) max(10000, (int) $pool->salary_ask);
        $contract = new Contract();
        $contract->player_id = (int) $player->id;
        $contract->team_id = (int) $team->id;
        $contract->salary = $contractSalary2;
        $contract->season_start = $season;
        $contract->season_end = $season + 2;
        $contract->status = Contract::STATUS_ACTIVE;
        $contract->termination_fee = Contract::calcTerminationFee($contractSalary2, 2, round(random_int(30, 60) / 100, 2));
        $contract->save(false);

        if ($fee > 0) {
            $team->budget = max(0, (int) $team->budget - $fee);
            $team->save(false, ['budget']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_MARKET_PLAYER, -$fee, sprintf('Ingaggio %s dal mercato', $player->name));
        }

        $pool->delete();
        return true;
    }

    private function cpuTryBuyListedPlayer(Team $team, int $season): bool
    {
        return (new CpuTransferOfferService())->offerForTeam($team);
    }

    /** @param string[]|null $onlyRoles */
    private function runCpuStaffHiringCycle(?array $onlyRoles = null): int
    {
        $season = $this->currentSeasonForGeneration();
        $now = time();
        $hired = 0;
        $requiredRoles = [
            Staff::ROLE_HEAD_COACH,
            Staff::ROLE_ASSISTANT_COACH,
            Staff::ROLE_GOALKEEPING_COACH,
            Staff::ROLE_FITNESS_COACH,
            Staff::ROLE_DOCTOR,
        ];
        if ($onlyRoles !== null) {
            $requiredRoles = array_values(array_intersect($requiredRoles, $onlyRoles));
        }
        $roleBaseSalary = [
            Staff::ROLE_HEAD_COACH => 85000,
            Staff::ROLE_ASSISTANT_COACH => 45000,
            Staff::ROLE_GOALKEEPING_COACH => 50000,
            Staff::ROLE_FITNESS_COACH => 36000,
            Staff::ROLE_DOCTOR => 42000,
        ];

        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            $wageBill = max(1, (int) $team->totalWageBill());
            if ((int) $team->budget < ($wageBill * 4)) {
                continue;
            }

            foreach ($requiredRoles as $role) {
                $exists = Staff::find()->where(['team_id' => (int) $team->id, 'role' => $role])->exists();
                if ($exists) {
                    continue;
                }

                $ability = random_int(38, 88);
                $experience = random_int(8, 42);
                $motivation = random_int(58, 98);
                $salaryBase = (int) ($roleBaseSalary[$role] ?? 35000);
                $salary = max(24000, (int) round($salaryBase * ($ability / 55)));

                $staffNat = WorldData::pickNationality();
                $staff = new Staff();
                $staff->team_id = (int) $team->id;
                $staff->name = WorldData::randomFirstName($staffNat) . ' ' . WorldData::randomLastName($staffNat);
                $staff->nationality = $staffNat;
                $staff->role = $role;
                $staff->ability = $ability;
                $staff->experience = $experience;
                $staff->age = max(30, min(69, $experience + random_int(22, 31)));
                $staff->motivation = $motivation;
                $staff->contract_start = $season;
                $staff->contract_ends = $season + random_int(1, 3) - 1;
                $staff->salary = $salary;
                $staff->specialisation = $this->staffRoleSpecialisation($role);
                if ($role === Staff::ROLE_HEAD_COACH) {
                    $staff->playing_style = Staff::randomPlayingStyle();
                    $staff->trait = Staff::randomTrait();
                }
                $staff->recomputeEfficiency();
                $staff->created_at = $now;
                $staff->updated_at = $now;
                if ($staff->save(false)) {
                    $hired++;
                }
            }
        }

        return $hired;
    }

    /**
     * @return array{offers:int,renewals:int}
     */
    private function runCpuSponsorMarketCycle(int $season, int $now): array
    {
        $accepted = 0;
        $offersCreated = 0;

        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            $active = SponsorService::getActiveContractForTeam((int) $team->id);
            if ($active) {
                continue;
            }

            $offer = SponsorService::getActiveOffer((int) $team->id);
            if ($offer) {
                $result = SponsorService::acceptOffer((int) $team->id, (int) $offer->id);
                if ($result) {
                    $accepted++;
                }
                continue;
            }

            $newOffer = SponsorService::createOfferForTeam($team);
            if ($newOffer) {
                SponsorService::acceptOffer((int) $team->id, (int) $newOffer->id);
                $accepted++;
                $offersCreated++;
            }
        }

        return ['accepted' => $accepted, 'offersCreated' => $offersCreated];
    }

    /**
     * SIP-0175: Proactively renew expiring CPU player contracts to maintain
     * roster continuity across season rollover.
     *
     * Contracts expiring this season or next are renewed at 85% of market
     * salary for +2 seasons, capped at 3 renewals per team per weekly tick.
     * Players aged ≥ 35 and teams with budget below one monthly wage are skipped.
     */
    private function runCpuContractRenewalCycle(int $season, int $now): int
    {
        $renewed  = 0;
        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new \app\components\PlayerValuator();

        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            $expiringContracts = Contract::find()
                ->with('player')
                ->where(['team_id' => (int) $team->id, 'status' => Contract::STATUS_ACTIVE])
                ->andWhere(['<=', 'season_end', $season + 1])
                ->orderBy(['season_end' => SORT_ASC])
                ->limit(3)
                ->all();

            $renewedThisTeam = 0;
            foreach ($expiringContracts as $contract) {
                if ($renewedThisTeam >= 3) {
                    break;
                }

                $player = $contract->player;
                if (!$player || (int) $player->age >= 35) {
                    continue;
                }

                $marketSalary = (int) ($player->general_skill * 500 + $player->experience * 100);
                $newSalary    = max(10000, (int) round($marketSalary * 0.85, -2));
                $monthlyWage  = SeasonHelper::periodicWage($newSalary);

                if ((int) $team->budget < $monthlyWage) {
                    continue;
                }

                $contract->status = Contract::STATUS_EXPIRED;
                $contract->save(false, ['status', 'updated_at']);

                $new                  = new Contract();
                $new->player_id       = (int) $player->id;
                $new->team_id         = (int) $team->id;
                $new->salary          = $newSalary;
                $new->season_start    = $season;
                $new->season_end      = $season + 2;
                $new->status          = Contract::STATUS_ACTIVE;
                $new->release_clause  = null;
                $new->termination_fee = Contract::calcTerminationFee($newSalary, 2, 0.40);
                $new->save(false);

                $renewedThisTeam++;
                $renewed++;
            }
        }

        return $renewed;
    }

    /**
     * SIP-0175: Three-stage emergency response when a CPU team's cash
     * runway drops below safe operating thresholds.
     *
     * Stage 1 (budget < 3 pay periods): list cheapest surplus player for sale.
     * Stage 2 (budget < 1 pay period):  fire costliest non-essential staff.
     * Stage 3 (budget ≤ 0):             emergency grant of 8 pay periods,
     *   logged as CAT_SEASON_GRANT; skips stages 1+2 for this tick.
     */
    /**
     * SIP-0209 #3: CPU teams reinvest spare budget into infrastructure upgrades.
     * One construction at a time per team; keeps a wage reserve so it never
     * starves wages/transfers. Develops broadly (lowest level first), by priority.
     */
    private function runCpuInfrastructureCycle(): int
    {
        $upgraded = 0;
        $priority = [
            ClubInfrastructure::TYPE_TRAINING_FIELDS,
            ClubInfrastructure::TYPE_PHYSIO_ROOM,
            ClubInfrastructure::TYPE_MEDICAL_CENTER,
            ClubInfrastructure::TYPE_PERFORMANCE_LAB,
            ClubInfrastructure::TYPE_ACADEMY_SUPPORT,
            ClubInfrastructure::TYPE_MEDIA_ROOM,
            // SIP-0279: stadium amenities, developed after the technical facilities above (own
            // seasonal cap, Team::UPGRADE_GROUP_STADIUM_AMENITY, so they never compete with them
            // for the same slot — this ordering is just which the CPU considers first within its
            // own budget/reserve check).
            ClubInfrastructure::TYPE_PARKING,
            ClubInfrastructure::TYPE_MUSEUM,
            ClubInfrastructure::TYPE_SHOPPING_MALL,
            ClubInfrastructure::TYPE_GATES,
            ClubInfrastructure::TYPE_ROOF_UPGRADE,
            ClubInfrastructure::TYPE_HEATED_PITCH,
            ClubInfrastructure::TYPE_SCREEN_UPGRADE,
        ];

        $season = SeasonHelper::currentSeason();
        /** @var Team[] $cpuTeams */
        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            ClubInfrastructure::ensureForTeam((int) $team->id);

            $wageBill = max(1, (int) $team->totalWageBill());
            $reserve  = $wageBill * 6; // keep a buffer for wages/transfers
            if ((int) $team->budget < $reserve) {
                continue;
            }

            $structures = ClubInfrastructure::find()->where(['team_id' => (int) $team->id])->all();

            // One construction at a time per team.
            $busy = false;
            foreach ($structures as $s) {
                if ($s->isUnderConstruction()) {
                    $busy = true;
                    break;
                }
            }
            if ($busy) {
                continue;
            }

            $byType = [];
            foreach ($structures as $s) {
                $byType[(string) $s->type] = $s;
            }

            // Target: lowest-level non-max structure (broad development),
            // tie-broken by priority order, affordable while keeping the reserve.
            $target = null;
            $bestLevel = PHP_INT_MAX;
            foreach ($priority as $type) {
                $s = $byType[$type] ?? null;
                if (!$s || $s->isAtMaxLevel()) {
                    continue;
                }
                if ($team->seasonUpgradesRemaining($season, Team::upgradeGroupForType($type)) <= 0) {
                    continue;
                }
                $cost = $s->nextUpgradeCost();
                if ((int) $team->budget - $cost < $reserve) {
                    continue;
                }
                if ((int) $s->level < $bestLevel) {
                    $bestLevel = (int) $s->level;
                    $target = $s;
                }
            }

            if ($target !== null && $target->startConstruction()) {
                $upgraded++;
            }
        }

        return $upgraded;
    }

    /**
     * SIP-0209 #3b: heuristic fallback so every CPU team has a valid captain even
     * when the AI-LLM layer doesn't run. Sets the most experienced/skilled senior
     * player as captain when none is set or the current captain left the squad.
     */
    private function runCpuCaptainCycle(): int
    {
        $set = 0;
        $cpuTeams = $this->cpuTeamsQuery()->select('id')->column();
        foreach ($cpuTeams as $tid) {
            $teamId = (int) $tid;
            $formation = Formation::find()
                ->where(['team_id' => $teamId, 'is_youth' => 0])
                ->orderBy(['is_active' => SORT_DESC, 'id' => SORT_DESC])
                ->one();
            if ($formation === null) {
                continue;
            }

            $captainId = (int) ($formation->captain_player_id ?? 0);
            if (
                $captainId > 0
                && Player::find()->where(['id' => $captainId, 'team_id' => $teamId, 'is_youth' => 0])->exists()
            ) {
                continue; // current captain still valid
            }

            $best = Player::find()
                ->where(['team_id' => $teamId, 'is_youth' => 0])
                ->orderBy(['experience' => SORT_DESC, 'general_skill' => SORT_DESC])
                ->limit(1)
                ->one();
            if ($best === null) {
                continue;
            }
            $formation->captain_player_id = (int) $best->id;
            $formation->save(false, ['captain_player_id']);
            $set++;
        }

        return $set;
    }

    /**
     * SIP-0209 #3b / SIP-0227: CPU teams promote ready youth (OVR ≥ PROMOTION_MIN_OVR, any
     * age) to the first team when the senior roster has room, renewing the squad from the
     * academy. Up to 2 per team per cycle, best first, only if wages are affordable.
     */
    private function runCpuYouthPromotionCycle(): int
    {
        $promoted = 0;
        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            $seniorCount = (int) Player::find()
                ->where(['team_id' => (int) $team->id, 'is_youth' => 0])
                ->count();
            $cap = $this->cpuDynamicRosterCap($team);
            if ($seniorCount >= $cap) {
                continue;
            }

            $eligible = Player::find()
                ->where(['team_id' => (int) $team->id, 'is_youth' => 1])
                ->andWhere(['>=', 'general_skill', YouthAcademyService::PROMOTION_MIN_OVR])
                ->orderBy(['general_skill' => SORT_DESC])
                ->limit(2)
                ->all();

            foreach ($eligible as $youth) {
                if ($seniorCount >= $cap) {
                    break;
                }
                $salary = max(10000, (int) round((int) $youth->general_skill * 500, -3));
                if ((int) $team->budget < $salary * 4) {
                    continue;
                }
                if (YouthAcademyService::promotePlayer((int) $youth->id, (int) $team->id)) {
                    $promoted++;
                    $seniorCount++;
                }
            }
        }

        return $promoted;
    }

    /**
     * SIP-0209 #3b: CPU teams expand the stadium when wealthy enough.
     * Stadium is a major investment → larger reserve (10× wages) than infra.
     * One expansion at a time (guarded by Stadium::isUnderConstruction()).
     */
    private function runCpuStadiumCycle(): int
    {
        $expanded = 0;
        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            $stadium = Stadium::findOne(['team_id' => (int) $team->id]);
            if (!$stadium || $stadium->isUnderConstruction()) {
                continue;
            }
            $cost = (int) $stadium->upgrade_cost;
            if ($cost <= 0) {
                continue;
            }
            $reserve = max(1, (int) $team->totalWageBill()) * 10;
            if ((int) $team->budget - $cost < $reserve) {
                continue;
            }
            if ($stadium->startConstruction()) {
                $expanded++;
            }
        }

        return $expanded;
    }

    private function runCpuBudgetRescue(int $now): int
    {
        $rescued = 0;
        $season  = $this->currentSeasonForGeneration();

        $cpuTeams = $this->cpuTeamsQuery()->all();
        foreach ($cpuTeams as $team) {
            $weeklyWage = SeasonHelper::periodicWage($team->totalWageBill());
            if ($weeklyWage <= 0) {
                continue;
            }
            $budget = (int) $team->budget;

            // Stage 3: broke — emergency grant, skip other stages this tick
            if ($budget <= 0) {
                $grant = $weeklyWage * 8;
                $team->budget = $grant;
                $team->save(false, ['budget', 'updated_at']);
                TeamTransaction::log(
                    (int) $team->id,
                    TeamTransaction::CAT_SEASON_GRANT,
                    $grant,
                    'Fondo di emergenza CPU',
                    TeamTransaction::WALLET_BUDGET,
                    $now
                );
                $rescued++;
                continue;
            }

            // Stage 2: < 1 pay period — fire costliest non-essential staff
            if ($budget < $weeklyWage) {
                $victim = Staff::find()
                    ->where(['team_id' => (int) $team->id])
                    ->andWhere(['in', 'role', [Staff::ROLE_SCOUT, Staff::ROLE_MATCH_ANALYST]])
                    ->orderBy(['salary' => SORT_DESC])
                    ->one();

                if ($victim) {
                    $history               = new StaffHistory();
                    $history->team_id      = (int) $team->id;
                    $history->name         = (string) $victim->name;
                    $history->role         = (string) $victim->role;
                    $history->ability      = (int) $victim->ability;
                    $history->experience   = (int) $victim->experience;
                    $history->motivation   = (int) $victim->motivation;
                    $history->salary       = (int) $victim->salary;
                    $history->efficiency   = (int) $victim->efficiency;
                    $history->joined_season = (int) ($victim->contract_start ?? $season);
                    $history->left_season  = $season;
                    $history->left_reason  = 'fired';
                    $history->created_at   = $now;
                    $history->save(false);
                    $victim->delete();
                }
            }

            // Stage 1: < 3 pay periods — list surplus player for sale
            if ($budget < $weeklyWage * 3) {
                $this->cpuListSurplusPlayer($team, $now);
                $rescued++;
            }
        }

        return $rescued;
    }

    private function staffRoleSpecialisation(string $role): string
    {
        return match ($role) {
            Staff::ROLE_HEAD_COACH => 'tattica',
            Staff::ROLE_FITNESS_COACH => 'fisico',
            Staff::ROLE_GOALKEEPING_COACH => 'portieri',
            Staff::ROLE_SCOUT => 'scouting',
            Staff::ROLE_DOCTOR => 'medico',
            default => 'equilibrato',
        };
    }

    /**
     * @return array{initiated:int,accepted:int,declined:int}
     */
    private function runCpuFriendlyBehavior(): array
    {
        $now = time();
        ['accepted' => $accepted, 'declined' => $declined] = $this->processCpuPendingFriendlyChallenges($now);
        $initiated = $this->cpuInitiateFriendlyChallenges($now);

        return [
            'initiated' => $initiated,
            'accepted' => $accepted,
            'declined' => $declined,
        ];
    }

    /**
     * @return array{accepted:int,declined:int}
     */
    private function processCpuPendingFriendlyChallenges(int $now): array
    {
        $accepted = 0;
        $declined = 0;

        $pending = FriendlyChallenge::find()
            ->alias('fc')
            ->innerJoin(Team::tableName() . ' t', 't.id = fc.challenged_id')
            ->where(['fc.status' => FriendlyChallenge::STATUS_PENDING, 't.is_cpu' => 1, 't.is_active' => 1])
            ->with(['challenger.players', 'challenged.players'])
            ->orderBy(['fc.created_at' => SORT_ASC, 'fc.id' => SORT_ASC])
            ->all();

        foreach ($pending as $challenge) {
            $challenger = $challenge->challenger;
            $challenged = $challenge->challenged;
            if (!$challenger || !$challenged) {
                $challenge->status = FriendlyChallenge::STATUS_DECLINED;
                $challenge->decline_reason = 'Invito non valido';
                $challenge->responded_at = $now;
                $challenge->save(false, ['status', 'decline_reason', 'responded_at']);
                $declined++;
                continue;
            }

            if (FriendlyChallengeService::hasWeeklyFriendlyCommitment((int) $challenger->id, (int) $challenge->proposed_at, (int) $challenge->id)) {
                $challenge->status = FriendlyChallenge::STATUS_DECLINED;
                $challenge->decline_reason = "Abbiamo gia' un'amichevole questa settimana";
                $challenge->responded_at = $now;
                $challenge->save(false, ['status', 'decline_reason', 'responded_at']);
                $declined++;
                continue;
            }

            ['accept' => $canAccept, 'reason' => $reason] = $this->cpuFriendlyDecision($challenged, (int) $challenge->proposed_at, (int) $challenge->id);
            if (!$canAccept) {
                $challenge->status = FriendlyChallenge::STATUS_DECLINED;
                $challenge->decline_reason = $reason;
                $challenge->responded_at = $now;
                $challenge->save(false, ['status', 'decline_reason', 'responded_at']);
                $declined++;

                if ($challenger->user_id) {
                    $title = $challenged->name . " ha declinato l'amichevole";
                    $body  = (string) $reason;
                    NotificationService::notify(
                        (int) $challenger->user_id,
                        NewsItem::CAT_FRIENDLY,
                        '-',
                        $title,
                        $body,
                        $this->safeUrl('/friendly/index'),
                        0,
                        "📩 <b>{$title}</b>\n{$body}"
                    );
                }
                continue;
            }

            $fixture = FriendlyChallengeService::createFixtureForChallenge($challenge);
            $challenge->status = FriendlyChallenge::STATUS_ACCEPTED;
            $challenge->fixture_id = (int) $fixture->id;
            $challenge->responded_at = $now;
            $challenge->save(false, ['status', 'fixture_id', 'responded_at']);
            $accepted++;

            if ($challenger->user_id) {
                $title = $challenged->name . " ha accettato l'amichevole";
                $body  = sprintf('Partita programmata per %s.', date('d/m H:i', (int) $challenge->proposed_at));
                NotificationService::notify(
                    (int) $challenger->user_id,
                    NewsItem::CAT_FRIENDLY,
                    '+',
                    $title,
                    $body,
                    $this->safeUrl('/fixture/live', ['id' => (int) $fixture->id]),
                    1,
                    "📩 <b>{$title}</b>\n{$body}"
                );
            }
        }

        return ['accepted' => $accepted, 'declined' => $declined];
    }

    /**
     * @return array{accept:bool,reason:string}
     */
    private function cpuFriendlyDecision(Team $team, int $proposedAt, ?int $excludeChallengeId = null): array
    {
        if (FriendlyChallengeService::hasWeeklyFriendlyCommitment((int) $team->id, $proposedAt, $excludeChallengeId)) {
            return ['accept' => false, 'reason' => "Abbiamo gia' un'amichevole questa settimana"];
        }

        $avgFreshness = FriendlyChallengeService::averageFreshness($team);
        if ($avgFreshness < 70.0) {
            return ['accept' => false, 'reason' => 'I nostri giocatori hanno bisogno di riposo'];
        }

        $acceptChance = 82;
        if ($avgFreshness < 75.0) {
            $acceptChance = 68;
        } elseif ($avgFreshness >= 88.0) {
            $acceptChance = 90;
        }

        if (random_int(1, 100) > $acceptChance) {
            return ['accept' => false, 'reason' => 'Preferiamo concentrarci sul campionato'];
        }

        return ['accept' => true, 'reason' => ''];
    }

    private function cpuInitiateFriendlyChallenges(int $now): int
    {
        $chanceRaw = trim((string) getenv('GM_CPU_FRIENDLY_INIT_CHANCE'));
        $chance = 30;
        if ($chanceRaw !== '' && is_numeric($chanceRaw)) {
            $chance = max(0, min(100, (int) $chanceRaw));
        }

        // SIP-0209 #2: with 90+ CPU teams and a handful of humans, a uniform random
        // target almost never lands on a human, so CPU friendly invites never reach
        // the user. Bias initiation toward human teams (still capped at 3 pending
        // invites per human below).
        $humanBiasRaw = trim((string) getenv('GM_CPU_FRIENDLY_HUMAN_BIAS'));
        $humanBias = 75;
        if ($humanBiasRaw !== '' && is_numeric($humanBiasRaw)) {
            $humanBias = max(0, min(100, (int) $humanBiasRaw));
        }

        $slot = FriendlyChallengeService::nextFriendlySlot($now);
        $humanTeams = Team::find()
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->all();
        if (empty($humanTeams)) {
            return 0;
        }

        $cpuTeams = $this->cpuTeamsQuery()->all();
        $initiated = 0;

        foreach ($cpuTeams as $cpuTeam) {
            if (random_int(1, 100) > $chance) {
                continue;
            }
            if (FriendlyChallengeService::hasWeeklyFriendlyCommitment((int) $cpuTeam->id, $slot)) {
                continue;
            }

            $humanCandidates = [];
            $cpuCandidates = [];
            $allTargets = array_merge($humanTeams, $cpuTeams);
            foreach ($allTargets as $target) {
                if ((int) $target->id === (int) $cpuTeam->id) {
                    continue;
                }
                if (FriendlyChallengeService::hasWeeklyFriendlyCommitment((int) $target->id, $slot)) {
                    continue;
                }
                $isHuman = !((int) ($target->is_cpu ?? 0));
                if ($isHuman) {
                    $pendingForTarget = (int) FriendlyChallenge::find()
                        ->where(['challenged_id' => (int) $target->id, 'status' => FriendlyChallenge::STATUS_PENDING])
                        ->count();
                    if ($pendingForTarget >= 3) {
                        continue;
                    }
                }
                $dup = FriendlyChallenge::find()
                    ->where([
                        'challenger_id' => (int) $cpuTeam->id,
                        'challenged_id' => (int) $target->id,
                        'status' => FriendlyChallenge::STATUS_PENDING,
                        'proposed_at' => $slot,
                    ])
                    ->exists();
                if ($dup) {
                    continue;
                }
                if ($isHuman) {
                    $humanCandidates[] = $target;
                } else {
                    $cpuCandidates[] = $target;
                }
            }

            // Prefer a human target with probability $humanBias so users reliably
            // receive invites; fall back to the other bucket when one is empty.
            $preferHuman = !empty($humanCandidates) && random_int(1, 100) <= $humanBias;
            if ($preferHuman) {
                $pool = $humanCandidates;
            } elseif (!empty($cpuCandidates)) {
                $pool = $cpuCandidates;
            } else {
                $pool = $humanCandidates;
            }
            if (empty($pool)) {
                continue;
            }
            $target = $pool[array_rand($pool)];

            $challenge = new FriendlyChallenge();
            $challenge->challenger_id = (int) $cpuTeam->id;
            $challenge->challenged_id = (int) $target->id;
            $challenge->status = FriendlyChallenge::STATUS_PENDING;
            $challenge->proposed_at = $slot;
            $challenge->created_at = $now;
            if ($challenge->save(false)) {
                $initiated++;
                if ($target->user_id) {
                    $title = 'Invito amichevole ricevuto';
                    $body  = sprintf('%s ti sfida per %s.', $cpuTeam->name, date('d/m H:i', $slot));
                    NotificationService::notify(
                        (int) $target->user_id,
                        NewsItem::CAT_FRIENDLY,
                        'I',
                        $title,
                        $body,
                        $this->safeUrl('/friendly/index'),
                        1,
                        "📩 <b>{$title}</b>\n{$body}"
                    );
                }
            }
        }

        return $initiated;
    }

    private function pickNeededPositionForCpu(int $teamId): string
    {
        $desired = ['GK' => 2, 'DF' => 6, 'MF' => 6, 'WG' => 2, 'FW' => 4];
        $rows = Player::find()
            ->select(['position', 'COUNT(*) AS c'])
            ->where(['team_id' => $teamId, 'is_youth' => 0])
            ->groupBy(['position'])
            ->asArray()
            ->all();
        $have = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach ($rows as $row) {
            $pos = strtoupper((string) ($row['position'] ?? ''));
            if (isset($have[$pos])) {
                $have[$pos] = (int) $row['c'];
            }
        }

        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $pos) {
            if ($have[$pos] < $desired[$pos]) {
                return $pos;
            }
        }

        return ['GK', 'DF', 'MF', 'WG', 'FW'][array_rand(['GK', 'DF', 'MF', 'WG', 'FW'])];
    }

    private function generatePlayerForCpuTeam(int $teamId, string $position, int $season): void
    {
        $nat = WorldData::pickNationality();
        $seed = new PlayerSeeder();
        $attrs = $seed->buildAttributes(
            $position,
            random_int(1, 99),
            WorldData::randomFirstName($nat) . ' ' . WorldData::randomLastName($nat),
            $nat
        );

        $player = new Player();
        $player->team_id = $teamId;
        $player->setAttributes($attrs, false);
        $player->save(false);
        PlayerAttributeHelper::ensureInitialTalents($player);

        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new \app\components\PlayerValuator();

        $contractSal3 = max(10000, (int) $valuator->suggestedSalary($player));
        $contract = new Contract();
        $contract->player_id = (int) $player->id;
        $contract->team_id = $teamId;
        $contract->salary = $contractSal3;
        $contract->season_start = $season;
        $contract->season_end = $season + 2;
        $contract->status = Contract::STATUS_ACTIVE;
        $contract->termination_fee = Contract::calcTerminationFee($contractSal3, 2, round(random_int(30, 60) / 100, 2));
        $contract->save(false);
    }

    private function restockStaffMarketForManagers(): int
    {
        $roles = [
            Staff::ROLE_HEAD_COACH,
            Staff::ROLE_ASSISTANT_COACH,
            Staff::ROLE_GOALKEEPING_COACH,
            Staff::ROLE_FITNESS_COACH,
            Staff::ROLE_DOCTOR,
            Staff::ROLE_SCOUT,
            Staff::ROLE_MATCH_ANALYST,
            Staff::ROLE_YOUTH_COACH,
        ];
        $baseSalary = [
            Staff::ROLE_HEAD_COACH => 80000,
            Staff::ROLE_ASSISTANT_COACH => 40000,
            Staff::ROLE_GOALKEEPING_COACH => 45000,
            Staff::ROLE_FITNESS_COACH => 30000,
            Staff::ROLE_DOCTOR => 42000,
            Staff::ROLE_SCOUT => 25000,
            Staff::ROLE_MATCH_ANALYST => 28000,
            Staff::ROLE_YOUTH_COACH => 35000,
        ];

        $created = 0;
        $now = time();

        // Cleanup expired and anomalous entries (TTL > 3× max allowed), but never
        // a candidate with a pending bid — see ensureMarketForTeam() in
        // StaffController for why (auction would resolve "Candidato non più
        // disponibile" even on a winning bid).
        $maxTtl = AuctionService::hoursForType(MarketBid::TYPE_STAFF) * 3600;
        $pendingCandidateIds = MarketBid::find()
            ->select('market_ref_id')
            ->where(['market_type' => MarketBid::TYPE_STAFF, 'status' => MarketBid::STATUS_PENDING])
            ->column();

        $deleteCondition = ['<=', 'expires_at', $now];
        $anomalousCondition = '(expires_at - generated_at) > :maxTtl';
        $params = [':maxTtl' => $maxTtl * 3];
        if ($pendingCandidateIds) {
            $deleteCondition = ['and', $deleteCondition, ['not in', 'id', $pendingCandidateIds]];
            $placeholders = [];
            foreach ($pendingCandidateIds as $i => $id) {
                $placeholders[] = ":pid{$i}";
                $params[":pid{$i}"] = $id;
            }
            $anomalousCondition .= ' AND id NOT IN (' . implode(',', $placeholders) . ')';
        }
        StaffMarket::deleteAll($deleteCondition);
        Yii::$app->db->createCommand(
            "DELETE FROM {{%staff_market}} WHERE {$anomalousCondition}",
            $params
        )->execute();

        $teams = Team::find()->where(['is_cpu' => 0])->andWhere(['not', ['user_id' => null]])->all();
        foreach ($teams as $team) {
            foreach ($roles as $role) {
                $available = (int) StaffMarket::find()
                    ->where(['team_id' => $team->id, 'role' => $role])
                    ->andWhere(['>', 'expires_at', $now])
                    ->count();

                $missing = max(0, 3 - $available);
                for ($i = 0; $i < $missing; $i++) {
                    $ability = random_int(30, 95);
                    $experience = random_int(5, 30);
                    $motivation = random_int(60, 100);
                    $salary = (int) round(($baseSalary[$role] ?? 30000) * ($ability / 50));

                    $candNat = WorldData::pickNationality();
                    $cand = new StaffMarket();
                    $cand->team_id = (int) $team->id;
                    $cand->name = WorldData::randomFirstName($candNat) . ' ' . WorldData::randomLastName($candNat);
                    $cand->nationality = $candNat;
                    $cand->role = $role;
                    $cand->ability = $ability;
                    $cand->experience = $experience;
                    $cand->motivation = $motivation;
                    $cand->salary = $salary;
                    $cand->contract_length = random_int(1, 3);
                    $cand->negotiations = 4;
                    $cand->raise_used = 0;
                    $cand->generated_at = $now;
                    $staffTtl = AuctionService::hoursForType(MarketBid::TYPE_STAFF) * 3600;
                    $staffMin = max(3600, (int) floor($staffTtl * 0.10));
                    $cand->expires_at = $now + random_int($staffMin, $staffTtl);
                    if ($role === Staff::ROLE_HEAD_COACH) {
                        $cand->playing_style = Staff::randomPlayingStyle();
                        $cand->trait = Staff::randomTrait();
                    }
                    $cand->save(false);
                    $created++;
                }
            }
        }

        return $created;
    }

    private function processLoanReturns(int $newSeason): int
    {
        $loans = Transfer::find()
            ->where(['transfer_type' => Transfer::TYPE_LOAN, 'status' => Transfer::STATUS_COMPLETED])
            ->andWhere(['not', ['loan_return_season' => null]])
            ->andWhere(['<=', 'loan_return_season', $newSeason])
            ->all();

        $returned = 0;
        foreach ($loans as $loan) {
            $player = $loan->player;
            if (!$player) {
                $loan->loan_return_season = null;
                $loan->save(false, ['loan_return_season', 'updated_at']);
                continue;
            }
            if ((int) $player->team_id === (int) $loan->to_team_id && $loan->from_team_id) {
                $player->team_id = (int) $loan->from_team_id;
                $player->save(false);
                // Expire loan contract at receiving team
                \app\models\Contract::updateAll(
                    ['status' => \app\models\Contract::STATUS_TERMINATED],
                    ['player_id' => $player->id, 'team_id' => (int)$loan->to_team_id, 'status' => \app\models\Contract::STATUS_ACTIVE]
                );
                // Reactivate parent contract
                \app\models\Contract::updateAll(
                    ['status' => \app\models\Contract::STATUS_ACTIVE],
                    ['player_id' => $player->id, 'status' => \app\models\Contract::STATUS_ON_LOAN]
                );
                $returned++;
            }
            $loan->loan_return_season = null;
            $loan->save(false, ['loan_return_season', 'updated_at']);
        }

        return $returned;
    }

    /**
     * SIP-0078: Timestamp-based loan return (runs between season rollovers).
     * Idempotent: marks loan_ends_at = null after returning to prevent double-run.
     */
    private function processLoanReturnsTimestamp(): int
    {
        $now = time();

        $loans = Transfer::find()
            ->where(['transfer_type' => Transfer::TYPE_LOAN, 'status' => Transfer::STATUS_COMPLETED])
            ->andWhere(['not', ['loan_ends_at' => null]])
            ->andWhere(['<=', 'loan_ends_at', $now])
            ->all();

        $returned = 0;
        foreach ($loans as $loan) {
            $player = $loan->player;
            if (!$player) {
                $loan->loan_ends_at = null;
                $loan->save(false, ['loan_ends_at', 'updated_at']);
                continue;
            }

            $loanTeam  = $loan->toTeam;
            $ownerTeam = $loan->fromTeam;

            // Return player to original club
            if ((int) $player->team_id === (int) $loan->to_team_id && $loan->from_team_id) {
                $player->team_id = (int) $loan->from_team_id;
                $player->save(false);
                $returned++;

                // Expire loan contract at receiving team, reactivate parent contract
                \app\models\Contract::updateAll(
                    ['status' => \app\models\Contract::STATUS_TERMINATED],
                    ['player_id' => $player->id, 'team_id' => (int)$loan->to_team_id, 'status' => \app\models\Contract::STATUS_ACTIVE]
                );
                \app\models\Contract::updateAll(
                    ['status' => \app\models\Contract::STATUS_ACTIVE],
                    ['player_id' => $player->id, 'status' => \app\models\Contract::STATUS_ON_LOAN]
                );

                // Notify owner manager
                if ($ownerTeam?->user_id) {
                    NotificationService::notify(
                        (int) $ownerTeam->user_id,
                        \app\models\NewsItem::CAT_TRANSFER,
                        '↩️',
                        Yii::t('app', 'Loan return: {player}', ['player' => $player->name]),
                        Yii::t('app', '{player} returned from {club}.', [
                            'player' => $player->name,
                            'club'   => $loanTeam?->name ?? '—',
                        ]),
                        '',
                        1,
                        '↩️ <b>' . Yii::t('app', 'Loan return') . ":</b> {$player->name}\n"
                        . Yii::t('app', 'Back from {club}.', ['club' => $loanTeam?->name ?? '—'])
                    );
                }

                // Notify loan club manager
                if ($loanTeam?->user_id && $loanTeam->user_id !== $ownerTeam?->user_id) {
                    NotificationService::notify(
                        (int) $loanTeam->user_id,
                        \app\models\NewsItem::CAT_TRANSFER,
                        '↩️',
                        Yii::t('app', 'Loan ended: {player}', ['player' => $player->name]),
                        Yii::t('app', '{player} has returned to {club}.', [
                            'player' => $player->name,
                            'club'   => $ownerTeam?->name ?? '—',
                        ]),
                        '',
                        0,
                        '↩️ <b>' . Yii::t('app', 'Loan ended') . ":</b> {$player->name} "
                        . Yii::t('app', 'returned to {club}.', ['club' => $ownerTeam?->name ?? '—'])
                    );
                }
            }

            // Mark as processed (idempotency)
            $loan->loan_ends_at = null;
            $loan->save(false, ['loan_ends_at', 'updated_at']);
        }

        return $returned;
    }

    private function retireVeteransWithProbability(int $newSeason): int
    {
        $players = Player::find()->where(['>=', 'age', 35])->all();
        $retired = 0;
        $season = max(1, $newSeason - 1);
        $now = time();

        foreach ($players as $player) {
            $chance = min(100, max(0, ((int) $player->age - 34) * 20));
            $mustRetire = (int) $player->age >= 39;
            $roll = random_int(1, 100);
            if (!$mustRetire && $roll > $chance) {
                continue;
            }

            $teamId = $player->team_id !== null ? (int) $player->team_id : null;
            $team = $teamId ? Team::findOne($teamId) : null;

            Yii::$app->db->createCommand()->insert('{{%player_event}}', [
                'player_id' => (int) $player->id,
                'team_id' => $teamId,
                'season' => $season,
                'type' => 'retirement',
                'message' => sprintf('%s si ritira dal calcio giocato.', $player->name),
                'created_at' => $now,
            ])->execute();

            if ($team && $team->user_id) {
                \app\components\NewsService::create(
                    (int) $team->user_id,
                    \app\models\NewsItem::CAT_SYSTEM,
                    '🧓',
                    "{$player->name} annuncia il ritiro",
                    'Il giocatore lascia il calcio professionistico al termine della stagione.'
                );
            }

            PlayerPool::deleteAll(['player_id' => (int) $player->id]);
            $player->delete();
            $retired++;
        }

        return $retired;
    }

    private function currentSeasonForGeneration(): int
    {
        return SeasonHelper::currentLeagueSeason();
    }

    private function competitionSeasonAlreadyExists(int $season): bool
    {
        return Competition::find()
            ->where(['!=', 'type', 'friendly'])
            ->andWhere(['>=', 'season', $season])
            ->exists();
    }

    /**
     * Maintains sponsor catalog yearly.
     * Rules:
     * - lower bound: 10% of total teams
     * - upper bound: 25% of total teams
     * - target fill: random between 20% and 25%
     * - delete only random sponsors unused by any team (or non-active fallback)
     *
     * @return array{teams:int,min:int,max:int,target:int,current:int,created:int,deleted:int,expiredContracts:int,autoAssigned:int}
     */
    private function refreshSponsorMarketForSeason(int $season): array
    {
        $expiredContracts = SponsorService::expireContracts();

        $teamCount = (int) Team::find()->count();
        if ($teamCount <= 0) {
            return [
                'teams' => 0,
                'min' => 0,
                'max' => 0,
                'target' => 0,
                'current' => (int) Sponsor::find()->count(),
                'created' => 0,
                'deleted' => 0,
                'expiredContracts' => (int) $expiredContracts,
                'autoAssigned' => 0,
            ];
        }

        $minSponsors = max(1, (int) ceil($teamCount * 0.10));
        $maxSponsors = max($minSponsors, (int) floor($teamCount * 0.25));
        $targetMin = max($minSponsors, (int) ceil($teamCount * 0.20));
        $targetMax = max($targetMin, $maxSponsors);
        $targetSponsors = random_int($targetMin, $targetMax);

        $created = 0;
        $deleted = 0;
        $currentSponsors = (int) Sponsor::find()->count();

        if ($currentSponsors < $targetSponsors) {
            $created = $this->createRandomSponsors($targetSponsors - $currentSponsors, $season);
        } elseif ($currentSponsors > $maxSponsors) {
            $deleted = $this->deleteRandomUnusedSponsors($currentSponsors - $maxSponsors);
        }

        $offersCreated = $this->createSponsorOffersForTeamsWithout();

        return [
            'teams' => $teamCount,
            'min' => $minSponsors,
            'max' => $maxSponsors,
            'target' => $targetSponsors,
            'current' => (int) Sponsor::find()->count(),
            'created' => $created,
            'deleted' => $deleted,
            'expiredContracts' => (int) $expiredContracts,
            'offersCreated' => $offersCreated,
        ];
    }

    private function createSponsorOffersForTeamsWithout(): int
    {
        $teams = Team::find()->all();
        $created = 0;

        foreach ($teams as $team) {
            $active = SponsorService::getActiveContractForTeam((int) $team->id);
            if ($active) {
                continue;
            }
            $pendingOffer = SponsorService::getActiveOffer((int) $team->id);
            if ($pendingOffer) {
                continue;
            }

            $offer = SponsorService::createOfferForTeam($team);
            if (!$offer) {
                continue;
            }
            $created++;

            if ($team->user_id && $offer->sponsor) {
                NotificationService::notify(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '🤝',
                    Yii::t('app', 'Sponsor proposal: {name}', ['name' => $offer->sponsor->name]),
                    Yii::t('app', 'A sponsor wants to partner with your club. Check the offer!'),
                    $this->safeUrl('/sponsor/index'),
                    1,
                    Yii::t('app', '<b>{name}</b> wants to sponsor your club! Check the offer before it expires.', [
                        'name' => $offer->sponsor->name,
                    ])
                );
            }
        }

        return $created;
    }

    /**
     * Resolve expired bids for transfer market, staff and sponsor auctions.
     *
     * @return array{resolved:int,won:int,lost:int}
     */
    private function resolveExpiredMarketBids(): array
    {
        $now = time();
        $allPendingBids = MarketBid::find()
            ->where(['status' => MarketBid::STATUS_PENDING])
            ->orderBy(['market_type' => SORT_ASC, 'market_ref_id' => SORT_ASC, 'bid_amount' => SORT_DESC, 'id' => SORT_ASC])
            ->all();
        if (empty($allPendingBids)) {
            return ['resolved' => 0, 'won' => 0, 'lost' => 0];
        }

        $transferPoolIds = [];
        $staffCandidateIds = [];
        foreach ($allPendingBids as $bid) {
            $normalizedType = MarketBid::normalizeMarketType((string) $bid->market_type);
            if ($normalizedType === MarketBid::TYPE_TRANSFER_MARKET) {
                $transferPoolIds[] = (int) $bid->market_ref_id;
            } elseif ($normalizedType === MarketBid::TYPE_STAFF) {
                $staffCandidateIds[] = (int) $bid->market_ref_id;
            }
        }
        $transferPoolIds = array_values(array_unique($transferPoolIds));
        $poolMap = [];
        if (!empty($transferPoolIds)) {
            foreach (PlayerPool::find()->where(['id' => $transferPoolIds])->all() as $pool) {
                $poolMap[(int) $pool->id] = $pool;
            }
        }
        $staffCandidateIds = array_values(array_unique($staffCandidateIds));
        $staffMap = [];
        if (!empty($staffCandidateIds)) {
            foreach (StaffMarket::find()->where(['id' => $staffCandidateIds])->all() as $candidate) {
                $staffMap[(int) $candidate->id] = $candidate;
            }
        }

        $bids = [];
        foreach ($allPendingBids as $bid) {
            $normalizedType = MarketBid::normalizeMarketType((string) $bid->market_type);
            if ($normalizedType === MarketBid::TYPE_TRANSFER_MARKET) {
                $pool = $poolMap[(int) $bid->market_ref_id] ?? null;
                if ((int) $bid->expires_at <= $now || !$pool || (int) $pool->expires_at <= $now) {
                    $bids[] = $bid;
                }
                continue;
            }

            if ($normalizedType === MarketBid::TYPE_STAFF) {
                $candidate = $staffMap[(int) $bid->market_ref_id] ?? null;
                if ((int) $bid->expires_at <= $now || !$candidate || (int) $candidate->expires_at <= $now) {
                    $bids[] = $bid;
                }
                continue;
            }

            if ((int) $bid->expires_at <= $now) {
                $bids[] = $bid;
            }
        }
        if (empty($bids)) {
            return ['resolved' => 0, 'won' => 0, 'lost' => 0];
        }

        $grouped = [];
        foreach ($bids as $bid) {
            $normalizedType = MarketBid::normalizeMarketType((string) $bid->market_type);
            $key = $normalizedType . ':' . (int) $bid->market_ref_id;
            $grouped[$key][] = $bid;
        }

        $resolved = 0;
        $won = 0;
        $lost = 0;
        foreach ($grouped as $group) {
            $type = MarketBid::normalizeMarketType((string) ($group[0]->market_type ?? ''));
            $result = match ($type) {
                MarketBid::TYPE_TRANSFER_MARKET => $this->resolveTransferMarketAuction($group, $now),
                MarketBid::TYPE_STAFF => $this->resolveStaffAuction($group, $now),
                MarketBid::TYPE_SPONSOR => $this->resolveSponsorAuction($group, $now),
                default => $this->resolveAsLost($group, 'Tipo asta non supportato', $now),
            };
            $resolved += (int) ($result['resolved'] ?? 0);
            $won += (int) ($result['won'] ?? 0);
            $lost += (int) ($result['lost'] ?? 0);
        }

        return ['resolved' => $resolved, 'won' => $won, 'lost' => $lost];
    }

    /**
     * @param MarketBid[] $bids
     * @return array{resolved:int,won:int,lost:int}
     */
    private function resolveTransferMarketAuction(array $bids, int $now): array
    {
        $poolId = (int) $bids[0]->market_ref_id;
        $pool = PlayerPool::findOne($poolId);
        $player = $pool?->player;
        if (!$pool || !$player || $player->team_id !== null) {
            return $this->resolveAsLost($bids, 'Giocatore non più disponibile', $now);
        }

        $winner = $this->pickFirstAffordableBid($bids);
        if (!$winner) {
            return $this->resolveAsLost($bids, 'Nessuna offerta valida', $now);
        }

        $winnerTeam = Team::findOne((int) $winner->team_id);
        if (!$winnerTeam) {
            return $this->resolveAsLost($bids, 'Squadra non trovata', $now);
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            $player->team_id = (int) $winnerTeam->id;
            $player->save(false);

            Contract::updateAll(
                ['status' => Contract::STATUS_TRANSFERRED],
                ['player_id' => (int) $player->id, 'status' => Contract::STATUS_ACTIVE]
            );

            $contractSeason = $this->currentSeasonForGeneration();
            $contractLength = 2; // default for pool signings
            $contractFactor = round(random_int(30, 60) / 100, 2);
            $contract = new Contract();
            $contract->player_id = (int) $player->id;
            $contract->team_id = (int) $winnerTeam->id;
            $contract->salary = (int) $pool->salary_ask;
            $contract->season_start = $contractSeason;
            $contract->season_end = $contractSeason + $contractLength - 1;
            $contract->status = Contract::STATUS_ACTIVE;
            // SIP-0091: termination fee at signing
            $contract->termination_fee = Contract::calcTerminationFee((int) $pool->salary_ask, $contractLength, $contractFactor);
            $contract->save(false);

            $transfer = new Transfer();
            $transfer->player_id = (int) $player->id;
            $transfer->from_team_id = null;
            $transfer->to_team_id = (int) $winnerTeam->id;
            $transfer->offered_by_team = (int) $winnerTeam->id;
            $transfer->fee = (int) $winner->bid_amount;
            $transfer->asking_fee = (int) $pool->asking_fee;
            $transfer->proposed_salary = (int) $pool->salary_ask;
            $transfer->transfer_type = Transfer::TYPE_FREE;
            $transfer->status = Transfer::STATUS_COMPLETED;
            $transfer->listed_at = $now;
            $transfer->resolved_at = $now;
            $transfer->save(false);

            $winnerTeam->budget -= (int) $winner->bid_amount;
            $winnerTeam->save(false, ['budget', 'updated_at']);
            TeamTransaction::log((int) $winnerTeam->id, TeamTransaction::CAT_MARKET_PLAYER, -(int) $winner->bid_amount, sprintf('Acquisto %s dal mercato', $player->name), TeamTransaction::WALLET_BUDGET, $now);
            $pool->delete();
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Yii::warning('Auction transfer_market failed: ' . $e->getMessage(), 'economy');
            return $this->resolveAsLost($bids, 'Errore sistema in assegnazione', $now);
        }

        \app\components\WeeklyMissionService::incrementTeam((int) $winnerTeam->id, 'transfer');

        $playerName = (string) $player->name;
        foreach ($bids as $bid) {
            $isWinner = (int) $bid->id === (int) $winner->id;
            $note = $isWinner
                ? "Asta vinta: {$playerName}"
                : "Asta persa: {$playerName} (vinto da {$winnerTeam->name})";
            $this->markBid($bid, $isWinner ? MarketBid::STATUS_WON : MarketBid::STATUS_LOST, $note, $now);
        }

        if ($winnerTeam->user_id) {
            $fmtBid = number_format((int) $winner->bid_amount, 0, ',', '.');
            NotificationService::notify(
                (int) $winnerTeam->user_id,
                NewsItem::CAT_TRANSFER,
                '🏁',
                "Asta vinta: {$player->name}",
                "Acquisto completato a €{$fmtBid}.",
                $this->safeUrl('/transfer/market'),
                1,
                "✅ Hai vinto l'asta per <b>{$player->name}</b>!\nCosto: €{$fmtBid}"
            );
        }
        foreach ($bids as $bid) {
            if ((int) $bid->id === (int) $winner->id) {
                continue;
            }
            $loserTeam = \app\models\Team::findOne($bid->team_id);
            if ($loserTeam && $loserTeam->user_id) {
                NotificationService::notify(
                    (int) $loserTeam->user_id,
                    NewsItem::CAT_TRANSFER,
                    '❌',
                    "Asta persa: {$player->name}",
                    "Vincitore: {$winnerTeam->name}",
                    '',
                    0,
                    "❌ Hai perso l'asta per <b>{$player->name}</b>.\nVincitore: {$winnerTeam->name}"
                );
            }
        }

        return ['resolved' => count($bids), 'won' => 1, 'lost' => max(0, count($bids) - 1)];
    }

    /**
     * @param MarketBid[] $bids
     * @return array{resolved:int,won:int,lost:int}
     */
    private function resolveStaffAuction(array $bids, int $now): array
    {
        $candidateId = (int) $bids[0]->market_ref_id;
        $candidate = StaffMarket::findOne($candidateId);
        if (!$candidate) {
            return $this->resolveAsLost($bids, 'Candidato non più disponibile', $now);
        }

        $winner = $this->pickFirstAffordableBid($bids);
        if (!$winner) {
            $candidate->delete();
            return $this->resolveAsLost($bids, 'Nessuna offerta valida', $now);
        }

        $team = Team::findOne((int) $winner->team_id);
        if (!$team || (int) $team->id !== (int) $candidate->team_id) {
            $candidate->delete();
            return $this->resolveAsLost($bids, 'Offerta non valida per il candidato', $now);
        }

        $season = $this->currentSeasonForGeneration();

        // SIP-0173: if the role is already covered, automatically fire the existing
        // staff member (paying the termination fee) and hire the auction winner,
        // instead of voiding the winning bid as lost.
        $existing = Staff::findOne(['team_id' => (int) $team->id, 'role' => (string) $candidate->role]);
        $terminationFee = $existing ? $existing->currentTerminationFee($season) : 0;
        if ($existing && (int) $team->budget < (int) $winner->bid_amount + $terminationFee) {
            $candidate->delete();
            return $this->resolveAsLost($bids, 'Ruolo già coperto, budget insufficiente per esonero', $now);
        }
        $isCoachReview = CpuCoachReview::find()->where([
            'bid_id' => (int) $winner->id,
            'status' => CpuCoachReview::STATUS_PENDING,
        ])->exists();
        if ($isCoachReview) {
            $projectedWageBill = max(
                0,
                (int) $team->totalWageBill()
                    - (int) ($existing->salary ?? 0)
                    + (int) $winner->bid_amount
            );
            $reserve = CpuCoachReviewService::WAGE_RESERVE_PERIODS
                * SeasonHelper::periodicWage($projectedWageBill);
            $requiredCash = (int) $winner->bid_amount + $terminationFee + $reserve;
            if ((int) $team->budget < $requiredCash) {
                $candidate->delete();
                return $this->resolveAsLost(
                    $bids,
                    'Budget insufficiente per asta, esonero e riserva stipendi',
                    $now
                );
            }
        }

        $ratio = ((float) $winner->bid_amount) / max(1.0, (float) $candidate->salary);
        $successChance = max(20, min(95, (int) round(40 + ($ratio * 45))));
        $winRoll = random_int(1, 100);
        if ($winRoll > $successChance) {
            $candidate->delete();
            return $this->resolveAsLost($bids, 'Trattativa non conclusa', $now);
        }

        $contractLength = max(1, min(3, (int) $candidate->contract_length));
        $staff = new Staff();
        $staff->team_id = (int) $team->id;
        $staff->name = (string) $candidate->name;
        $staff->role = (string) $candidate->role;
        $staff->ability = (int) $candidate->ability;
        $staff->experience = (int) $candidate->experience;
        $staff->age = max(30, min(68, (int) $candidate->experience + random_int(22, 30)));
        $staff->motivation = (int) $candidate->motivation;
        $staff->contract_start = $season;
        $staff->contract_ends  = $season + $contractLength - 1;
        $staff->salary = (int) $winner->bid_amount;
        $staff->specialisation = $this->roleSpecialisationForAuction((string) $candidate->role);
        if ((string) $candidate->role === Staff::ROLE_HEAD_COACH) {
            $staff->playing_style = !empty($candidate->playing_style)
                ? (string) $candidate->playing_style
                : Staff::randomPlayingStyle();
            $staff->trait = !empty($candidate->trait)
                ? (string) $candidate->trait
                : Staff::randomTrait();
        }
        // SIP-0091: calculate termination fee at signing
        $factor = round(random_int(25, 50) / 100, 2);
        $staff->termination_fee = Staff::calcTerminationFee((int) $winner->bid_amount, $contractLength, $factor);
        $staff->recomputeEfficiency();

        $existingName = null;
        $tx = Yii::$app->db->beginTransaction();
        try {
            if (!$staff->save(false)) {
                throw new \RuntimeException('Errore firma staff');
            }

            if ($existing) {
                $existingName = (string) $existing->name;

                $existingHistory = new StaffHistory();
                $existingHistory->team_id      = (int) $team->id;
                $existingHistory->name         = $existingName;
                $existingHistory->role         = (string) $existing->role;
                $existingHistory->ability      = (int) $existing->ability;
                $existingHistory->experience    = (int) $existing->experience;
                $existingHistory->motivation    = (int) $existing->motivation;
                $existingHistory->salary        = (int) $existing->salary;
                $existingHistory->efficiency    = (int) $existing->efficiency;
                $existingHistory->joined_season = max(1, (int) $existing->contract_ends - 1);
                $existingHistory->left_season   = $season;
                $existingHistory->left_reason   = 'fired';
                $existingHistory->created_at    = $now;
                $existingHistory->save(false);

                if ($terminationFee > 0) {
                    $team->budget -= $terminationFee;
                    TeamTransaction::log((int) $team->id, TeamTransaction::CAT_STAFF_TERMINATION, -$terminationFee, sprintf('Esonero %s (sostituito da asta)', $existingName), TeamTransaction::WALLET_BUDGET, $now);
                }
                $existing->delete();
            }

            $team->budget -= (int) $winner->bid_amount;
            $team->save(false, ['budget', 'updated_at']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_MARKET_STAFF, -(int) $winner->bid_amount, sprintf('Ingaggio staff %s (%s)', $staff->name, $staff->role), TeamTransaction::WALLET_BUDGET, $now);
            $candidate->delete();

            // SIP-0091: record hire in staff history
            $hireHistory = new StaffHistory();
            $hireHistory->team_id      = (int) $team->id;
            $hireHistory->name         = (string) $staff->name;
            $hireHistory->role         = (string) $staff->role;
            $hireHistory->ability      = (int) $staff->ability;
            $hireHistory->experience   = (int) $staff->experience;
            $hireHistory->motivation   = (int) $staff->motivation;
            $hireHistory->salary       = (int) $staff->salary;
            $hireHistory->efficiency   = (int) $staff->efficiency;
            $hireHistory->joined_season = $season;
            $hireHistory->left_season  = $season;
            $hireHistory->left_reason  = 'hired';
            $hireHistory->created_at   = $now;
            $hireHistory->save(false);

            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Yii::warning('Auction staff failed: ' . $e->getMessage(), 'economy');
            return $this->resolveAsLost($bids, 'Errore sistema in assegnazione', $now);
        }

        foreach ($bids as $bid) {
            $isWinner = (int) $bid->id === (int) $winner->id;
            $wonNote = 'Assunto ' . $staff->name . ' (' . $staff->role . ') a €' . number_format((int) $winner->bid_amount, 0, ',', '.');
            $lostNote = 'Non aggiudicato: ' . ($candidate->name ?? '') . ' (' . ($candidate->role ?? '') . ')';
            $this->markBid($bid, $isWinner ? MarketBid::STATUS_WON : MarketBid::STATUS_LOST, $isWinner ? $wonNote : $lostNote, $now);
        }

        if ($team->user_id) {
            $fmtStaff = number_format((int) $winner->bid_amount, 0, ',', '.');
            if ($existingName !== null) {
                $fmtFee = number_format($terminationFee, 0, ',', '.');
                $body = "Ruolo {$staff->role} · costo asta €{$fmtStaff}.\n{$existingName} esonerato (fee €{$fmtFee}).";
                $push = "✅ Hai vinto l'asta staff per <b>{$staff->name}</b>!\nCosto: €{$fmtStaff}\n{$existingName} esonerato (fee €{$fmtFee}).";
            } else {
                $body = "Ruolo {$staff->role} · costo asta €{$fmtStaff}.";
                $push = "✅ Hai vinto l'asta staff per <b>{$staff->name}</b>!\nCosto: €{$fmtStaff}";
            }
            NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_STAFF,
                '🧑‍💼',
                "Staff assunto: {$staff->name}",
                $body,
                $this->safeUrl('/staff/view'),
                0,
                $push
            );
        }
        foreach ($bids as $bid) {
            if ((int) $bid->id === (int) $winner->id) {
                continue;
            }
            $loserTeam = Team::findOne($bid->team_id);
            if ($loserTeam && $loserTeam->user_id) {
                NotificationService::notify(
                    (int) $loserTeam->user_id,
                    NewsItem::CAT_STAFF,
                    '❌',
                    "Asta staff persa: {$staff->name}",
                    "Vincitore: {$team->name}",
                    '',
                    0,
                    "❌ Hai perso l'asta staff per <b>{$staff->name}</b>.\nVincitore: {$team->name}"
                );
            }
        }

        return ['resolved' => count($bids), 'won' => 1, 'lost' => max(0, count($bids) - 1)];
    }

    /**
     * @param MarketBid[] $bids
     * @return array{resolved:int,won:int,lost:int}
     */
    private function resolveSponsorAuction(array $bids, int $now): array
    {
        $sponsor = Sponsor::findOne((int) $bids[0]->market_ref_id);
        if (!$sponsor) {
            return $this->resolveAsLost($bids, 'Sponsor non più disponibile', $now);
        }

        $winner = null;
        foreach ($this->sortBidsDesc($bids) as $bid) {
            $team = Team::findOne((int) $bid->team_id);
            if (!$team || (int) $team->budget < (int) $bid->bid_amount) {
                continue;
            }
            $available = SponsorService::findAvailableSponsorsForTeam($team);
            $allowed = false;
            foreach ($available as $offer) {
                if ((int) $offer->id === (int) $sponsor->id) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                continue;
            }
            $winner = $bid;
            break;
        }

        if (!$winner) {
            return $this->resolveAsLost($bids, 'Nessuna offerta valida', $now);
        }

        $team = Team::findOne((int) $winner->team_id);
        if (!$team) {
            return $this->resolveAsLost($bids, 'Squadra non trovata', $now);
        }

        $currentHolder = TeamSponsor::find()
            ->with(['team', 'sponsor'])
            ->where([
                'sponsor_id' => (int) $sponsor->id,
                'status' => TeamSponsor::STATUS_ACTIVE,
            ])
            ->orderBy(['ends_at' => SORT_DESC, 'id' => SORT_DESC])
            ->one();
        $winnerActive = SponsorService::getActiveContractForTeam((int) $team->id);
        $isRenewal = $currentHolder && (int) $currentHolder->team_id === (int) $team->id;

        $ratio = ((float) $winner->bid_amount) / max(1.0, (float) $sponsor->base_payment);
        $successChance = max(15, min(95, (int) round(35 + ($ratio * 55))));
        if (random_int(1, 100) > $successChance) {
            return $this->resolveAsLost($bids, 'Offerta non accettata dallo sponsor', $now);
        }

        $tx = Yii::$app->db->beginTransaction();
        $displacedTeam = null;
        try {
            SponsorService::expireContracts(false);
            if ($currentHolder && (int) $currentHolder->team_id !== (int) $team->id) {
                $displacedTeam = $currentHolder->team;
                $currentHolder->status = TeamSponsor::STATUS_TERMINATED;
                $currentHolder->ends_at = $now;
                $currentHolder->save(false, ['status', 'ends_at']);
            }

            $active = $winnerActive;
            $switchPenalty = 0;
            if ($active) {
                if ((int) $active->sponsor_id === (int) $sponsor->id) {
                    $isRenewal = true;
                } else {
                    $active->status = TeamSponsor::STATUS_TERMINATED;
                    $active->ends_at = $now;
                    $active->save(false, ['status', 'ends_at']);
                    if ($active->sponsor) {
                        $switchPenalty = (int) round((int) $active->sponsor->base_payment * 0.05);
                    }
                }
            }

            if ($currentHolder && (int) $currentHolder->team_id === (int) $team->id) {
                $currentHolder->status = TeamSponsor::STATUS_ACTIVE;
                $currentHolder->ends_at += SponsorService::contractDurationSeconds((int) $sponsor->duration_seasons);
                $currentHolder->save(false, ['status', 'ends_at']);
            } else {
                $contract = new TeamSponsor();
                $contract->team_id = (int) $team->id;
                $contract->sponsor_id = (int) $sponsor->id;
                $contract->signed_at = $now;
                $contract->ends_at = $now + SponsorService::contractDurationSeconds((int) $sponsor->duration_seasons);
                $contract->status = TeamSponsor::STATUS_ACTIVE;
                $contract->save(false);
            }

            // SIP-0100: achievement check after sponsor signed
            if ($team->user_id) {
                \app\components\AchievementService::checkSponsor((int) $team->user_id, (int) $team->id);
            }

            $bonus = $isRenewal ? (int) round((int) $sponsor->base_payment * 0.05) : (int) round((int) $sponsor->base_payment * 0.10);
            $sponsorDelta = $bonus - $switchPenalty - (int) $winner->bid_amount;
            $team->budget += $sponsorDelta;
            $team->save(false, ['budget', 'updated_at']);
            TeamTransaction::log(
                (int) $team->id,
                TeamTransaction::CAT_SPONSOR_BONUS,
                $sponsorDelta,
                sprintf('%s sponsor %s', $isRenewal ? 'Rinnovo' : 'Firma', $sponsor->name),
                TeamTransaction::WALLET_BUDGET,
                $now
            );
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Yii::warning('Auction sponsor failed: ' . $e->getMessage(), 'economy');
            return $this->resolveAsLost($bids, 'Errore firma sponsor', $now);
        }

        foreach ($bids as $bid) {
            $isWinner = (int) $bid->id === (int) $winner->id;
            $this->markBid($bid, $isWinner ? MarketBid::STATUS_WON : MarketBid::STATUS_LOST, $isWinner ? 'Asta sponsor vinta' : 'Offerta non vincente', $now);
        }

        if ($team->user_id) {
            $fmtBid  = number_format((int) $winner->bid_amount, 0, ',', '.');
            $fmtPay  = number_format((int) $sponsor->base_payment, 0, ',', '.');
            $title = $isRenewal
                ? Yii::t('app', 'Sponsor renewed: {name}', ['name' => $sponsor->name])
                : Yii::t('app', 'Sponsor acquired: {name}', ['name' => $sponsor->name]);
            $body = $isRenewal
                ? Yii::t('app', 'Renewal auction won with €{amount}.', ['amount' => $fmtBid])
                : Yii::t('app', 'Auction won with €{amount}.', ['amount' => $fmtBid]);
            NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_FINANCE,
                '🤝',
                $title,
                $body,
                $this->safeUrl('/sponsor/index'),
                1,
                $isRenewal
                    ? Yii::t('app', 'You renewed the sponsor auction for <b>{name}</b>!<br>Income: €{amount}/season', ['name' => $sponsor->name, 'amount' => $fmtPay])
                    : Yii::t('app', 'You won the sponsor auction for <b>{name}</b>!<br>Income: €{amount}/season', ['name' => $sponsor->name, 'amount' => $fmtPay])
            );
        }
        foreach ($bids as $bid) {
            if ((int) $bid->id === (int) $winner->id) {
                continue;
            }
            $loserTeam = Team::findOne($bid->team_id);
            if ($loserTeam && $loserTeam->user_id) {
                NotificationService::notify(
                    (int) $loserTeam->user_id,
                    NewsItem::CAT_FINANCE,
                    '❌',
                    "Asta sponsor persa: {$sponsor->name}",
                    "Vincitore: {$team->name}",
                    '',
                    0,
                    "❌ Hai perso l'asta sponsor per <b>{$sponsor->name}</b>.\nVincitore: {$team->name}"
                );
            }
        }

        if ($displacedTeam && (int) $displacedTeam->id !== (int) $team->id && $displacedTeam->user_id) {
            NotificationService::notify(
                (int) $displacedTeam->user_id,
                NewsItem::CAT_FINANCE,
                '⚠️',
                Yii::t('app', 'Sponsor lost: {name}', ['name' => $sponsor->name]),
                Yii::t('app', 'Another club won the contract.'),
                $this->safeUrl('/sponsor/index'),
                1,
                Yii::t('app', 'You lost the sponsor contract for <b>{name}</b>.', ['name' => $sponsor->name])
            );
        }

        return ['resolved' => count($bids), 'won' => 1, 'lost' => max(0, count($bids) - 1)];
    }

    /**
     * @param MarketBid[] $bids
     * @return array{resolved:int,won:int,lost:int}
     */
    private function resolveAsLost(array $bids, string $reason, int $now): array
    {
        foreach ($bids as $bid) {
            $this->markBid($bid, MarketBid::STATUS_LOST, $reason, $now);
        }
        return ['resolved' => count($bids), 'won' => 0, 'lost' => count($bids)];
    }

    private function markBid(MarketBid $bid, string $status, string $note, int $now): void
    {
        $bid->status = $status;
        $bid->resolved_at = $now;
        $bid->result_note = substr($note, 0, 255);
        $bid->updated_at = $now;
        $bid->save(false, ['status', 'resolved_at', 'result_note', 'updated_at']);
        CpuCoachReviewService::syncBidResult($bid, $now);
    }

    /**
     * @param MarketBid[] $bids
     */
    private function pickFirstAffordableBid(array $bids): ?MarketBid
    {
        foreach ($this->sortBidsDesc($bids) as $bid) {
            $team = Team::findOne((int) $bid->team_id);
            if ($team && (int) $team->budget >= (int) $bid->bid_amount) {
                return $bid;
            }
        }
        return null;
    }

    /**
     * @param MarketBid[] $bids
     * @return MarketBid[]
     */
    private function sortBidsDesc(array $bids): array
    {
        usort($bids, static function (MarketBid $a, MarketBid $b): int {
            if ((int) $a->bid_amount === (int) $b->bid_amount) {
                return (int) $a->created_at <=> (int) $b->created_at;
            }
            return (int) $b->bid_amount <=> (int) $a->bid_amount;
        });
        return $bids;
    }

    private function roleSpecialisationForAuction(string $role): string
    {
        return match ($role) {
            Staff::ROLE_HEAD_COACH => 'tattica',
            Staff::ROLE_FITNESS_COACH => 'fisico',
            Staff::ROLE_GOALKEEPING_COACH => 'portieri',
            Staff::ROLE_SCOUT => 'scouting',
            default => 'equilibrato',
        };
    }

    private function createRandomSponsors(int $count, int $season): int
    {
        if ($count <= 0) {
            return 0;
        }

        $created = 0;
        $attempts = 0;
        $maxAttempts = max(20, $count * 25);

        while ($created < $count && $attempts < $maxAttempts) {
            $attempts++;
            $name = $this->generateSponsorName();
            if (Sponsor::find()->where(['name' => $name])->exists()) {
                continue;
            }

            $base = random_int(30_000, 180_000);
            $inflation = 1 + (max(0, $season - 1) * 0.03);
            $base = (int) (round(($base * $inflation) / 1_000) * 1_000);
            $winBonus = (int) round($base * (random_int(8, 18) / 100));

            $sponsor = new Sponsor();
            $sponsor->name = $name;
            $sponsor->base_payment = $base;
            $sponsor->win_bonus = $winBonus;
            $sponsor->duration_seasons = random_int(1, 2);
            $sponsor->prestige_required = random_int(0, 40);

            if ($sponsor->save(false)) {
                $created++;
            }
        }

        return $created;
    }

    private function deleteRandomUnusedSponsors(int $count): int
    {
        if ($count <= 0) {
            return 0;
        }

        $deleted = 0;

        // First pass: sponsors never used by any team.
        $neverUsedIds = Sponsor::find()
            ->alias('s')
            ->leftJoin('{{%team_sponsor}} ts', 'ts.sponsor_id = s.id')
            ->where(['ts.id' => null])
            ->select('s.id')
            ->column();

        shuffle($neverUsedIds);
        $firstBatch = array_slice($neverUsedIds, 0, $count);
        if (!empty($firstBatch)) {
            $deleted += Sponsor::deleteAll(['id' => $firstBatch]);
        }

        $remaining = $count - $deleted;
        if ($remaining <= 0) {
            return $deleted;
        }

        // Fallback: no active usage (old/expired links only).
        $inactiveIds = Sponsor::find()
            ->alias('s')
            ->where([
                'not exists',
                TeamSponsor::find()
                    ->alias('ts')
                    ->select('1')
                    ->where('ts.sponsor_id = s.id')
                    ->andWhere(['ts.status' => 'active']),
            ])
            ->select('s.id')
            ->column();

        shuffle($inactiveIds);
        $secondBatch = array_slice(array_values(array_diff($inactiveIds, $firstBatch)), 0, $remaining);
        if (!empty($secondBatch)) {
            TeamSponsor::deleteAll(['sponsor_id' => $secondBatch]);
            $deleted += Sponsor::deleteAll(['id' => $secondBatch]);
        }

        return $deleted;
    }

    private function generateSponsorName(): string
    {
        $prefix = self::SPONSOR_NAME_PREFIXES[array_rand(self::SPONSOR_NAME_PREFIXES)];
        $suffix = self::SPONSOR_NAME_SUFFIXES[array_rand(self::SPONSOR_NAME_SUFFIXES)];
        $year = (int) date('y');

        if (random_int(1, 100) <= 35) {
            return sprintf('%s %s %d', $prefix, $suffix, random_int(1, 99));
        }

        if (random_int(1, 100) <= 20) {
            return sprintf('%s %s %d', $prefix, $suffix, $year);
        }

        return sprintf('%s %s', $prefix, $suffix);
    }

    /**
     * @return array{0:int[],1:int} ranked team IDs, archived rows count
     */
    private function archiveCompetitionStandings(Competition $competition, int $newSeason): array
    {
        $completedSeason = $newSeason - 1;
        $archived = Yii::$app->db->createCommand(
            'SELECT team_id FROM {{%standing_archive}}
             WHERE competition_id = :competition AND season = :season
             ORDER BY final_position ASC',
            [':competition' => (int) $competition->id, ':season' => $completedSeason]
        )->queryColumn();
        if ($archived !== []) {
            return [array_map('intval', $archived), 0];
        }

        $standings = Standing::find()
            ->where(['competition_id' => $competition->id])
            ->orderBy([
                'points' => SORT_DESC,
                new \yii\db\Expression('(goals_for - goals_against) DESC'),
                'goals_for' => SORT_DESC,
                'team_id' => SORT_ASC,
            ])
            ->all();

        if (empty($standings)) {
            throw new \RuntimeException('Nessuna classifica trovata da archiviare.');
        }

        $rows = [];
        $teamIds = [];
        $now = time();
        foreach ($standings as $i => $s) {
            $finalPos = $i + 1;
            $teamIds[] = (int) $s->team_id;
            $rows[] = [
                'standing_id'    => (int) $s->id,
                'competition_id' => (int) $s->competition_id,
                'team_id'        => (int) $s->team_id,
                'season'         => $completedSeason,
                'final_position' => $finalPos,
                'points'         => (int) $s->points,
                'played'         => (int) $s->played,
                'won'            => (int) $s->won,
                'drawn'          => (int) $s->drawn,
                'lost'           => (int) $s->lost,
                'goals_for'      => (int) $s->goals_for,
                'goals_against'  => (int) $s->goals_against,
                'archived_at'    => $now,
            ];
        }

        Yii::$app->db->createCommand()->batchInsert('{{%standing_archive}}', [
            'standing_id',
            'competition_id',
            'team_id',
            'season',
            'final_position',
            'points',
            'played',
            'won',
            'drawn',
            'lost',
            'goals_for',
            'goals_against',
            'archived_at',
        ], $rows)->execute();

        return [$teamIds, count($rows)];
    }

    /**
     * @param int[] $rankedTeamIds
     */
    private function applySeasonBudgetGrants(array $rankedTeamIds): void
    {
        $n = count($rankedTeamIds);
        foreach ($rankedTeamIds as $idx => $teamId) {
            $team = Team::findOne($teamId);
            if (!$team) {
                continue;
            }
            $pos = $idx + 1;
            $grant = self::BASE_SEASON_GRANT + (self::POSITION_BONUS * max(0, $n - $pos));
            $team->budget += $grant;
            $team->save(false);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_SEASON_GRANT, $grant, sprintf('Premio fine stagione (%d°)', $pos));
        }
    }

    /**
     * @param int[] $competitionTeamIds
     * @return array{expired:int,released:int}
     */
    private function expireContractsAndReleaseFreeAgents(array $competitionTeamIds, int $newSeason): array
    {
        if (empty($competitionTeamIds)) {
            return ['expired' => 0, 'released' => 0];
        }

        // Only human-managed teams: CPU players are handled by maintainCpuRostersFromPool
        $humanTeamIds = (array) Team::find()
            ->select('id')
            ->where(['id' => $competitionTeamIds, 'is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->column();

        $expiredContracts = Contract::find()
            ->select(['id', 'player_id'])
            ->where(['team_id' => $competitionTeamIds, 'status' => Contract::STATUS_ACTIVE])
            ->andWhere(['<', 'season_end', $newSeason])
            ->asArray()
            ->all();

        if (empty($expiredContracts)) {
            return ['expired' => 0, 'released' => 0];
        }

        $contractIds = array_map(static fn(array $row): int => (int) $row['id'], $expiredContracts);
        $playerIds   = array_values(array_unique(array_map(static fn(array $row): int => (int) $row['player_id'], $expiredContracts)));

        $expired = Contract::updateAll(['status' => Contract::STATUS_EXPIRED], ['id' => $contractIds]);

        $released = 0;
        $retired  = 0;
        $pooled   = 0;

        if (empty($playerIds)) {
            return ['expired' => (int) $expired, 'released' => 0];
        }

        // Only release human-team players into the market
        $humanPlayers = Player::find()
            ->where(['id' => $playerIds, 'team_id' => $humanTeamIds])
            ->all();

        // CPU players: just detach from team (roster maintenance will refill)
        Player::updateAll(['team_id' => null, 'number' => null], [
            'and',
            ['id' => $playerIds],
            ['not', ['team_id' => $humanTeamIds ?: [0]]],
        ]);

        $now       = time();
        $ttlFull   = AuctionService::hoursForType(MarketBid::TYPE_TRANSFER_MARKET) * 3600;
        $ttlShort  = 24 * 3600;
        $valuator  = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new \app\components\PlayerValuator();

        foreach ($humanPlayers as $player) {
            $age = (int) $player->age;

            // ≥ 38: retire — delete player
            if ($age >= 38) {
                $player->delete();
                $retired++;
                continue;
            }

            // Release from team
            $player->team_id = null;
            $player->number = null;
            $player->save(false, ['team_id', 'number']);
            $released++;

            // Skip if already in pool
            if (PlayerPool::find()->where(['player_id' => $player->id])->exists()) {
                continue;
            }

            // 36–37: half-price, short TTL
            $discount  = $age >= 36 ? 0.50 : 0.80;
            $ttl       = $age >= 36 ? $ttlShort : $ttlFull;
            $asking    = max(0, (int) round($valuator->marketValue($player) * $discount, -3));
            $salaryAsk = max(10000, (int) round($valuator->suggestedSalary($player) * 0.7, -2));

            // Spread entries across TTL window
            $minExpiry = max(3600, (int) floor($ttl * 0.10));
            $expiresAt = $now + random_int($minExpiry, $ttl);

            $pool = new PlayerPool();
            $pool->player_id       = (int) $player->id;
            $pool->asking_fee      = $asking;
            $pool->salary_ask      = $salaryAsk;
            $pool->available_since = $now;
            $pool->expires_at      = $expiresAt;
            $pool->save(false);
            $pooled++;
        }

        if ($retired > 0) {
            $this->stdout("🏁 Ritirati (≥38 anni): {$retired}\n");
        }
        if ($pooled > 0) {
            $this->stdout("🔓 Svincolati nel mercato: {$pooled}\n");
        }

        return ['expired' => (int) $expired, 'released' => $released];
    }

    /**
     * @param int[] $competitionTeamIds
     * @return array{expired:int,motivated:int}
     */
    private function expireStaffContractsForCompetitionTeams(array $competitionTeamIds, int $newSeason): array
    {
        if (empty($competitionTeamIds)) {
            return ['expired' => 0, 'motivated' => 0];
        }

        $expiredRows = Staff::find()
            ->where(['team_id' => $competitionTeamIds])
            ->andWhere(['<', 'contract_ends', $newSeason])
            ->all();

        $expiredCount = 0;
        foreach ($expiredRows as $staff) {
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
            $history->left_season = $newSeason - 1;
            $history->left_reason = 'expired';
            $history->created_at = time();
            $history->save(false);

            $teamName = Team::find()->select('name')->where(['id' => (int) $staff->team_id])->scalar();
            $this->stdout("📣 Contratto scaduto: {$staff->name} lascia {$teamName}.\n");
            $staff->delete();
            $expiredCount++;
        }

        $motivatedDrop = Staff::updateAll(
            ['motivation' => new \yii\db\Expression('GREATEST(0, motivation - 10)')],
            [
                'and',
                ['team_id' => $competitionTeamIds],
                ['contract_ends' => $newSeason],
            ]
        );

        return ['expired' => $expiredCount, 'motivated' => (int) $motivatedDrop];
    }

    /**
     * @return array{evolved:int,retired:int}
     */
    private function applySeasonPlayerEvolutionAndRetirement(int $newSeason): array
    {
        $players = Player::find()->all();
        $evolved = 0;

        foreach ($players as $player) {
            $this->applyGrowthDecayToPlayer($player);
            $player->general_skill = $this->recalculateGeneralSkill($player);
            $player->save(false);
            $evolved++;
        }

        $retired = $this->retireFreeAgentsOverAge($newSeason);

        return ['evolved' => $evolved, 'retired' => $retired];
    }

    private function applyGrowthDecayToPlayer(Player $player): void
    {
        [$primaryStats, $secondaryStats] = $this->resolveStatGroups($player->position);
        [$primaryRange, $secondaryRange] = $this->resolveAgeDeltaRanges((int) $player->age);

        foreach ($primaryStats as $stat) {
            $current = (int) $player->{$stat};
            $delta = random_int($primaryRange[0], $primaryRange[1]);
            $player->{$stat} = $this->clampSkill($current + $delta);
        }

        foreach ($secondaryStats as $stat) {
            $current = (int) $player->{$stat};
            $delta = random_int($secondaryRange[0], $secondaryRange[1]);
            $player->{$stat} = $this->clampSkill($current + $delta);
        }
    }

    /**
     * @return array{0:int,1:int}
     */
    private function resolveAgeDeltaRanges(int $age): array
    {
        return match (true) {
            $age < 23 => [[0, 3], [0, 2]],
            $age <= 27 => [[0, 1], [0, 1]],
            $age <= 30 => [[0, 0], [0, 0]],
            $age <= 34 => [[-2, 0], [-1, 0]],
            default => [[-4, -1], [-2, 0]],
        };
    }

    /**
     * @return array{0:string[],1:string[]}
     */
    private function resolveStatGroups(string $position): array
    {
        $p = strtoupper($position);

        if (in_array($p, ['GK', 'PO'], true)) {
            return [['skill_po'], ['skill_rg', 'skill_tc']];
        }
        if (in_array($p, ['DF', 'D', 'DS', 'DD'], true)) {
            return [['skill_df', 'skill_cn'], ['skill_pa', 'skill_tc']];
        }
        if (in_array($p, ['MF', 'C', 'CS', 'CD'], true)) {
            return [['skill_cn', 'skill_pa'], ['skill_rg', 'skill_tc', 'skill_cr']];
        }
        if (in_array($p, ['FW', 'A', 'AS', 'AD'], true)) {
            return [['skill_tr', 'skill_cr'], ['skill_pa', 'skill_rg', 'skill_tc']];
        }

        return [['skill_pa', 'skill_cn'], ['skill_df', 'skill_rg', 'skill_tc']];
    }

    private function recalculateGeneralSkill(Player $player): int
    {
        $total = 0;
        foreach (self::GENERAL_SKILL_STATS as $stat) {
            $total += (int) $player->{$stat};
        }

        return (int) round($total / count(self::GENERAL_SKILL_STATS));
    }

    private function clampSkill(int $value): int
    {
        return max(1, min(99, $value));
    }

    private function retireFreeAgentsOverAge(int $newSeason): int
    {
        $retiredPlayers = Player::find()
            ->where(['team_id' => null])
            ->andWhere(['>', 'age', 38])
            ->all();

        if (empty($retiredPlayers)) {
            return 0;
        }

        $now = time();
        $rows = [];
        $playerIds = [];
        $retiredSeason = $newSeason - 1;

        foreach ($retiredPlayers as $player) {
            $playerIds[] = (int) $player->id;
            $rows[] = [
                'player_id' => (int) $player->id,
                'team_id' => null,
                'season' => $retiredSeason,
                'type' => 'retirement',
                'message' => sprintf('%s si ritira dal calcio professionistico.', $player->name),
                'created_at' => $now,
            ];
        }

        Yii::$app->db->createCommand()->batchInsert('{{%player_event}}', [
            'player_id',
            'team_id',
            'season',
            'type',
            'message',
            'created_at',
        ], $rows)->execute();

        return Player::deleteAll(['id' => $playerIds]);
    }

    private function applyPromotionRelegationHook(Competition $competition): int
    {
        $moves = 0;

        if ($competition->tier === Competition::TIER_C) {
            $moves += $this->moveTopHumanWithCpuSwap($competition, Competition::TIER_B);
            // Option 1: eliminate worst CPU in Serie C and seed a fresh one
            $moves += $this->replaceBottomCpuInSerieC($competition);
            return $moves;
        }

        if ($competition->tier === Competition::TIER_B) {
            $moves += $this->moveTopHumanWithCpuSwap($competition, Competition::TIER_A);
            $moves += $this->moveBottomHumanWithCpuSwap($competition, Competition::TIER_C);
            return $moves;
        }

        if ($competition->tier === Competition::TIER_A) {
            $moves += $this->moveBottomHumanWithCpuSwap($competition, Competition::TIER_B);
        }

        return $moves;
    }

    /**
     * Eliminates the worst CPU team in a Serie C girone and replaces it with a
     * freshly generated CPU team. This refreshes the league each season.
     * Human teams are never eliminated.
     */
    private function replaceBottomCpuInSerieC(Competition $competition): int
    {
        $standing = $this->findCpuStanding($competition->id, false); // false = worst
        if ($standing === null) {
            return 0;
        }

        $oldTeam = Team::findOne($standing->team_id);
        if (!$oldTeam || !$oldTeam->is_cpu) {
            return 0;
        }

        $oldName = $oldTeam->name;

        // Delete all data for the outgoing CPU team
        $playerIds = Player::find()->select('id')->where(['team_id' => $oldTeam->id])->column();
        if (!empty($playerIds)) {
            Contract::deleteAll(['player_id' => $playerIds]);
            $formationIds = Formation::find()->select('id')->where(['team_id' => $oldTeam->id])->column();
            if (!empty($formationIds)) {
                FormationSlot::deleteAll(['formation_id' => $formationIds]);
            }
            Formation::deleteAll(['team_id' => $oldTeam->id]);
            Player::deleteAll(['team_id' => $oldTeam->id]);
        }
        Standing::deleteAll(['team_id' => $oldTeam->id]);
        Stadium::deleteAll(['team_id' => $oldTeam->id]);
        $oldTeam->delete();

        // Seed a fresh CPU team into this Serie C girone
        $worldSeeder = new WorldSeeder();
        $newTeam = $worldSeeder->seedCpuTeamForCompetition($competition, 3_000_000);

        $this->stdout("🔄 Serie C refresh: {$oldName} eliminata → {$newTeam->name} inserita nel girone {$competition->group_number}\n");
        return 1;
    }

    private function moveTopHumanWithCpuSwap(Competition $sourceCompetition, int $targetTier): int
    {
        $sourceStanding = $this->findHumanStanding($sourceCompetition->id, true);
        if ($sourceStanding === null) {
            return 0;
        }

        $targetCompetition = $this->findTargetCompetition($sourceCompetition, $targetTier);
        if ($targetCompetition === null) {
            return 0;
        }

        $targetCpuStanding = $this->findCpuStanding($targetCompetition->id, false);
        if ($targetCpuStanding === null) {
            return 0;
        }

        $team = Team::findOne($sourceStanding->team_id);
        $result = $this->swapStandingCompetition($sourceStanding, $targetCpuStanding);
        if ($result > 0 && $team) {
            $tierName = Competition::TIER_NAMES[$targetTier] ?? "Tier {$targetTier}";
            $this->stdout("⬆️  Promozione: {$team->name} → {$tierName} (girone {$targetCompetition->group_number})\n");
            $this->publishDivisionMoveNews($team, $sourceCompetition, $targetCompetition, true);
        }
        return $result;
    }

    private function moveBottomHumanWithCpuSwap(Competition $sourceCompetition, int $targetTier): int
    {
        $sourceStanding = $this->findHumanStanding($sourceCompetition->id, false);
        if ($sourceStanding === null) {
            return 0;
        }

        $targetCompetition = $this->findTargetCompetition($sourceCompetition, $targetTier);
        if ($targetCompetition === null) {
            return 0;
        }

        $targetCpuStanding = $this->findCpuStanding($targetCompetition->id, false);
        if ($targetCpuStanding === null) {
            return 0;
        }

        $team = Team::findOne($sourceStanding->team_id);
        $result = $this->swapStandingCompetition($sourceStanding, $targetCpuStanding);
        if ($result > 0 && $team) {
            $tierName = Competition::TIER_NAMES[$targetTier] ?? "Tier {$targetTier}";
            $this->stdout("⬇️  Retrocessione: {$team->name} → {$tierName} (girone {$targetCompetition->group_number})\n");
            $this->publishDivisionMoveNews($team, $sourceCompetition, $targetCompetition, false);
        }
        return $result;
    }

    private function publishDivisionMoveNews(
        Team $team,
        Competition $fromCompetition,
        Competition $toCompetition,
        bool $isPromotion
    ): void {
        if (!$team->user_id) {
            return;
        }

        $tierName = Competition::TIER_NAMES[(int)$toCompetition->tier] ?? $toCompetition->getLabel();
        $title = $isPromotion
            ? "Promozione in {$tierName}"
            : "Retrocessione in {$tierName}";
        $body = $isPromotion
            ? sprintf('%s sale da %s a %s.', $team->name, $fromCompetition->getLabel(), $toCompetition->getLabel())
            : sprintf('%s scende da %s a %s.', $team->name, $fromCompetition->getLabel(), $toCompetition->getLabel());

        NewsService::create(
            (int) $team->user_id,
            NewsItem::CAT_SYSTEM,
            $isPromotion ? '⬆️' : '⬇️',
            $title,
            $body,
            'index.php?r=standing%2Findex&competitionId=' . (int) $toCompetition->id,
            1
        );
    }

    private function findTargetCompetition(Competition $sourceCompetition, int $targetTier): ?Competition
    {
        $target = Competition::find()
            ->where([
                'type' => 'league',
                'tier' => $targetTier,
                'group_number' => $sourceCompetition->group_number,
                'country_code' => $sourceCompetition->country_code,
            ])
            ->orderBy(['season' => SORT_DESC, 'id' => SORT_ASC])
            ->one();

        if ($target !== null) {
            return $target;
        }

        return Competition::find()
            ->where([
                'type' => 'league',
                'tier' => $targetTier,
                'country_code' => $sourceCompetition->country_code,
            ])
            ->orderBy(['season' => SORT_DESC, 'group_number' => SORT_ASC, 'id' => SORT_ASC])
            ->one();
    }

    private function findHumanStanding(int $competitionId, bool $top): ?Standing
    {
        $query = Standing::find()
            ->alias('s')
            ->innerJoin(Team::tableName() . ' t', 't.id = s.team_id')
            ->where(['s.competition_id' => $competitionId])
            ->andWhere(['t.is_cpu' => 0])
            ->andWhere(['is not', 't.user_id', null]);

        if ($top) {
            $query->orderBy([
                's.points' => SORT_DESC,
                new \yii\db\Expression('(s.goals_for - s.goals_against) DESC'),
                's.goals_for' => SORT_DESC,
                's.team_id' => SORT_ASC,
            ]);
        } else {
            $query->orderBy([
                's.points' => SORT_ASC,
                new \yii\db\Expression('(s.goals_for - s.goals_against) ASC'),
                's.goals_for' => SORT_ASC,
                's.team_id' => SORT_DESC,
            ]);
        }

        return $query->one();
    }

    private function findCpuStanding(int $competitionId, bool $top): ?Standing
    {
        $query = Standing::find()
            ->alias('s')
            ->innerJoin(Team::tableName() . ' t', 't.id = s.team_id')
            ->where(['s.competition_id' => $competitionId])
            ->andWhere(['t.is_cpu' => 1, 't.is_active' => 1])
            ->andWhere(['t.user_id' => null]);

        if ($top) {
            $query->orderBy([
                's.points' => SORT_DESC,
                new \yii\db\Expression('(s.goals_for - s.goals_against) DESC'),
                's.goals_for' => SORT_DESC,
                's.team_id' => SORT_ASC,
            ]);
        } else {
            $query->orderBy([
                's.points' => SORT_ASC,
                new \yii\db\Expression('(s.goals_for - s.goals_against) ASC'),
                's.goals_for' => SORT_ASC,
                's.team_id' => SORT_DESC,
            ]);
        }

        return $query->one();
    }

    private function swapStandingCompetition(Standing $humanStanding, Standing $cpuStanding): int
    {
        $from = (int) $humanStanding->competition_id;
        $to = (int) $cpuStanding->competition_id;

        if ($from === $to) {
            return 0;
        }

        $humanStanding->competition_id = $to;
        $cpuStanding->competition_id = $from;
        $humanStanding->save(false);
        $cpuStanding->save(false);

        return 1;
    }

    /**
     * @return int[]
     */
    private function currentCompetitionTeamIds(int $competitionId): array
    {
        $rows = Standing::find()
            ->where(['competition_id' => $competitionId])
            ->orderBy([
                'points' => SORT_DESC,
                new \yii\db\Expression('(goals_for - goals_against) DESC'),
                'goals_for' => SORT_DESC,
                'team_id' => SORT_ASC,
            ])
            ->all();

        $teamIds = [];
        foreach ($rows as $row) {
            $teamIds[] = (int) $row->team_id;
        }

        return $teamIds;
    }

    /**
     * @param int[] $teamIds
     */
    private function resetSeasonRevenueForTeams(array $teamIds): void
    {
        if (empty($teamIds)) {
            return;
        }
        Stadium::updateAll(['season_revenue' => 0], ['team_id' => $teamIds]);
    }

    /**
     * @param int[] $teamIds
     */
    private function recreateZeroStandings(int $competitionId, array $teamIds): void
    {
        // Idempotente: mai due righe per la stessa (competizione, squadra). Senza questo, un
        // secondo giro (o team_ids con doppioni) creava classifiche gonfiate (es. Serie B a 24).
        $seen = [];
        foreach ($teamIds as $teamId) {
            $teamId = (int) $teamId;
            if (isset($seen[$teamId])) {
                continue;
            }
            $seen[$teamId] = true;
            if (Standing::find()->where(['competition_id' => $competitionId, 'team_id' => $teamId])->exists()) {
                continue;
            }
            $standing = new Standing();
            $standing->competition_id = $competitionId;
            $standing->team_id = $teamId;
            $standing->points = 0;
            $standing->played = 0;
            $standing->won = 0;
            $standing->drawn = 0;
            $standing->lost = 0;
            $standing->goals_for = 0;
            $standing->goals_against = 0;
            $standing->save(false);
        }
    }

    /**
     * @param int[] $rankedTeamIds
     */
    private function generateNextSeasonFixtures(Competition $competition, array $rankedTeamIds, int $season): int
    {
        $teams = Team::find()
            ->where(['id' => $rankedTeamIds])
            ->indexBy('id')
            ->all();

        $orderedTeams = [];
        foreach ($rankedTeamIds as $id) {
            if (isset($teams[$id])) {
                $orderedTeams[] = $teams[$id];
            }
        }

        if (count($orderedTeams) < 2) {
            throw new \RuntimeException('Numero squadre insufficiente per generare calendario.');
        }

        // Start at least one week after rollover date.
        $kickoffBase = strtotime('next Saturday midnight', time() + 7 * 86400);
        if ($kickoffBase === false) {
            $kickoffBase = time() + 7 * 86400;
        }

        (new FixtureSeeder())->seed($orderedTeams, $competition, $kickoffBase, 604800, $season);

        $n = count($orderedTeams);
        return $n * ($n - 1);
    }

    private function dailyTrainingScale(): float
    {
        return \app\components\SeasonHelper::dailyTrainingScale();
    }

    private function technicalSkillPhaseModifier(int $currentSkill): float
    {
        if ($currentSkill < 40) {
            return 1.35;
        }
        if ($currentSkill < 80) {
            return 1.00;
        }
        return 0.45;
    }

    private function formConditionAsymptoticModifier(int $currentValue): float
    {
        $currentValue = max(0, min(99, $currentValue));
        if ($currentValue < 60) {
            return 1.25;
        }
        if ($currentValue < 80) {
            return 1.00;
        }
        return max(0.25, (99 - $currentValue) / 19.0);
    }

    /**
     * @return array{gain:float, limit:int, phase:string}
     */
    private function tacticExpectedDailyGain(int $value, int $alloc, int $seasonDays, float $staffMod): array
    {
        $value = max(0, min(100, $value));
        $alloc = max(0, min(100, $alloc));

        if ($alloc <= 5 || $value >= 100) {
            return ['gain' => 0.0, 'limit' => $value, 'phase' => 'none'];
        }

        $intensity = ($alloc - 5) / 95.0;
        $staffAdj = max(0.85, min(1.15, $staffMod));

        if ($value < 30) {
            $phaseGainCap = 120;
            $phaseLimit = 30;
            $phase = 'base';
        } elseif ($value < 80) {
            $phaseGainCap = 75;
            $phaseLimit = 80;
            $phase = 'consolidation';
        } else {
            $phaseGainCap = 35;
            $phaseLimit = 100;
            $phase = 'mastery';
        }

        return [
            'gain' => ($phaseGainCap / max(1, $seasonDays)) * $intensity * $staffAdj,
            'limit' => $phaseLimit,
            'phase' => $phase,
        ];
    }

    private function rollScaledPositive(float $base, float $scale): int
    {
        $scaled = max(0.0, $base * $scale);
        if ($scaled <= 0.0) {
            return 0;
        }
        $whole = (int) floor($scaled);
        $frac = $scaled - $whole;
        if ($frac > 0 && mt_rand(1, 10000) <= (int) round($frac * 10000)) {
            $whole++;
        }
        return $whole;
    }

    private function rollScaledSigned(int $baseDelta, float $scale): int
    {
        if ($baseDelta === 0) {
            return 0;
        }
        $sign = $baseDelta > 0 ? 1 : -1;
        return $sign * $this->rollScaledPositive((float) abs($baseDelta), $scale);
    }

    /**
     * @param int[] $teamIds
     */
    private function countTeams(array $teamIds): int
    {
        return count($teamIds);
    }

    /**
     * Tactical training horizon in days for seasonal cap logic.
     */
    private function seasonDaysForTacticTraining(): int
    {
        $raw = trim((string) getenv('GM_TACTIC_SEASON_DAYS'));
        if ($raw !== '' && ctype_digit($raw)) {
            $v = (int) $raw;
            if ($v >= 30 && $v <= 180) {
                return $v;
            }
        }
        return 90;
    }

    /**
     * Baseline tactic values for current season.
     *
     * Uses first available snapshot of season; fallback to current row.
     *
     * @param string[] $tacticFields
     * @param array<string,mixed> $currentTacticRow
     * @return array<string,int>
     */
    private function loadTacticSeasonBaseline(
        int $teamId,
        int $season,
        array $tacticFields,
        array $currentTacticRow
    ): array {
        $baseline = [];
        foreach ($tacticFields as $field) {
            $baseline[$field] = max(0, min(100, (int) ($currentTacticRow[$field] ?? 0)));
        }

        try {
            $first = Yii::$app->db->createCommand(
                'SELECT * FROM {{%training_tactic_snapshot}}
                 WHERE team_id = :t AND season = :s
                 ORDER BY snapshot_date ASC, id ASC
                 LIMIT 1',
                [':t' => $teamId, ':s' => $season]
            )->queryOne();
            if (!$first) {
                return $baseline;
            }
            foreach ($tacticFields as $field) {
                if (array_key_exists($field, $first)) {
                    $baseline[$field] = max(0, min(100, (int) $first[$field]));
                }
            }
        } catch (\Throwable) {
            return $baseline;
        }

        return $baseline;
    }

    private function hasSetPiecePhysicalAllocColumn(): bool
    {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        try {
            $schema = Yii::$app->db->schema->getTableSchema('{{%training_skill}}', true);
            $has = $schema !== null && isset($schema->columns['alloc_calci_piazzati']);
        } catch (\Throwable) {
            $has = false;
        }
        return $has;
    }

    /**
     * Computes attendance factor (0.0–1.0) for a competitive fixture based on:
     *  - Home team league position (top = more fans)
     *  - Away team league position (rival/top team = more fans)
     *  - Season round (opening/closing = more fans)
     */
    private function computeCompetitiveAttendance(Fixture $fixture): float
    {
        $base = 0.60; // base 60%

        // ── Home/Away standing rank (derived from ordered table) ────────
        $table = Standing::find()
            ->where(['competition_id' => $fixture->competition_id])
            ->orderBy([
                'points' => SORT_DESC,
                new \yii\db\Expression('(goals_for - goals_against) DESC'),
                'goals_for' => SORT_DESC,
                'team_id' => SORT_ASC,
            ])
            ->all();
        $totalTeams = count($table);
        $positionMap = [];
        foreach ($table as $idx => $row) {
            $positionMap[(int) $row->team_id] = $idx + 1;
        }

        $homePos = $positionMap[(int) $fixture->home_team_id] ?? null;
        if ($homePos !== null && $totalTeams > 0) {
            $posRatio = 1 - (($homePos - 1) / max(1, $totalTeams - 1));
            // top team: +15%, bottom team: -15%
            $base += ($posRatio - 0.5) * 0.30;
        }

        $awayPos = $positionMap[(int) $fixture->away_team_id] ?? null;
        if ($awayPos !== null && $totalTeams > 0) {
            $awayRatio = 1 - (($awayPos - 1) / max(1, $totalTeams - 1));
            // top away team: +10%
            $base += ($awayRatio - 0.5) * 0.20;
        }

        // ── Season round effect ──────────────────────────────────────────
        $totalRounds = (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%fixture}} WHERE competition_id=:c',
            [':c' => $fixture->competition_id]
        )->queryScalar();
        $roundsPlayed = (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%fixture}} WHERE competition_id=:c AND status=:s AND match_date <= :d',
            [':c' => $fixture->competition_id, ':s' => Fixture::STATUS_FINISHED, ':d' => $fixture->match_date]
        )->queryScalar();

        if ($totalRounds > 0) {
            $roundProgress = $roundsPlayed / $totalRounds;
            if ($roundProgress <= 0.10) {
                $base += 0.12; // opening day
            } elseif ($roundProgress >= 0.90) {
                $base += 0.18; // title/relegation run-in
            }
        }

        return max(0.10, min(1.0, $base));
    }

    /**
     * Build route URL in both web and console contexts.
     *
     * @param array<string, scalar> $params
     */
    /**
     * Backfill player_stat for finished league fixtures that have 0 stat rows.
     * Called once after deploying the EndMatch fix.
     *
     * Usage: ./yii economy/backfill-player-stats
     */
    public function actionBackfillPlayerStats(): int
    {
        $db = Yii::$app->db;

        // Find finished league fixtures with no player_stat rows
        $fixtures = $db->createCommand("
            SELECT f.id, f.home_team_id, f.away_team_id,
                   ms.home_formation_id, ms.away_formation_id,
                   ms.home_score, ms.away_score
            FROM fixture f
            JOIN competition c ON c.id = f.competition_id
            LEFT JOIN match_state ms ON ms.fixture_id = f.id
            WHERE f.status = 2
              AND c.type != 'friendly'
              AND NOT EXISTS (SELECT 1 FROM player_stat ps WHERE ps.fixture_id = f.id)
        ")->queryAll();

        if (empty($fixtures)) {
            $this->stdout("No fixtures need backfill.\n");
            return ExitCode::OK;
        }

        $filled = 0;
        foreach ($fixtures as $row) {
            $fixtureId  = (int) $row['id'];
            $homeTeamId = (int) $row['home_team_id'];
            $awayTeamId = (int) $row['away_team_id'];

            // Build stats from match events
            $stats = [];
            $ensure = function (int $pid, int $teamId) use (&$stats): array {
                if (!isset($stats[$pid])) {
                    $stats[$pid] = ['team_id' => $teamId, 'goals' => 0, 'assists' => 0,
                        'yellow_cards' => 0, 'red_cards' => 0, 'minutes_played' => 0,
                        'saves' => 0, 'clean_sheet' => 0, 'penalties_scored' => 0, 'penalties_missed' => 0];
                }
                return $stats[$pid];
            };

            // Goals + assists
            $goals = $db->createCommand('SELECT player_id, team_side, detail FROM match_event WHERE fixture_id=:f AND type=\'goal\' AND player_id IS NOT NULL', [':f' => $fixtureId])->queryAll();
            foreach ($goals as $g) {
                $teamId = $g['team_side'] === 'home' ? $homeTeamId : $awayTeamId;
                $ensure((int)$g['player_id'], $teamId);
                $stats[(int)$g['player_id']]['goals']++;

                $detail = $g['detail'] ? json_decode($g['detail'], true) : [];
                $assistId = (int) ($detail['assister_id'] ?? 0);
                if ($assistId > 0 && $assistId !== (int)$g['player_id']) {
                    $ensure($assistId, $teamId);
                    $stats[$assistId]['assists']++;
                }
            }

            // GK saves
            $saves = $db->createCommand('SELECT player_id FROM match_event WHERE fixture_id=:f AND type=\'gk_save\' AND player_id IS NOT NULL', [':f' => $fixtureId])->queryAll();
            foreach ($saves as $s) {
                $gk = \app\models\Player::findOne((int)$s['player_id']);
                if ($gk) {
                    $ensure((int)$gk->id, (int)$gk->team_id);
                    $stats[(int)$gk->id]['saves']++;
                }
            }

            // Minutes: top 11 players per side (simple fallback)
            foreach (['home' => $homeTeamId, 'away' => $awayTeamId] as $side => $teamId) {
                $formColKey = $side === 'home' ? 'home_formation_id' : 'away_formation_id';
                $formId = (int)($row[$formColKey] ?? 0);
                if ($formId > 0) {
                    $pids = $db->createCommand('SELECT DISTINCT player_id FROM formation_slot WHERE formation_id=:f AND player_id IS NOT NULL', [':f' => $formId])->queryColumn();
                } else {
                    $pids = \app\models\Player::find()->select('id')->where(['team_id' => $teamId])->orderBy(['general_skill' => SORT_DESC])->limit(11)->column();
                }
                foreach ($pids as $pid) {
                    $ensure((int)$pid, $teamId);
                    $stats[(int)$pid]['minutes_played'] = 90;
                }
            }

            if (empty($stats)) {
                continue;
            }

            $now = time();
            foreach ($stats as $playerId => $s) {
                $db->createCommand()->upsert('{{%player_stat}}', array_merge(['fixture_id' => $fixtureId, 'player_id' => $playerId, 'created_at' => $now], $s), true)->execute();
            }
            $filled++;
            $this->stdout("Backfilled fixture #{$fixtureId}: " . count($stats) . " players\n");
        }

        $this->stdout("Done. Backfilled {$filled} fixtures.\n");
        return ExitCode::OK;
    }

    /**
     * Rebuild league assists from goal event detail.assister_id.
     *
     * Usage: ./yii economy/backfill-assists
     */
    public function actionBackfillAssists(): int
    {
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();

        try {
            $fixtureIds = array_map('intval', $db->createCommand(
                'SELECT f.id
                 FROM {{%fixture}} f
                 JOIN {{%competition}} c ON c.id = f.competition_id
                 WHERE f.status = 2
                   AND c.type = "league"'
            )->queryColumn());

            if (empty($fixtureIds)) {
                $tx->commit();
                $this->stdout("No finished league fixtures found.\n");
                return ExitCode::OK;
            }

            foreach (array_chunk($fixtureIds, 500) as $chunk) {
                $db->createCommand()->update(
                    '{{%player_stat}}',
                    ['assists' => 0],
                    ['fixture_id' => $chunk]
                )->execute();
            }

            $events = $db->createCommand(
                'SELECT me.fixture_id, me.player_id AS scorer_id, me.team_side, me.detail,
                        f.home_team_id, f.away_team_id
                 FROM {{%match_event}} me
                 JOIN {{%fixture}} f ON f.id = me.fixture_id
                 JOIN {{%competition}} c ON c.id = f.competition_id
                 WHERE me.type = "goal"
                   AND me.player_id IS NOT NULL
                   AND f.status = 2
                   AND c.type = "league"
                   AND me.detail LIKE "%assister_id%"'
            )->queryAll();

            $counts = [];
            foreach ($events as $event) {
                $detail = $event['detail'] ? (json_decode((string) $event['detail'], true) ?: []) : [];
                $assistId = (int) ($detail['assister_id'] ?? 0);
                $scorerId = (int) $event['scorer_id'];
                if ($assistId <= 0 || $assistId === $scorerId) {
                    continue;
                }

                $fixtureId = (int) $event['fixture_id'];
                $teamId = $event['team_side'] === 'home'
                    ? (int) $event['home_team_id']
                    : (int) $event['away_team_id'];
                $key = $fixtureId . ':' . $assistId;

                if (!isset($counts[$key])) {
                    $counts[$key] = [
                        'fixture_id' => $fixtureId,
                        'player_id' => $assistId,
                        'team_id' => $teamId,
                        'assists' => 0,
                    ];
                }
                $counts[$key]['assists']++;
            }

            $now = time();
            foreach ($counts as $row) {
                $db->createCommand(
                    'INSERT INTO {{%player_stat}}
                        (fixture_id, player_id, team_id, goals, assists, yellow_cards, red_cards,
                         minutes_played, penalties_scored, penalties_missed, saves, clean_sheet, created_at)
                     VALUES
                        (:fixture_id, :player_id, :team_id, 0, :assists, 0, 0, 0, 0, 0, 0, 0, :created_at)
                     ON DUPLICATE KEY UPDATE
                        assists = VALUES(assists),
                        team_id = VALUES(team_id)',
                    [
                        ':fixture_id' => $row['fixture_id'],
                        ':player_id' => $row['player_id'],
                        ':team_id' => $row['team_id'],
                        ':assists' => $row['assists'],
                        ':created_at' => $now,
                    ]
                )->execute();
            }

            $tx->commit();
            $this->stdout('Done. Rebuilt ' . count($counts) . " league assist rows.\n");
            return ExitCode::OK;
        } catch (\Throwable $e) {
            $tx->rollBack();
            $this->stderr("Assist backfill failed: {$e->getMessage()}\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /**
     * SIP-0025: Auto-rollover all league competitions whose season is fully played.
     * Runs daily via orchestrator. Legacy cron schedule was 0 3 * * *.
     * Safe to run multiple times — idempotent.
     *
     * Usage: ./yii economy/auto-rollover
     */
    public function actionAutoRollover(): int
    {
        $cupResult = \app\components\CupCompetitionService::progressAll();
        $this->stdout('Cup progress: ' . json_encode($cupResult, JSON_UNESCAPED_SLASHES) . "\n");

        $competitions = Competition::find()
            ->where(['type' => 'league'])
            ->all();

        $rolled = 0;
        $skipped = 0;

        foreach ($competitions as $competition) {
            $total = (int) Fixture::find()
                ->where(['competition_id' => $competition->id, 'season' => (int) $competition->season])
                ->count();

            if ($total === 0) {
                $skipped++;
                continue;
            }

            $unfinished = (int) Fixture::find()
                ->where(['competition_id' => $competition->id, 'season' => (int) $competition->season])
                ->andWhere(['!=', 'status', Fixture::STATUS_FINISHED])
                ->count();

            if ($unfinished > 0) {
                $skipped++;
                continue;
            }

            $newSeason = $competition->season + 1;
            $this->stdout("🔄 Rollover automatico: {$competition->name} → stagione {$newSeason}\n");

            $exitCode = $this->actionSeasonRollover($competition->id, $newSeason);
            if ($exitCode === ExitCode::OK) {
                $rolled++;
            } else {
                $this->stderr("❌ Rollover fallito per competition #{$competition->id}\n");
            }
        }

        $this->stdout("✅ Auto-rollover: {$rolled} completati, {$skipped} saltati.\n");

        // SIP-0158: generate cross-series playoffs for completed tier groups
        $playoffResult = \app\components\CrossSeriesPlayoffService::generateAllPending();
        if ($playoffResult['generated'] > 0) {
            $this->stdout("🏆 Cross-series playoff generati: {$playoffResult['generated']}\n");
        }

        // SIP-0158: award winners of completed playoff brackets
        $awardResult = \app\components\CrossSeriesPlayoffService::processCompletedPlayoffs();
        if ($awardResult['awarded'] > 0) {
            $this->stdout("🥇 Cross-series playoff premiati: {$awardResult['awarded']}\n");
        }

        return ExitCode::OK;
    }

    /**
     * SIP-0025: Pre-seed a new Serie C group when the current pool of free CPU teams
     * drops below the configured threshold (default: 4).
     * Run daily or after each registration burst.
     *
     * Usage: ./yii economy/ensure-expansion-pool [minFreeSlots]
     */
    public function actionEnsureExpansionPool(int $minFreeSlots = 4): int
    {
        $countryCodes = Competition::find()
            ->select('country_code')
            ->where(['type' => 'league', 'tier' => Competition::TIER_C])
            ->distinct()
            ->column();

        $seeded = 0;
        foreach ($countryCodes as $cc) {
            $freeSlots = (int) \app\models\Team::find()
                ->innerJoin(
                    \app\models\Standing::tableName() . ' s',
                    's.team_id = ' . \app\models\Team::tableName() . '.id'
                )
                ->innerJoin(
                    Competition::tableName() . ' c',
                    'c.id = s.competition_id'
                )
                ->where([
                    \app\models\Team::tableName() . '.is_cpu'   => 1,
                    \app\models\Team::tableName() . '.is_active' => 1,
                    \app\models\Team::tableName() . '.user_id'  => null,
                    \app\models\Team::tableName() . '.country_code' => $cc,
                    'c.tier' => Competition::TIER_C,
                    'c.type' => 'league',
                ])
                ->count();

            if ($freeSlots < $minFreeSlots) {
                $nextGroup = (int) Competition::find()
                    ->where(['tier' => Competition::TIER_C, 'country_code' => $cc])
                    ->max('group_number') + 1;

                $this->stdout("🌍 [{$cc}] Slot liberi: {$freeSlots} < {$minFreeSlots} — seed nuovo girone C #{$nextGroup}\n");

                $tx = \Yii::$app->db->beginTransaction();
                try {
                    (new \app\components\WorldSeeder())->seedLeague(
                        Competition::TIER_C,
                        $nextGroup,
                        null,
                        16,
                        $cc
                    );
                    $tx->commit();
                    $seeded++;
                    $this->stdout("✅ [{$cc}] Girone C #{$nextGroup} creato.\n");
                } catch (\Throwable $e) {
                    $tx->rollBack();
                    $this->stderr("❌ [{$cc}] Espansione fallita: {$e->getMessage()}\n");
                }
            } else {
                $this->stdout("ℹ️  [{$cc}] Slot liberi ok ({$freeSlots}).\n");
            }
        }

        $this->stdout("✅ Expansion pool: {$seeded} nuovi gironi creati.\n");
        return ExitCode::OK;
    }

    private function safeUrl(string $route, array $params = []): string
    {
        if (Yii::$app instanceof \yii\console\Application) {
            $q = http_build_query($params);
            return $q !== '' ? ($route . '?' . $q) : $route;
        }
        return Yii::$app->urlManager->createUrl(array_merge([$route], $params));
    }

    // ── SIP-0176: CPU AI Manager ──────────────────────────────────────────────

    /**
     * Inserts one orchestrator_event per CPU team to trigger an LLM strategy call.
     * Skips teams that already have a pending event (idempotent).
     * available_at is jittered up to 1 hour to spread LLM load.
     */
    private function scheduleAiStrategyEvents(int $now): int
    {
        $cpuTeams = Team::find()->select('id')->where(['is_cpu' => 1, 'is_active' => 1])->column();
        $scheduled = 0;
        foreach ($cpuTeams as $teamId) {
            $exists = (int) Yii::$app->db->createCommand(
                "SELECT COUNT(*) FROM {{%orchestrator_event}}
                 WHERE event_type='cpu.ai_strategy' AND aggregate_id=:t AND status='pending'",
                [':t' => (int) $teamId]
            )->queryScalar();
            if ($exists > 0) {
                continue;
            }
            Yii::$app->db->createCommand()->insert('{{%orchestrator_event}}', [
                'event_type'   => 'cpu.ai_strategy',
                'aggregate_id' => (int) $teamId,
                'payload_json' => null,
                'status'       => 'pending',
                'available_at' => $now + random_int(0, 3600),
                'attempts'     => 0,
                'created_at'   => $now,
            ])->execute();
            $scheduled++;
        }
        return $scheduled;
    }

    /**
     * SIP-0209 #17: inserts one `cpu.economy_tick` orchestrator event per CPU team
     * so the weekly maintenance cycles run per-team (constant memory, fault
     * isolation) instead of all-at-once inside pay_wages. Deduped on pending.
     */
    private function scheduleCpuEconomyEvents(int $now): int
    {
        $cpuTeams = Team::find()->select('id')->where(['is_cpu' => 1, 'is_active' => 1])->column();
        $scheduled = 0;
        foreach ($cpuTeams as $teamId) {
            $exists = (int) Yii::$app->db->createCommand(
                "SELECT COUNT(*) FROM {{%orchestrator_event}}
                 WHERE event_type='cpu.economy_tick' AND aggregate_id=:t AND status='pending'",
                [':t' => (int) $teamId]
            )->queryScalar();
            if ($exists > 0) {
                continue;
            }
            Yii::$app->db->createCommand()->insert('{{%orchestrator_event}}', [
                'event_type'   => 'cpu.economy_tick',
                'aggregate_id' => (int) $teamId,
                'payload_json' => null,
                'status'       => 'pending',
                'available_at' => $now + random_int(0, 1800),
                'attempts'     => 0,
                'created_at'   => $now,
            ])->execute();
            $scheduled++;
        }
        return $scheduled;
    }

    /**
     * SIP-0209 #17: run the weekly CPU maintenance cycles for ONE team.
     * Called by OrchestratorController::actionCpuEconomyTick() via HTTP, one event
     * per team. Each cycle is idempotent/guarded, so a retry is safe (staff only if
     * role empty, infra only if not building, captain only if absent, youth only if
     * room). Wage payment stays inline in pay_wages (not here).
     *
     * @return array<string,int|bool|string>
     */
    public function actionCpuEconomyTick(int $teamId): array
    {
        $team = Team::findOne(['id' => $teamId, 'is_cpu' => 1, 'is_active' => 1]);
        if ($team === null) {
            return ['ok' => false, 'error' => 'team not found'];
        }

        $season = $this->currentSeasonForGeneration();
        $now    = time();

        $this->cpuTickOnlyTeamId = $teamId;
        try {
            $filled   = $this->maintainCpuRostersFromPool(18);
            $staff    = $this->runCpuStaffHiringCycle();
            $coachReview = (new CpuCoachReviewService())->reviewTeam($team, $season, $now);
            $sponsors = $this->runCpuSponsorMarketCycle($season, $now);
            // SIP-0175: renewal + rescue after sponsor so budgets reflect income.
            $renewed  = $this->runCpuContractRenewalCycle($season, $now);
            $rescued  = $this->runCpuBudgetRescue($now);
            $infra    = $this->runCpuInfrastructureCycle();
            $stadium  = $this->runCpuStadiumCycle();
            $promoted = $this->runCpuYouthPromotionCycle();
            $captains = $this->runCpuCaptainCycle();
        } finally {
            $this->cpuTickOnlyTeamId = null;
        }

        return [
            'ok'            => true,
            'team_id'       => $teamId,
            'roster_filled' => $filled,
            'staff_hired'   => $staff,
            'coach_review'  => (string) ($coachReview['status'] ?? 'skipped'),
            'coach_review_reason' => (string) ($coachReview['reason'] ?? ''),
            'sponsors'      => (int) ($sponsors['accepted'] ?? 0),
            'renewed'       => $renewed,
            'rescued'       => $rescued,
            'infra'         => $infra,
            'stadium'       => $stadium,
            'promoted'      => $promoted,
            'captains'      => $captains,
        ];
    }

    /**
     * Called by OrchestratorController::actionCpuAiStrategy() via HTTP.
     * Builds team context, calls LLM, parses decisions, persists them. Client is injectable so
     * the end-to-end test drives this flow without a real LLM HTTP call.
     */
    public ?\app\components\CpuAiClientInterface $cpuAiClient = null;

    private function cpuAiClient(): \app\components\CpuAiClientInterface
    {
        return $this->cpuAiClient ??= new \app\components\CpuAiClient();
    }

    public function actionCpuAiStrategy(int $teamId): array
    {
        // SIP-0225: disabled → skipped (not failed); deterministic CPU autonomy still runs.
        if (!\app\components\CpuAiClient::isEnabled()) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'ai_manager_disabled'];
        }

        $team = Team::findOne(['id' => $teamId, 'is_cpu' => 1, 'is_active' => 1]);
        if ($team === null) {
            return ['ok' => false, 'error' => 'team not found'];
        }

        $season = $this->currentSeasonForGeneration();
        $now    = time();

        $context   = $this->buildTeamContext($team, $season);
        $rawContent = $this->cpuAiClient()->chat($context);
        if ($rawContent === '') {
            Yii::warning("CpuAiClient returned empty response for team {$teamId}", 'cpu_ai');
            return ['ok' => false, 'error' => 'llm_empty'];
        }

        $decisions = CpuAiDecisionParser::parse($rawContent);
        if (empty($decisions)) {
            Yii::warning(
                "CpuAiDecisionParser found no valid decisions for team {$teamId}: "
                . mb_substr($rawContent, 0, 1000),
                'cpu_ai'
            );
            return ['ok' => false, 'error' => 'parse_empty'];
        }

        // SIP-0300: drop decisions the team facts already prove inapplicable.
        $staffRoles = array_map('strval', array_column($context['staff'], 'role'));
        $modules = FormationAutoHelper::moduleOptions();
        $contractPlayerIds = array_map('intval', Contract::find()
            ->select('player_id')
            ->where(['team_id' => $teamId, 'status' => Contract::STATUS_ACTIVE])
            ->column());
        $kept = [];
        $discarded = 0;
        foreach ($decisions as $d) {
            $reason = \app\components\CpuAiDecisionPrevalidator::discardReason(
                $d,
                $staffRoles,
                $modules,
                $contractPlayerIds
            );
            if ($reason !== null) {
                $discarded++;
                Yii::warning("CPU AI decision discarded [{$d['type']}] team {$teamId}: {$reason}", 'cpu_ai');
                continue;
            }
            $kept[] = $d;
        }

        $inserted = 0;
        $tx = Yii::$app->db->beginTransaction();
        try {
            foreach ($kept as $d) {
                $rec = new CpuAiDecision();
                $rec->team_id       = $teamId;
                $rec->decision_type = $d['type'];
                $rec->payload_json  = json_encode($d['payload'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $rec->rationale     = $d['rationale'];
                $rec->season        = $season;
                $rec->expires_at    = $now + 8 * 86400;
                $rec->executed_at   = null;
                $rec->apply_attempts = 0;
                $rec->apply_error = null;
                $rec->apply_status = CpuAiDecision::STATUS_PENDING;
                $rec->next_apply_at = $now;
                $rec->created_at    = $now;
                if (!$rec->save(false)) {
                    throw new \RuntimeException('CPU AI decision persistence failed');
                }
                $inserted++;
            }
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            throw $e;
        }

        return ['ok' => true, 'inserted' => $inserted, 'discarded' => $discarded];
    }

    /**
     * SIP-0225: re-queue historically failed cpu.ai_strategy events after a deploy that fixes
     * the cause. Idempotent: for each CPU team with a failed event and NO pending/processing
     * one, archive the obsolete failures and create one fresh event. A new event id is required:
     * resetting attempts on the old row would collide with existing orchestrator_run
     * idempotency keys (`event:<id>:<attempt>`).
     *
     * Usage: ./yii economy/reschedule-cpu-ai
     */
    public function actionRescheduleCpuAi(): int
    {
        $db = Yii::$app->db;

        $busyTeams = (new \yii\db\Query())
            ->select('aggregate_id')->distinct()
            ->from('{{%orchestrator_event}}')
            ->where(['event_type' => 'cpu.ai_strategy'])
            ->andWhere(['in', 'status', ['pending', 'processing']])
            ->andWhere(['not', ['aggregate_id' => null]])
            ->column();

        $pick = (new \yii\db\Query())
            ->select(['aggregate_id', 'max_id' => new \yii\db\Expression('MAX(id)')])
            ->from('{{%orchestrator_event}}')
            ->where(['event_type' => 'cpu.ai_strategy', 'status' => 'failed'])
            ->andWhere(['not', ['aggregate_id' => null]]);
        if ($busyTeams !== []) {
            $pick->andWhere(['not in', 'aggregate_id', $busyTeams]);
        }
        $rows = $pick->groupBy('aggregate_id')->all();

        if ($rows === []) {
            $this->stdout("Nessun evento cpu.ai_strategy da ripianificare.\n");
            return \yii\console\ExitCode::OK;
        }

        $now = time();
        $created = 0;
        $tx = $db->beginTransaction();
        try {
            foreach ($rows as $row) {
                $teamId = (int) $row['aggregate_id'];
                $source = (new \yii\db\Query())
                    ->from('{{%orchestrator_event}}')
                    ->where(['id' => (int) $row['max_id'], 'status' => 'failed'])
                    ->one();
                if (!$source) {
                    continue;
                }

                $stillBusy = (new \yii\db\Query())
                    ->from('{{%orchestrator_event}}')
                    ->where(['event_type' => 'cpu.ai_strategy', 'aggregate_id' => $teamId])
                    ->andWhere(['in', 'status', ['pending', 'processing']])
                    ->exists();
                if ($stillBusy) {
                    continue;
                }

                $db->createCommand()->update('{{%orchestrator_event}}', [
                    'status' => 'archived',
                    'processed_at' => $now,
                    'last_error' => 'Archived: superseded by rescheduled CPU AI event',
                ], [
                    'event_type' => 'cpu.ai_strategy',
                    'aggregate_id' => $teamId,
                    'status' => 'failed',
                ])->execute();

                $db->createCommand()->insert('{{%orchestrator_event}}', [
                    'event_type' => 'cpu.ai_strategy',
                    'aggregate_type' => (string) ($source['aggregate_type'] ?? 'team'),
                    'aggregate_id' => $teamId,
                    'payload_json' => $source['payload_json'] ?? null,
                    'status' => 'pending',
                    'attempts' => 0,
                    'available_at' => $now,
                    'created_at' => $now,
                    'processed_at' => null,
                    'last_error' => null,
                ])->execute();
                $created++;
            }
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            throw $e;
        }

        $this->stdout("Ripianificati {$created} eventi cpu.ai_strategy nuovi (uno per team).\n");
        return \yii\console\ExitCode::OK;
    }

    /**
     * Archive obsolete failed strategy events after their root cause has been fixed and
     * runtime smoke-tested. This is intentionally separate from rescheduling: operators can
     * choose whether old LLM requests still carry business value.
     *
     * Usage: ./yii economy/archive-failed-cpu-ai "superseded after SIP-0225 repair"
     */
    public function actionArchiveFailedCpuAi(string $reason = 'superseded after SIP-0225 runtime repair'): int
    {
        $reason = trim($reason);
        if ($reason === '') {
            $this->stderr("Motivazione obbligatoria.\n");
            return ExitCode::USAGE;
        }

        $message = mb_substr('Archived: ' . $reason, 0, 255);
        $count = Yii::$app->db->createCommand()->update('{{%orchestrator_event}}', [
            'status' => 'archived',
            'processed_at' => time(),
            'last_error' => $message,
        ], [
            'event_type' => 'cpu.ai_strategy',
            'status' => 'failed',
        ])->execute();

        $this->stdout("Archiviati {$count} eventi cpu.ai_strategy falliti: {$reason}.\n");
        return ExitCode::OK;
    }

    /** SIP-0225: max application attempts before a failing decision is given up. */
    private const MAX_APPLY_ATTEMPTS = 3;
    private const APPLY_RETRY_SECONDS = 300;
    private const APPLY_CLAIM_TIMEOUT_SECONDS = 600;

    /** Orchestrator/CLI entrypoint for the independent five-minute apply pipeline. */
    public function actionApplyCpuAiDecisions(): int
    {
        $stats = $this->applyPendingCpuAiDecisions();
        $this->stdout(sprintf(
            "CPU AI decisions: attempted %d | applied %d | skipped %d | retry %d | failed %d | expired %d\n",
            $stats['attempted'],
            $stats['applied'],
            $stats['skipped'],
            $stats['retry'],
            $stats['failed'],
            $stats['expired']
        ));
        return ExitCode::OK;
    }

    /**
     * Claim and apply pending decisions. A stale processing claim is recovered after ten
     * minutes. `executed_at` is written only after a real successful application.
     *
     * @return array{attempted:int,applied:int,skipped:int,retry:int,failed:int,expired:int}
     */
    public function applyPendingCpuAiDecisions(?int $now = null, int $limit = 100): array
    {
        $now ??= time();
        $db = Yii::$app->db;
        $stats = ['attempted' => 0, 'applied' => 0, 'skipped' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];

        $db->createCommand()->update('{{%cpu_ai_decision}}', [
            'apply_status' => CpuAiDecision::STATUS_PENDING,
            'apply_error' => 'Recovered stale processing claim',
            'next_apply_at' => $now,
        ], [
            'and',
            ['apply_status' => CpuAiDecision::STATUS_PROCESSING],
            ['<=', 'next_apply_at', $now],
        ])->execute();

        $stats['expired'] = $db->createCommand()->update('{{%cpu_ai_decision}}', [
            'apply_status' => CpuAiDecision::STATUS_EXPIRED,
            'apply_error' => 'Decision expired before successful application',
            'next_apply_at' => null,
        ], [
            'and',
            ['apply_status' => CpuAiDecision::STATUS_PENDING],
            ['<=', 'expires_at', $now],
        ])->execute();

        $ids = CpuAiDecision::find()
            ->select('id')
            ->where(['apply_status' => CpuAiDecision::STATUS_PENDING])
            ->andWhere(['>', 'expires_at', $now])
            ->andWhere(['or', ['next_apply_at' => null], ['<=', 'next_apply_at', $now]])
            ->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(max(1, min(500, $limit)))
            ->column();

        $season = $this->currentSeasonForGeneration();
        foreach ($ids as $id) {
            $claimed = $db->createCommand()->update('{{%cpu_ai_decision}}', [
                'apply_status' => CpuAiDecision::STATUS_PROCESSING,
                'next_apply_at' => $now + self::APPLY_CLAIM_TIMEOUT_SECONDS,
            ], [
                'id' => (int) $id,
                'apply_status' => CpuAiDecision::STATUS_PENDING,
            ])->execute();
            if ($claimed !== 1) {
                continue;
            }

            $decision = CpuAiDecision::findOne((int) $id);
            if ($decision === null) {
                continue;
            }
            $stats['attempted']++;
            $failure = $this->applyOneCpuAiDecision($decision, $season, $now);
            $outcome = $failure instanceof \app\components\CpuAiNoOpException
                ? $this->recordDecisionSkipped($decision, $failure->getMessage())
                : $this->recordDecisionOutcome($decision, $failure?->getMessage(), $now);
            $stats[$outcome]++;
        }

        $this->pruneCpuAiDecisions();
        return $stats;
    }

    /**
     * Apply a single CPU AI decision. Returns null on success, or the failure: a
     * CpuAiNoOpException means nothing to act on (SIP-0300), anything else is an error the
     * caller retries or gives up.
     */
    private function applyOneCpuAiDecision(CpuAiDecision $d, int $season, int $now): ?\Throwable
    {
        $payload = json_decode($d->payload_json, true) ?? [];
        try {
            match ($d->decision_type) {
                CpuAiDecision::TYPE_FORMATION          => $this->applyAiFormation((int) $d->team_id, $payload),
                CpuAiDecision::TYPE_TRAINING           => $this->applyAiTraining((int) $d->team_id, $season, $payload, $now),
                CpuAiDecision::TYPE_TRANSFER_BUY       => $this->applyAiTransferBuy((int) $d->team_id, $season),
                CpuAiDecision::TYPE_TRANSFER_SELL      => $this->applyAiTransferSell((int) $d->team_id, $now),
                CpuAiDecision::TYPE_AUCTION_BID        => $this->applyAiAuctionBid((int) $d->team_id, $payload),
                CpuAiDecision::TYPE_STAFF_FIRE         => $this->applyAiStaffFire((int) $d->team_id, $payload, $now),
                CpuAiDecision::TYPE_STAFF_HIRE_ROLE    => $this->applyAiStaffHireRole((int) $d->team_id, $payload),
                CpuAiDecision::TYPE_SPONSOR_BID        => $this->applyAiSponsorBid((int) $d->team_id, $payload, $season, $now),
                CpuAiDecision::TYPE_CAPTAIN_SET        => $this->applyAiCaptain((int) $d->team_id, $payload),
                CpuAiDecision::TYPE_CONTRACT_RENEW     => $this->applyAiContractRenew((int) $d->team_id, $payload, $season),
                CpuAiDecision::TYPE_CONTRACT_TERMINATE => $this->applyAiContractTerminate((int) $d->team_id, $payload),
                default                                 => throw new \DomainException('Unknown CPU AI decision type'),
            };
        } catch (\app\components\CpuAiNoOpException $e) {
            Yii::info("applyCpuAiDecisions [{$d->decision_type}] team {$d->team_id} skipped: " . $e->getMessage(), 'cpu_ai');
            return $e;
        } catch (\Throwable $e) {
            Yii::warning("applyCpuAiDecisions [{$d->decision_type}] team {$d->team_id}: " . $e->getMessage(), 'cpu_ai');
            return $e;
        }

        return null;
    }

    /**
     * SIP-0300: a valid decision with nothing to act on is closed as skipped at the first
     * attempt, keeping the reason; retrying would not change the outcome.
     */
    public function recordDecisionSkipped(CpuAiDecision $d, string $reason): string
    {
        $d->apply_attempts = (int) $d->apply_attempts + 1;
        $d->apply_error = mb_substr($reason, 0, 255);
        $d->executed_at = null;
        $d->apply_status = CpuAiDecision::STATUS_SKIPPED;
        $d->next_apply_at = null;
        $d->save(false, ['apply_attempts', 'apply_error', 'executed_at', 'apply_status', 'next_apply_at']);
        return 'skipped';
    }

    /**
     * SIP-0225: record the outcome of applying a decision.
     * - success: mark executed_at, clear apply_error.
     * - failure below the attempt cap: stay pending (executed_at stays null), record error.
     * - failure at the cap: mark failed and keep executed_at null.
     */
    public function recordDecisionOutcome(
        CpuAiDecision $d,
        ?string $error,
        int $now,
        int $maxAttempts = self::MAX_APPLY_ATTEMPTS
    ): string {
        if ($error === null) {
            $d->executed_at = $now;
            $d->apply_error = null;
            $d->apply_status = CpuAiDecision::STATUS_APPLIED;
            $d->next_apply_at = null;
            $d->save(false, ['executed_at', 'apply_error', 'apply_status', 'next_apply_at']);
            return 'applied';
        }

        $d->apply_attempts = (int) $d->apply_attempts + 1;
        $d->apply_error = mb_substr($error, 0, 255);
        if ($d->apply_attempts >= $maxAttempts) {
            $d->executed_at = null;
            $d->apply_status = CpuAiDecision::STATUS_FAILED;
            $d->next_apply_at = null;
            $d->save(false, ['apply_attempts', 'apply_error', 'executed_at', 'apply_status', 'next_apply_at']);
            return 'failed';
        }

        $d->executed_at = null;
        $d->apply_status = CpuAiDecision::STATUS_PENDING;
        $d->next_apply_at = $now + self::APPLY_RETRY_SECONDS;
        $d->save(false, ['apply_attempts', 'apply_error', 'executed_at', 'apply_status', 'next_apply_at']);
        return 'retry';
    }

    private function pruneCpuAiDecisions(): void
    {
        $teamIds = Team::find()->select('id')->where(['is_cpu' => 1, 'is_active' => 1])->column();
        foreach ($teamIds as $teamId) {
            $keepIds = CpuAiDecision::find()
                ->select('id')
                ->where(['team_id' => (int) $teamId])
                ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
                ->limit(10)
                ->column();
            if ($keepIds !== []) {
                Yii::$app->db->createCommand()->delete('{{%cpu_ai_decision}}', [
                    'and',
                    ['team_id' => (int) $teamId],
                    ['not in', 'id', $keepIds],
                    ['in', 'apply_status', [
                        CpuAiDecision::STATUS_APPLIED,
                        CpuAiDecision::STATUS_FAILED,
                        CpuAiDecision::STATUS_EXPIRED,
                        CpuAiDecision::STATUS_SKIPPED,
                    ]],
                ])->execute();
            }
        }
    }

    /**
     * Builds a compact JSON-serializable context for a CPU team (~600 tokens).
     */
    private function buildTeamContext(Team $team, int $season): array
    {
        $wageBill  = $team->totalWageBill();
        $monthly   = SeasonHelper::periodicWage($wageBill);

        // The standing table has no 'position' column — derive it by ranking within
        // the competition (points, then goal difference). SIP-0209 #3 bugfix: this
        // query previously selected a non-existent 'position' column and made every
        // cpu.ai_strategy event fail with HTTP 500.
        $standing = Yii::$app->db->createCommand(
            'SELECT competition_id, points, played, goals_for, goals_against
             FROM {{%standing}} WHERE team_id=:t ORDER BY id DESC LIMIT 1',
            [':t' => (int) $team->id]
        )->queryOne() ?: [];
        if ($standing) {
            $compId = (int) ($standing['competition_id'] ?? 0);
            $pts    = (int) ($standing['points'] ?? 0);
            $gd     = (int) ($standing['goals_for'] ?? 0) - (int) ($standing['goals_against'] ?? 0);
            $standing['position'] = 1 + (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%standing}} WHERE competition_id=:c
                   AND (points > :p OR (points = :p AND (goals_for - goals_against) > :gd))',
                [':c' => $compId, ':p' => $pts, ':gd' => $gd]
            )->queryScalar();
        }

        $players = Player::find()
            ->with('activeContract')
            ->where(['team_id' => (int) $team->id])
            ->orderBy(['general_skill' => SORT_DESC])
            ->limit(16)
            ->all();

        $rosterData = [];
        foreach ($players as $p) {
            $contractEnd = $p->activeContract?->season_end ?? 0;
            $rosterData[] = [
                'id'            => (int) $p->id,
                'pos'           => (string) ($p->position ?? 'MF'),
                'age'           => (int) $p->age,
                'ovr'           => (int) $p->general_skill,
                'form'          => (int) $p->form,
                'contract_ends' => $contractEnd,
                'salary'        => (int) ($p->activeContract?->salary ?? 0),
            ];
        }

        $staffData = [];
        $staffRows = Staff::find()->where(['team_id' => (int) $team->id])->all();
        foreach ($staffRows as $s) {
            $staffData[] = [
                'role'          => $s->role,
                'efficiency'    => (int) $s->efficiency,
                'contract_ends' => (int) $s->contract_ends,
                'salary'        => (int) $s->salary,
            ];
        }

        // Detect weaknesses
        $weaknesses = [];
        $positions  = array_column($rosterData, 'pos');
        foreach (['GK', 'DF', 'MF', 'FW'] as $pos) {
            if (!in_array($pos, $positions, true)) {
                $weaknesses[] = "missing_role:{$pos}";
            }
        }
        $expiring = array_filter($rosterData, fn($p) => $p['contract_ends'] <= $season + 1);
        if (count($expiring) >= 3) {
            $weaknesses[] = 'contracts_expiring_next_season:' . count($expiring);
        }
        $forms = array_column($rosterData, 'form');
        $avgForm = count($forms) > 0 ? (int) (array_sum($forms) / count($forms)) : 50;
        if ($avgForm < 45) {
            $weaknesses[] = "low_form_avg:{$avgForm}";
        }
        $roles = array_column($staffData, 'role');
        if (!in_array('head_coach', $roles, true)) {
            $weaknesses[] = 'no_head_coach';
        }

        // Market snapshot (listed players + pool top-5 by position gap)
        $listed = Yii::$app->db->createCommand(
            'SELECT p.id, p.general_skill AS ovr, tf.asking_fee
             FROM {{%transfer}} tf
             JOIN {{%player}} p ON p.id=tf.player_id
             WHERE tf.status=\'listed\' AND tf.from_team_id != :t
             ORDER BY p.general_skill DESC LIMIT 5',
            [':t' => (int) $team->id]
        )->queryAll();

        return [
            'team' => [
                'id'           => (int) $team->id,
                'budget'       => (int) $team->budget,
                'monthly_wage' => $monthly,
                'season'       => $season,
            ],
            'standing'   => $standing ?: (object) [],
            'roster'     => $rosterData,
            'staff'      => $staffData,
            'wage_bill'  => ['season' => $wageBill, 'monthly' => $monthly],
            'weaknesses' => $weaknesses,
            'market'     => ['listed_players' => $listed],
        ];
    }

    // ── SIP-0176 apply helpers ────────────────────────────────────────────────

    private function applyAiTransferBuy(int $teamId, int $season): void
    {
        $team = Team::findOne(['id' => $teamId, 'is_cpu' => 1, 'is_active' => 1]);
        if ($team === null) {
            throw new \DomainException('CPU team not found');
        }
        if (!$this->cpuTryBuyListedPlayer($team, $season)) {
            throw new \app\components\CpuAiNoOpException('No valid transfer offer could be placed');
        }
    }

    private function applyAiTransferSell(int $teamId, int $now): void
    {
        $team = Team::findOne(['id' => $teamId, 'is_cpu' => 1, 'is_active' => 1]);
        if ($team === null) {
            throw new \DomainException('CPU team not found');
        }
        if ($this->cpuListSurplusPlayer($team, $now) < 1) {
            throw new \app\components\CpuAiNoOpException('No surplus player could be listed');
        }
    }

    /** SIP-0176/0225 payload key aliases; shared with the SIP-0300 pre-validation. */
    private static function resolveAiFormationModule(array $payload): string
    {
        return \app\components\CpuAiDecisionPrevalidator::formationModule($payload);
    }

    /** SIP-0176/0225 payload key aliases; shared with the SIP-0300 pre-validation. */
    private static function resolveAiPlayerId(array $payload): int
    {
        return \app\components\CpuAiDecisionPrevalidator::playerId($payload);
    }

    private function applyAiFormation(int $teamId, array $payload): void
    {
        $module = self::resolveAiFormationModule($payload);
        if (!in_array($module, FormationAutoHelper::moduleOptions(), true)) {
            throw new \DomainException('Invalid or missing formation module');
        }
        $team = Team::findOne(['id' => $teamId, 'is_cpu' => 1, 'is_active' => 1]);
        $formation = Formation::activeForTeam($teamId);
        if ($team === null) {
            throw new \DomainException('CPU team not found');
        }
        if ($formation === null) {
            throw new \DomainException('Active senior formation not found');
        }

        $helper = new FormationAutoHelper();
        $result = $helper->autoAssign(
            $formation,
            $team,
            $module,
            FormationAutoHelper::normalizeTactic((string) $formation->tactic),
            $helper->normalizeMarking((string) $formation->marking),
            (int) $formation->offside_trap,
            (string) ($formation->trained_tactic ?? '')
        );
        if ((int) ($result['assigned'] ?? 0) < 11) {
            throw new \RuntimeException('Formation could not assign eleven eligible players');
        }
    }

    private function applyAiTraining(int $teamId, int $season, array $payload, int $now): void
    {
        $allowed = [
            'alloc_po', 'alloc_df', 'alloc_cn', 'alloc_pa', 'alloc_rg',
            'alloc_cr', 'alloc_tc', 'alloc_tr', 'alloc_forma', 'alloc_cond',
            'alloc_calci_piazzati',
        ];
        $row = ['team_id' => $teamId, 'season' => $season, 'updated_at' => $now];
        foreach ($allowed as $field) {
            if (isset($payload[$field])) {
                $row[$field] = max(0, min(100, (int) $payload[$field]));
            }
        }
        if (count($row) <= 3) {
            throw new \DomainException('Training decision has no recognized allocations');
        }
        Yii::$app->db->createCommand()->upsert('{{%training_skill}}', $row, array_diff_key($row, [
            'team_id' => true, 'season' => true,
        ]))->execute();
    }

    private function applyAiAuctionBid(int $teamId, array $payload): void
    {
        $poolId = (int) ($payload['player_pool_id'] ?? $payload['ref_id'] ?? 0);
        $amount = (int) ($payload['bid_amount'] ?? 0);
        if ($poolId <= 0 || $amount <= 0) {
            throw new \DomainException('Invalid auction bid payload');
        }
        $team = Team::findOne($teamId);
        if ($team === null || (int) $team->budget < $amount) {
            throw new \DomainException('Auction bid exceeds current team budget');
        }
        AuctionService::placeOrUpdateBid($teamId, MarketBid::TYPE_PLAYER_POOL, $poolId, $amount);
    }

    private function applyAiStaffFire(int $teamId, array $payload, int $now): void
    {
        $role = (string) ($payload['role'] ?? '');
        // Head-coach replacement is deterministic and auction-backed.
        if ($role === '' || $role === Staff::ROLE_HEAD_COACH) {
            throw new \DomainException('Invalid staff role for dismissal');
        }
        $staff = Staff::find()->where(['team_id' => $teamId, 'role' => $role])->one();
        if ($staff === null) {
            throw new \DomainException('Staff member for requested role not found');
        }
        $team = Team::findOne($teamId);
        if ($team === null) {
            throw new \DomainException('CPU team not found');
        }
        $season = $this->currentSeasonForGeneration();
        $terminationFee = $staff->currentTerminationFee($season);
        if ((int) $team->budget < $terminationFee) {
            throw new \DomainException('Insufficient budget for staff termination');
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            $history = new StaffHistory();
            $history->team_id = $teamId;
            $history->name = (string) $staff->name;
            $history->role = (string) $staff->role;
            $history->ability = (int) $staff->ability;
            $history->experience = (int) $staff->experience;
            $history->motivation = (int) $staff->motivation;
            $history->salary = (int) $staff->salary;
            $history->efficiency = (int) $staff->efficiency;
            $history->joined_season = (int) $staff->contract_start;
            $history->left_season = $season;
            $history->left_reason = 'cpu_ai_fire';
            $history->created_at = $now;
            $history->save(false);

            if ($terminationFee > 0) {
                $team->budget -= $terminationFee;
                $team->save(false, ['budget', 'updated_at']);
                TeamTransaction::log(
                    $teamId,
                    TeamTransaction::CAT_STAFF_TERMINATION,
                    -$terminationFee,
                    sprintf('Esonero CPU AI %s', $staff->name),
                    TeamTransaction::WALLET_BUDGET,
                    $now
                );
            }
            $staff->delete();
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            throw $e;
        }
    }

    private function applyAiStaffHireRole(int $teamId, array $payload): void
    {
        $role = is_string($payload['role'] ?? null) ? trim($payload['role']) : '';
        if (!in_array($role, \app\components\CpuAiDecisionPrevalidator::HIRABLE_ROLES, true)) {
            throw new \DomainException('Invalid or missing staff role');
        }
        if (Staff::find()->where(['team_id' => $teamId, 'role' => $role])->exists()) {
            throw new \app\components\CpuAiNoOpException('Requested staff role already covered');
        }

        $previousScope = $this->cpuTickOnlyTeamId;
        $this->cpuTickOnlyTeamId = $teamId;
        try {
            $hired = $this->runCpuStaffHiringCycle([$role]);
        } finally {
            $this->cpuTickOnlyTeamId = $previousScope;
        }
        if ($hired < 1) {
            throw new \app\components\CpuAiNoOpException('Requested staff role could not be hired');
        }
    }

    private function applyAiSponsorBid(int $teamId, array $payload, int $season, int $now): void
    {
        $sponsorId = (int) ($payload['sponsor_id'] ?? 0);
        $amount    = (int) ($payload['bid_amount'] ?? 0);
        if ($sponsorId <= 0 || $amount <= 0) {
            throw new \DomainException('Invalid sponsor bid payload');
        }
        $team = Team::findOne($teamId);
        if ($team === null || (int) $team->budget < $amount) {
            throw new \DomainException('Sponsor bid exceeds current team budget');
        }
        AuctionService::placeOrUpdateBid($teamId, MarketBid::TYPE_SPONSOR, $sponsorId, $amount);
    }

    private function applyAiCaptain(int $teamId, array $payload): void
    {
        $playerId = (int) ($payload['player_id'] ?? 0);
        if ($playerId <= 0) {
            throw new \DomainException('Invalid captain player id');
        }
        $formation = Formation::find()
            ->where(['team_id' => $teamId, 'is_youth' => 0])
            ->orderBy(['id' => SORT_DESC])
            ->one();
        if ($formation === null) {
            throw new \DomainException('Active senior formation not found');
        }
        $exists = Player::find()->where(['id' => $playerId, 'team_id' => $teamId])->exists();
        if (!$exists) {
            throw new \DomainException('Captain does not belong to CPU team');
        }
        $formation->captain_player_id = $playerId;
        $formation->save(false, ['captain_player_id']);
    }

    private function applyAiContractRenew(int $teamId, array $payload, int $season): void
    {
        $playerId = self::resolveAiPlayerId($payload);
        if ($playerId <= 0) {
            throw new \DomainException('Invalid contract player id');
        }
        $contract = Contract::find()
            ->where(['team_id' => $teamId, 'player_id' => $playerId, 'status' => Contract::STATUS_ACTIVE])
            ->one();
        if ($contract === null) {
            throw new \DomainException('Active contract does not belong to CPU team');
        }
        $player = $contract->player;
        if (!$player || (int) $player->age >= 35) {
            throw new \DomainException('Player is not eligible for renewal');
        }
        $newSalary = max(10000, (int) round((int) $player->general_skill * 500 * 0.85, -2));
        $team = Team::findOne($teamId);
        if ($team === null || (int) $team->budget < SeasonHelper::periodicWage($newSalary)) {
            throw new \DomainException('Insufficient budget for contract renewal');
        }
        $contract->status = Contract::STATUS_EXPIRED;
        $contract->save(false, ['status']);

        $new = new Contract();
        $new->player_id       = $playerId;
        $new->team_id         = $teamId;
        $new->salary          = $newSalary;
        $new->season_start    = $season;
        $new->season_end      = $season + 2;
        $new->status          = Contract::STATUS_ACTIVE;
        $new->release_clause  = null;
        $new->termination_fee = Contract::calcTerminationFee($newSalary, 2, 0.40);
        $new->save(false);
    }

    private function applyAiContractTerminate(int $teamId, array $payload): void
    {
        $playerId = self::resolveAiPlayerId($payload);
        if ($playerId <= 0) {
            throw new \DomainException('Invalid contract player id');
        }
        $contract = Contract::find()
            ->where([
                'player_id' => $playerId,
                'team_id' => $teamId,
                'status' => Contract::STATUS_ACTIVE,
            ])
            ->one();
        if ($contract === null) {
            throw new \DomainException('Active contract does not belong to CPU team');
        }
        $contract->status = Contract::STATUS_TERMINATED;
        $contract->save(false, ['status']);

        $player = Player::findOne($playerId);
        if ($player) {
            $player->team_id = null;
            $player->number = null;
            $player->save(false, ['team_id', 'number']);
        }
    }
}
