<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0100: a single unlocked achievement for a manager.
 *
 * @property int      $id
 * @property int      $user_id
 * @property string   $code
 * @property int      $season 0 for permanent achievements, season number for seasonal achievements
 * @property int      $unlocked_at
 */
class ManagerAchievement extends ActiveRecord
{
    public static function tableName(): string { return '{{%manager_achievement}}'; }

    public function rules(): array
    {
        return [
            [['user_id', 'code', 'unlocked_at'], 'required'],
            [['user_id', 'unlocked_at'], 'integer'],
            [['season'], 'integer', 'allowArray' => false],
            [['code'], 'string', 'max' => 60],
        ];
    }
}
