<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var int $playerWagesWeekly */
/** @var int $staffWagesWeekly */
/** @var int $totalWagesWeekly */
/** @var float $weeklyStadiumIncome */
/** @var string $stadiumIncomeBasis 'home' | 'away' | 'none': next league match the stadium estimate is based on */
/** @var float $weeklySponsorIncome */
/** @var bool $hasActiveSponsor */
/** @var int $weeklyTvRights */
/** @var int $weeklyAmenityIncome */
/** @var int $stadiumMaintenance */
/** @var int $infrastructureMaintenance */
/** @var int $actualIncome */
/** @var int $actualExpenses */
/** @var app\models\TeamWageDue|null $wageDue */

use app\assets\EconomyIndexAsset;
use yii\helpers\Html;
use yii\helpers\Url;

EconomyIndexAsset::register($this);

$this->title = Yii::t('app', 'Financial Balance');
$this->params['breadcrumbs'][] = $this->title;

// SIP-0172: weekly maintenance (stadium + infrastructures) is part of fixed expenses.
$totalExpenses = $totalWagesWeekly + $stadiumMaintenance + $infrastructureMaintenance;
$totalIncome = $weeklyStadiumIncome + $weeklySponsorIncome + $weeklyTvRights + $weeklyAmenityIncome;
$netBalance = $totalIncome - $totalExpenses;
$cashBalance = (int) $team->budget;
$academyBudget = (int) $team->academy_budget;
$debtWarning = $cashBalance < 0;
$actualNet = $actualIncome - $actualExpenses;
// Issue #86: the projection names its real basis instead of assuming a home match and a sponsor.
$stadiumBasisNote = match ($stadiumIncomeBasis) {
    'home' => Yii::t('app', 'Stadium: next league match at home, 70% attendance.'),
    'away' => Yii::t('app', 'Stadium: no gate receipts, the next league match is away.'),
    default => Yii::t('app', 'Stadium: no league match scheduled.'),
};
$sponsorBasisNote = $hasActiveSponsor
    ? Yii::t('app', 'Sponsor: active contract.')
    : Yii::t('app', 'Sponsor: none active.');
?>

<div class="economy-index">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm"><?= Yii::t('app', 'Cash flow analysis and weekly projections. Cash balance, academy budget and weekly flow are separate.') ?></p>
        </div>
        <div class="text-end text-gold">
            <small class="d-block text-muted-gm"><?= Yii::t('app', 'Cash balance') ?></small>
            <span class="h2 fw-bold <?= $cashBalance < 0 ? 'text-danger' : '' ?>">€<?= number_format($cashBalance, 0, ',', '.') ?></span>
            <div class="text-muted-gm small mt-1">
                <?= Yii::t('app', 'Academy budget') ?>:
                <span class="text-white">€<?= number_format($academyBudget, 0, ',', '.') ?></span>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <?php if ($debtWarning): ?>
            <?php /* SIP-0307 lotto 7: with cash below zero the debt warning is the dominant zone (red: a risk to fix, not an opportunity), linking straight to the Bank. */ ?>
            <div class="col-12">
                <section class="economy-alert">
                    <div class="economy-alert-icon" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill"></i></div>
                    <div class="economy-alert-text">
                        <h2><?= Yii::t('app', 'Liquidity alert active') ?></h2>
                        <p><?= Yii::t('app', 'Cash balance is below zero. Fix liquidity before spending more: consider a loan or cut fixed expenses.') ?></p>
                    </div>
                    <div class="economy-alert-actions">
                        <a href="<?= Url::to(['/bank/index']) ?>" class="btn btn-gold"><i class="bi bi-bank me-1"></i><?= Yii::t('app', 'Go to Bank') ?></a>
                        <a href="<?= Url::to(['/economy/movements']) ?>" class="btn btn-outline-gold"><?= Yii::t('app', 'View movements') ?></a>
                    </div>
                </section>
            </div>
        <?php endif ?>

        <?php if ($wageDue !== null):
            /* SIP-0317: the manager pays the player wages within 48 hours; paying on time lifts morale. */
            $dueAmount = (int) $wageDue->amount;
            $dueAmountLabel = '€' . number_format($dueAmount, 0, ',', '.');
            $canPayWages = $cashBalance >= $dueAmount; ?>
            <div class="col-12">
                <section class="economy-alert is-wages" aria-labelledby="wage-due-title">
                    <div class="economy-alert-icon" aria-hidden="true"><i class="bi bi-cash-coin"></i></div>
                    <div class="economy-alert-text">
                        <h2 id="wage-due-title"><?= Html::encode(Yii::t('app', 'Player wages due: {amount}', ['amount' => $dueAmountLabel])) ?></h2>
                        <p><?= Html::encode(Yii::t('app', 'Pay by {date} to lift squad morale. After that the wages are charged automatically and morale drops.', ['date' => date('d/m H:i', (int) $wageDue->due_at)])) ?></p>
                        <?php if (!$canPayWages): ?>
                            <p class="economy-alert-note"><?= Html::encode(Yii::t('app', 'Cash balance is not enough to pay now.')) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="economy-alert-actions">
                        <?= Html::beginForm(['/economy/pay-wages'], 'post') ?>
                        <?= Html::submitButton('<i class="bi bi-check2-circle me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Pay now')), [
                            'class' => 'btn btn-gold',
                            'disabled' => !$canPayWages,
                            'data-gm-confirm' => Yii::t('app', 'Pay {amount} of player wages now?', ['amount' => $dueAmountLabel]),
                        ]) ?>
                        <?= Html::endForm() ?>
                    </div>
                </section>
            </div>
        <?php endif ?>

        <div class="col-12">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="gm-card h-100">
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Cash balance') ?></div>
                        <div class="h3 mb-0 <?= $cashBalance < 0 ? 'text-danger' : 'text-success' ?>">€<?= number_format($cashBalance, 0, ',', '.') ?></div>
                        <div class="text-muted-gm small mt-2"><?= Yii::t('app', 'Real club cash. Separate from weekly cash flow.') ?></div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="gm-card h-100">
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Weekly cash flow') ?></div>
                        <div class="h3 mb-0 <?= $netBalance >= 0 ? 'text-success' : 'text-danger' ?>">
                            <?= Html::encode(\app\models\TeamTransaction::formatAmount((int) $netBalance)) ?>
                        </div>
                        <div class="text-muted-gm small mt-2"><?= Yii::t('app', 'Estimated income minus weekly expenses.') ?></div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="gm-card h-100">
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Debt warning') ?></div>
                        <div class="h3 mb-0 <?= $debtWarning ? 'text-danger' : 'text-success' ?>">
                            <?= $debtWarning ? Yii::t('app', 'Active') : Yii::t('app', 'Clear') ?>
                        </div>
                        <div class="text-muted-gm small mt-2">
                            <?= $debtWarning
                                ? Yii::t('app', 'Club cash is below zero. Fix liquidity before spending more.')
                                : Yii::t('app', 'No debt warning on current cash balance.') ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Summary Card -->
        <div class="col-12">
<?php /* SIP-0236: keep the card on the theme surface (no grey gradient override). */ ?>
            <div class="gm-card">
                <div class="row text-center align-items-center">
                    <div class="col-md-4 border-end border-secondary">
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'WEEKLY PROJECTION') ?></div>
                        <div class="h3 mb-0 <?= $netBalance >= 0 ? 'text-success' : 'text-danger' ?>">
                            <?= Html::encode(\app\models\TeamTransaction::formatAmount((int) $netBalance)) ?>
                        </div>
                    </div>
                    <div class="col-md-8 text-md-start ps-md-5">
                        <p class="text-muted-gm small mb-0">
                            <?= Yii::t('app', 'Based on current wages and estimated revenues, weekly cash flow is') ?> <?= $netBalance >= 0 ? '<span class="text-success fw-bold">' . Yii::t('app', 'Positive') . '</span>' : '<span class="text-danger fw-bold">' . Yii::t('app', 'Negative') . '</span>' ?>.
                            <?= Html::encode($stadiumBasisNote) ?> <?= Html::encode($sponsorBasisNote) ?>
                            <?= Yii::t('app', 'Cash balance and academy budget are separate ledgers.') ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Actual (last 7 days), from the real budget ledger -->
        <div class="col-12">
            <div class="gm-card">
                <div class="row text-center align-items-center">
                    <div class="col-md-4 border-end border-secondary">
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'ACTUAL (LAST 7 DAYS)') ?></div>
                        <div class="h3 mb-0 <?= $actualNet >= 0 ? 'text-success' : 'text-danger' ?>">
                            <?= Html::encode(\app\models\TeamTransaction::formatAmount((int) $actualNet)) ?>
                        </div>
                    </div>
                    <div class="col-md-8 text-md-start ps-md-5">
                        <p class="text-muted-gm small mb-1">
                            <?= Yii::t('app', 'Real ledger movements on the budget wallet over the last 7 days') ?>:
                            <span class="text-success fw-bold"><?= Yii::t('app', 'Income') ?> €<?= number_format($actualIncome, 0, ',', '.') ?></span>
                            · <span class="text-danger fw-bold"><?= Yii::t('app', 'Expenses') ?> €<?= number_format($actualExpenses, 0, ',', '.') ?></span>
                        </p>
                        <p class="text-muted-gm small mb-0">
                            <?= Yii::t('app', 'This is the actual cash flow recorded in') ?> <a href="<?= Url::to(['/economy/movements']) ?>"><?= Yii::t('app', 'movements') ?></a>,
                            <?= Yii::t('app', 'compare it with the weekly projection above.') ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Income -->
        <div class="col-md-6">
            <div class="gm-card h-100">
                <h3 class="h5 mb-4 text-white"><i class="bi bi-arrow-down-left text-success"></i> <?= Yii::t('app', 'Estimated Revenue (Week)') ?></h3>
                <ul class="attribute-list">
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Stadium Revenue (Est.)') ?>
                            <?php if ($stadiumIncomeBasis !== 'home'): ?><small class="d-block"><?= Html::encode($stadiumIncomeBasis === 'away' ? Yii::t('app', 'Next league match is away') : Yii::t('app', 'No league match scheduled')) ?></small><?php endif ?>
                        </span>
                        <span class="text-white fw-bold">€<?= number_format($weeklyStadiumIncome, 0, ',', '.') ?></span>
                    </li>
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Official Sponsor') ?>
                            <?php if (!$hasActiveSponsor): ?><small class="d-block"><a href="<?= Url::to(['/sponsor/index']) ?>" class="text-gold"><?= Yii::t('app', 'No active sponsor') ?></a></small><?php endif ?>
                        </span>
                        <span class="text-white fw-bold">€<?= number_format($weeklySponsorIncome, 0, ',', '.') ?></span>
                    </li>
                    <li>
                        <span class="text-muted-gm">📺 <?= Yii::t('app', 'TV Rights') ?></span>
                        <span class="text-white fw-bold">€<?= number_format($weeklyTvRights, 0, ',', '.') ?></span>
                    </li>
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Stadium Amenities') ?></span>
                        <span class="text-white fw-bold">€<?= number_format($weeklyAmenityIncome, 0, ',', '.') ?></span>
                    </li>
                    <li class="border-top border-secondary mt-3 pt-3">
                        <span class="text-white fw-bold"><?= Yii::t('app', 'Total Revenue') ?></span>
                        <span class="text-success h5 mb-0">€<?= number_format($totalIncome, 0, ',', '.') ?></span>
                    </li>
                </ul>
            </div>
        </div>

        <!-- Expenses -->
        <div class="col-md-6">
            <div class="gm-card h-100">
                <h3 class="h5 mb-4 text-white"><i class="bi bi-arrow-up-right text-danger"></i> <?= Yii::t('app', 'Fixed Expenses (Week)') ?></h3>
                <ul class="attribute-list">
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Player Wages') ?></span>
                        <span class="text-white fw-bold">€<?= number_format($playerWagesWeekly, 0, ',', '.') ?></span>
                    </li>
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Staff Wages') ?></span>
                        <span class="text-white fw-bold">€<?= number_format($staffWagesWeekly, 0, ',', '.') ?></span>
                    </li>
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Stadium Maintenance') ?></span>
                        <span class="text-white fw-bold">€<?= number_format($stadiumMaintenance, 0, ',', '.') ?></span>
                    </li>
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Infrastructure Maintenance') ?></span>
                        <span class="text-white fw-bold">€<?= number_format($infrastructureMaintenance, 0, ',', '.') ?></span>
                    </li>
                    <li class="border-top border-secondary mt-3 pt-3">
                        <span class="text-white fw-bold"><?= Yii::t('app', 'Total Expenses') ?></span>
                        <span class="text-danger h5 mb-0">€<?= number_format($totalExpenses, 0, ',', '.') ?></span>
                    </li>
                </ul>
            </div>
        </div>
    </div>

    <!-- Health Check -->
    <div class="gm-card mt-4 border-<?= $netBalance >= 0 ? 'success' : 'warning' ?>">
        <h4 class="h6 text-<?= $netBalance >= 0 ? 'success' : 'warning' ?> mb-3"><?= Yii::t('app', 'Financial Health Check') ?></h4>
        <?php
        // Bug fix 2026-12-10: the red segment used to be a fixed 50% width
        // whenever there were any expenses, regardless of the ratio, so the
        // bar looked almost full red even at a ratio of 0.03. A single bar
        // now scales with the ratio (1.0 == healthy == half-full) and its
        // color reflects whether the club is above or below that threshold.
        $healthRatio = $totalExpenses > 0 ? $totalIncome / $totalExpenses : 0;
        $healthBarWidth = min(100, $healthRatio * 50);
        $healthBarColor = $healthRatio >= 1.0 ? 'bg-success' : 'bg-danger';
        ?>
        <div class="progress bg-dark mb-3" style="height: 10px;">
            <div class="progress-bar <?= $healthBarColor ?>" style="width: <?= $healthBarWidth ?>%"></div>
        </div>
        <p class="small text-muted-gm mb-0">
            <?= Yii::t('app', 'The ratio of income to expenses is') ?> <?= round($healthRatio, 2) ?>.
            <?= Yii::t('app', 'A value above 1.0 indicates a financially sustainable club.') ?>
        </p>
    </div>
</div>
