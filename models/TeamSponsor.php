<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\db\ActiveRecord;
use yii\db\Expression;

/**
 * @property int $id
 * @property int $team_id
 * @property int $sponsor_id
 * @property int $signed_at
 * @property int $ends_at
 * @property string $status
 * @property Sponsor|null $sponsor
 * @property Team|null $team
 */
class TeamSponsor extends ActiveRecord
{
    public const STATUS_OFFERED = 'offered';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_TERMINATED = 'terminated';

    /**
     * Issue #79: a proposal lasts hours and a signed contract a season, but a proposal
     * nobody accepted also ends as STATUS_EXPIRED. An expired row whose window is this
     * short was a lapsed proposal, not a contract.
     */
    public const LAPSED_OFFER_MAX_WINDOW = 7 * 86400;

    /** Query condition for proposals that lapsed without being accepted. */
    public static function lapsedOfferCondition(): array
    {
        return ['and',
            ['status' => self::STATUS_EXPIRED],
            ['<=', new Expression('ends_at - signed_at'), self::LAPSED_OFFER_MAX_WINDOW],
        ];
    }

    public function isLapsedOffer(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            && (int) $this->ends_at - (int) $this->signed_at <= self::LAPSED_OFFER_MAX_WINDOW;
    }

    /** History label: a lapsed proposal is not an expired contract. */
    public function historyStatusLabel(): string
    {
        if ($this->isLapsedOffer()) {
            return Yii::t('app', 'Proposal lapsed');
        }

        return match ($this->status) {
            self::STATUS_ACTIVE => Yii::t('app', 'Active'),
            self::STATUS_EXPIRED => Yii::t('app', 'Expired'),
            self::STATUS_TERMINATED => Yii::t('app', 'Terminated'),
            default => Yii::t('app', 'Proposal'),
        };
    }

    public static function tableName(): string
    {
        return '{{%team_sponsor}}';
    }

    public function rules(): array
    {
        return [
            [['team_id', 'sponsor_id', 'signed_at', 'ends_at'], 'required'],
            [['team_id', 'sponsor_id', 'signed_at', 'ends_at'], 'integer'],
            [['status'], 'string', 'max' => 20],
            [['status'], 'default', 'value' => self::STATUS_ACTIVE],
            [['status'], 'in', 'range' => [self::STATUS_OFFERED, self::STATUS_ACTIVE, self::STATUS_EXPIRED, self::STATUS_TERMINATED]],
        ];
    }

    public function getSponsor()
    {
        return $this->hasOne(Sponsor::class, ['id' => 'sponsor_id']);
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}
