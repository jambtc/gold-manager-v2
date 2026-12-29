<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0158: one team participating in a cross-series playoff.
 *
 * @property int $id
 * @property int $playoff_id
 * @property int $team_id
 * @property int $source_competition_id
 * @property int $seed
 * @property int $regular_points
 * @property int $regular_gd
 * @property int $regular_goals_for
 * @property int $created_at
 *
 * @property Team|null        $team
 * @property Competition|null $sourceCompetition
 */
class CrossSeriesPlayoffParticipant extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%cross_series_playoff_participant}}';
    }

    public function rules(): array
    {
        return [
            [['playoff_id', 'team_id', 'source_competition_id', 'seed'], 'required'],
            [['playoff_id', 'team_id', 'source_competition_id', 'seed', 'regular_points', 'regular_gd', 'regular_goals_for', 'created_at'], 'integer'],
        ];
    }

    public function getTeam(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    public function getSourceCompetition(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Competition::class, ['id' => 'source_competition_id']);
    }
}
