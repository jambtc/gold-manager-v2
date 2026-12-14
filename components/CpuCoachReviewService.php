<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CpuCoachReview;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MarketBid;
use app\models\Staff;
use app\models\StaffMarket;
use app\models\Standing;
use app\models\Team;
use Yii;

final class CpuCoachReviewService
{
    public const MIN_MATCHES = 6;
    public const RECENT_MATCHES = 5;
    public const MAX_RECENT_POINTS = 4;
    public const MIN_POSITION_GAP = 3;
    public const MIN_TENURE_DAYS = 30;
    public const MIN_EFFICIENCY_GAIN = 10;
    public const MAX_BUDGET_SHARE = 0.30;
    public const WAGE_RESERVE_PERIODS = 2;

    /**
     * @return array<string,int|bool|string>
     */
    public function reviewTeam(Team $team, ?int $season = null, ?int $now = null): array
    {
        $season ??= SeasonHelper::currentSeason();
        $now ??= time();
        if ((int) $team->is_cpu !== 1) {
            return self::result('skipped', 'not_cpu');
        }

        $this->syncOpenReviews((int) $team->id, $now);
        if (CpuCoachReview::find()->where([
            'team_id' => (int) $team->id,
            'season' => $season,
            'status' => CpuCoachReview::STATUS_COMPLETED,
        ])->exists()) {
            return self::result('skipped', 'changed_this_season');
        }
        if (CpuCoachReview::find()->where([
            'team_id' => (int) $team->id,
            'status' => CpuCoachReview::STATUS_PENDING,
        ])->exists()) {
            return self::result('pending', 'auction_in_progress');
        }

        $coach = Staff::find()
            ->where(['team_id' => (int) $team->id, 'role' => Staff::ROLE_HEAD_COACH])
            ->orderBy(['efficiency' => SORT_DESC, 'id' => SORT_ASC])
            ->one();
        if (!$coach) {
            return self::result('skipped', 'no_head_coach');
        }

        $coachTier = Staff::efficiencyTier((int) $coach->efficiency);
        if ($coachTier >= 4) {
            return self::result('skipped', 'elite_coach');
        }
        if ((int) ($coach->created_at ?? 0) > $now - (self::MIN_TENURE_DAYS * 86400)) {
            return self::result('skipped', 'coach_tenure');
        }

        $standing = $this->findLeagueStanding((int) $team->id, $season);
        if (!$standing) {
            return self::result('skipped', 'no_league_standing');
        }

        $competitionId = (int) $standing->competition_id;
        $rows = Standing::find()
            ->where(['competition_id' => $competitionId])
            ->all();
        $actualPosition = self::positionInStandings($rows, (int) $team->id);
        $expectedPosition = $this->expectedPosition($rows, (int) $team->id);
        $recent = $this->recentLeagueForm((int) $team->id, $competitionId);
        $decision = self::performanceDecision(
            $actualPosition,
            count($rows),
            (int) $standing->played,
            (int) $recent['points'],
            (int) $recent['matches'],
            $expectedPosition
        );
        if (!$decision['eligible']) {
            return self::result('skipped', (string) $decision['reason'], [
                'actual_position' => $actualPosition,
                'expected_position' => $expectedPosition,
                'recent_points' => (int) $recent['points'],
            ]);
        }

        $terminationFee = $coach->currentTerminationFee($season);
        $maxBid = self::maxAffordableBid($team, $terminationFee);
        if ($maxBid <= 0) {
            return self::result('skipped', 'insufficient_budget');
        }

        $candidate = $this->findCandidate(
            (int) $team->id,
            (int) $coach->efficiency,
            $maxBid,
            $now
        );
        if (!$candidate) {
            $candidate = $this->createCandidate(
                (int) $team->id,
                (int) $coach->efficiency,
                $maxBid,
                $now
            );
        }
        if (!$candidate) {
            return self::result('skipped', 'no_affordable_upgrade');
        }

        $candidateEfficiency = (int) round($candidate->getEfficiencyPreview());
        $bidAmount = self::candidateBidAmount((int) $candidate->salary);
        $projectedWageBill = max(
            0,
            (int) $team->totalWageBill() - (int) $coach->salary + $bidAmount
        );
        $finalMaxBid = self::maxAffordableAmount(
            (int) $team->budget,
            $terminationFee,
            $projectedWageBill
        );
        if ($bidAmount > $finalMaxBid) {
            return self::result('skipped', 'candidate_over_budget');
        }

        $bid = AuctionService::placeOrUpdateBid(
            (int) $team->id,
            MarketBid::TYPE_STAFF,
            (int) $candidate->id,
            $bidAmount,
            (int) $candidate->expires_at
        );

        $review = new CpuCoachReview();
        $review->team_id = (int) $team->id;
        $review->season = $season;
        $review->coach_id = (int) $coach->id;
        $review->candidate_id = (int) $candidate->id;
        $review->bid_id = (int) $bid->id;
        $review->actual_position = $actualPosition;
        $review->expected_position = $expectedPosition;
        $review->recent_points = (int) $recent['points'];
        $review->coach_efficiency = (int) $coach->efficiency;
        $review->candidate_efficiency = $candidateEfficiency;
        $review->status = CpuCoachReview::STATUS_PENDING;
        $review->reason = sprintf(
            'position=%d expected=%d recent_points=%d/%d',
            $actualPosition,
            $expectedPosition,
            (int) $recent['points'],
            (int) $recent['matches']
        );
        $review->created_at = $now;
        $review->resolved_at = null;
        $review->save(false);

        return self::result('bid_placed', 'underperformance', [
            'review_id' => (int) $review->id,
            'bid_id' => (int) $bid->id,
            'actual_position' => $actualPosition,
            'expected_position' => $expectedPosition,
            'recent_points' => (int) $recent['points'],
            'coach_efficiency' => (int) $coach->efficiency,
            'candidate_efficiency' => $candidateEfficiency,
            'bid_amount' => $bidAmount,
        ]);
    }

    /**
     * Pure eligibility rule, suitable for tests and diagnostics.
     *
     * @return array{eligible:bool,reason:string}
     */
    public static function performanceDecision(
        int $actualPosition,
        int $totalTeams,
        int $played,
        int $recentPoints,
        int $recentMatches,
        int $expectedPosition
    ): array {
        if ($played < self::MIN_MATCHES) {
            return ['eligible' => false, 'reason' => 'not_enough_matches'];
        }
        if ($recentMatches < self::RECENT_MATCHES) {
            return ['eligible' => false, 'reason' => 'not_enough_recent_matches'];
        }
        $bottomStart = max(1, (int) floor(max(1, $totalTeams) * 0.75) + 1);
        if ($actualPosition < $bottomStart) {
            return ['eligible' => false, 'reason' => 'not_bottom_quarter'];
        }
        if ($recentPoints > self::MAX_RECENT_POINTS) {
            return ['eligible' => false, 'reason' => 'recent_form_acceptable'];
        }
        if (($actualPosition - $expectedPosition) < self::MIN_POSITION_GAP) {
            return ['eligible' => false, 'reason' => 'performance_matches_squad'];
        }
        return ['eligible' => true, 'reason' => 'underperformance'];
    }

    public static function candidateQualifies(int $currentEfficiency, int $candidateEfficiency): bool
    {
        return $candidateEfficiency >= $currentEfficiency + self::MIN_EFFICIENCY_GAIN
            || Staff::efficiencyTier($candidateEfficiency) > Staff::efficiencyTier($currentEfficiency);
    }

    public static function requiredCandidateEfficiency(int $currentEfficiency): int
    {
        $nextTier = match (Staff::efficiencyTier($currentEfficiency)) {
            0 => 1,
            1 => 35,
            2 => 60,
            3 => 80,
            default => 101,
        };
        return min(100, min($currentEfficiency + self::MIN_EFFICIENCY_GAIN, $nextTier));
    }

    public static function maxAffordableBid(Team $team, int $terminationFee): int
    {
        return self::maxAffordableAmount(
            (int) $team->budget,
            $terminationFee,
            (int) $team->totalWageBill()
        );
    }

    public static function maxAffordableAmount(
        int $budget,
        int $terminationFee,
        int $seasonWageBill
    ): int {
        $budget = max(0, $budget);
        $wageReserve = self::WAGE_RESERVE_PERIODS
            * SeasonHelper::periodicWage(max(0, $seasonWageBill));
        $cashAfterCommitments = max(0, $budget - max(0, $terminationFee) - $wageReserve);
        $policyCap = (int) floor($budget * self::MAX_BUDGET_SHARE);
        return max(0, min($cashAfterCommitments, $policyCap));
    }

    public static function candidateBidAmount(int $salary): int
    {
        return max(1000, (int) round(max(1, $salary) * 1.10, -2));
    }

    public static function syncBidResult(MarketBid $bid, int $now): void
    {
        if (MarketBid::normalizeMarketType((string) $bid->market_type) !== MarketBid::TYPE_STAFF) {
            return;
        }
        $status = (string) $bid->status === MarketBid::STATUS_WON
            ? CpuCoachReview::STATUS_COMPLETED
            : CpuCoachReview::STATUS_FAILED;
        CpuCoachReview::updateAll(
            ['status' => $status, 'resolved_at' => $now],
            ['bid_id' => (int) $bid->id, 'status' => CpuCoachReview::STATUS_PENDING]
        );
    }

    private function syncOpenReviews(int $teamId, int $now): void
    {
        $reviews = CpuCoachReview::find()->where([
            'team_id' => $teamId,
            'status' => CpuCoachReview::STATUS_PENDING,
        ])->all();
        foreach ($reviews as $review) {
            $bid = $review->bid_id ? MarketBid::findOne((int) $review->bid_id) : null;
            if (!$bid || (string) $bid->status === MarketBid::STATUS_PENDING) {
                continue;
            }
            self::syncBidResult($bid, $now);
        }
    }

    private function findLeagueStanding(int $teamId, int $season): ?Standing
    {
        return Standing::find()
            ->alias('s')
            ->innerJoin(['c' => Competition::tableName()], 'c.id = s.competition_id')
            ->where([
                's.team_id' => $teamId,
                'c.type' => 'league',
                'c.season' => $season,
            ])
            ->orderBy(['s.played' => SORT_DESC, 's.id' => SORT_DESC])
            ->one();
    }

    /**
     * @param Standing[] $rows
     */
    private static function positionInStandings(array $rows, int $teamId): int
    {
        usort($rows, static function (Standing $a, Standing $b): int {
            return ((int) $b->points <=> (int) $a->points)
                ?: (((int) $b->goals_for - (int) $b->goals_against) <=> ((int) $a->goals_for - (int) $a->goals_against))
                ?: ((int) $b->goals_for <=> (int) $a->goals_for)
                ?: ((int) $a->team_id <=> (int) $b->team_id);
        });
        foreach ($rows as $index => $row) {
            if ((int) $row->team_id === $teamId) {
                return $index + 1;
            }
        }
        return count($rows);
    }

    /**
     * @param Standing[] $rows
     */
    private function expectedPosition(array $rows, int $teamId): int
    {
        $strengths = [];
        foreach ($rows as $row) {
            $id = (int) $row->team_id;
            $strengths[] = ['team_id' => $id, 'strength' => $this->baseTeamStrength($id)];
        }
        usort($strengths, static fn(array $a, array $b): int =>
            ($b['strength'] <=> $a['strength']) ?: ($a['team_id'] <=> $b['team_id'])
        );
        foreach ($strengths as $index => $row) {
            if ((int) $row['team_id'] === $teamId) {
                return $index + 1;
            }
        }
        return count($strengths);
    }

    private function baseTeamStrength(int $teamId): int
    {
        $formation = Formation::activeForTeam($teamId);
        if (!$formation) {
            return 0;
        }
        $slots = FormationSlot::find()
            ->with('player')
            ->where(['formation_id' => (int) $formation->id])
            ->all();
        $strength = FormationStrengthHelper::calculate($formation, $slots, false, false, true);
        return (int) ($strength['overall'] ?? 0);
    }

    /**
     * @return array{matches:int,points:int}
     */
    private function recentLeagueForm(int $teamId, int $competitionId): array
    {
        $fixtures = Fixture::find()
            ->where(['competition_id' => $competitionId, 'status' => Fixture::STATUS_FINISHED])
            ->andWhere(['or', ['home_team_id' => $teamId], ['away_team_id' => $teamId]])
            ->orderBy(['match_date' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(self::RECENT_MATCHES)
            ->all();
        $points = 0;
        foreach ($fixtures as $fixture) {
            $isHome = (int) $fixture->home_team_id === $teamId;
            $mine = (int) ($isHome ? $fixture->home_score : $fixture->away_score);
            $theirs = (int) ($isHome ? $fixture->away_score : $fixture->home_score);
            $points += $mine > $theirs ? 3 : ($mine === $theirs ? 1 : 0);
        }
        return ['matches' => count($fixtures), 'points' => $points];
    }

    private function findCandidate(
        int $teamId,
        int $currentEfficiency,
        int $maxBid,
        int $now
    ): ?StaffMarket {
        $eligible = [];
        $candidates = StaffMarket::find()
            ->where(['team_id' => $teamId, 'role' => Staff::ROLE_HEAD_COACH])
            ->andWhere(['>', 'expires_at', $now])
            ->all();
        foreach ($candidates as $candidate) {
            $efficiency = (int) round($candidate->getEfficiencyPreview());
            $bid = self::candidateBidAmount((int) $candidate->salary);
            if (self::candidateQualifies($currentEfficiency, $efficiency) && $bid <= $maxBid) {
                $eligible[] = ['candidate' => $candidate, 'efficiency' => $efficiency, 'bid' => $bid];
            }
        }
        if ($eligible === []) {
            return null;
        }
        usort($eligible, static fn(array $a, array $b): int =>
            ($a['efficiency'] <=> $b['efficiency']) ?: ($a['bid'] <=> $b['bid'])
        );
        return $eligible[0]['candidate'];
    }

    private function createCandidate(
        int $teamId,
        int $currentEfficiency,
        int $maxBid,
        int $now
    ): ?StaffMarket {
        $target = self::requiredCandidateEfficiency($currentEfficiency);
        if ($target > 90) {
            return null;
        }

        $experience = random_int(20, 40);
        $motivation = random_int(88, 100);
        $requiredAbility = (int) ceil(
            max(1.0, $target - ($experience / 8)) * 100 / (0.9 * $motivation)
        );
        $ability = max(40, min(95, $requiredAbility + random_int(0, 4)));
        $salary = (int) round(80000 * ($ability / 50), -2);
        if (self::candidateBidAmount($salary) > $maxBid) {
            return null;
        }

        $nationality = WorldData::pickNationality();
        $candidate = new StaffMarket();
        $candidate->team_id = $teamId;
        $candidate->name = WorldData::randomFirstName($nationality) . ' ' . WorldData::randomLastName($nationality);
        $candidate->nationality = $nationality;
        $candidate->role = Staff::ROLE_HEAD_COACH;
        $candidate->playing_style = Staff::randomPlayingStyle();
        $candidate->trait = Staff::randomTrait();
        $candidate->ability = $ability;
        $candidate->experience = $experience;
        $candidate->motivation = $motivation;
        $candidate->salary = $salary;
        $candidate->contract_length = 2;
        $candidate->negotiations = 4;
        $candidate->raise_used = 0;
        $candidate->generated_at = $now;
        $candidate->expires_at = $now + (AuctionService::hoursForType(MarketBid::TYPE_STAFF) * 3600);
        if (!$candidate->save(false)) {
            return null;
        }

        $efficiency = (int) round($candidate->getEfficiencyPreview());
        if (!self::candidateQualifies($currentEfficiency, $efficiency)) {
            $candidate->delete();
            return null;
        }
        return $candidate;
    }

    /**
     * @param array<string,int|bool|string> $extra
     * @return array<string,int|bool|string>
     */
    private static function result(string $status, string $reason, array $extra = []): array
    {
        return array_merge(['ok' => true, 'status' => $status, 'reason' => $reason], $extra);
    }
}
