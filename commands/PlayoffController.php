<?php

declare(strict_types=1);

namespace app\commands;

use app\components\CrossSeriesPlayoffService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SIP-0158: cross-series champions playoff commands.
 */
final class PlayoffController extends Controller
{
    /**
     * Generates pending cross-series playoffs for all eligible tier+country groups.
     *
     * Usage: ./yii playoff/generate
     */
    public function actionGenerate(): int
    {
        $result = CrossSeriesPlayoffService::generateAllPending();
        $this->stdout("Playoff generati: {$result['generated']}, saltati: {$result['skipped']}\n");
        return ExitCode::OK;
    }

    /**
     * Processes completed playoff fixtures and awards winners.
     *
     * Usage: ./yii playoff/process
     */
    public function actionProcess(): int
    {
        $result = CrossSeriesPlayoffService::processCompletedPlayoffs();
        $this->stdout("Playoff processati: {$result['processed']}, premi assegnati: {$result['awarded']}\n");
        return ExitCode::OK;
    }
}
