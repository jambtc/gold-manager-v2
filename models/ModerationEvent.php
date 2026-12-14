<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * SIP-0207 Phase 1b — a deduplicated, admin-actionable record of a blocked UGC attempt.
 *
 * @property int         $id
 * @property int|null    $user_id
 * @property int|null    $team_id
 * @property string      $field           team_name | stadium_name | chat
 * @property string      $reason          too_short | too_long | bad_format | blocklist
 * @property string      $category        length | format | offensive
 * @property string|null $matched_term
 * @property string      $attempted_value
 * @property string      $dedup_key
 * @property int         $occurrences
 * @property string      $status          pending | confirmed | dismissed
 * @property int|null    $resolved_by
 * @property int|null    $resolved_at
 * @property int         $created_at
 * @property int         $updated_at
 */
class ModerationEvent extends ActiveRecord
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_DISMISSED = 'dismissed';

    public static function tableName(): string
    {
        return '{{%moderation_event}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function getUser(): \yii\db\ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    public function getTeam(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }
}
