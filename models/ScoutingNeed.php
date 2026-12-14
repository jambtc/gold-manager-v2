<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $team_id
 * @property string $position
 * @property int $min_ovr
 * @property int $created_at
 */
class ScoutingNeed extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%scouting_need}}';
    }

    public function rules(): array
    {
        return [
            [['team_id', 'position', 'created_at'], 'required'],
            [['team_id', 'min_ovr', 'created_at'], 'integer'],
            [['min_ovr'], 'integer', 'min' => 0, 'max' => 99],
            [['min_ovr'], 'default', 'value' => 0],
            [['position'], 'string', 'max' => 3],
            [['position'], 'in', 'range' => ['ANY', 'GK', 'DF', 'MF', 'WG', 'FW']],
        ];
    }
}
