<?php

declare(strict_types=1);

/** @var yii\web\View $this */

use app\components\AdminNavigation;
use yii\helpers\Html;
use yii\helpers\Url;

// SIP-0307 lot 13: grouped side menu on every admin page, with the counters of the queues to work through.
$controller = Yii::$app->controller;
$current = $controller !== null
    ? AdminNavigation::currentRoute($controller->id . '/' . ($controller->action->id ?? ''))
    : null;
$counts = AdminNavigation::counts();
?>
<nav class="ad-side" id="ad-side" aria-label="<?= Html::encode(Yii::t('app', 'Admin sections')) ?>">
    <?php foreach (AdminNavigation::groups() as $group): ?>
    <h2><?= Html::encode($group['label']) ?></h2>
        <?php foreach ($group['items'] as $item):
            $isCurrent = $item['route'] === $current;
            $counter = $item['count'] ?? null;
            $n = $counter !== null ? ($counts[$counter] ?? 0) : 0;
        ?>
    <a href="<?= Url::to(['/' . $item['route']]) ?>"<?= $isCurrent ? ' class="current" aria-current="page"' : '' ?>>
        <i class="bi <?= Html::encode($item['icon']) ?>" aria-hidden="true"></i><?= Html::encode($item['label']) ?>
        <?php if ($n > 0): ?><span class="cnt <?= AdminNavigation::tone($counter) ?>"><?= $n > 99 ? '99+' : $n ?></span><?php endif; ?>
    </a>
        <?php endforeach; ?>
    <?php endforeach; ?>
</nav>
