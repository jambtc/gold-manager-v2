<?php

declare(strict_types=1);

namespace app\jobs;

use app\components\ScoutingService;
use Yii;
use yii\base\BaseObject;
use yii\queue\JobInterface;

/**
 * Ranks scouting prospects asynchronously via AI, never inside the match engine.
 */
class RankScoutingProspectsJob extends BaseObject implements JobInterface
{
    public int $teamId;
    public int $limit = 8;

    public function execute($queue): void
    {
        try {
            Yii::$app->db->createCommand('SELECT 1')->execute();
        } catch (\Exception $e) {
            Yii::$app->db->close();
            Yii::$app->db->open();
        }

        if ($this->teamId <= 0) {
            return;
        }

        $count = ScoutingService::rankProspectsForTeam($this->teamId, $this->limit);
        Yii::info("RankScoutingProspectsJob: team #{$this->teamId} ranked {$count} prospects", 'queue');
    }
}
