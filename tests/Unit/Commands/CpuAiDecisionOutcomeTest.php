<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\models\CpuAiDecision;
use Yii;

/**
 * SIP-0225 Phase 1: a decision that fails to apply must not be marked as a successful
 * execution. It retries a limited number of times, then is given up with the error kept.
 */
final class CpuAiDecisionOutcomeTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99911;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_decision_outcome_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%cpu_ai_decision}}', ['team_id' => self::TEAM_ID])->execute();
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    private function freshDecision(): CpuAiDecision
    {
        $now = time();
        $d = new CpuAiDecision();
        $d->team_id = self::TEAM_ID;
        $d->decision_type = 'captain_set';
        $d->payload_json = '{}';
        $d->rationale = 'x';
        $d->season = 1;
        $d->expires_at = $now + 86400;
        $d->executed_at = null;
        $d->apply_attempts = 0;
        $d->apply_error = null;
        $d->apply_status = CpuAiDecision::STATUS_PENDING;
        $d->next_apply_at = $now;
        $d->created_at = $now;
        $d->save(false);
        return $d;
    }

    private function controller(): EconomyController
    {
        return new EconomyController('economy', Yii::$app);
    }

    public function testSuccessMarksExecutedAndClearsError(): void
    {
        $now = time();
        $d = $this->freshDecision();
        $this->controller()->recordDecisionOutcome($d, null, $now);

        $d->refresh();
        verify((int) $d->executed_at)->equals($now);
        verify($d->apply_error)->null();
        verify($d->apply_status)->equals(CpuAiDecision::STATUS_APPLIED);
    }

    public function testFailureBelowCapStaysPending(): void
    {
        $d = $this->freshDecision();
        $now = time();
        $this->controller()->recordDecisionOutcome($d, 'boom', $now, 3);

        $d->refresh();
        verify($d->executed_at)->null();          // still pending, will retry
        verify((int) $d->apply_attempts)->equals(1);
        verify($d->apply_error)->equals('boom');
        verify($d->apply_status)->equals(CpuAiDecision::STATUS_PENDING);
        verify((int) $d->next_apply_at)->equals($now + 300);
    }

    public function testFailureAtCapGivesUpButKeepsError(): void
    {
        $now = time();
        $d = $this->freshDecision();
        // maxAttempts=1 → first failure already reaches the cap.
        $this->controller()->recordDecisionOutcome($d, 'still broken', $now, 1);

        $d->refresh();
        verify((int) $d->apply_attempts)->equals(1);
        verify($d->executed_at)->null();
        verify($d->apply_status)->equals(CpuAiDecision::STATUS_FAILED);
        verify($d->next_apply_at)->null();
        verify($d->apply_error)->equals('still broken');
    }

    /** SIP-0300: nothing to act on closes the decision at once, without retries. */
    public function testSkippedClosesWithoutRetry(): void
    {
        $d = $this->freshDecision();
        $outcome = $this->controller()->recordDecisionSkipped($d, 'No surplus player could be listed');

        $d->refresh();
        verify($outcome)->equals('skipped');
        verify($d->apply_status)->equals(CpuAiDecision::STATUS_SKIPPED);
        verify((int) $d->apply_attempts)->equals(1);
        verify($d->executed_at)->null();
        verify($d->next_apply_at)->null();
        verify($d->apply_error)->equals('No surplus player could be listed');
    }
}
