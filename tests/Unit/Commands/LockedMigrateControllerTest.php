<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\LockedMigrateController;
use Codeception\Test\Unit;
use Yii;

final class LockedMigrateControllerTest extends Unit
{
    private const LOCK_NAME = 'gm.migrate';

    public function testRunActionAcquiresAndReleasesTheLock(): void
    {
        $controller = new LockedMigrateController('migrate', Yii::$app);

        $exitCode = $controller->runAction('history', ['1']);

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            1,
            (int) Yii::$app->db->createCommand('SELECT IS_FREE_LOCK(:lock)', [':lock' => self::LOCK_NAME])->queryScalar(),
            'the lock must be released once the action finishes'
        );
    }

    public function testContendedLockFailsWithoutRunningTheAction(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/test_db.php';
        // Codeception shares PDOs between Yii connections; contention needs a real second session.
        $other = new \PDO($config['dsn'], $config['username'], $config['password']);
        $this->assertNotSame(
            (int) Yii::$app->db->createCommand('SELECT CONNECTION_ID()')->queryScalar(),
            (int) $other->query('SELECT CONNECTION_ID()')->fetchColumn()
        );

        $historyBefore = (int) Yii::$app->db->createCommand('SELECT COUNT(*) FROM {{%migration}}')->queryScalar();

        try {
            $acquire = $other->prepare('SELECT GET_LOCK(?, 0)');
            $acquire->execute([self::LOCK_NAME]);
            $this->assertSame(1, (int) $acquire->fetchColumn(), 'test setup: the other session must actually hold the lock');

            $controller = new LockedMigrateController('migrate', Yii::$app);
            $controller->lockTimeoutSeconds = 1;

            $exitCode = $controller->runAction('up', []);

            $this->assertSame(75, $exitCode, 'a contended lock must fail with a non-zero, distinct exit code');
            $this->assertSame(
                $historyBefore,
                (int) Yii::$app->db->createCommand('SELECT COUNT(*) FROM {{%migration}}')->queryScalar(),
                'migrate/up must never run while the lock is held by someone else'
            );
        } finally {
            $release = $other->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([self::LOCK_NAME]);
        }
    }
}
