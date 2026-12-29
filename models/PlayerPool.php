<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $player_id
 * @property int $asking_fee
 * @property int $salary_ask  € per season (canonical unit, matches Contract::salary)
 * @property int $available_since
 * @property int $expires_at
 * @property int $is_flash  SIP-0104: 1 = flash opportunity (short-window)
 *
 * @property Player|null $player
 */
class PlayerPool extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%player_pool}}';
    }

    public function rules(): array
    {
        return [
            [['player_id', 'asking_fee', 'salary_ask', 'available_since', 'expires_at'], 'required'],
            [['player_id', 'asking_fee', 'salary_ask', 'available_since', 'expires_at', 'is_flash'], 'integer'],
        ];
    }

    /** SIP-0302: no club can bid less than the asking fee. */
    public function minimumBid(): int
    {
        return max(1, (int) $this->asking_fee);
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
}
