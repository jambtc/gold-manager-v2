<?php

declare(strict_types=1);

/**
 * SIP-0279: card edificio estratta da index.php per essere condivisa con
 * stadium/view.php (ampliamenti stadio) — stesso markup, stessi bottoni
 * che POSTano alle route generiche club-infrastructure/build|demolish|repair|complete-demolition.
 *
 * @var yii\web\View $this
 * @var app\models\ClubInfrastructure $building
 * @var app\models\Team $team
 * @var int $season
 */

use app\models\ClubInfrastructure;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Json;

$type     = (string) $building->type;
$label    = ClubInfrastructure::getLabel($type);
$icon     = ClubInfrastructure::getIcon($type);
$desc     = ClubInfrastructure::getDescription($type);
$maxLevel = ClubInfrastructure::getMaxLevel($type);
$level    = (int) $building->level;
$isMax    = $building->isAtMaxLevel();
$upgradeGroup = Team::upgradeGroupForType($type);
$upgradesLeft = $team->seasonUpgradesRemaining($season, $upgradeGroup);
$upgradeCap = Team::upgradeGroupCap($upgradeGroup);
$isBuilding   = $building->isUnderConstruction();
$isDemolishing = $building->isDemolishing();
$isDemolReady  = $building->isDemolitionComplete();
$nextCost = $building->nextUpgradeCost();
$nextDays = $building->nextUpgradeDays();
$nextLvl  = $building->nextLevel();
$formId   = 'frmBuild_' . $type;
$demolishFormId = 'frmDemolish_' . $building->id;
$repairFormId = 'frmRepair_' . $building->id;
$isMortgaged = $building->isMortgaged();
$refund = $building->demolitionRefund();
$refundRate = (int) round(ClubInfrastructure::demolitionRefundRate() * 100);
$demolishDays    = $building->demolitionDays();
$demolishConfirm = Yii::t('app', 'Demolish {name} from level {old} to {new}? Demolition takes {days} day(s). Refund {rate}%: €{amount} collected at completion.', [
    'name'   => $label,
    'old'    => $level,
    'new'    => max(0, $level - 1),
    'days'   => $demolishDays,
    'rate'   => $refundRate,
    'amount' => number_format($refund, 0, ',', '.'),
]);
?>
<div class="col-lg-6">
    <div class="gm-card h-100 d-flex flex-column">

        <!-- Header -->
        <div class="d-flex align-items-center gap-3 mb-3">
            <div style="width:44px;height:44px;flex-shrink:0;display:flex;align-items:center;justify-content:center;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.2);border-radius:.6rem">
                <i class="bi <?= $icon ?> text-gold fs-5"></i>
            </div>
            <div class="flex-grow-1 min-w-0">
                <div class="fw-bold text-white"><?= Html::encode($label) ?></div>
                <div style="font-size:.72rem;color:var(--text-secondary)"><?= $desc ?></div>
            </div>
            <div style="text-align:right;flex-shrink:0">
                <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase">Lv</div>
                <div style="font-size:1.4rem;font-weight:900;color:<?= $isMax ? 'var(--gold)' : '#fff' ?>;line-height:1"><?= $level ?><span style="font-size:.8rem;color:var(--text-secondary)">/<?= $maxLevel ?></span></div>
            </div>
        </div>

        <!-- Level progress dots -->
        <div style="display:flex;gap:.3rem;margin-bottom:1rem">
            <?php for ($i = 1; $i <= $maxLevel; $i++): ?>
            <div style="flex:1;height:4px;border-radius:2px;background:<?= $i <= $level ? 'var(--gold)' : 'rgba(255,255,255,.1)' ?>"></div>
            <?php endfor; ?>
        </div>

        <!-- Construction progress -->
        <?php if ($isBuilding): ?>
        <div style="background:rgba(255,165,0,.07);border:1px solid rgba(245,158,11,.25);border-radius:.5rem;padding:.8rem;margin-bottom:1rem">
            <div style="font-size:.7rem;color:var(--gold);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.4rem">
                <i class="bi bi-cone-striped me-1"></i><?= Yii::t('app', 'Works in progress') ?>
            </div>
            <div class="progress mb-1" style="height:6px;background:rgba(255,255,255,.08);border-radius:3px">
                <div class="progress-bar" style="width:<?= $building->constructionProgressPct() ?>%;background:var(--gold);border-radius:3px"></div>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:.7rem;color:var(--text-secondary)">
                <span><?= $building->constructionProgressPct() ?>%</span>
                <span><?= $building->constructionDaysLeft() ?> giorni</span>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($isDemolishing): ?>
        <div style="background:rgba(239,68,68,.07);border:1px solid rgba(239,68,68,.25);border-radius:.5rem;padding:.8rem;margin-bottom:1rem">
            <div style="font-size:.7rem;color:var(--accent-red);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.4rem">
                <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Demolition in progress') ?>
            </div>
            <div class="progress mb-1" style="height:6px;background:rgba(255,255,255,.08);border-radius:3px">
                <div class="progress-bar bg-danger" style="width:<?= $building->demolitionProgressPct() ?>%;border-radius:3px"></div>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:.7rem;color:var(--text-secondary)">
                <span><?= $building->demolitionProgressPct() ?>%</span>
                <span><?= $building->demolitionDaysLeft() ?> <?= Yii::t('app', 'days left') ?></span>
            </div>
        </div>
        <?php elseif ($isDemolReady): ?>
        <div style="background:rgba(34,197,94,.08);border:1px solid rgba(34,197,94,.3);border-radius:.5rem;padding:.65rem;font-size:.76rem;color:#22c55e;font-weight:700;margin-bottom:1rem">
            <i class="bi bi-check-circle me-1"></i><?= Yii::t('app', 'Demolition complete — collect refund') ?>
            · €<?= number_format($refund, 0, ',', '.') ?>
        </div>
        <?php endif; ?>

        <?php if ($isMortgaged): ?>
        <div class="mb-3" style="background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.25);border-radius:.5rem;padding:.65rem;font-size:.76rem;color:var(--accent-red);font-weight:700">
            <i class="bi bi-lock me-1"></i><?= Yii::t('app', 'Mortgaged') ?>
        </div>
        <?php endif; ?>

        <!-- SIP-0164: condition, failure & repair -->
        <?php if ($level > 0): ?>
        <div class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-1" style="font-size:.72rem">
                <span class="text-muted-gm"><?= Yii::t('app', 'Condition') ?></span>
                <span class="fw-bold" style="color:<?= $building->condition >= 50 ? 'var(--accent-green)' : 'var(--accent-red)' ?>"><?= (int) $building->condition ?>%</span>
            </div>
            <div class="progress" style="height:6px;background:rgba(255,255,255,.08);border-radius:3px">
                <div class="progress-bar" style="width:<?= (int) $building->condition ?>%;background:<?= $building->condition >= 50 ? 'var(--accent-green)' : 'var(--accent-red)' ?>;border-radius:3px"></div>
            </div>
        </div>

        <?php if ($building->failure_active): ?>
        <div class="mb-3" style="background:rgba(239,68,68,.08);border:1px solid var(--accent-red);border-radius:.5rem;padding:.65rem;font-size:.76rem;color:var(--accent-red);font-weight:700">
            <i class="bi bi-exclamation-triangle me-1"></i><?= Yii::t('app', 'Failure! {name} is damaged and underperforming until repaired.', ['name' => $label]) ?>
        </div>
        <?= Html::beginForm(['club-infrastructure/repair', 'id' => $building->id], 'post', ['id' => $repairFormId]) ?>
        <?= Html::endForm() ?>
        <?php if ($team->budget >= $building->repairCost()): ?>
        <button type="button" class="btn btn-gold w-100 btn-sm fw-bold mb-3"
                onclick="window.gmConfirm('<?= Yii::t('app', 'Repair for €{amount}', ['amount' => number_format($building->repairCost(), 0, ',', '.')]) ?>?').then(function(ok){if(ok)document.getElementById('<?= $repairFormId ?>').submit();})">
            <i class="bi bi-wrench-adjustable me-1"></i><?= Yii::t('app', 'Repair for €{amount}', ['amount' => number_format($building->repairCost(), 0, ',', '.')]) ?>
        </button>
        <?php else: ?>
        <button class="btn btn-outline-secondary w-100 btn-sm fw-bold mb-3" disabled><?= Yii::t('app', 'Insufficient budget') ?></button>
        <?php endif; ?>
        <?php elseif ($building->maintenance_unpaid_weeks > 0): ?>
        <div class="mb-3" style="background:rgba(245,158,11,.08);border:1px solid var(--gold);border-radius:.5rem;padding:.6rem;font-size:.72rem;color:var(--gold)">
            <i class="bi bi-exclamation-circle me-1"></i><?= Yii::t('app', 'Maintenance unpaid: condition is dropping.') ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <div class="mt-auto">
            <?php if ($isMax): ?>
            <div class="text-center py-2" style="font-size:.78rem;color:var(--gold);font-weight:700">
                <i class="bi bi-check-circle me-1"></i><?= Yii::t('app', 'Maximum level reached') ?>
            </div>
            <?php elseif ($isBuilding): ?>
            <button class="btn btn-outline-secondary w-100 btn-sm fw-bold" disabled>
                <i class="bi bi-cone-striped me-1"></i><?= Yii::t('app', 'Under construction') ?>
            </button>
            <?php elseif ($upgradesLeft <= 0): ?>
            <button type="button" class="btn btn-outline-secondary w-100 btn-sm fw-bold" disabled
                    title="<?= Html::encode(Yii::t('app', 'Season upgrade limit reached for this group (max {max} per season).', ['max' => $upgradeCap])) ?>">
                <i class="bi bi-lock me-1"></i>0/<?= $upgradeCap ?>
            </button>
            <?php else: ?>
            <div class="d-flex justify-content-between align-items-center mb-2" style="font-size:.75rem;color:var(--text-secondary)">
                <span><i class="bi bi-arrow-up-circle me-1"></i>Lv <?= $nextLvl ?></span>
                <span><i class="bi bi-clock me-1"></i><?= $nextDays ?> giorni</span>
                <span style="color:<?= $team->budget >= $nextCost ? 'var(--accent-green)' : 'var(--accent-red)' ?>;font-weight:700">€<?= number_format($nextCost, 0, ',', '.') ?></span>
            </div>
            <?php if ($team->budget >= $nextCost): ?>
            <?= Html::beginForm(['club-infrastructure/build', 'type' => $type], 'post', ['id' => $formId]) ?>
            <?= Html::endForm() ?>
            <button type="button" class="btn btn-gold w-100 btn-sm fw-bold"
                    onclick="window.gmConfirm('Spendere €<?= number_format($nextCost, 0, ',', '.') ?> per costruire <?= Html::encode($label) ?> Lv <?= $nextLvl ?>? Completa in <?= $nextDays ?> giorni.').then(function(ok){if(ok)document.getElementById('<?= $formId ?>').submit();})">
                <i class="bi bi-hammer me-1"></i><?= Yii::t('app', 'Start construction') ?>
            </button>
            <?php else: ?>
            <button class="btn btn-outline-secondary w-100 btn-sm fw-bold" disabled>
                <?= Yii::t('app', 'Insufficient budget') ?>
                <span style="color:var(--accent-red);font-size:.7rem;display:block;font-weight:400">-€<?= number_format($nextCost - $team->budget, 0, ',', '.') ?></span>
            </button>
            <?php endif; ?>
            <?php endif; ?>

            <?php if ($level > 0): ?>
            <div class="mt-2">
                <?= Html::beginForm(['club-infrastructure/demolish', 'id' => $building->id], 'post', ['id' => $demolishFormId]) ?>
                <?= Html::endForm() ?>
                <?php if ($isDemolReady): ?>
                    <?php $completeDemolFormId = 'frmCompleteDemol_' . $building->id; ?>
                    <?= Html::beginForm(['club-infrastructure/complete-demolition', 'id' => $building->id], 'post', ['id' => $completeDemolFormId]) ?>
                    <?= Html::endForm() ?>
                    <button type="button" class="btn btn-success w-100 btn-sm fw-bold"
                            onclick="document.getElementById('<?= Html::encode($completeDemolFormId) ?>').submit()">
                        <i class="bi bi-cash-coin me-1"></i><?= Yii::t('app', 'Collect refund') ?> · €<?= number_format($refund, 0, ',', '.') ?>
                    </button>
                <?php elseif ($isDemolishing): ?>
                    <button class="btn btn-outline-secondary w-100 btn-sm fw-bold" disabled>
                        <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Demolition in progress') ?>
                        (<?= $building->demolitionDaysLeft() ?> <?= Yii::t('app', 'days') ?>)
                    </button>
                <?php elseif ($isBuilding): ?>
                    <button class="btn btn-outline-secondary w-100 btn-sm fw-bold" disabled>
                        <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Demolition blocked during construction') ?>
                    </button>
                <?php elseif ($isMortgaged): ?>
                    <button class="btn btn-outline-secondary w-100 btn-sm fw-bold" disabled>
                        <i class="bi bi-lock me-1"></i><?= Yii::t('app', 'Demolition blocked by mortgage') ?>
                    </button>
                <?php else: ?>
                    <button type="button" class="btn btn-outline-danger w-100 btn-sm fw-bold"
                            onclick="window.gmConfirm(<?= Html::encode(Json::htmlEncode($demolishConfirm)) ?>).then(function(ok){if(ok)document.getElementById('<?= Html::encode($demolishFormId) ?>').submit();})">
                        <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Demolish') ?> · €<?= number_format($refund, 0, ',', '.') ?>
                    </button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

    </div>
</div>
