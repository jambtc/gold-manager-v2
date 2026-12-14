<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var array<string,mixed> $data */

use app\components\MatchShareService;
use yii\helpers\Html;
use yii\helpers\Url;

$title = MatchShareService::ogTitle($fixture);
$desc  = MatchShareService::ogDescription($fixture);
$canonical = Url::to(['/share/result', 'id' => (int) $fixture->id, 's' => MatchShareService::sign((int) $fixture->id)], true);
$ogImage = Url::to('@web/img/og-card.png', true);
$playUrl = Url::to(['/site/index', 'utm_source' => 'share', 'utm_medium' => 'social', 'utm_campaign' => 'match_result'], true);

$this->title = $title;

// Open Graph + Twitter Card: the rich preview any platform shows when the link is posted.
$this->registerMetaTag(['property' => 'og:type', 'content' => 'website'], 'og:type');
$this->registerMetaTag(['property' => 'og:site_name', 'content' => MatchShareService::APP_NAME], 'og:site_name');
$this->registerMetaTag(['property' => 'og:title', 'content' => $title], 'og:title');
$this->registerMetaTag(['property' => 'og:description', 'content' => $desc], 'og:description');
$this->registerMetaTag(['property' => 'og:url', 'content' => $canonical], 'og:url');
$this->registerMetaTag(['property' => 'og:image', 'content' => $ogImage], 'og:image');
$this->registerMetaTag(['property' => 'og:image:width', 'content' => '1200'], 'og:image:width');
$this->registerMetaTag(['property' => 'og:image:height', 'content' => '630'], 'og:image:height');
$this->registerMetaTag(['name' => 'twitter:card', 'content' => 'summary_large_image'], 'twitter:card');
$this->registerMetaTag(['name' => 'twitter:title', 'content' => $title], 'twitter:title');
$this->registerMetaTag(['name' => 'twitter:description', 'content' => $desc], 'twitter:description');
$this->registerMetaTag(['name' => 'twitter:image', 'content' => $ogImage], 'twitter:image');
$this->registerMetaTag(['name' => 'description', 'content' => $desc], 'description');

$homeWin = $data['homeScore'] > $data['awayScore'];
$awayWin = $data['awayScore'] > $data['homeScore'];
?>
<div style="background:#0f172a;border:1px solid rgba(245,158,11,.3);border-radius:1rem;padding:1.75rem 1.5rem;box-shadow:0 10px 40px rgba(0,0,0,.5);">
    <?php if ($data['competition'] !== ''): ?>
        <div style="text-align:center;color:#94a3b8;font-size:.8rem;letter-spacing:.05em;text-transform:uppercase;margin-bottom:1rem;">
            <?= Html::encode($data['competition']) ?> · <?= Html::encode($data['date']) ?>
        </div>
    <?php endif; ?>

    <div style="display:flex;align-items:center;justify-content:center;gap:1rem;">
        <div style="flex:1;text-align:right;font-weight:700;font-size:1.15rem;color:<?= $homeWin ? '#f59e0b' : '#e2e8f0' ?>;">
            <?= Html::encode((string) $data['homeName']) ?>
        </div>
        <div style="font-weight:800;font-size:2.2rem;color:#fff;white-space:nowrap;">
            <?= (int) $data['homeScore'] ?> <span style="color:#64748b;">–</span> <?= (int) $data['awayScore'] ?>
        </div>
        <div style="flex:1;text-align:left;font-weight:700;font-size:1.15rem;color:<?= $awayWin ? '#f59e0b' : '#e2e8f0' ?>;">
            <?= Html::encode((string) $data['awayName']) ?>
        </div>
    </div>

    <div style="text-align:center;color:#64748b;font-size:.78rem;margin-top:1rem;">
        <?= Html::encode(Yii::t('app', 'Full time')) ?>
    </div>
</div>

<div style="text-align:center;">
    <a class="gm-cta" href="<?= Html::encode($playUrl) ?>"><?= Html::encode(Yii::t('app', 'Play on Gold Manager')) ?></a>
</div>

<div class="gm-footer">
    <?= Html::encode(Yii::t('app', 'Your football management career, matchday after matchday.')) ?>
</div>
