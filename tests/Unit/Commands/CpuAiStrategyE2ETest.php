<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\components\CpuAiClientInterface;
use app\models\CpuAiDecision;
use Yii;

/**
 * SIP-0225 Phase 1: end-to-end smoke of the CPU AI strategy flow with an injected fake client
 * (no real LLM HTTP): context -> client -> parser -> persisted cpu_ai_decision row. Also the
 * disabled-manager path must skip, not fail.
 */
final class CpuAiStrategyE2ETest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99901;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1, 'name' => '_cpu_ai_e2e',
            'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        putenv('GM_AI_MANAGER_ENABLED');
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%cpu_ai_decision}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%training_skill}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    private function fakeClient(): CpuAiClientInterface
    {
        return new class implements CpuAiClientInterface {
            public function chat(array $context): string
            {
                return json_encode([
                    'summary'   => 'test plan',
                    'decisions' => [
                        ['type' => 'training', 'payload' => ['alloc_po' => 25], 'rationale' => 'goalkeeper focus'],
                    ],
                ]);
            }
        };
    }

    public function testInjectedClientPersistsAndAppliesDecision(): void
    {
        putenv('GM_AI_MANAGER_ENABLED=1');
        $controller = new EconomyController('economy', Yii::$app);
        $controller->cpuAiClient = $this->fakeClient();

        $res = $controller->actionCpuAiStrategy(self::TEAM_ID);

        verify($res['ok'])->true();
        verify((int) ($res['inserted'] ?? 0))->equals(1);

        $row = CpuAiDecision::find()->where(['team_id' => self::TEAM_ID])->one();
        verify($row)->notNull();
        verify($row->decision_type)->equals('training');
        verify($row->executed_at)->null();
        verify($row->apply_status)->equals(CpuAiDecision::STATUS_PENDING);

        $stats = $controller->applyPendingCpuAiDecisions(time());
        verify($stats['applied'])->equals(1);

        $row->refresh();
        verify($row->apply_status)->equals(CpuAiDecision::STATUS_APPLIED);
        verify($row->executed_at)->notNull();
        verify((int) Yii::$app->db->createCommand(
            'SELECT alloc_po FROM {{%training_skill}} WHERE team_id=:t',
            [':t' => self::TEAM_ID]
        )->queryScalar())->equals(25);
    }

    /** SIP-0300: a dismissal for a role the team does not have is never persisted. */
    public function testInapplicableDecisionIsDiscardedBeforePersisting(): void
    {
        putenv('GM_AI_MANAGER_ENABLED=1');
        $controller = new EconomyController('economy', Yii::$app);
        $controller->cpuAiClient = new class implements CpuAiClientInterface {
            public function chat(array $context): string
            {
                return json_encode([
                    'summary'   => 'test plan',
                    'decisions' => [
                        ['type' => 'staff_fire', 'payload' => ['role' => 'doctor'], 'rationale' => 'no doctor here'],
                        ['type' => 'training', 'payload' => ['alloc_po' => 25], 'rationale' => 'goalkeeper focus'],
                    ],
                ]);
            }
        };

        $res = $controller->actionCpuAiStrategy(self::TEAM_ID);

        verify($res['ok'])->true();
        verify((int) $res['inserted'])->equals(1);
        verify((int) $res['discarded'])->equals(1);
        $types = CpuAiDecision::find()->select('decision_type')->where(['team_id' => self::TEAM_ID])->column();
        verify($types)->equals(['training']);
    }

    /** SIP-0300: a sale with no surplus player is skipped at the first attempt. */
    public function testSaleWithoutSurplusIsSkippedAtFirstAttempt(): void
    {
        $now = time();
        $d = new CpuAiDecision();
        $d->team_id = self::TEAM_ID;
        $d->decision_type = CpuAiDecision::TYPE_TRANSFER_SELL;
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

        $stats = (new EconomyController('economy', Yii::$app))->applyPendingCpuAiDecisions($now);

        verify($stats['skipped'])->equals(1);
        verify($stats['retry'])->equals(0);
        $d->refresh();
        verify($d->apply_status)->equals(CpuAiDecision::STATUS_SKIPPED);
        verify((int) $d->apply_attempts)->equals(1);
        verify($d->apply_error)->equals('No surplus player could be listed');
    }

    /**
     * A deliberate "nothing to do" answer must be a success with zero decisions, not a
     * parse_empty error. Production logs on 2026-12-21 showed this was the actual cause of
     * almost all "parse_empty" failures on the first CPU AI run on the shared Ollama VPS.
     */
    public function testDeliberateEmptyDecisionsIsASuccessNotAParseFailure(): void
    {
        putenv('GM_AI_MANAGER_ENABLED=1');
        $controller = new EconomyController('economy', Yii::$app);
        $controller->cpuAiClient = new class implements CpuAiClientInterface {
            public function chat(array $context): string
            {
                return json_encode(['summary' => 'No changes needed.', 'decisions' => []]);
            }
        };

        $res = $controller->actionCpuAiStrategy(self::TEAM_ID);

        verify($res['ok'])->true();
        verify((int) ($res['inserted'] ?? -1))->equals(0);
        verify($res['error'] ?? null)->null();
        verify((int) CpuAiDecision::find()->where(['team_id' => self::TEAM_ID])->count())->equals(0);
    }

    public function testDisabledManagerSkipsWithoutInsertingOrFailing(): void
    {
        putenv('GM_AI_MANAGER_ENABLED=0');
        $controller = new EconomyController('economy', Yii::$app);
        $controller->cpuAiClient = $this->fakeClient();

        $res = $controller->actionCpuAiStrategy(self::TEAM_ID);

        verify($res['ok'])->true();
        verify($res['skipped'] ?? false)->true();
        verify((int) CpuAiDecision::find()->where(['team_id' => self::TEAM_ID])->count())->equals(0);
    }
}
