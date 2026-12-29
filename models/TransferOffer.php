<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $transfer_id
 * @property int $from_team_id
 * @property int $to_team_id
 * @property int $player_id
 * @property int $offered_fee
 * @property string $status pending|accepted|rejected|withdrawn
 * @property int $created_at
 * @property int $expires_at
 * @property int $updated_at
 * @property string|null $request_id
 * @property string|null $request_source
 *
 * @property Transfer|null $transfer
 * @property Team|null $fromTeam
 * @property Team|null $toTeam
 * @property Player|null $player
 */
class TransferOffer extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_WITHDRAWN = 'withdrawn';

    public static function tableName(): string
    {
        return '{{%transfer_offer}}';
    }

    /**
     * Offers waiting for the team's answer: pending and not expired. The one
     * count shown in the Market badge, the Dashboard and the digest (issue #39).
     */
    public static function pendingIncomingCount(int $teamId, ?int $now = null): int
    {
        return (int) static::find()
            ->where(['to_team_id' => $teamId, 'status' => self::STATUS_PENDING])
            ->andWhere(['>', 'expires_at', $now ?? time()])
            ->count();
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['transfer_id', 'from_team_id', 'to_team_id', 'player_id', 'offered_fee', 'expires_at'], 'required'],
            [['transfer_id', 'from_team_id', 'to_team_id', 'player_id', 'offered_fee', 'created_at', 'expires_at', 'updated_at'], 'integer'],
            [['status'], 'string', 'max' => 20],
            [['request_id'], 'string', 'max' => 96],
            [['request_source'], 'string', 'max' => 24],
            [['status'], 'in', 'range' => [
                self::STATUS_PENDING,
                self::STATUS_ACCEPTED,
                self::STATUS_REJECTED,
                self::STATUS_WITHDRAWN,
            ]],
        ];
    }

    public function getTransfer()
    {
        return $this->hasOne(Transfer::class, ['id' => 'transfer_id']);
    }

    public function getFromTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'from_team_id']);
    }

    public function getToTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'to_team_id']);
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
}
