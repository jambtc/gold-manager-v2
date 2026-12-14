<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\MatchState;
use Yii;
use yii\db\Connection;

final class MatchTickTimelineMigrationTest extends \Codeception\Test\Unit
{
    public function testAdditiveTimelineAndRollbackPreserveExistingMatchState(): void
    {
        /** @var Connection $db */
        $db = Yii::createObject(require dirname(__DIR__, 3) . '/config/test_db.php');
        $db->tablePrefix = 'sip286_timeline_';
        self::assertSame('gold_manager_test', $db->createCommand('SELECT DATABASE()')->queryScalar());
        require_once dirname(__DIR__, 3) . '/migrations/m261110_120000_add_match_tick_timeline.php';
        try {
            $db->createCommand('CREATE TEMPORARY TABLE {{%match_state}} (
                fixture_id INT PRIMARY KEY, phase VARCHAR(20), current_minute INT,
                home_score INT, away_score INT
            ) ENGINE=InnoDB')->execute();
            $db->createCommand()->batchInsert('{{%match_state}}', [
                'fixture_id', 'phase', 'current_minute', 'home_score', 'away_score',
            ], [
                [1, 'NOT_STARTED', 0, 0, 0], [2, 'FIRST_HALF', 37, 1, 0],
                [3, 'HALF_TIME', 45, 1, 1], [4, 'FINISHED', 90, 3, 2],
            ])->execute();
            $before = $db->createCommand('SELECT * FROM {{%match_state}} ORDER BY fixture_id')->queryAll();
            $migration = new \m261110_120000_add_match_tick_timeline(['db' => $db, 'compact' => true]);
            $migration->safeUp();
            $rows = $db->createCommand('SELECT tick_sequence, next_tick_at FROM {{%match_state}} ORDER BY fixture_id')->queryAll();
            self::assertSame([0, 0, 0, 0], array_column($rows, 'tick_sequence'));
            self::assertSame([null, null, null, null], array_column($rows, 'next_tick_at'));
            $indexes = $db->createCommand("SHOW INDEX FROM {{%match_state}} WHERE Key_name = 'idx_match_state_next_tick'")->queryAll();
            self::assertSame(['next_tick_at', 'fixture_id'], array_column($indexes, 'Column_name'));
            $db->createCommand()->update('{{%match_state}}', [
                'tick_sequence' => 1, 'next_tick_at' => 1794312005,
            ], ['fixture_id' => 1])->execute();
            $migration->safeDown();
            self::assertSame($before, $db->createCommand('SELECT * FROM {{%match_state}} ORDER BY fixture_id')->queryAll());
        } finally {
            $db->createCommand('DROP TEMPORARY TABLE IF EXISTS {{%match_state}}')->execute();
            $db->close();
        }
    }

    public function testInternalTimelineCannotBeMassAssigned(): void
    {
        $state = new MatchState();
        self::assertFalse($state->isAttributeSafe('tick_sequence'));
        self::assertFalse($state->isAttributeSafe('next_tick_at'));
    }
}
