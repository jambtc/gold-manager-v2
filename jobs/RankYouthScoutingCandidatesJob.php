<?php

declare(strict_types=1);

namespace app\jobs;

use app\components\YouthAcademyService;
use Yii;
use yii\base\BaseObject;
use yii\queue\JobInterface;

/** Ranks generated academy candidates outside web and match-engine requests. */
final class RankYouthScoutingCandidatesJob extends BaseObject implements JobInterface
{
    public int $teamId = 0;
    public string $position = '';
    public int $minOverall = 0;
    public int $minPotential = 0;

    public function execute($queue): void
    {
        try {
            Yii::$app->db->createCommand('SELECT 1')->execute();
        } catch (\Throwable) {
            Yii::$app->db->close();
            Yii::$app->db->open();
        }

        if ($this->teamId <= 0) {
            return;
        }

        $count = YouthAcademyService::rankRecruitmentCandidatesForTeam(
            $this->teamId,
            $this->position,
            $this->minOverall,
            $this->minPotential
        );
        Yii::info("RankYouthScoutingCandidatesJob: team #{$this->teamId} selected {$count} candidates", 'queue');
    }
}
