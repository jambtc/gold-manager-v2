<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var string $content */

use yii\helpers\Html;

// SIP-0223: a deliberately minimal, self-contained public layout for shared result pages.
// No app assets, no auth chrome — light and crawler-friendly. Open Graph tags come from the
// view via registerMetaTag and are emitted by $this->head().
\app\assets\ShareLayoutAsset::register($this);
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="<?= Yii::$app->language ?>">
<head>
    <meta charset="<?= Yii::$app->charset ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f59e0b">
    <link rel="icon" type="image/svg+xml" href="<?= Yii::getAlias('@web/img/favicon.svg') ?>">
    <title><?= Html::encode($this->title) ?></title>
    <?php $this->head() ?>
</head>
<body>
<?php $this->beginBody() ?>
    <div class="gm-share-wrap">
        <div class="gm-brand">
            <img src="<?= Yii::getAlias('@web/img/icon-192.png') ?>" alt="Gold Manager">
            <span>GOLD MANAGER</span>
        </div>
        <?= $content ?>
    </div>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
