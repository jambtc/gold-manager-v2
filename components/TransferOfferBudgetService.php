<?php

declare(strict_types=1);

namespace app\components;

use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;

final class TransferOfferBudgetService
{
    private const CPU_MAX_REDUCTION_PERCENT = 20;

    public const RESULT_VALID = 'valid';
    public const RESULT_REDUCED = 'reduced';
    public const RESULT_WITHDRAWN = 'withdrawn';

    /**
     * Reconcile pending offers involving a team before rendering its market.
     *
     * @return array{checked:int,reduced:int,withdrawn:int}
     */
    public function reconcileForTeam(int $teamId, ?int $now = null): array
    {
        return $this->reconcileQuery(
            TransferOffer::find()
                ->where(['status' => TransferOffer::STATUS_PENDING])
                ->andWhere(['or', ['from_team_id' => $teamId], ['to_team_id' => $teamId]]),
            $now
        );
    }

    /**
     * Reconcile every pending offer for one listing.
     *
     * @return array{checked:int,reduced:int,withdrawn:int}
     */
    public function reconcileTransfer(int $transferId, ?int $now = null): array
    {
        return $this->reconcileQuery(
            TransferOffer::find()->where([
                'transfer_id' => $transferId,
                'status' => TransferOffer::STATUS_PENDING,
            ]),
            $now
        );
    }

    /**
     * Periodic world-wide reconciliation run by the orchestrator.
     *
     * @return array{checked:int,reduced:int,withdrawn:int}
     */
    public function reconcileAll(?int $now = null): array
    {
        return $this->reconcileQuery(
            TransferOffer::find()->where(['status' => TransferOffer::STATUS_PENDING]),
            $now
        );
    }

    public function reconcileOffer(TransferOffer $offer, ?int $now = null): string
    {
        $now ??= time();
        if (
            $offer->status !== TransferOffer::STATUS_PENDING
            || (int) $offer->expires_at <= $now
        ) {
            return self::RESULT_VALID;
        }

        /** @var Transfer|null $transfer */
        $transfer = Transfer::findOne((int) $offer->transfer_id);
        if (!$transfer || $transfer->transfer_type === Transfer::TYPE_FREE) {
            return self::RESULT_VALID;
        }

        /** @var Team|null $buyer */
        $buyer = Team::findOne((int) $offer->from_team_id);
        $budget = $buyer ? max(0, (int) $buyer->budget) : 0;
        if ($buyer && $budget >= (int) $offer->offered_fee) {
            return self::RESULT_VALID;
        }

        $isCpuOffer = (bool) ($buyer?->is_cpu)
            || strtolower((string) $offer->request_source) === 'cpu';
        $minimumCpuRevision = (int) ceil(
            (int) $offer->offered_fee * ((100 - self::CPU_MAX_REDUCTION_PERCENT) / 100)
        );
        if ($buyer && $isCpuOffer && $budget >= $minimumCpuRevision) {
            $offer->offered_fee = $budget;
            $offer->request_source = 'cpu-budget-adjustment';
            $offer->save(false, ['offered_fee', 'request_source', 'updated_at']);
            TransferNotificationService::notifySellerOffer($transfer, $buyer, $budget, true);
            return self::RESULT_REDUCED;
        }

        $offer->status = TransferOffer::STATUS_WITHDRAWN;
        $offer->request_source = $isCpuOffer ? 'cpu-budget-withdrawal' : 'budget-withdrawal';
        $offer->save(false, ['status', 'request_source', 'updated_at']);
        TransferNotificationService::notifyBudgetWithdrawal($offer, $buyer, $transfer);

        return self::RESULT_WITHDRAWN;
    }

    /**
     * @return array{checked:int,reduced:int,withdrawn:int}
     */
    private function reconcileQuery(\yii\db\ActiveQuery $query, ?int $now): array
    {
        $result = ['checked' => 0, 'reduced' => 0, 'withdrawn' => 0];
        /** @var TransferOffer[] $offers */
        $offers = $query->with(['transfer', 'fromTeam', 'player'])->all();
        foreach ($offers as $offer) {
            $result['checked']++;
            $state = $this->reconcileOffer($offer, $now);
            if ($state === self::RESULT_REDUCED) {
                $result['reduced']++;
            } elseif ($state === self::RESULT_WITHDRAWN) {
                $result['withdrawn']++;
            }
        }
        return $result;
    }
}
