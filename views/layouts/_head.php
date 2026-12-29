<?php

declare(strict_types=1);

/** @var yii\web\View $this */

use app\assets\AppAsset;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

AppAsset::register($this);

// Bootstrap Icons — local copy (no CDN)
$this->registerLinkTag(['rel' => 'stylesheet', 'href' => Yii::getAlias('@web/css/bootstrap-icons.css')]);

$this->registerCsrfMetaTags();
$this->registerMetaTag(['charset' => Yii::$app->charset], 'charset');
$this->registerMetaTag(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1'], 'viewport');

if (!empty($this->params['meta_description'])) {
    $metaDescription = (string) $this->params['meta_description'];
    $this->registerMetaTag(['name' => 'description', 'content' => $metaDescription], 'description');

    // Issue #102: canonical address and the preview shown when the page is shared.
    $canonicalUrl = (string) ($this->params['canonical_url'] ?? Url::canonical());
    $shareTitle = in_array((string) $this->title, ['', Yii::$app->name], true)
        ? Yii::$app->name
        : $this->title . ' | ' . Yii::$app->name;
    $shareImage = Url::to('@web/img/og-card.png', true);
    $this->registerLinkTag(['rel' => 'canonical', 'href' => $canonicalUrl], 'canonical');
    $this->registerMetaTag(['property' => 'og:type', 'content' => 'website'], 'og:type');
    $this->registerMetaTag(['property' => 'og:site_name', 'content' => Yii::$app->name], 'og:site_name');
    $this->registerMetaTag(['property' => 'og:title', 'content' => $shareTitle], 'og:title');
    $this->registerMetaTag(['property' => 'og:description', 'content' => $metaDescription], 'og:description');
    $this->registerMetaTag(['property' => 'og:url', 'content' => $canonicalUrl], 'og:url');
    $this->registerMetaTag(['property' => 'og:image', 'content' => $shareImage], 'og:image');
    $this->registerMetaTag(['property' => 'og:image:width', 'content' => '1200'], 'og:image:width');
    $this->registerMetaTag(['property' => 'og:image:height', 'content' => '630'], 'og:image:height');
    $this->registerMetaTag(['name' => 'twitter:card', 'content' => 'summary_large_image'], 'twitter:card');
    $this->registerMetaTag(['name' => 'twitter:title', 'content' => $shareTitle], 'twitter:title');
    $this->registerMetaTag(['name' => 'twitter:description', 'content' => $metaDescription], 'twitter:description');
    $this->registerMetaTag(['name' => 'twitter:image', 'content' => $shareImage], 'twitter:image');
}

// Pagine di accesso e registrazione: fuori dai motori di ricerca, così non prendono il posto della home.
$noindexRoutes = ['site/login', 'site/register', 'site/forgot-password', 'site/reset-password', 'site/pending'];
if (in_array(Yii::$app->controller?->route, $noindexRoutes, true)) {
    $this->registerMetaTag(['name' => 'robots', 'content' => 'noindex, nofollow'], 'robots');
}

$this->registerLinkTag(['rel' => 'icon', 'type' => 'image/svg+xml', 'href' => Yii::getAlias('@web/img/favicon.svg')]);
$this->registerLinkTag(['rel' => 'icon', 'type' => 'image/png', 'sizes' => '32x32', 'href' => Yii::getAlias('@web/img/favicon-32.png')]);
$this->registerLinkTag(['rel' => 'shortcut icon', 'href' => Yii::getAlias('@web/img/favicon.ico')]);
$this->registerLinkTag(['rel' => 'apple-touch-icon', 'href' => Yii::getAlias('@web/img/apple-touch-icon.png')]);
$this->registerLinkTag(['rel' => 'manifest', 'href' => Yii::getAlias('@web/manifest.json')]);
$this->registerMetaTag(['name' => 'theme-color', 'content' => '#f59e0b'], 'theme-color');
$this->registerMetaTag(['name' => 'mobile-web-app-capable', 'content' => 'yes'], 'mobile-web-app');
$this->registerMetaTag(['name' => 'apple-mobile-web-app-capable', 'content' => 'yes'], 'apple-mobile');
$this->registerMetaTag(['name' => 'apple-mobile-web-app-status-bar-style', 'content' => 'black-translucent'], 'apple-status');
/* SW registration is handled by web/bundles/layout/pwa.js (SIP-0136) */
?>
<?php $pageTitle = (string) $this->title; ?>
<title><?= Html::encode($pageTitle === '' || $pageTitle === Yii::$app->name ? Yii::$app->name : $pageTitle . ' | ' . Yii::$app->name) ?></title>
<?php if (!empty($this->params['json_ld']) && is_array($this->params['json_ld'])): ?>
<?= Html::script(Json::htmlEncode($this->params['json_ld']), ['type' => 'application/ld+json']) ?>
<?php endif; ?>
<?php $this->head() ?>
