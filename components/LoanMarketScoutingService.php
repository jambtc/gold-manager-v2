<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;
use app\models\Team;
use app\models\Transfer;
use yii\db\Expression;
use Yii;

/**
 * SIP-0172 #8: keeps the loan market populated by surfacing CPU squad
 * surplus as loan listings, and provides tier-aware accept/reject
 * thresholds for incoming loan offers on those listings.
 */
final class LoanMarketScoutingService
{
    private const POSITION_MIN_KEEP = ['GK' => 2, 'DF' => 5, 'MF' => 5, 'WG' => 1, 'FW' => 3];

    /**
     * Minimum number of players a squad must retain at a position before
     * any of them can be loaned out.
     */
    public static function minKeepForPosition(string $position): int
    {
        return self::POSITION_MIN_KEEP[strtoupper($position)] ?? 1;
    }

    /**
     * Pick the best loan-out candidate from a squad: a backup beyond the
     * minimum depth needed at their position, preferring the
     * lowest-skill/youngest squad-filler (the player who benefits most
     * from playing time elsewhere and is least missed at home).
     *
     * @param array<int, array{id:int, position:string, general_skill:int, age:int}> $players
     * @param array<int, bool> $listedIds player ids already on the market, keyed by id
     * @return array{id:int, position:string, general_skill:int, age:int}|null
     */
    public static function selectLoanCandidate(array $players, array $listedIds): ?array
    {
        $counts = [];
        foreach ($players as $p) {
            $pos = strtoupper($p['position']);
            $counts[$pos] = ($counts[$pos] ?? 0) + 1;
        }

        $candidates = [];
        foreach ($players as $p) {
            if (!empty($listedIds[$p['id']])) {
                continue;
            }
            $pos = strtoupper($p['position']);
            if (($counts[$pos] ?? 0) <= self::minKeepForPosition($pos)) {
                continue;
            }
            $candidates[] = $p;
        }
        if (empty($candidates)) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['general_skill'] !== $b['general_skill']) {
                return $a['general_skill'] <=> $b['general_skill'];
            }
            return $a['age'] <=> $b['age'];
        });

        return $candidates[0];
    }

    /**
     * SIP-0172 #8 "Loan Candidate Rules": when a club from a lower division
     * (higher tier number) asks a higher-division CPU club for a loan, the
     * lending club holds out for better terms and refuses more readily.
     * Tiers follow Competition::TIER_* (1=Serie A ... 3=Serie C); a larger
     * gap means a bigger division mismatch.
     *
     * @return array{accept:int, reject:int}
     */
    public static function loanThresholds(int $market, int $asking, int $lendingTier, int $borrowingTier): array
    {
        // Bug fix 2026-12-12: this used to reuse the SALE formula
        // (max(85% of asking, 80% of market)). generateCandidates() sets
        // a loan's asking_fee to only 5-30% of market value by design, so
        // the market*0.80 floor always dominated in practice: any loan
        // offer effectively had to reach 80% of the player's full transfer
        // value to be accepted, regardless of what was actually asked.
        // Real-world symptom: loan offers were rejected even at several
        // times the asking fee. Thresholds now scale off the asking fee
        // itself, which the lending club already set appropriately.
        $accept = (int) round($asking * 1.10);
        $reject = (int) round($asking * 0.60);

        $tierGap = $borrowingTier - $lendingTier;
        if ($tierGap > 0) {
            $accept = (int) round($accept * (1 + 0.15 * $tierGap));
            $reject = (int) round($reject * (1 + 0.10 * $tierGap));
        }

        return ['accept' => $accept, 'reject' => $reject];
    }

    /**
     * Generate up to $limit new loan listings from CPU squads' depth-chart
     * surplus, across all CPU teams/series. Returns the number created.
     *
     * Silent and side-effect-bounded: any failure on a single team is
     * skipped so one bad row never blocks the rest of the scan.
     */
    public static function generateCandidates(int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $now = time();
        $created = 0;

        $listedIds = array_fill_keys(
            array_map('intval', Transfer::find()
                ->select('player_id')
                ->where(['status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
                ->column()),
            true
        );

        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new PlayerValuator();

        $minDays     = (int) (getenv('GM_LOAN_MIN_DAYS') ?: 7);
        $maxDays     = min((int) (getenv('GM_LOAN_MAX_DAYS') ?: 365), 180);
        $listingDays = Transfer::listingDays();

        $cpuTeams = Team::find()
            ->where(['is_cpu' => 1, 'is_active' => 1])
            ->orderBy(new Expression('RAND()'))
            ->all();

        foreach ($cpuTeams as $team) {
            if ($created >= $limit) {
                break;
            }

            try {
                $squad = Player::find()->where(['team_id' => (int) $team->id])->all();
                if (count($squad) <= 18) {
                    continue;
                }

                $rows = array_map(static fn (Player $p): array => [
                    'id' => (int) $p->id,
                    'position' => (string) ($p->position ?? ''),
                    'general_skill' => (int) ($p->general_skill ?? 0),
                    'age' => (int) ($p->age ?? 0),
                ], $squad);

                $picked = self::selectLoanCandidate($rows, $listedIds);
                if ($picked === null) {
                    continue;
                }

                $player = Player::findOne($picked['id']);
                if (!$player) {
                    continue;
                }

                $market   = max(10000, (int) $valuator->marketValue($player));
                $asking   = max(1000, (int) round($market * (mt_rand(5, 30) / 100), -2));
                $loanDays = mt_rand($minDays, max($minDays, $maxDays));

                $transfer = new Transfer();
                $transfer->player_id = (int) $player->id;
                $transfer->from_team_id = (int) $team->id;
                $transfer->fee = $asking;
                $transfer->asking_fee = $asking;
                $transfer->proposed_salary = max(1000, (int) round($valuator->suggestedSalary($player) * 0.5));
                $transfer->status = Transfer::STATUS_LISTED;
                $transfer->transfer_type = Transfer::TYPE_LOAN;
                $transfer->loan_return_season = null;
                $transfer->loan_ends_at = $now + $loanDays * 86400;
                $transfer->listed_at = $now;
                $transfer->expires_at = $now + $listingDays * 86400;
                $transfer->save(false);

                RivalBidService::onPlayerListed($transfer);

                $listedIds[(int) $player->id] = true;
                $created++;
            } catch (\Throwable) {
                continue;
            }
        }

        return $created;
    }
}
