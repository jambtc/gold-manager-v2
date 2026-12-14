<?php

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var int $youthCount */
/** @var int $readyScouts */

use yii\helpers\Url;

$this->title = Yii::t('app', 'Youth Academy');
?>

<div class="page-header mb-4 d-flex align-items-center justify-content-between">
    <div>
        <h1 class="h3 mb-0"><?= Yii::t('app', 'Youth Academy') ?> <span class="badge bg-warning text-dark ms-1" style="font-size:.65em"><?= Yii::t('app', 'Primavera') ?></span></h1>
        <p class="text-secondary small mb-0"><?= Yii::t('app', 'Young talents in development') ?></p>
    </div>
    <div class="gm-card h-100 d-flex flex-column align-items-center justify-content-center py-4 text-center" style="border:1px solid var(--border)">
        <div style="font-size:2rem;margin-bottom:.5rem">💰</div>
        <div class="fw-black text-gold" style="font-size:1.4rem">€<?= number_format((int) $team->academy_budget, 0, ',', '.') ?></div>
        <div class="text-muted-gm small mt-1"><?= Yii::t('app', 'Academy budget') ?></div>
    </div>
</div>


<div class="row g-3">
    <div class="col-md-3">
        <a href="<?= Url::to(['/academy/roster']) ?>" class="text-decoration-none">
            <div class="gm-card h-100 d-flex flex-column align-items-center justify-content-center py-4 text-center" style="cursor:pointer;transition:.15s;border:1px solid var(--border)">
                <div style="font-size:2rem;margin-bottom:.5rem">🧒</div>
                <div class="fw-black text-white" style="font-size:2rem"><?= $youthCount ?>/18</div>
                <div class="text-muted-gm small mt-1"><?= Yii::t('app', 'Youth Roster') ?></div>
            </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="<?= Url::to(['/academy/scouting']) ?>" class="text-decoration-none">
            <div class="gm-card h-100 d-flex flex-column align-items-center justify-content-center py-4 text-center" style="cursor:pointer;transition:.15s;border:1px solid var(--border)">
                <div style="font-size:2rem;margin-bottom:.5rem">🔭</div>
                <div class="fw-black text-white" style="font-size:2rem">
                    <?= Yii::t('app', 'Scouting') ?>
                    <?php if ($readyScouts > 0): ?>
                        <span class="badge bg-warning text-dark ms-1" style="font-size:.6em"><?= $readyScouts ?> ✓</span>
                    <?php endif; ?>
                </div>
                <div class="text-muted-gm small mt-1"><?= Yii::t('app', 'Scout & sign talents') ?></div>
            </div>
        </a>
    </div>
    <div class="col-md-3">
        <a href="<?= Url::to(['/academy/matches']) ?>" class="text-decoration-none">
            <div class="gm-card h-100 d-flex flex-column align-items-center justify-content-center py-4 text-center" style="cursor:pointer;transition:.15s;border:1px solid var(--border)">
                <div style="font-size:2rem;margin-bottom:.5rem">🏆</div>
                <div class="fw-black text-white" style="font-size:2rem"><?= Yii::t('app', 'Primavera') ?></div>
                <div class="text-muted-gm small mt-1"><?= Yii::t('app', 'Primavera League') ?></div>
            </div>
        </a>
    </div>

    <div class="col-md-3">
        <a href="<?= Url::to(['/standing/youth']) ?>" class="text-decoration-none">
            <div class="gm-card h-100 d-flex flex-column align-items-center justify-content-center py-4 text-center" style="cursor:pointer;transition:.15s;border:1px solid var(--border)">
                <div style="font-size:2rem;margin-bottom:.5rem">📊</div>
                <div class="fw-black text-white" style="font-size:2rem"><?= Yii::t('app', 'Standings') ?></div>
                <div class="text-muted-gm small mt-1"><?= Yii::t('app', 'Primavera league table') ?></div>
            </div>
        </a>
    </div>
</div>