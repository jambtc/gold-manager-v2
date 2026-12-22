<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * SIP-0129: direct message between two managers.
 *
 * @property int $id
 * @property int $from_user_id
 * @property int $to_user_id
 * @property string|null $subject
 * @property string $body
 * @property int $is_read
 * @property int|null $reply_to_id
 * @property int $report_count
 * @property int $is_flagged
 * @property int $created_at
 */
class ManagerMessage extends ActiveRecord
{
    public const DAILY_LIMIT = 20;
    public const FLAG_THRESHOLD = 3;

    public static function tableName(): string
    {
        return '{{%manager_message}}';
    }

    public function rules(): array
    {
        return [
            [['from_user_id', 'to_user_id', 'body', 'created_at'], 'required'],
            [['from_user_id', 'to_user_id', 'is_read', 'reply_to_id', 'report_count', 'is_flagged', 'created_at'], 'integer'],
            [['subject'], 'string', 'max' => 120],
            [['body'], 'string'],
        ];
    }

    public function getFromUser(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'from_user_id']);
    }

    public function getToUser(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'to_user_id']);
    }

    /**
     * Number of messages sent by $userId since the start of the current day.
     */
    public static function sentToday(int $userId): int
    {
        return (int) self::find()
            ->where(['from_user_id' => $userId])
            ->andWhere(['>=', 'created_at', strtotime('today')])
            ->count();
    }

    /**
     * SIP-0305/SIP-0307: unread badge for the Messaggi nav icon.
     */
    public static function unreadCount(int $userId): int
    {
        return (int) self::find()
            ->where(['to_user_id' => $userId, 'is_read' => 0])
            ->count();
    }
}
