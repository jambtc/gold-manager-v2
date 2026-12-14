<?php

declare(strict_types=1);

namespace app\models;

use RuntimeException;
use yii\db\ActiveRecord;

/**
 * SIP-0224 — generic admin-editable key/value setting (integer values).
 *
 * @property string   $setting_key
 * @property int      $int_value
 * @property int|null $updated_by
 * @property int      $updated_at
 */
class GameSetting extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%game_setting}}';
    }

    /** Read an integer setting, falling back to $default when the key is not stored. */
    public static function getInt(string $key, int $default = 0): int
    {
        $row = static::findOne(['setting_key' => $key]);

        return $row !== null ? (int) $row->int_value : $default;
    }

    /**
     * Upsert an integer setting. Returns true when the stored value actually changed.
     */
    public static function setInt(string $key, int $value, ?int $updatedBy = null): bool
    {
        $row = static::findOne(['setting_key' => $key]);
        if ($row === null) {
            $row = new static();
            $row->setting_key = $key;
        } elseif ((int) $row->int_value === $value) {
            return false;
        }
        $row->int_value = $value;
        $row->updated_by = $updatedBy;
        $row->updated_at = time();
        if (!$row->save(false)) {
            throw new RuntimeException("Unable to persist game setting: {$key}");
        }

        return true;
    }
}
