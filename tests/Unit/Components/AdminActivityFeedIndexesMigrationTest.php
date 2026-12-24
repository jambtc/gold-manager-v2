<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use Yii;
use yii\db\Migration;

/**
 * Hotfix regression: the php container's entrypoint and the deploy workflow
 * both call `migrate/up` around the same boot. Before the migration lock
 * (LockedMigrateController) existed, that race let both calls see this
 * migration as pending and both try to create the same index, failing with
 * "Duplicate key name". safeUp/safeDown must tolerate being called again on
 * an index that is already there (or already gone).
 */
final class AdminActivityFeedIndexesMigrationTest extends \Codeception\Test\Unit
{
    public function testSafeUpAndSafeDownAreIdempotent(): void
    {
        require_once Yii::getAlias('@app/migrations/m261223_140000_add_admin_activity_feed_indexes.php');

        $migration = Yii::createObject([
            'class' => 'm261223_140000_add_admin_activity_feed_indexes',
            'db' => 'db',
        ]);
        $this->assertInstanceOf(Migration::class, $migration);

        // Test DB already ran this migration once via the normal migrate/up;
        // re-running safeUp on top of that is exactly the race scenario.
        $migration->safeUp();
        $migration->safeUp();

        $this->assertNotEmpty(
            Yii::$app->db->createCommand(
                "SHOW INDEX FROM {{%orchestrator_run}} WHERE Key_name = 'idx-orchestrator_run-started_at-id'"
            )->queryAll(),
            'safeUp must leave the index in place after two calls, not error on the second'
        );

        $migration->safeDown();
        $migration->safeDown();

        $this->assertSame(
            [],
            Yii::$app->db->createCommand(
                "SHOW INDEX FROM {{%orchestrator_run}} WHERE Key_name = 'idx-orchestrator_run-started_at-id'"
            )->queryAll(),
            'safeDown must leave the index gone after two calls, not error on the second'
        );

        // Restore: the rest of the suite (and other tests in this run) expect
        // the index the normal migrate/up already put there.
        $migration->safeUp();
    }
}
