<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * Append-only audit events for actions not represented by canonical domain logs.
 *
 * @property int $id
 * @property string $category
 * @property string $event_type
 * @property string $severity
 * @property string $source
 * @property int|null $source_id
 * @property int|null $actor_user_id
 * @property int|null $team_id
 * @property int|null $fixture_id
 * @property string $title
 * @property string|null $details
 * @property string|null $metadata_json
 * @property int $created_at
 */
final class AdminActivityLog extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%admin_activity_log}}';
    }

    public function rules(): array
    {
        return [
            [['category', 'event_type', 'severity', 'source', 'title', 'created_at'], 'required'],
            [['source_id', 'actor_user_id', 'team_id', 'fixture_id', 'created_at'], 'integer'],
            [['details', 'metadata_json'], 'string'],
            [['category'], 'string', 'max' => 32],
            [['event_type'], 'string', 'max' => 80],
            [['severity'], 'in', 'range' => ['info', 'success', 'warning', 'error']],
            [['source'], 'string', 'max' => 40],
            [['title'], 'string', 'max' => 160],
        ];
    }
}
