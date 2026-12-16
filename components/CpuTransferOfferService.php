<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use Yii;

/**
 * Creates real, manager-visible offers from CPU clubs.
 *
 * One hourly run evaluates each active listing once. A listing can receive at
 * most one new CPU offer per run and at most interested_clubs CPU offers over
 * its lifetime. Existing offers from the same CPU club are never duplicated.
 */
final class CpuTransferOfferService
{
    private const DESIRED_BY_POSITION = [
        'GK' => 2,
        'DF' => 6,
        'MF' => 6,
        'WG' => 2,
        'FW' => 4,
    ];

    /**
     * @param callable(int,int):int|null $randomInt
     * @param Team[]|null $cpuTeams
     * @return array{evaluated:int,created:int}
     */
    public function run(
        ?int $now = null,
        ?callable $randomInt = null,
        ?array $cpuTeams = null,
        bool $force = false
    ): array {
        $now ??= time();
        $randomInt ??= static fn(int $min, int $max): int => random_int($min, $max);
        $cpuTeams ??= Team::find()
            ->where(['is_cpu' => 1, 'is_active' => 1])
            ->andWhere(['>', 'budget', 0])
            ->all();

        if ($cpuTeams === []) {
            return ['evaluated' => 0, 'created' => 0];
        }

        $rosters = $this->rosterProfile($cpuTeams);
        $listings = Transfer::find()
            ->alias('t')
            ->innerJoin(['seller' => Team::tableName()], 'seller.id = t.from_team_id')
            ->where(['t.status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->andWhere(['t.transfer_type' => [Transfer::TYPE_SALE, Transfer::TYPE_LOAN]])
            ->andWhere(['>', 't.expires_at', $now])
            ->with(['player', 'fromTeam'])
            // Human listings must not be starved by a large CPU market.
            ->orderBy(['seller.is_cpu' => SORT_ASC, 't.listed_at' => SORT_ASC, 't.id' => SORT_ASC])
            ->all();

        $evaluated = 0;
        $created = 0;
        $usedBuyerIds = [];

        foreach ($listings as $transfer) {
            $player = Player::findOne((int) $transfer->player_id);
            if (!$player || !$transfer->from_team_id) {
                continue;
            }
            $evaluated++;

            $interest = max(0, (int) $transfer->interested_clubs);
            if ($interest === 0) {
                $interest = RivalBidService::computeInterest($transfer);
                if ($interest > 0) {
                    $transfer->interested_clubs = $interest;
                    $transfer->save(false, ['interested_clubs', 'updated_at']);
                    TransferNotificationService::notifySellerInterest($transfer);
                }
            }
            if ($interest === 0) {
                continue;
            }

            $existingCpuTeamIds = TransferOffer::find()
                ->alias('o')
                ->select('o.from_team_id')
                ->innerJoin(['buyer' => Team::tableName()], 'buyer.id = o.from_team_id AND buyer.is_cpu = 1 AND buyer.is_active = 1')
                ->where(['o.transfer_id' => (int) $transfer->id])
                ->column();
            $existingCpuTeamIds = array_map('intval', $existingCpuTeamIds);
            if (count(array_unique($existingCpuTeamIds)) >= $interest) {
                continue;
            }

            if (!$force && !$this->passesTiming($transfer, $now, count($existingCpuTeamIds), $randomInt)) {
                continue;
            }

            $amount = $this->offerAmount($transfer, $player, $randomInt);
            if ($amount <= 0) {
                continue;
            }

            $buyers = $this->eligibleBuyers(
                $cpuTeams,
                $rosters,
                $transfer,
                $player,
                $amount,
                $existingCpuTeamIds,
                $usedBuyerIds,
                $now
            );
            if ($buyers === []) {
                continue;
            }

            $buyer = $buyers[$randomInt(0, count($buyers) - 1)];
            if ($this->createOffer($transfer, $player, $buyer, $amount, $now)) {
                $created++;
                $usedBuyerIds[] = (int) $buyer->id;
            }
        }

        return ['evaluated' => $evaluated, 'created' => $created];
    }

    /** Senior squad size above which a CPU club stops buying. */
    public static function rosterMax(): int
    {
        return max(18, min(32, (int) (getenv('GM_CPU_TRANSFER_ROSTER_MAX') ?: 26)));
    }

    /**
     * Used by an explicit CPU AI transfer decision. Timing probability is
     * bypassed, while affordability, roster, interest and duplicate guards stay.
     */
    public function offerForTeam(Team $team, ?int $now = null): bool
    {
        $result = $this->run($now, null, [$team], true);
        return $result['created'] > 0;
    }

    /**
     * @param callable(int,int):int $randomInt
     */
    private function passesTiming(Transfer $transfer, int $now, int $existingOffers, callable $randomInt): bool
    {
        $listedAt = max(0, (int) $transfer->listed_at);
        $age = max(0, $now - $listedAt);
        if ($age < 3600) {
            return false;
        }

        $chance = max(1, min(100, (int) (getenv('GM_CPU_TRANSFER_OFFER_CHANCE') ?: 15)));
        $remaining = max(0, (int) $transfer->expires_at - $now);
        if ($existingOffers === 0 && $age >= 12 * 3600) {
            $chance = max($chance, 25);
        }
        if ($remaining <= 12 * 3600) {
            $chance = max($chance, 45);
        }

        return $randomInt(1, 100) <= $chance;
    }

    /**
     * @param callable(int,int):int $randomInt
     */
    private function offerAmount(
        Transfer $transfer,
        Player $player,
        callable $randomInt
    ): int {
        $ask = max(1, (int) ($transfer->asking_fee ?: $transfer->fee));
        if ($transfer->transfer_type === Transfer::TYPE_LOAN) {
            $percent = $randomInt(85, 105);
            return max(1, (int) round($ask * ($percent / 100), -3));
        }

        $valuator = Yii::$app->has('playerValuator')
            ? Yii::$app->get('playerValuator')
            : new PlayerValuator();
        $market = max(1, (int) $valuator->marketValue($player));
        $valuationCap = max(1, (int) round($market * 1.10, -3));
        $anchor = min($ask, $valuationCap);
        $min = max(1, (int) round($anchor * 0.82, -3));
        $max = max($min, min((int) round($ask * 1.03, -3), $valuationCap));

        return max(1, (int) round($randomInt($min, $max), -3));
    }

    /**
     * @param Team[] $cpuTeams
     * @param array<int,array{total:int,positions:array<string,int>}> $rosters
     * @param int[] $existingCpuTeamIds
     * @param int[] $usedBuyerIds
     * @return Team[]
     */
    private function eligibleBuyers(
        array $cpuTeams,
        array $rosters,
        Transfer $transfer,
        Player $player,
        int $amount,
        array $existingCpuTeamIds,
        array $usedBuyerIds,
        int $now
    ): array {
        $position = strtoupper((string) $player->position);
        $preferred = [];
        $fallback = [];
        $rosterMax = self::rosterMax();

        foreach ($cpuTeams as $team) {
            $teamId = (int) $team->id;
            if (
                $teamId === (int) $transfer->from_team_id
                || in_array($teamId, $existingCpuTeamIds, true)
                || in_array($teamId, $usedBuyerIds, true)
                || (int) $team->budget < $amount
            ) {
                continue;
            }
            if ($transfer->transfer_type === Transfer::TYPE_SALE && !TransferWindowService::isOpen($now, $teamId)) {
                continue;
            }

            $profile = $rosters[$teamId] ?? ['total' => 0, 'positions' => []];
            if ($profile['total'] >= $rosterMax) {
                continue;
            }

            $have = (int) ($profile['positions'][$position] ?? 0);
            $desired = (int) (self::DESIRED_BY_POSITION[$position] ?? 3);
            if ($have < $desired) {
                $preferred[] = $team;
            } else {
                $fallback[] = $team;
            }
        }

        return $preferred !== [] ? $preferred : $fallback;
    }

    private function createOffer(
        Transfer $transfer,
        Player $player,
        Team $buyer,
        int $amount,
        int $now
    ): bool {
        if (!$buyer->refresh()) {
            return false;
        }
        $amount = min($amount, max(0, (int) $buyer->budget));
        if ($amount <= 0) {
            return false;
        }

        $offer = new TransferOffer();
        $offer->transfer_id = (int) $transfer->id;
        $offer->from_team_id = (int) $buyer->id;
        $offer->to_team_id = (int) $transfer->from_team_id;
        $offer->player_id = (int) $player->id;
        $offer->offered_fee = $amount;
        $offer->status = TransferOffer::STATUS_PENDING;
        $offer->expires_at = (int) $transfer->expires_at;
        $offer->request_id = sprintf('cpu-%d-%d-%d', (int) $buyer->id, (int) $transfer->id, $now);
        $offer->request_source = 'cpu';
        if (!$offer->save(false)) {
            return false;
        }

        if ($transfer->status === Transfer::STATUS_LISTED) {
            $transfer->status = Transfer::STATUS_BID_MADE;
            $transfer->save(false, ['status', 'updated_at']);
        }
        TransferNotificationService::notifySellerOffer($transfer, $buyer, $amount);

        return true;
    }

    /**
     * @param Team[] $cpuTeams
     * @return array<int,array{total:int,positions:array<string,int>}>
     */
    private function rosterProfile(array $cpuTeams): array
    {
        $ids = array_map(static fn(Team $team): int => (int) $team->id, $cpuTeams);
        $rows = Player::find()
            ->select(['team_id', 'position', 'COUNT(*) AS total'])
            ->where(['team_id' => $ids, 'is_youth' => 0])
            ->groupBy(['team_id', 'position'])
            ->asArray()
            ->all();

        $profiles = [];
        foreach ($ids as $id) {
            $profiles[$id] = ['total' => 0, 'positions' => []];
        }
        foreach ($rows as $row) {
            $teamId = (int) $row['team_id'];
            $position = strtoupper((string) $row['position']);
            $count = (int) $row['total'];
            $profiles[$teamId]['total'] += $count;
            $profiles[$teamId]['positions'][$position] = $count;
        }

        return $profiles;
    }
}
