<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AdminActivityFeedService;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Feed sources read through the newest-first indexes must still return the same rows:
 * training grouped by team and day, orchestrator failures plus each job's latest run.
 */
final class AdminActivityFeedQueryTest extends Unit
{
    // Far beyond any real row, so the 'after' filter isolates the rows inserted here.
    private const BASE = 2100000000;

    private ?Transaction $_transaction = null;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    public function testTrainingGroupsByTeamAndDayNewestFirst(): void
    {
        [$teamA, $teamB] = [990001, 990002];
        $this->snapshots($teamA, '2036-07-01', 3, self::BASE + 10);
        $this->snapshots($teamB, '2036-07-01', 2, self::BASE + 20);
        $this->snapshots($teamA, '2036-07-02', 1, self::BASE + 30);

        $items = $this->feed(['category' => 'training']);

        $this->assertSame([
            'training:' . $teamA . ':2036-07-02',
            'training:' . $teamB . ':2036-07-01',
            'training:' . $teamA . ':2036-07-01',
        ], array_column($items, 'key'));
        $this->assertSame([self::BASE + 30, self::BASE + 20, self::BASE + 10], array_map('intval', array_column($items, 'created_at')));
        $this->assertStringContainsString('3', (string) $items[2]['details']);
    }

    public function testTrainingTeamFilterKeepsOnlyThatTeam(): void
    {
        [$teamA, $teamB] = [990001, 990002];
        $this->snapshots($teamA, '2036-07-01', 2, self::BASE + 10);
        $this->snapshots($teamB, '2036-07-01', 2, self::BASE + 20);
        $this->snapshots($teamA, '2036-07-02', 2, self::BASE + 30);

        $items = $this->feed(['category' => 'training', 'team_id' => $teamA]);

        $this->assertSame([
            'training:' . $teamA . ':2036-07-02',
            'training:' . $teamA . ':2036-07-01',
        ], array_column($items, 'key'));
    }

    public function testTrainingBeforeCursorPagesOlderGroups(): void
    {
        $team = 990001;
        $this->snapshots($team, '2036-07-01', 1, self::BASE + 10);
        $this->snapshots($team, '2036-07-02', 1, self::BASE + 30);

        $items = $this->feed(['category' => 'training', 'before' => self::BASE + 30]);

        $this->assertSame(['training:' . $team . ':2036-07-01'], array_column($items, 'key'));
    }

    public function testOrchestratorKeepsFailuresAndLatestRunOfEachJob(): void
    {
        $oldOk = $this->orchestratorRun('feedtest_job', 'ok', self::BASE + 100);
        $latestOk = $this->orchestratorRun('feedtest_job', 'ok', self::BASE + 200);
        $failed = $this->orchestratorRun('feedtest_other', 'failed', self::BASE + 150);
        $otherLatest = $this->orchestratorRun('feedtest_other', 'ok', self::BASE + 160);

        $keys = array_column($this->feed(['category' => 'system']), 'key');

        $this->assertSame([
            'orchestrator:' . $latestOk,
            'orchestrator:' . $otherLatest,
            'orchestrator:' . $failed,
        ], $keys);
        $this->assertNotContains('orchestrator:' . $oldOk, $keys);
    }

    /** @param array<string,mixed> $filters @return array<int,array<string,mixed>> */
    private function feed(array $filters): array
    {
        return (new AdminActivityFeedService())->fetch($filters + ['after' => self::BASE])['items'];
    }

    private function snapshots(int $teamId, string $date, int $players, int $createdAt): void
    {
        foreach (range(1, $players) as $index) {
            Yii::$app->db->createCommand()->insert('{{%training_snapshot}}', [
                'team_id' => $teamId,
                'player_id' => $teamId * 100 + $index + (int) str_replace('-', '', $date) % 50,
                'snapshot_date' => $date,
                'created_at' => $createdAt,
            ])->execute();
        }
    }

    private function orchestratorRun(string $job, string $status, int $startedAt): int
    {
        Yii::$app->db->createCommand()->insert('{{%orchestrator_run}}', [
            'source_type' => 'test',
            'job_name' => $job,
            'idempotency_key' => 'feedtest-' . bin2hex(random_bytes(8)),
            'status' => $status,
            'started_at' => $startedAt,
            'finished_at' => $startedAt,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }
}
