<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property int    $loan_id
 * @property int    $team_id
 * @property string $asset_type
 * @property int    $asset_id
 * @property string $asset_label
 * @property int    $asset_market_value
 * @property int    $collateral_value
 * @property float  $ltv
 * @property string $status
 * @property int|null $released_at
 * @property int    $created_at
 * @property int    $updated_at
 */
class BankLoanCollateral extends ActiveRecord
{
    public const STATUS_ACTIVE     = 'active';
    public const STATUS_RELEASED   = 'released';
    /** SIP-0318: pledged asset of a defaulted loan; it can only be sold. */
    public const STATUS_FORECLOSED = 'foreclosed';

    public const ASSET_STADIUM = 'stadium';
    public const ASSET_INFRA   = 'infrastructure';

    public static function tableName(): string { return '{{%bank_loan_collateral}}'; }

    public function behaviors(): array { return [TimestampBehavior::class]; }

    /** Still pledged to a bank: active, or foreclosed after a default (SIP-0318). */
    public static function isAssetMortgaged(int $teamId, string $assetType, int $assetId): bool
    {
        return static::find()
            ->where([
                'team_id'    => $teamId,
                'asset_type' => $assetType,
                'asset_id'   => $assetId,
                'status'     => [self::STATUS_ACTIVE, self::STATUS_FORECLOSED],
            ])
            ->exists();
    }

    /** SIP-0318: foreclosed asset, blocked except for the sale. */
    public static function isAssetForeclosed(int $teamId, string $assetType, int $assetId): bool
    {
        return static::find()
            ->where([
                'team_id'    => $teamId,
                'asset_type' => $assetType,
                'asset_id'   => $assetId,
                'status'     => self::STATUS_FORECLOSED,
            ])
            ->exists();
    }

    /**
     * @return list<self>
     */
    public static function foreclosedForTeam(int $teamId): array
    {
        return array_values(static::find()
            ->where(['team_id' => $teamId, 'status' => self::STATUS_FORECLOSED])
            ->orderBy(['id' => SORT_ASC])
            ->all());
    }
}
