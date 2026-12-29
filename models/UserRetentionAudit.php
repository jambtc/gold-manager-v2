<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0159 / SIP-0161: audit trail for retention/deletion actions.
 *
 * @property int $id
 * @property int $user_id
 * @property string $action
 * @property string|null $reason
 * @property int|null $scheduled_deletion_at
 * @property int $performed_at
 * @property string|null $metadata_json
 * @property int $created_at
 *
 * @property User|null $user
 */
class UserRetentionAudit extends ActiveRecord
{
    public const ACTION_NOTICE_SENT          = 'notice_sent';
    public const ACTION_LOGIN_RESCUED        = 'login_rescued';
    public const ACTION_ACTIVITY_RESCUED     = 'activity_rescued';
    public const ACTION_DELETED              = 'deleted';
    public const ACTION_SKIPPED_EXEMPT       = 'skipped_exempt';
    public const ACTION_SKIPPED_GENERATED    = 'skipped_generated';
    public const ACTION_ACCESS_LOG_DELETED   = 'access_log_deleted';
    public const ACTION_ACCESS_LOG_ANON      = 'access_log_anonymized';
    public const ACTION_DELETION_REQUESTED   = 'deletion_requested';
    public const ACTION_DELETION_CANCELLED   = 'deletion_cancelled';

    public static function tableName(): string
    {
        return '{{%user_retention_audit}}';
    }

    public function rules(): array
    {
        return [
            [['user_id', 'action', 'performed_at'], 'required'],
            [['user_id', 'scheduled_deletion_at', 'performed_at', 'created_at'], 'integer'],
            [['action'], 'string', 'max' => 32],
            [['reason'], 'string', 'max' => 20],
            [['metadata_json'], 'string'],
        ];
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public static function log(int $userId, string $action, ?string $reason = null, ?int $scheduledDeletionAt = null, array $metadata = []): void
    {
        $row = new self();
        $row->user_id = $userId;
        $row->action = $action;
        $row->reason = $reason;
        $row->scheduled_deletion_at = $scheduledDeletionAt;
        $row->performed_at = time();
        $row->metadata_json = $metadata !== [] ? json_encode($metadata) : null;
        $row->created_at = time();
        $row->save(false);
    }
}
