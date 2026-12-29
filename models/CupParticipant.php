<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $cup_id
 * @property int $team_id
 * @property int|null $source_competition_id
 * @property int $qualification_rank
 * @property int $seed
 * @property int|null $eliminated_round
 * @property int $created_at
 *
 * @property Team|null $team
 */
final class CupParticipant extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%cup_participant}}';
    }

    public function rules(): array
    {
        return [
            [['cup_id', 'team_id', 'seed', 'created_at'], 'required'],
            [['cup_id', 'team_id', 'source_competition_id', 'qualification_rank', 'seed', 'eliminated_round', 'created_at'], 'integer'],
        ];
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}
