<?php

declare(strict_types=1);

namespace app\components;

use app\models\MarketBid;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use Yii;

/**
 * SIP-0302: CPU clubs get free agents only by winning the auction, like managers do.
 *
 * Every auction has three phases, proportional to its length (hours refer to 24):
 * managers only (first 18), CPU clubs may bid or raise, no CPU bids (last 2), so an
 * outbid manager always has time to answer.
 */
final class FreeAgentAuctionService
{
    private const MANAGERS_ONLY_SHARE = 18 / 24;
    private const FINAL_QUIET_SHARE = 2 / 24;

    /** A CPU club never pays more than this multiple of the player's market value. */
    private const VALUE_CAP = 1.10;

    private const DESIRED_BY_POSITION = ['GK' => 2, 'DF' => 6, 'MF' => 6, 'WG' => 2, 'FW' => 4];

    /** Minimum OVR => chance (%) per run that a club with no gap in the role bids anyway. */
    private const INTEREST_BY_OVR = [68 => 60, 55 => 40, 45 => 20];

    /** The bid that would win now: highest amount, then oldest. */
    public static function leadingBid(int $poolId): ?MarketBid
    {
        return MarketBid::find()
            ->where([
                'market_type' => MarketBid::transferMarketTypes(),
                'market_ref_id' => $poolId,
                'status' => MarketBid::STATUS_PENDING,
            ])
            ->orderBy(['bid_amount' => SORT_DESC, 'created_at' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(1)
            ->one();
    }

    /**
     * Highest pending amount for each of the given auctions.
     *
     * @param int[] $poolIds
     * @return array<int,int> pool id => amount
     */
    public static function highestAmounts(array $poolIds): array
    {
        if ($poolIds === []) {
            return [];
        }
        $rows = MarketBid::find()
            ->select(['market_ref_id', 'amount' => 'MAX(bid_amount)'])
            ->where([
                'market_type' => MarketBid::transferMarketTypes(),
                'market_ref_id' => $poolIds,
                'status' => MarketBid::STATUS_PENDING,
            ])
            ->groupBy(['market_ref_id'])
            ->asArray()
            ->all();

        $amounts = [];
        foreach ($rows as $row) {
            $amounts[(int) $row['market_ref_id']] = (int) $row['amount'];
        }

        return $amounts;
    }

    /** Smallest raise suggested to a manager over the current highest bid. */
    public static function suggestedRaise(int $highest): int
    {
        return $highest + max(1000, (int) round($highest * 0.01, -3));
    }

    public static function cpuMayBid(PlayerPool $entry, int $now): bool
    {
        $start = (int) $entry->available_since;
        $end = (int) $entry->expires_at;
        $length = $end - $start;
        if ($length <= 0) {
            return false;
        }

        return $now >= $start + (int) ceil($length * self::MANAGERS_ONLY_SHARE)
            && $now < $end - (int) ceil($length * self::FINAL_QUIET_SHARE);
    }

    /**
     * One pass over the auctions open to CPU clubs: at most one new bid per auction and
     * one per club.
     *
     * @param Team[] $cpuTeams clubs allowed to buy now (transfer window already checked)
     * @param callable(int,int):int|null $randomInt
     * @return int bids placed or raised
     */
    public function run(array $cpuTeams, ?int $now = null, ?callable $randomInt = null): int
    {
        $now ??= time();
        $randomInt ??= static fn(int $min, int $max): int => random_int($min, $max);
        $entries = $cpuTeams === [] ? [] : $this->openEntries($now);
        if ($entries === []) {
            return 0;
        }

        $teamIds = array_map(static fn(Team $team): int => (int) $team->id, $cpuTeams);
        $rosters = $this->rosterCounts($teamIds);
        $pending = $this->pendingBids($teamIds);
        $rosterMax = CpuTransferOfferService::rosterMax();
        $usedTeamIds = [];
        $placed = 0;

        foreach ($entries as $entry) {
            $player = $entry->player;
            $leader = self::leadingBid((int) $entry->id);
            $amount = $this->cpuAmount($entry, $player, $leader, $randomInt);
            if ($amount === null) {
                continue;
            }

            $position = strtoupper((string) $player->position);
            $needy = [];
            $others = [];
            foreach ($cpuTeams as $team) {
                $teamId = (int) $team->id;
                if (isset($usedTeamIds[$teamId]) || ($leader && (int) $leader->team_id === $teamId)) {
                    continue;
                }
                $otherBids = array_diff_key($pending[$teamId] ?? [], ['player:' . (int) $entry->id => true]);
                if ((int) $team->budget - array_sum($otherBids) < $amount) {
                    continue;
                }
                $playerBids = count(array_filter(
                    array_keys($otherBids),
                    static fn(string $key): bool => str_starts_with($key, 'player:')
                ));
                if (array_sum($rosters[$teamId] ?? []) + $playerBids >= $rosterMax) {
                    continue;
                }
                if (($rosters[$teamId][$position] ?? 0) < (self::DESIRED_BY_POSITION[$position] ?? 0)) {
                    $needy[] = $team;
                } else {
                    $others[] = $team;
                }
            }

            $buyers = $needy;
            if ($buyers === [] && $randomInt(1, 100) <= $this->interestChance($player->getNaturalOverall())) {
                $buyers = $others;
            }
            if ($buyers === []) {
                continue;
            }

            $buyer = $buyers[$randomInt(0, count($buyers) - 1)];
            if ($this->placeBid($buyer, $entry, $amount)) {
                $usedTeamIds[(int) $buyer->id] = true;
                $placed++;
            }
        }

        return $placed;
    }

    /**
     * Bid requested by a CPU AI decision: same phases, budget and value cap as run().
     *
     * @throws \DomainException invalid request
     * @throws CpuAiNoOpException valid request that cannot be honoured now
     */
    public function bidForTeam(Team $team, int $poolId, int $amount, ?int $now = null): void
    {
        $now ??= time();
        if ((int) $team->budget < $amount) {
            throw new \DomainException('Auction bid exceeds current team budget');
        }
        $entry = PlayerPool::findOne($poolId);
        $player = $entry?->player;
        if ($entry === null || $player === null || $player->team_id !== null) {
            throw new CpuAiNoOpException('Free agent no longer available');
        }
        if (!self::cpuMayBid($entry, $now)) {
            throw new CpuAiNoOpException('Auction not open to CPU clubs now');
        }
        if (!TransferWindowService::isOpen($now, (int) $team->id)) {
            throw new CpuAiNoOpException('Transfer window closed');
        }
        if ($amount < $entry->minimumBid()) {
            throw new CpuAiNoOpException('Auction bid below the asking fee');
        }
        if ($amount > $this->valueCap($player)) {
            throw new CpuAiNoOpException('Auction bid exceeds the player value cap');
        }
        if (!$this->placeBid($team, $entry, $amount)) {
            throw new CpuAiNoOpException('Auction already led by an equal or higher bid');
        }
    }

    /**
     * Amount a CPU club would bid now, or null when the auction is already too expensive.
     *
     * @param callable(int,int):int $randomInt
     */
    private function cpuAmount(PlayerPool $entry, Player $player, ?MarketBid $leader, callable $randomInt): ?int
    {
        $ask = max(1000, (int) $entry->asking_fee);
        $cap = $this->valueCap($player);
        $highest = (int) ($leader->bid_amount ?? 0);
        if ($ask > $cap || $highest >= $cap) {
            return null;
        }

        $amount = $highest < $ask
            ? (int) round($ask * $randomInt(100, 105) / 100, -3)
            : max($highest + 1000, (int) round($highest * $randomInt(103, 108) / 100, -3));

        return min($cap, max($ask, $amount));
    }

    private function valueCap(Player $player): int
    {
        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new PlayerValuator();

        return (int) round($valuator->marketValue($player) * self::VALUE_CAP, -3);
    }

    private function interestChance(int $overall): int
    {
        foreach (self::INTEREST_BY_OVR as $minimum => $chance) {
            if ($overall >= $minimum) {
                return $chance;
            }
        }

        return 0;
    }

    /** Same lock as the manager's bid, so two bids on one auction never interleave. */
    private function placeBid(Team $team, PlayerPool $entry, int $amount): bool
    {
        $poolId = (int) $entry->id;
        $lockScope = 'transfer.market.' . $poolId;
        $lock = MultiplayerSyncService::acquireLock($lockScope, 15);
        if ($lock === null) {
            return false;
        }

        try {
            $leader = self::leadingBid($poolId);
            if ($leader && ((int) $leader->team_id === (int) $team->id || (int) $leader->bid_amount >= $amount)) {
                return false;
            }
            AuctionService::placeOrUpdateBid(
                (int) $team->id,
                MarketBid::TYPE_TRANSFER_MARKET,
                $poolId,
                $amount,
                (int) $entry->expires_at
            );

            return true;
        } finally {
            MultiplayerSyncService::releaseLock($lockScope, $lock);
        }
    }

    /** @return PlayerPool[] auctions in the CPU phase, soonest expiry first */
    private function openEntries(int $now): array
    {
        $entries = PlayerPool::find()
            ->where(['>', 'expires_at', $now])
            ->with(['player'])
            ->orderBy(['expires_at' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return array_values(array_filter(
            $entries,
            static fn(PlayerPool $entry): bool => $entry->player->team_id === null
                && self::cpuMayBid($entry, $now)
        ));
    }

    /**
     * @param int[] $teamIds
     * @return array<int,array<string,int>> team id => position => senior players
     */
    private function rosterCounts(array $teamIds): array
    {
        $rows = Player::find()
            ->select(['team_id', 'position', 'total' => 'COUNT(*)'])
            ->where(['team_id' => $teamIds, 'is_youth' => 0])
            ->groupBy(['team_id', 'position'])
            ->asArray()
            ->all();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['team_id']][strtoupper((string) $row['position'])] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Money already committed by each club on every open auction.
     *
     * @param int[] $teamIds
     * @return array<int,array<string,int>> team id => "player:<pool id>" or "<type>:<id>" => amount
     */
    private function pendingBids(array $teamIds): array
    {
        $rows = MarketBid::find()
            ->select(['team_id', 'market_type', 'market_ref_id', 'bid_amount'])
            ->where(['team_id' => $teamIds, 'status' => MarketBid::STATUS_PENDING])
            ->asArray()
            ->all();

        $pending = [];
        foreach ($rows as $row) {
            $type = MarketBid::normalizeMarketType((string) $row['market_type']);
            $prefix = $type === MarketBid::TYPE_TRANSFER_MARKET ? 'player' : $type;
            $pending[(int) $row['team_id']][$prefix . ':' . (int) $row['market_ref_id']] = (int) $row['bid_amount'];
        }

        return $pending;
    }
}
