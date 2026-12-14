<?php

declare(strict_types=1);

namespace app\commands;

use app\components\CupCompetitionService;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Json;

/** Operational commands for SIP-0214 knockout cups. */
final class CupController extends Controller
{
    public function actionProgress(): int
    {
        $this->stdout(Json::encode(CupCompetitionService::progressAll()) . PHP_EOL);
        return ExitCode::OK;
    }
}
