<?php

declare(strict_types=1);

namespace app\commands;

use app\components\ReputationService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SIP-0101 reputation and rivalry commands.
 */
final class ReputationController extends Controller
{
    /**
     * Rebuilds manager reputation snapshots and club rivalry scores.
     *
     * Usage: ./yii reputation/rebuild
     */
    public function actionRebuild(): int
    {
        $result = ReputationService::rebuildAll();
        $this->stdout("Reputation rebuild completed: {$result['managers']} manager(s), {$result['rivalries']} club rivalries, {$result['manager_rivalries']} manager rivalries, {$result['news']} news item(s)\n");

        return ExitCode::OK;
    }
}
