<?php

declare(strict_types=1);

namespace app\commands;

use app\components\NarrativeNewsService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SIP-0102 narrative/news generation commands.
 */
final class NarrativeController extends Controller
{
    /**
     * Generates one contextual narrative news item per human manager when possible.
     *
     * Usage: ./yii narrative/generate-daily-news
     */
    public function actionGenerateDailyNews(): int
    {
        $result = NarrativeNewsService::generateForAllManagers();
        $this->stdout("Narrative news generated: {$result['generated']} generated, {$result['skipped']} skipped\n");

        return ExitCode::OK;
    }
}
