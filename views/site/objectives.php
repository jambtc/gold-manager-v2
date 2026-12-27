<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team|null $team */
/** @var array<string,string> $dailyObjectives */
/** @var string[] $todayProgress */
/** @var int $dailyStreak */
/** @var int $rewardPerMission */
/** @var int $rewardPaidToday */
/** @var string[] $claimableMissions */
/** @var array $weeklyMissions */
/** @var array{paid:int,cap:int,bonus:int,bonus_rewarded:bool} $weeklyRewardSummary */
/** @var array<int,int> $streakRewards */
/** @var \app\models\ManagerAchievement[] $recentAchievements */
/** @var \app\models\ManagerReputation|null $reputation */
/** @var \app\models\BoardMandate|null $activeMandate */
/** @var int|null $mandatePos */
/** @var int $mandateTotal */

use app\assets\SiteObjectivesAsset;
use app\models\ManagerReputation;
use yii\helpers\Html;

SiteObjectivesAsset::register($this);

$this->title = Yii::t('app', 'Objectives & Missions');
$this->params['breadcrumbs'][] = $this->title;

$tierColors = ['easy' => '#4ade80', 'medium' => '#facc15', 'hard' => '#f87171'];
$repColors  = [
    ManagerReputation::TIER_UNKNOWN   => '#94a3b8',
    ManagerReputation::TIER_RISING    => '#60a5fa',
    ManagerReputation::TIER_RELIABLE  => '#4ade80',
    ManagerReputation::TIER_RESPECTED => '#fd7e14',
    ManagerReputation::TIER_ELITE     => '#f59e0b',
];
$repLabels  = [
    ManagerReputation::TIER_UNKNOWN   => Yii::t('app', 'Unknown'),
    ManagerReputation::TIER_RISING    => Yii::t('app', 'Rising'),
    ManagerReputation::TIER_RELIABLE  => Yii::t('app', 'Reliable'),
    ManagerReputation::TIER_RESPECTED => Yii::t('app', 'Respected'),
    ManagerReputation::TIER_ELITE     => Yii::t('app', 'Elite'),
];
$catalogue  = \app\components\AchievementService::catalogue();
// Valori sicuri per la custom property CSS --ob-c (colori da allowlist interna).
$cssColor = static fn (string $c): string => Html::encode('--ob-c:' . $c);
?>

<div class="py-2">

    <div class="ob-head">
        <h1><i class="bi bi-target"></i><?= Yii::t('app', 'Objectives & Missions') ?></h1>
        <?php if ($reputation): ?>
        <?php
        $repColor = $repColors[$reputation->tier] ?? '#94a3b8';
        $repLabel = $repLabels[(string) $reputation->tier] ?? Yii::t('app', 'Unknown');
        ?>
        <span class="ob-rep-badge" style="<?= $cssColor($repColor) ?>">
            <i class="bi bi-award-fill" aria-hidden="true"></i>
            <?= Html::encode(Yii::t('app', '{tier} Manager', ['tier' => $repLabel])) ?> &middot; <?= (int)$reputation->score ?>/100
        </span>
        <?php endif; ?>
    </div>

    <?php /* SIP-0150: mandato del consiglio */ if (!empty($activeMandate)): ?>
        <?php
        $mandateAchieved = $mandatePos !== null && $mandateTotal > 0
            && $activeMandate->isAchieved((int) $mandatePos, (int) $mandateTotal);
        ?>
        <div class="gm-card ob-mandate<?= $mandateAchieved ? ' is-achieved' : '' ?>">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div>
                    <div class="ob-mandate-kicker">
                        <?= Yii::t('app', 'Board mandate') ?> · <?= Yii::t('app', 'Season') ?> <?= (int) $activeMandate->season ?>
                    </div>
                    <div class="fw-bold text-white">
                        <i class="bi <?= $mandateAchieved ? 'bi-check-circle-fill ob-mandate-ok' : 'bi-clipboard-check' ?>" aria-hidden="true"></i>
                        <?= Html::encode($activeMandate->objectiveLabel()) ?>
                    </div>
                    <?php if ($mandatePos !== null): ?>
                        <div class="ob-mandate-pos">
                            <?= Yii::t('app', 'Current position:') ?> <strong><?= (int) $mandatePos ?></strong>/<?= (int) $mandateTotal ?>
                            <?= $mandateAchieved ? ' · ' . Yii::t('app', 'On track') : '' ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="text-end small text-secondary">
                    <div><i class="bi bi-award" aria-hidden="true"></i> +€<?= number_format($activeMandate->budget_bonus, 0, ',', '.') ?></div>
                    <div><i class="bi bi-x-circle" aria-hidden="true"></i> -<?= Html::encode((string) $activeMandate->penalty_pct) ?>% <?= Yii::t('app', 'on failure') ?></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="ob-cols">

        <!-- ── Daily objectives ───────────────────────────────────────── -->
        <div class="gm-card ob-card">
            <h2>
                <i class="bi bi-sun"></i><?= Yii::t('app', 'Daily Objectives') ?>
                <span class="ob-count"><?= count($todayProgress) ?>/<?= count($dailyObjectives) ?></span>
                <?php if ($dailyStreak > 0): ?>
                    <span class="ob-streak" title="<?= Html::encode(Yii::t('app', 'Consecutive days with all missions done')) ?>">
                        🔥 <?= (int) $dailyStreak ?>
                    </span>
                <?php endif; ?>
            </h2>

            <?php $allDone = count($todayProgress) >= count($dailyObjectives); ?>
            <?php // #89: the list stays visible while a completed mission is still to be claimed. ?>
            <?php if ($allDone && $claimableMissions === []): ?>
                <div class="ob-all-done">
                    <i class="bi bi-check-circle-fill"></i>
                    <div><?= Yii::t('app', 'All done today!') ?></div>
                </div>
            <?php else: ?>
                <?php foreach ($dailyObjectives as $code => $label): ?>
                <?php $done = in_array($code, $todayProgress, true); ?>
                <?php $claimable = in_array($code, $claimableMissions, true); ?>
                <div class="ob-daily-row<?= $claimable ? ' claimable' : ($done ? ' done' : '') ?>">
                    <i class="bi <?= $done ? 'bi-check-circle-fill' : 'bi-circle' ?>"></i>
                    <span class="ob-label"><?= Html::encode($label) ?></span>
                    <?php if ($claimable): ?>
                        <?= $this->render('_claim_mission', ['code' => $code, 'label' => $label, 'amount' => $rewardPerMission, 'return' => 'objectives']) ?>
                    <?php elseif (!$done): ?>
                        <span class="ob-reward">+€<?= number_format($rewardPerMission, 0, ',', '.') ?></span>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($rewardPaidToday > 0): ?>
                <div class="ob-note is-gold">
                    <i class="bi bi-cash-coin me-1"></i>
                    <?= Yii::t('app', '€{amount} earned today', ['amount' => number_format($rewardPaidToday, 0, ',', '.')]) ?>
                </div>
            <?php endif; ?>

            <?php
            $nextStreak = null;
            foreach ($streakRewards as $days => $amount) {
                if ($days > $dailyStreak) {
                    $nextStreak = ['days' => $days, 'amount' => $amount];
                    break;
                }
            }
            ?>
            <?php if ($nextStreak !== null): ?>
                <div class="ob-note">
                    <?= Yii::t('app', 'Next streak reward: day {days}, €{amount}', [
                        'days' => $nextStreak['days'],
                        'amount' => number_format($nextStreak['amount'], 0, ',', '.'),
                    ]) ?>
                </div>
            <?php endif; ?>

            <div class="ob-progress-head">
                <span><?= Yii::t('app', 'Today') ?></span>
                <span><?= count($todayProgress) ?>/<?= count($dailyObjectives) ?></span>
            </div>
            <div class="ob-bar">
                <div style="width:<?= count($dailyObjectives) > 0 ? (int) round(count($todayProgress) / count($dailyObjectives) * 100) : 0 ?>%"></div>
            </div>
        </div>

        <!-- ── Weekly missions ───────────────────────────────────────── -->
        <div class="gm-card ob-card">
            <?php
            $weekDone  = count(array_filter($weeklyMissions, fn($m) => $m['completed']));
            $weekStart = \app\components\WeeklyMissionService::currentWeekStart();
            $weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));
            ?>
            <div class="ob-weekly-head">
                <h2>
                    <i class="bi bi-calendar-week-fill"></i><?= Yii::t('app', 'Weekly Missions') ?>
                    <span class="ob-count"><?= $weekDone ?>/<?= count($weeklyMissions) ?></span>
                </h2>
                <span class="ob-week-range"><?= Html::encode(Yii::$app->formatter->asDate($weekStart, 'd MMM')) ?> – <?= Html::encode(Yii::$app->formatter->asDate($weekEnd, 'd MMM')) ?></span>
            </div>

            <div class="ob-weekly-summary">
                <span class="ob-paid">
                    <?= Yii::t('app', 'Weekly rewards: €{paid} / €{cap}', [
                        'paid' => number_format($weeklyRewardSummary['paid'], 0, ',', '.'),
                        'cap' => number_format($weeklyRewardSummary['cap'], 0, ',', '.'),
                    ]) ?>
                </span>
                <span class="ob-bonus">
                    <?= $weeklyRewardSummary['bonus_rewarded']
                        ? Yii::t('app', 'Perfect-week bonus earned')
                        : Yii::t('app', 'Complete all: +€{amount}', [
                            'amount' => number_format($weeklyRewardSummary['bonus'], 0, ',', '.'),
                        ]) ?>
                </span>
            </div>

            <?php foreach ($weeklyMissions as $m): ?>
            <?php
            $pct   = $m['target'] > 0 ? min(100, (int) round($m['current'] / $m['target'] * 100)) : 0;
            $color = $tierColors[$m['tier']] ?? 'var(--gold)';
            ?>
            <div class="ob-mission<?= $m['completed'] ? ' done' : '' ?>" style="<?= $cssColor($color) ?>">
                <div class="ob-mission-head">
                    <div class="ob-mission-title">
                        <span class="ob-mission-icon" aria-hidden="true"><?= Html::encode($m['icon']) ?></span>
                        <div>
                            <span class="ob-mission-name"><?= Html::encode($m['title']) ?></span>
                            <div class="ob-mission-desc"><?= Html::encode($m['desc'] ?? '') ?></div>
                        </div>
                    </div>
                    <div class="ob-mission-meta">
                        <span class="ob-tier"><?= Html::encode(Yii::t('app', ucfirst($m['tier']))) ?></span>
                        <?php if ($m['completed']): ?>
                            <i class="bi bi-check-circle-fill"></i>
                        <?php else: ?>
                            <span class="ob-progress"><?= (int) $m['current'] ?>/<?= (int) $m['target'] ?></span>
                        <?php endif; ?>
                        <span class="ob-reward">+€<?= number_format((int) $m['reward'], 0, ',', '.') ?></span>
                    </div>
                </div>
                <?php if (!$m['completed']): ?>
                <div class="ob-mission-bar"><div style="width:<?= $pct ?>%"></div></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

    </div><!-- /ob-cols -->

    <!-- ── Achievements ──────────────────────────────────────────────── -->
    <?php if (!empty($recentAchievements) || !empty($catalogue)): ?>
    <div class="gm-card ob-card ob-ach-card">
        <h2><i class="bi bi-trophy-fill"></i><?= Yii::t('app', 'Achievements') ?></h2>

        <div class="ob-ach-grid">
            <?php
            $earned = [];
            foreach ($recentAchievements as $a) { $earned[$a->code] = $a; }
            foreach ($catalogue as $code => $def):
                $ach   = $earned[$code] ?? null;
                $done  = $ach !== null;
            ?>
            <div class="ob-ach<?= $done ? ' done' : '' ?>">
                <span class="ob-ic" aria-hidden="true"><?= Html::encode($def['icon']) ?></span>
                <div>
                    <div class="ob-t"><?= Html::encode($def['title']) ?></div>
                    <div class="ob-d"><?= Html::encode($def['desc']) ?></div>
                    <?php if ($ach !== null): ?>
                    <div class="ob-date"><?= Html::encode(Yii::$app->formatter->asDate($ach->unlocked_at, 'medium')) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Reputation ────────────────────────────────────────────────── -->
    <?php if ($reputation): ?>
    <?php $repColor = $repColors[$reputation->tier] ?? '#94a3b8'; ?>
    <div class="gm-card ob-card" style="<?= $cssColor($repColor) ?>">
        <h2 class="ob-rep-title"><i class="bi bi-person-badge-fill"></i><?= Yii::t('app', 'Manager Reputation') ?></h2>
        <div class="pr-score">
            <div class="v"><?= (int)$reputation->score ?></div>
            <div>
                <div class="lbl"><?= Yii::t('app', 'Score') ?></div>
                <div class="tier"><?= Html::encode($repLabel) ?></div>
            </div>
        </div>
        <div class="pr-stats">
            <?php foreach (['wins' => 'Wins', 'draws' => 'Draws', 'losses' => 'Losses', 'clean_sheets' => 'Clean sheets', 'promotions' => 'Promotions'] as $field => $label): ?>
            <?php if (isset($reputation->$field)): ?>
            <div>
                <div class="v is-<?= $field ?>"><?= (int)$reputation->$field ?></div>
                <div class="l"><?= Yii::t('app', $label) ?></div>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

</div>
