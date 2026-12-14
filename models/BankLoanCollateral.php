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
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_RELEASED = 'released';

    public const ASSET_STADIUM = 'stadium';
    public const ASSET_INFRA   = 'infrastructure';

    public static function tableName(): string { return '{{%bank_loan_collateral}}'; }

    public function behaviors(): array { return [TimestampBehavior::class]; }

    public static function isAssetMortgaged(int $teamId, string $assetType, int $assetId): bool
    {
        return static::find()
            ->where([
                'team_id'    => $teamId,
                'asset_type' => $assetType,
                'asset_id'   => $assetId,
                'status'     => self::STATUS_ACTIVE,
            ])
            ->exists();
    }
}
