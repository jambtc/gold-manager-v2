<?php

declare(strict_types=1);

namespace app\components;

use app\models\AdminActivityLog;
use Throwable;
use Yii;

/**
 * Non-blocking writer for admin-only audit events.
 */
final class AdminActivityService
{
    private const ALLOWED_SEVERITIES = ['info', 'success', 'warning', 'error'];

    /**
     * @param array<string,scalar|null> $params
     * @param array{
     *   severity?:string,source?:string,source_id?:int,actor_user_id?:int,
     *   team_id?:int,fixture_id?:int,details?:string,metadata?:array<string,mixed>
     * } $options
     */
    public static function record(
        string $category,
        string $eventType,
        string $titleKey,
        array $params = [],
        array $options = []
    ): void {
        try {
            if (Yii::$app->db->schema->getTableSchema(AdminActivityLog::tableName(), true) === null) {
                return;
            }

            $severity = (string) ($options['severity'] ?? 'info');
            if (!in_array($severity, self::ALLOWED_SEVERITIES, true)) {
                $severity = 'info';
            }

            $model = new AdminActivityLog();
            $model->category = mb_substr($category, 0, 32);
            $model->event_type = mb_substr($eventType, 0, 80);
            $model->severity = $severity;
            $model->source = mb_substr((string) ($options['source'] ?? 'application'), 0, 40);
            $model->source_id = isset($options['source_id']) ? (int) $options['source_id'] : null;
            $model->actor_user_id = isset($options['actor_user_id']) ? (int) $options['actor_user_id'] : null;
            $model->team_id = isset($options['team_id']) ? (int) $options['team_id'] : null;
            $model->fixture_id = isset($options['fixture_id']) ? (int) $options['fixture_id'] : null;
            $model->title = mb_substr(Yii::t('app', $titleKey, $params, 'en-US'), 0, 160);
            $model->details = self::cleanText((string) ($options['details'] ?? ''), 2000);
            $model->metadata_json = self::encodeMetadata($options['metadata'] ?? []);
            $model->created_at = time();
            $model->save(false);
        } catch (Throwable $e) {
            Yii::warning('Admin activity audit skipped: ' . $e->getMessage(), __METHOD__);
        }
    }

    private static function cleanText(string $value, int $limit): ?string
    {
        $value = trim(strip_tags($value));
        return $value === '' ? null : mb_substr($value, 0, $limit);
    }

    /** @param mixed $metadata */
    private static function encodeMetadata($metadata): ?string
    {
        if (!is_array($metadata) || $metadata === []) {
            return null;
        }

        $safe = [];
        foreach (array_slice($metadata, 0, 20, true) as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-z0-9_]{1,40}$/i', $key)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $safe[$key] = is_string($value) ? mb_substr($value, 0, 300) : $value;
            }
        }

        return $safe === [] ? null : json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
