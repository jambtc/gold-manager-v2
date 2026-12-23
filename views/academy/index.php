<?php

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var int $youthCount */
/** @var int $readyScouts */

use app\assets\AcademyIndexAsset;
use yii\helpers\Url;

AcademyIndexAsset::register($this);

$this->title = Yii::t('app', 'Youth Academy');

// SIP-0307 lotto 6: same capacity thresholds as the Youth Roster page (green / gold from 14 / red at 18).
$youthMax = 18;
$youthPct = min(100, (int) round($youthCount / $youthMax * 100));
$youthColor = $youthCount >= $youthMax ? 'var(--accent-red)' : ($youthCount >= 14 ? 'var(--gold)' : 'var(--accent-green)');
$rosterNearCapacity = $youthCount >= 14;
?>

<div class="academy-index">
    <div class="ay-head">
        <div>
            <h1 class="h3 mb-0"><i class="bi bi-mortarboard"></i> <?= Yii::t('app', 'Youth Academy') ?> <span class="badge ay-head-badge ms-1"><?= Yii::t('app', 'Primavera') ?></span></h1>
            <p class="text-secondary small mb-0"><?= Yii::t('app', 'Young talents in development') ?></p>
        </div>
        <div class="gm-card ay-budget">
            <div class="ay-icon"><i class="bi bi-cash-coin"></i></div>
            <div>
                <div class="ay-budget-value">€<?= number_format((int) $team->academy_budget, 0, ',', '.') ?></div>
                <div class="ay-budget-label"><?= Yii::t('app', 'Academy budget') ?></div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-12 col-sm-6 col-md-3">
            <a href="<?= Url::to(['/academy/roster']) ?>" class="text-decoration-none d-block h-100">
                <div class="gm-card ay-tile<?= $rosterNearCapacity ? ' attn' : '' ?>">
                    <div class="ay-icon"><i class="bi bi-people-fill"></i></div>
                    <div class="ay-tile-value"><?= (int) $youthCount ?><span class="ay-tile-max">/<?= $youthMax ?></span></div>
                    <div class="ay-tile-label"><?= Yii::t('app', 'Youth Roster') ?></div>
                    <div class="ay-cap-bar"><span style="width:<?= $youthPct ?>%;background:<?= $youthColor ?>"></span></div>
                </div>
            </a>
        </div>
        <div class="col-12 col-sm-6 col-md-3">
            <a href="<?= Url::to(['/academy/scouting']) ?>" class="text-decoration-none d-block h-100">
                <div class="gm-card ay-tile<?= $readyScouts > 0 ? ' attn' : '' ?>">
                    <div class="ay-icon"><i class="bi bi-binoculars-fill"></i></div>
                    <div class="ay-tile-value ay-tile-title">
                        <?= Yii::t('app', 'Scouting') ?>
                        <?php if ($readyScouts > 0): ?>
                            <span class="ay-ready-badge"><?= (int) $readyScouts ?> ✓</span>
                        <?php endif; ?>
                    </div>
                    <div class="ay-tile-label"><?= Yii::t('app', 'Scout & sign talents') ?></div>
                </div>
            </a>
        </div>
        <div class="col-12 col-sm-6 col-md-3">
            <a href="<?= Url::to(['/academy/matches']) ?>" class="text-decoration-none d-block h-100">
                <div class="gm-card ay-tile">
                    <div class="ay-icon"><i class="bi bi-trophy-fill"></i></div>
                    <div class="ay-tile-value ay-tile-title"><?= Yii::t('app', 'Primavera') ?></div>
                    <div class="ay-tile-label"><?= Yii::t('app', 'Primavera League') ?></div>
                </div>
            </a>
        </div>
        <div class="col-12 col-sm-6 col-md-3">
            <a href="<?= Url::to(['/standing/youth']) ?>" class="text-decoration-none d-block h-100">
                <div class="gm-card ay-tile">
                    <div class="ay-icon"><i class="bi bi-list-ol"></i></div>
                    <div class="ay-tile-value ay-tile-title"><?= Yii::t('app', 'Standings') ?></div>
                    <div class="ay-tile-label"><?= Yii::t('app', 'Primavera league table') ?></div>
                </div>
            </a>
        </div>
    </div>
</div>
