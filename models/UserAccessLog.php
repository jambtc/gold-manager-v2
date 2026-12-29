<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0159: login access log (max 180 days retention, then deleted/anonymized).
 *
 * @property int $id
 * @property int $user_id
 * @property int $logged_at
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property int $success
 * @property string|null $failure_reason
 * @property string|null $device_hash
 * @property int|null $anonymized_at
 * @property int|null $deleted_at
 * @property int $created_at
 *
 * @property User|null $user
 */
class UserAccessLog extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%user_access_log}}';
    }

    public function rules(): array
    {
        return [
            [['user_id', 'logged_at'], 'required'],
            [['user_id', 'logged_at', 'anonymized_at', 'deleted_at', 'created_at'], 'integer'],
            [['success'], 'boolean'],
            [['ip_address'], 'string', 'max' => 45],
            [['user_agent'], 'string', 'max' => 255],
            [['failure_reason'], 'string', 'max' => 255],
            [['device_hash'], 'string', 'max' => 64],
        ];
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }
}
