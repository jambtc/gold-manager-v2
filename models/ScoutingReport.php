<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;
use yii\behaviors\TimestampBehavior;

/**
 * @property int $id
 * @property int $team_id
 * @property int $player_id
 * @property string $revealed_talent
 * @property int $potential_score
 * @property string $report_text
 * @property string $status
 * @property int $ready_at
 * @property int $scout_eff
 * @property int $created_at
 * @property Player|null $player
 */
class ScoutingReport extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_READY = 'ready';
    public const STATUS_ARCHIVED = 'dismissed';

    public static function tableName(): string { return '{{%scouting_report}}'; }

    public function behaviors(): array
    {
        return [
            [
                'class' => TimestampBehavior::class,
                'updatedAtAttribute' => false,
            ],
        ];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'player_id'], 'required'],
            [['team_id', 'player_id', 'potential_score', 'ready_at', 'scout_eff', 'created_at'], 'integer'],
            [['report_text'], 'string'],
            [['status'], 'string', 'max' => 10],
            [['revealed_talent'], 'string', 'max' => 50],
        ];
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
}
