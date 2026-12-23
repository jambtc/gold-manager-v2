<?php

declare(strict_types=1);

/** @var array<int,array<string,mixed>> $jobs */

use yii\helpers\Html;

// Only the class name is shown: unserialize without building objects, so a payload
// in Redis can never run code while the admin reads the queue.
$decode = static function (array $job): string {
    if (empty($job['serialized'])) {
        return '—';
    }
    $raw = base64_decode((string) $job['serialized'], true);
    if ($raw === false) {
        return Yii::t('app', '(not decodable)');
    }
    $obj = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_object($obj)) {
        return Yii::t('app', '(unknown format)');
    }
    $props = (array) $obj;
    return (string) ($props['__PHP_Incomplete_Class_Name'] ?? get_class($obj));
};
?>
<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th>ID</th>
                <th><?= Html::encode(Yii::t('app', 'Job type')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Attempt')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Added')) ?></th>
                <th>TTR</th>
                <th><?= Html::encode(Yii::t('app', 'Delay')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($jobs as $job): $attempt = (int) ($job['attempt'] ?? 0); ?>
            <tr>
                <td class="muted"><?= (int) ($job['id'] ?? 0) ?></td>
                <td><code><?= Html::encode($decode($job)) ?></code></td>
                <td class="c"<?= $attempt > 0 ? ' style="color:#f87171;font-weight:800"' : '' ?>><?= $attempt ?></td>
                <td class="muted"><?= isset($job['pushed_at']) ? date('d/m H:i:s', (int) $job['pushed_at']) : '—' ?></td>
                <td class="muted"><?= isset($job['ttr']) ? (int) $job['ttr'] . 's' : '—' ?></td>
                <td class="muted"><?= isset($job['delay']) ? (int) $job['delay'] . 's' : '—' ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
