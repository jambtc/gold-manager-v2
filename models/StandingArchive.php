<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/** Read-only final league table snapshot for one completed season. */
final class StandingArchive extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%standing_archive}}';
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getCompetition()
    {
        return $this->hasOne(Competition::class, ['id' => 'competition_id']);
    }
}
