<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\OrchestratorTaskBridge;
use app\components\TransferRetentionService;
use app\models\Transfer;
use app\models\TransferOffer;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0311: transfer-market retention run by the orchestrator.
 * - only resolved rows past the retention window are deleted;
 * - active listings/offers and recently-resolved rows are never touched;
 * - dry run changes nothing but reports the real counts.
 */
final class TransferRetentionServiceTest extends Unit
{
    private ?Transaction $_transaction = null;
    private array $_teamIds = [];
    private array $_playerIds = [];

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function team(): int
    {
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'name' => 'retention-team-' . bin2hex(random_bytes(4)),
            'is_cpu' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $id = (int) Yii::$app->db->getLastInsertID();
        $this->_teamIds[] = $id;
        return $id;
    }

    private function player(int $teamId): int
    {
        Yii::$app->db->createCommand()->insert('{{%player}}', [
            'team_id' => $teamId, 'name' => 'Retention Player ' . bin2hex(random_bytes(3)),
            'position' => 'CM', 'age' => 24, 'number' => null,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $id = (int) Yii::$app->db->getLastInsertID();
        $this->_playerIds[] = $id;
        return $id;
    }

    private function transfer(int $fromTeam, int $playerId, string $status, ?int $resolvedAt): Transfer
    {
        $transfer = new Transfer();
        $transfer->player_id = $playerId;
        $transfer->from_team_id = $fromTeam;
        $transfer->transfer_type = Transfer::TYPE_SALE;
        $transfer->status = $status;
        $transfer->fee = 1000;
        $transfer->listed_at = ($resolvedAt ?? time()) - 86400;
        $transfer->expires_at = ($resolvedAt ?? time()) + 86400;
        $transfer->resolved_at = $resolvedAt;
        $this->assertTrue($transfer->save(false));
        return $transfer;
    }

    public function testOldResolvedTransferIsDeleted(): void
    {
        $team = $this->team();
        $player = $this->player($team);
        $old = $this->transfer($team, $player, Transfer::STATUS_EXPIRED, time() - 100 * 86400);

        TransferRetentionService::pruneExpired();

        $this->assertNull(Transfer::findOne($old->id));
    }

    public function testRecentlyResolvedTransferIsKept(): void
    {
        $team = $this->team();
        $player = $this->player($team);
        $recent = $this->transfer($team, $player, Transfer::STATUS_EXPIRED, time() - 10 * 86400);

        TransferRetentionService::pruneExpired();

        $this->assertNotNull(Transfer::findOne($recent->id));
    }

    public function testActiveListingIsNeverDeletedEvenIfOld(): void
    {
        $team = $this->team();
        $player = $this->player($team);
        $active = $this->transfer($team, $player, Transfer::STATUS_LISTED, null);
        $active->listed_at = time() - 400 * 86400;
        $active->save(false, ['listed_at']);

        TransferRetentionService::pruneExpired();

        $this->assertNotNull(Transfer::findOne($active->id));
    }

    public function testOldOfferOnAStillActiveTransferIsDeletedIndependently(): void
    {
        $fromTeam = $this->team();
        $toTeam = $this->team();
        $player = $this->player($fromTeam);
        $active = $this->transfer($fromTeam, $player, Transfer::STATUS_LISTED, null);

        $offer = new TransferOffer();
        $offer->transfer_id = $active->id;
        $offer->from_team_id = $toTeam;
        $offer->to_team_id = $fromTeam;
        $offer->player_id = $player;
        $offer->offered_fee = 900;
        $offer->status = TransferOffer::STATUS_REJECTED;
        $offer->expires_at = time() - 90 * 86400;
        $this->assertTrue($offer->save(false));
        // TimestampBehavior overwrites created_at/updated_at on save(); force them old afterwards.
        Yii::$app->db->createCommand()->update('{{%transfer_offer}}', [
            'created_at' => time() - 100 * 86400,
            'updated_at' => time() - 100 * 86400,
        ], ['id' => $offer->id])->execute();

        TransferRetentionService::pruneExpired();

        $this->assertNotNull(Transfer::findOne($active->id));
        $this->assertNull(TransferOffer::findOne($offer->id));
    }

    public function testDryRunChangesNothingButReportsRealCounts(): void
    {
        $team = $this->team();
        $player = $this->player($team);
        $old = $this->transfer($team, $player, Transfer::STATUS_EXPIRED, time() - 100 * 86400);

        $result = TransferRetentionService::pruneExpired(true);

        $this->assertNotNull(Transfer::findOne($old->id));
        $this->assertGreaterThanOrEqual(1, $result['transfersDeleted']);
    }

    public function testBridgeReturnsTheServiceCounters(): void
    {
        $this->assertSame(
            ['transfersDeleted', 'offersDeleted'],
            array_keys(OrchestratorTaskBridge::pruneExpiredTransfers())
        );
    }
}
