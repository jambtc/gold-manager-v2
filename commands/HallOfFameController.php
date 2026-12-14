<?php
declare(strict_types=1);

namespace app\commands;

use app\components\CompetitionHonourService;
use yii\console\Controller;

final class HallOfFameController extends Controller
{
    /** Verified backfill only; default does not write. Usage: hall-of-fame/backfill 0 to apply. */
    public function actionBackfill(bool $dryRun = true): int
    {
        $this->stdout(json_encode(CompetitionHonourService::backfill($dryRun), JSON_THROW_ON_ERROR) . PHP_EOL);
        return 0;
    }
}
