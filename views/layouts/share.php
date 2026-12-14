<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var string $content */

use yii\helpers\Html;

// SIP-0223: a deliberately minimal, self-contained public layout for shared result pages.
// No app assets, no auth chrome — light and crawler-friendly. Open Graph tags come from the
// view via registerMetaTag and are emitted by $this->head().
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
    <style>
        :root { color-scheme: dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: linear-gradient(160deg, #0f172a 0%, #1e293b 100%);
            color: #e2e8f0;
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            padding: 1.25rem;
        }
        .gm-share-wrap { width: 100%; max-width: 640px; }
        .gm-brand { text-align: center; margin-bottom: 1.25rem; }
        .gm-brand img { width: 56px; height: 56px; vertical-align: middle; }
        .gm-brand span { font-weight: 800; letter-spacing: .04em; color: #f59e0b; font-size: 1.15rem; margin-left: .5rem; }
        .gm-footer { text-align: center; margin-top: 1.5rem; font-size: .8rem; color: #64748b; }
        .gm-cta {
            display: inline-block; margin-top: 1rem; padding: .7rem 1.6rem;
            background: linear-gradient(135deg, #fbbf24, #f59e0b); color: #0f172a;
            font-weight: 800; text-decoration: none; border-radius: .6rem;
        }
    </style>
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
