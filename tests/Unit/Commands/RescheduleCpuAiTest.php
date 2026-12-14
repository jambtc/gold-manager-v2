<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use Yii;

/**
 * SIP-0225 Phase 1: re-queue historically failed cpu.ai_strategy events, idempotently and
 * without creating a duplicate pending event for a team that already has one.
 */
final class RescheduleCpuAiTest extends \Codeception\Test\Unit
{
    private const A = 999111; // one failed → should be re-queued
    private const B = 999222; // failed + already pending → must stay untouched
    private const C = 999333; // two failed → exactly one re-queued

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $mk = function (int $agg, string $status) use ($db, $now) {
            $db->createCommand()->insert('{{%orchestrator_event}}', [
                'event_type' => 'cpu.ai_strategy', 'aggregate_type' => 'team', 'aggregate_id' => $agg,
                'status' => $status, 'attempts' => 8, 'available_at' => $now, 'created_at' => $now,
            ])->execute();
        };
        $mk(self::A, 'failed');
        $mk(self::B, 'failed');
        $mk(self::B, 'pending');
        $mk(self::C, 'failed');
        $mk(self::C, 'failed');
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()
            ->delete('{{%orchestrator_event}}', ['aggregate_id' => [self::A, self::B, self::C]])
            ->execute();
    }

    private function evCount(int $agg, string $status): int
    {
        return (int) (new \yii\db\Query())
            ->from('{{%orchestrator_event}}')
            ->where(['event_type' => 'cpu.ai_strategy', 'aggregate_id' => $agg, 'status' => $status])
            ->count();
    }

    public function testRequeuesFailedWithoutDuplicatingPending(): void
    {
        (new EconomyController('economy', Yii::$app))->actionRescheduleCpuAi();

        // A: old failure archived, fresh event pending.
        verify($this->evCount(self::A, 'pending'))->equals(1);
        verify($this->evCount(self::A, 'failed'))->equals(0);
        verify($this->evCount(self::A, 'archived'))->equals(1);

        // B: already had a pending → left completely alone.
        verify($this->evCount(self::B, 'pending'))->equals(1);
        verify($this->evCount(self::B, 'failed'))->equals(1);

        // C: both old failures archived, exactly one fresh event queued.
        verify($this->evCount(self::C, 'pending'))->equals(1);
        verify($this->evCount(self::C, 'failed'))->equals(0);
        verify($this->evCount(self::C, 'archived'))->equals(2);
    }

    public function testSecondRunIsIdempotent(): void
    {
        $controller = new EconomyController('economy', Yii::$app);
        $controller->actionRescheduleCpuAi();
        $controller->actionRescheduleCpuAi();

        // No extra pending events created for any team on the second pass.
        verify($this->evCount(self::A, 'pending'))->equals(1);
        verify($this->evCount(self::B, 'pending'))->equals(1);
        verify($this->evCount(self::C, 'pending'))->equals(1);
        verify($this->evCount(self::C, 'archived'))->equals(2);
    }

    public function testArchiveFailedEventsKeepsPendingAndRecordsReason(): void
    {
        $controller = new EconomyController('economy', Yii::$app);
        $controller->actionArchiveFailedCpuAi('test recovery completed');
        $controller->actionArchiveFailedCpuAi('test recovery completed');

        verify($this->evCount(self::A, 'archived'))->equals(1);
        verify($this->evCount(self::B, 'archived'))->equals(1);
        verify($this->evCount(self::B, 'pending'))->equals(1);
        verify($this->evCount(self::C, 'archived'))->equals(2);
        $error = (string) (new \yii\db\Query())
            ->select('last_error')
            ->from('{{%orchestrator_event}}')
            ->where(['aggregate_id' => self::A, 'status' => 'archived'])
            ->scalar();
        verify(str_contains($error, 'test recovery completed'))->true();
    }
}
