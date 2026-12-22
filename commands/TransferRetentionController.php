<?php

declare(strict_types=1);

namespace app\commands;

use app\components\TransferRetentionService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SIP-0311: prunes resolved transfer-market rows past the retention window.
 */
final class TransferRetentionController extends Controller
{
    public bool $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun']);
    }

    /**
     * Usage: ./yii transfer-retention/prune-expired [--dryRun=1]
     */
    public function actionPruneExpired(): int
    {
        $result = TransferRetentionService::pruneExpired($this->dryRun);

        $this->stdout(sprintf(
            "%sprune-expired: transfersDeleted=%d offersDeleted=%d\n",
            $this->dryRun ? '[dry-run] ' : '',
            $result['transfersDeleted'],
            $result['offersDeleted']
        ));

        return ExitCode::OK;
    }
}
