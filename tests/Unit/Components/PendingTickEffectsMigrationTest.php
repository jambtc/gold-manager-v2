<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\MatchState;
use Yii;
use yii\db\Connection;

final class PendingTickEffectsMigrationTest extends \Codeception\Test\Unit
{
    public function testAdditivePlanCannotBeDroppedWhilePending(): void
    {
        /** @var Connection $db */
        $db = Yii::createObject(require dirname(__DIR__, 3) . '/config/test_db.php');
        $db->tablePrefix = 'sip286_effects_';
        self::assertSame('gold_manager_test', $db->createCommand('SELECT DATABASE()')->queryScalar());
        require_once dirname(__DIR__, 3) . '/migrations/m261111_120000_add_pending_tick_effects.php';
        try {
            $db->createCommand('CREATE TEMPORARY TABLE {{%match_state}} (
                fixture_id INT PRIMARY KEY, current_minute INT, home_score INT
            ) ENGINE=InnoDB')->execute();
            $db->createCommand()->insert('{{%match_state}}', [
                'fixture_id' => 1, 'current_minute' => 37, 'home_score' => 2,
            ])->execute();
            $before = $db->createCommand('SELECT * FROM {{%match_state}}')->queryAll();
            $migration = new \m261111_120000_add_pending_tick_effects(['db' => $db, 'compact' => true]);
            $migration->safeUp();
            self::assertNull($db->createCommand('SELECT pending_tick_effects FROM {{%match_state}}')->queryScalar());
            $db->createCommand()->update('{{%match_state}}', ['pending_tick_effects' => '{}'])->execute();
            try {
                $migration->safeDown();
                self::fail('Pending gameplay must prevent rollback');
            } catch (\RuntimeException $error) {
                self::assertSame('Cannot remove pending tick effects before they are consumed', $error->getMessage());
            }
            self::assertSame('{}', $db->createCommand('SELECT pending_tick_effects FROM {{%match_state}}')->queryScalar());
            $db->createCommand()->update('{{%match_state}}', ['pending_tick_effects' => null])->execute();
            self::assertTrue($migration->safeDown());
            self::assertSame($before, $db->createCommand('SELECT * FROM {{%match_state}}')->queryAll());
        } finally {
            $db->createCommand('DROP TEMPORARY TABLE IF EXISTS {{%match_state}}')->execute();
            $db->close();
        }
    }

    public function testPlanCannotBeMassAssigned(): void
    {
        self::assertFalse((new MatchState())->isAttributeSafe('pending_tick_effects'));
    }
}
