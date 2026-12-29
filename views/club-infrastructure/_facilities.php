<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\ClubInfrastructure[] $buildings */

use app\components\FormatHelper;
use app\components\SeasonHelper;
use app\models\ClubInfrastructure;
use app\models\Team;
use yii\helpers\Html;

$bonuses = ClubInfrastructure::getTeamBonuses((int)$team->id);

// SIP-0254: upgrade rimanenti per gruppo, questa stagione.
$season       = SeasonHelper::currentSeason();
$facRemaining = $team->seasonUpgradesRemaining($season, Team::UPGRADE_GROUP_FACILITY);
$acaRemaining = $team->seasonUpgradesRemaining($season, Team::UPGRADE_GROUP_ACADEMY);
?>

<section class="py-2 mt-4" id="club-facilities" style="scroll-margin-top:7rem">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <h2 class="h5 fw-bold mb-0">
            <i class="bi bi-buildings text-gold me-2"></i><?= Yii::t('app', 'Club Infrastructure') ?>
        </h2>
        <div class="d-flex align-items-center gap-3">
            <span class="fw-bold" style="font-size:.9rem;color:var(--accent-green)">
                <i class="bi bi-cash-stack me-1"></i>€<?= number_format((float)$team->budget, 0, ',', '.') ?>
            </span>
            <span style="font-size:.75rem;color:var(--text-secondary)"><?= Html::encode($team->name) ?></span>
        </div>
    </div>

    <!-- SIP-0254: upgrade stagionali rimanenti per gruppo -->
    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php
        $upgradeBadge = static function (string $label, int $left, int $cap): string {
            $color = $left > 0 ? 'var(--accent-green)' : 'var(--accent-red)';
            return '<span class="badge" style="font-size:.72rem;background:rgba(255,255,255,.05);border:1px solid var(--border);color:var(--text-secondary)">'
                . '<i class="bi bi-arrow-up-circle me-1"></i>' . Html::encode($label) . ': '
                . '<span class="fw-bold" style="color:' . $color . '">' . $left . '</span> / ' . $cap
                . ' ' . Yii::t('app', 'this season') . '</span>';
        };
        echo $upgradeBadge(Yii::t('app', 'Technical facilities'), $facRemaining, Team::MAX_FACILITY_UPGRADES);
        echo $upgradeBadge(Yii::t('app', 'Academy area'), $acaRemaining, Team::MAX_ACADEMY_UPGRADES);
        ?>
    </div>

    <!-- Active bonuses summary -->
    <div class="gm-card mb-4">
        <div class="row g-3 text-center">
            <div class="col-6 col-md-3">
                <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.3rem"><?= Yii::t('app', 'Training bonus') ?></div>
                <div style="font-size:1.2rem;font-weight:900;color:var(--accent-green)">+<?= round(($bonuses['staffMod']) * 100, 1) ?>%</div>
            </div>
            <div class="col-6 col-md-3">
                <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.3rem"><?= Yii::t('app', 'Daily freshness') ?></div>
                <div style="font-size:1.2rem;font-weight:900;color:var(--accent-blue)">+<?= FormatHelper::dec($bonuses['freshBonus']) ?>/<?= Yii::t('app', 'd') ?></div>
            </div>
            <div class="col-6 col-md-3">
                <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.3rem"><?= Yii::t('app', 'Injury recovery') ?></div>
                <div style="font-size:1.2rem;font-weight:900;color:var(--accent-red)">-<?= round(((float) $bonuses['medicalRecoveryPct']) * 100) ?>%</div>
            </div>
            <div class="col-6 col-md-3">
                <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.3rem"><?= Yii::t('app', 'Talent growth') ?></div>
                <div style="font-size:1.2rem;font-weight:900;color:var(--gold)">+<?= round(((float) $bonuses['talentGrowthMod'] - 1.0) * 100) ?>%</div>
            </div>
        </div>
    </div>

    <!-- Building cards -->
    <div class="row g-4">
        <?php foreach ($buildings as $building): ?>
            <?= $this->render('_building_card', ['building' => $building, 'team' => $team, 'season' => $season]) ?>
        <?php endforeach; ?>
    </div>
</section>
