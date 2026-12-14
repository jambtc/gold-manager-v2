<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0129: one spam report by a recipient against a manager_message.
 *
 * @property int $id
 * @property int $message_id
 * @property int $reporter_user_id
 * @property int $created_at
 */
class ManagerMessageReport extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%manager_message_report}}';
    }

    public function rules(): array
    {
        return [
            [['message_id', 'reporter_user_id', 'created_at'], 'required'],
            [['message_id', 'reporter_user_id', 'created_at'], 'integer'],
        ];
    }
}
