<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team|null $team */
/** @var array<string,string> $dailyObjectives */
/** @var string[] $todayProgress */
/** @var int $dailyStreak */
/** @var int $rewardPerMission */
/** @var int $rewardPaidToday */
/** @var array $weeklyMissions */
/** @var array{paid:int,cap:int,bonus:int,bonus_rewarded:bool} $weeklyRewardSummary */
/** @var array<int,int> $streakRewards */
/** @var \app\models\ManagerAchievement[] $recentAchievements */
/** @var \app\models\ManagerReputation|null $reputation */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Objectives & Missions');
$this->params['breadcrumbs'][] = $this->title;

$tierColors = ['easy' => '#4ade80', 'medium' => '#facc15', 'hard' => '#f87171'];
$repColors  = ['bronze' => '#cd7f32', 'silver' => '#94a3b8', 'gold' => '#f59e0b', 'platinum' => '#67e8f9', 'legend' => '#a855f7'];
$repLabels  = ['bronze' => 'Bronze', 'silver' => 'Silver', 'gold' => 'Gold', 'platinum' => 'Platinum', 'legend' => 'Legend'];
$catalogue  = \app\components\AchievementService::catalogue();
?>

<div class="py-2">

    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0"><i class="bi bi-target text-gold me-2"></i><?= Yii::t('app', 'Objectives & Missions') ?></h1>
        <?php if ($reputation): ?>
        <?php $repColor = $repColors[$reputation->tier] ?? '#94a3b8'; ?>
        <span class="badge" style="background:rgba(0,0,0,.3);color:<?= $repColor ?>;border:1px solid <?= $repColor ?>40;font-size:.75rem;padding:.4rem .8rem">
            <i class="bi bi-award-fill me-1"></i>
            <?= Html::encode($repLabels[$reputation->tier] ?? ucfirst($reputation->tier)) ?> Manager &middot; <?= (int)$reputation->score ?>/100
        </span>
        <?php endif; ?>
    </div>

    <?php /* SIP-0150: mandato del consiglio */ if (!empty($activeMandate)): ?>
        <?php
        $mandateAchieved = $mandatePos !== null && $mandateTotal > 0
            && $activeMandate->isAchieved((int) $mandatePos, (int) $mandateTotal);
        $mBorder = $mandateAchieved ? 'rgba(34,197,94,.5)' : 'rgba(245,158,11,.4)';
        $mBg     = $mandateAchieved ? 'rgba(34,197,94,.08)' : 'rgba(245,158,11,.07)';
        ?>
        <div class="gm-card mb-4 p-3" style="border-color:<?= $mBorder ?>;background:<?= $mBg ?>">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div>
                    <div class="small text-secondary mb-1 text-uppercase fw-semibold" style="letter-spacing:.05em;font-size:.65em">
                        <?= Yii::t('app', 'Board mandate') ?> · <?= Yii::t('app', 'Season') ?> <?= $activeMandate->season ?>
                    </div>
                    <div class="fw-bold text-white">
                        <?= $mandateAchieved ? '✅' : '📋' ?> <?= Html::encode($activeMandate->objectiveLabel()) ?>
                    </div>
                    <?php if ($mandatePos !== null): ?>
                        <div class="small mt-1" style="color:<?= $mandateAchieved ? '#4ade80' : '#fbbf24' ?>">
                            <?= Yii::t('app', 'Current position:') ?> <strong><?= (int) $mandatePos ?></strong>/<?= (int) $mandateTotal ?>
                            <?= $mandateAchieved ? ' · ' . Yii::t('app', 'On track') : '' ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="text-end small text-secondary">
                    <div>🏅 +€<?= number_format($activeMandate->budget_bonus, 0, ',', '.') ?></div>
                    <div>❌ -<?= $activeMandate->penalty_pct ?>% <?= Yii::t('app', 'on failure') ?></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <!-- ── Daily objectives ───────────────────────────────────────── -->
        <div class="col-lg-4">
            <div class="gm-card h-100">
                <h5 class="fw-bold mb-3">
                    <i class="bi bi-sun text-gold me-2"></i><?= Yii::t('app', 'Daily Objectives') ?>
                    <span class="ms-2 small fw-normal text-muted-gm"><?= count($todayProgress) ?>/<?= count($dailyObjectives) ?></span>
                    <?php if ($dailyStreak > 0): ?>
                        <span class="ms-2 small fw-normal" style="color:#4ade80" title="<?= Html::encode(Yii::t('app', 'Consecutive days with all missions done')) ?>">
                            🔥 <?= (int) $dailyStreak ?>
                        </span>
                    <?php endif; ?>
                </h5>

                <?php $allDone = count($todayProgress) >= count($dailyObjectives); ?>
                <?php if ($allDone): ?>
                    <div class="text-center py-3" style="color:#4ade80">
                        <i class="bi bi-check-circle-fill fs-2 d-block mb-2"></i>
                        <div class="fw-bold small"><?= Yii::t('app', 'All done today!') ?></div>
                    </div>
                <?php else: ?>
                    <?php foreach ($dailyObjectives as $code => $label): ?>
                    <?php $done = in_array($code, $todayProgress, true); ?>
                    <div class="d-flex align-items-center gap-2 py-2" style="border-bottom:1px solid var(--border)">
                        <i class="bi <?= $done ? 'bi-check-circle-fill' : 'bi-circle' ?> flex-shrink-0"
                           style="color:<?= $done ? '#4ade80' : 'var(--text-secondary)' ?>"></i>
                        <span class="small <?= $done ? 'text-decoration-line-through text-muted-gm' : '' ?>"><?= Html::encode($label) ?></span>
                        <?php if (!$done): ?>
                            <span class="small ms-auto" style="color:var(--gold)">+€<?= number_format($rewardPerMission, 0, ',', '.') ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if ($rewardPaidToday > 0): ?>
                    <div class="small text-center mt-3" style="color:var(--gold)">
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
                    <div class="small text-center mt-2 text-muted-gm">
                        <?= Yii::t('app', 'Next streak reward: day {days}, €{amount}', [
                            'days' => $nextStreak['days'],
                            'amount' => number_format($nextStreak['amount'], 0, ',', '.'),
                        ]) ?>
                    </div>
                <?php endif; ?>

                <div class="mt-3">
                    <div class="d-flex justify-content-between small text-muted-gm mb-1">
                        <span><?= Yii::t('app', 'Today') ?></span>
                        <span><?= count($todayProgress) ?>/<?= count($dailyObjectives) ?></span>
                    </div>
                    <div class="progress" style="height:6px;background:rgba(255,255,255,.1)">
                        <div class="progress-bar" style="width:<?= count($dailyObjectives) > 0 ? round(count($todayProgress) / count($dailyObjectives) * 100) : 0 ?>%;background:var(--gold)"></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── Weekly missions ───────────────────────────────────────── -->
        <div class="col-lg-8">
            <div class="gm-card h-100">
                <?php
                $weekDone  = count(array_filter($weeklyMissions, fn($m) => $m['completed']));
                $weekStart = \app\components\WeeklyMissionService::currentWeekStart();
                $weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));
                ?>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0 fw-bold">
                        <i class="bi bi-calendar-week-fill text-gold me-2"></i><?= Yii::t('app', 'Weekly Missions') ?>
                        <span class="ms-2 small fw-normal text-muted-gm"><?= $weekDone ?>/<?= count($weeklyMissions) ?></span>
                    </h5>
                    <span class="small text-muted-gm"><?= $weekStart ?> – <?= $weekEnd ?></span>
                </div>

                <div class="d-flex justify-content-between align-items-center small mb-3 px-2 py-2 rounded"
                     style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.18)">
                    <span class="text-muted-gm">
                        <?= Yii::t('app', 'Weekly rewards: €{paid} / €{cap}', [
                            'paid' => number_format($weeklyRewardSummary['paid'], 0, ',', '.'),
                            'cap' => number_format($weeklyRewardSummary['cap'], 0, ',', '.'),
                        ]) ?>
                    </span>
                    <span style="color:var(--gold)">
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
                <div class="mb-3 pb-3" style="border-bottom:1px solid var(--border)">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <div class="d-flex align-items-center gap-2">
                            <span style="font-size:1.1rem"><?= $m['icon'] ?></span>
                            <div>
                                <span class="small fw-bold <?= $m['completed'] ? 'text-decoration-line-through text-muted-gm' : '' ?>">
                                    <?= Html::encode($m['title']) ?>
                                </span>
                                <div class="text-muted-gm" style="font-size:.72rem"><?= Html::encode($m['desc'] ?? '') ?></div>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-shrink-0">
                            <span class="badge" style="background:<?= $color ?>22;color:<?= $color ?>;font-size:.65rem;border:1px solid <?= $color ?>44">
                                <?= Html::encode(Yii::t('app', ucfirst($m['tier']))) ?>
                            </span>
                            <?php if ($m['completed']): ?>
                                <i class="bi bi-check-circle-fill" style="color:#4ade80"></i>
                            <?php else: ?>
                                <span class="small text-muted-gm"><?= $m['current'] ?>/<?= $m['target'] ?></span>
                            <?php endif; ?>
                            <span class="small" style="color:var(--gold)">+€<?= number_format((int) $m['reward'], 0, ',', '.') ?></span>
                        </div>
                    </div>
                    <?php if (!$m['completed']): ?>
                    <div class="progress mt-1" style="height:4px;background:rgba(255,255,255,.08)">
                        <div class="progress-bar" style="width:<?= $pct ?>%;background:<?= $color ?>;transition:width .4s"></div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

    </div><!-- /row -->

    <!-- ── Achievements ──────────────────────────────────────────────── -->
    <?php if (!empty($recentAchievements) || !empty($catalogue)): ?>
    <div class="gm-card mt-4">
        <h5 class="fw-bold mb-3"><i class="bi bi-trophy-fill text-gold me-2"></i><?= Yii::t('app', 'Achievements') ?></h5>

        <div class="row g-3">
            <?php
            $earned = [];
            foreach ($recentAchievements as $a) { $earned[$a->code] = $a; }
            foreach ($catalogue as $code => $def):
                $ach   = $earned[$code] ?? null;
                $done  = $ach !== null;
            ?>
            <div class="col-sm-6 col-md-4 col-lg-3">
                <div class="p-3 rounded-3 h-100" style="background:rgba(255,255,255,.<?= $done ? '04' : '02' ?>);border:1px solid <?= $done ? 'rgba(245,158,11,.3)' : 'var(--border)' ?>">
                    <div class="d-flex align-items-start gap-2">
                        <span style="font-size:1.5rem;opacity:<?= $done ? '1' : '.3' ?>"><?= $def['icon'] ?></span>
                        <div>
                            <div class="fw-bold small <?= $done ? '' : 'text-muted-gm' ?>"><?= Html::encode($def['title']) ?></div>
                            <div style="font-size:.72rem;color:var(--text-secondary)"><?= Html::encode($def['desc']) ?></div>
                            <?php if ($done && $ach): ?>
                            <div style="font-size:.65rem;color:var(--gold);margin-top:.2rem">
                                <?= date('d M Y', $ach->unlocked_at) ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Reputation ────────────────────────────────────────────────── -->
    <?php if ($reputation): ?>
    <?php $repColor = $repColors[$reputation->tier] ?? '#94a3b8'; ?>
    <div class="gm-card mt-4">
        <h5 class="fw-bold mb-3"><i class="bi bi-person-badge-fill me-2" style="color:<?= $repColor ?>"></i><?= Yii::t('app', 'Manager Reputation') ?></h5>
        <div class="row g-3">
            <div class="col-auto">
                <div style="font-size:2.5rem;font-weight:900;color:<?= $repColor ?>"><?= Html::encode($repLabels[$reputation->tier] ?? ucfirst($reputation->tier)) ?></div>
                <div class="small text-muted-gm"><?= Yii::t('app', 'Score') ?>: <span style="color:var(--gold);font-weight:700"><?= (int)$reputation->score ?>/100</span></div>
            </div>
            <?php foreach (['wins' => 'Wins', 'draws' => 'Draws', 'losses' => 'Losses', 'clean_sheets' => 'Clean sheets', 'promotions' => 'Promotions'] as $field => $label): ?>
            <?php if (isset($reputation->$field)): ?>
            <div class="col-auto text-center" style="min-width:80px">
                <div class="fw-bold fs-5" style="color:var(--gold)"><?= (int)$reputation->$field ?></div>
                <div class="small text-muted-gm"><?= Yii::t('app', $label) ?></div>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

</div>
