<?php

declare(strict_types=1);

namespace app\commands;

use Yii;
use yii\console\controllers\MigrateController;

/**
 * Hotfix: the php container's entrypoint runs `migrate/up` at boot, and the
 * deploy workflow runs `migrate/up` again right after `docker compose up -d`
 * without waiting for the first one to finish. Yii's migration runner takes
 * no lock of its own and MySQL does not roll back DDL already executed, so
 * two concurrent `migrate/up` calls can both see the same migration as
 * pending and both try to apply it (e.g. "Duplicate key name").
 *
 * This controller wraps every migrate action in a MySQL named lock
 * (GET_LOCK), so a second concurrent invocation waits for the first to
 * finish instead of racing it. Once the first run has applied the
 * migration, the second one acquires the lock, runs, and finds nothing left
 * to do ("No new migrations").
 */
class LockedMigrateController extends MigrateController
{
    private const LOCK_NAME = 'gm.migrate';

    /** Overridable in tests so a contended-lock test does not block for real. */
    public int $lockTimeoutSeconds = 600;

    /**
     * @param string $id
     * @param array<int|string,mixed> $params
     */
    public function runAction($id, $params = []): int
    {
        $db = Yii::$app->db;
        $acquired = (bool) $db->createCommand(
            'SELECT GET_LOCK(:name, :timeout)',
            [':name' => self::LOCK_NAME, ':timeout' => $this->lockTimeoutSeconds]
        )->queryScalar();

        if (!$acquired) {
            $this->stderr(sprintf(
                "Could not acquire the migration lock ('%s') within %d seconds -- another migrate is running or stuck.\n",
                self::LOCK_NAME,
                $this->lockTimeoutSeconds
            ));
            return 75; // EX_TEMPFAIL-ish: distinct from both 0 (ok) and 1 (generic failure)
        }

        try {
            return parent::runAction($id, $params);
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:name)', [':name' => self::LOCK_NAME])->execute();
        }
    }
}
