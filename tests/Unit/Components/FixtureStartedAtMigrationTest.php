<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use Yii;
use yii\db\Connection;

final class FixtureStartedAtMigrationTest extends \Codeception\Test\Unit
{
    public function testBackfillAndRollbackNeverRescheduleFixtures(): void
    {
        /** @var Connection $db */
        $db = Yii::createObject(require dirname(__DIR__, 3) . '/config/test_db.php');
        $db->tablePrefix = 'sip286_';
        $this->assertSame('gold_manager_test', $db->createCommand('SELECT DATABASE()')->queryScalar());
        require_once dirname(__DIR__, 3) . '/migrations/m261014_160000_add_fixture_started_at.php';
        try {
            $db->createCommand('CREATE TEMPORARY TABLE {{%fixture}} (id INT PRIMARY KEY, status INT, match_date INT)')->execute();
            $db->createCommand('CREATE TEMPORARY TABLE {{%match_event}} (id INT PRIMARY KEY, fixture_id INT, type VARCHAR(30), created_at INT)')->execute();
            $db->createCommand()->batchInsert('{{%fixture}}', ['id', 'status', 'match_date'], [
                [1, 2, 100], [2, 1, 200], [3, 2, 300], [4, 0, 400], [5, 2, 500], [6, 2, 600],
            ])->execute();
            $db->createCommand()->batchInsert('{{%match_event}}', ['id', 'fixture_id', 'type', 'created_at'], [
                [1, 1, 'kickoff', 110], [2, 2, 'kickoff', 210],
                [3, 3, 'kickoff', 310], [4, 3, 'kickoff', 311],
                [5, 4, 'kickoff', 410], [6, 5, 'pre_match', 490], [7, 6, 'kickoff', 0],
            ])->execute();
            $migration = new \m261014_160000_add_fixture_started_at(['db' => $db, 'compact' => true]);
            $migration->safeUp();
            $rows = $db->createCommand('SELECT id, match_date, started_at FROM {{%fixture}} ORDER BY id')->queryAll();
            $this->assertSame([110, 210, null, null, null, null], array_column($rows, 'started_at'));
            $this->assertSame([100, 200, 300, 400, 500, 600], array_column($rows, 'match_date'));
            $migration->safeDown();
            $this->assertCount(6, $db->createCommand('SELECT id, match_date FROM {{%fixture}}')->queryAll());
            $this->assertSame([], $db->createCommand("SHOW COLUMNS FROM {{%fixture}} LIKE 'started_at'")->queryAll());
        } finally {
            $db->createCommand('DROP TEMPORARY TABLE IF EXISTS {{%match_event}}, {{%fixture}}')->execute();
            $db->close();
        }
    }
}
