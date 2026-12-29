<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0176: LLM-generated decision for a CPU-managed team.
 *
 * @property int    $id
 * @property int    $team_id
 * @property string      $decision_type
 * @property string      $payload_json
 * @property string|null $rationale
 * @property int         $season
 * @property int         $expires_at
 * @property int|null    $executed_at
 * @property int         $apply_attempts
 * @property string|null $apply_error
 * @property string      $apply_status
 * @property int|null    $next_apply_at
 * @property int         $created_at
 *
 * @property Team|null $team
 */
class CpuAiDecision extends ActiveRecord
{
    public const TYPE_FORMATION           = 'formation';
    public const TYPE_TRAINING            = 'training';
    public const TYPE_TRANSFER_BUY        = 'transfer_buy';
    public const TYPE_TRANSFER_SELL       = 'transfer_sell';
    public const TYPE_AUCTION_BID         = 'auction_bid';
    public const TYPE_STAFF_FIRE          = 'staff_fire';
    public const TYPE_STAFF_HIRE_ROLE     = 'staff_hire_role';
    public const TYPE_SPONSOR_BID         = 'sponsor_bid';
    public const TYPE_CAPTAIN_SET         = 'captain_set';
    public const TYPE_CONTRACT_RENEW      = 'contract_renew';
    public const TYPE_CONTRACT_TERMINATE  = 'contract_terminate';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    /** SIP-0300: valid decision with nothing to act on; closed without retries. */
    public const STATUS_SKIPPED = 'skipped';

    public static function tableName(): string
    {
        return '{{%cpu_ai_decision}}';
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}
