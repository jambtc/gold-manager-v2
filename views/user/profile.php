<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var app\models\Team|null $team */
/** @var app\models\ManagerReputation|null $reputation */
/** @var array<int,array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $clubRivalries */
/** @var array<int,array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $managerRivalries */

use app\models\ManagerReputation;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Profile');
$this->params['breadcrumbs'][] = $this->title;
?>

<div class="user-profile">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm"><?= Yii::t('app', 'Manager reputation and rivalries.') ?></p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?= Html::a('<i class="bi bi-gear me-1"></i>' . Yii::t('app', 'Settings'), ['/user/settings'], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
            <?php if ($team): ?>
                <?= Html::a('<i class="bi bi-trophy me-1"></i>' . Yii::t('app', 'Club'), ['/club/' . (int) $team->id], ['class' => 'btn btn-outline-warning btn-sm', 'encode' => false]) ?>
            <?php endif; ?>
            <?= Html::a('<i class="bi bi-target me-1"></i>' . Yii::t('app', 'Objectives'), ['/site/objectives'], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
            <span class="role-badge"><?= Html::encode((string) $user->role) ?></span>
        </div>
    </div>

    <div class="row g-4">

        <!-- Reputazione -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h5 text-white mb-3"><i class="bi bi-award text-gold me-2"></i><?= Yii::t('app', 'Manager reputation') ?></h3>
                <?php if ($reputation): ?>
                    <?php
                    $tierColors = [
                        ManagerReputation::TIER_ELITE     => '#f59e0b',
                        ManagerReputation::TIER_RESPECTED => '#60a5fa',
                        ManagerReputation::TIER_RELIABLE  => '#4ade80',
                        ManagerReputation::TIER_RISING    => '#a78bfa',
                        ManagerReputation::TIER_UNKNOWN   => 'var(--text-secondary)',
                    ];
                    $tierColor = $tierColors[$reputation->tier] ?? 'var(--text-secondary)';
                    $scorePct  = max(0, min(100, (int) $reputation->score));
                    $total     = (int) $reputation->wins + (int) $reputation->draws + (int) $reputation->losses;
                    ?>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div style="font-size:2rem;font-weight:900;color:<?= $tierColor ?>;line-height:1"><?= $scorePct ?></div>
                        <div>
                            <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em"><?= Yii::t('app', 'Score') ?></div>
                            <div style="font-size:.85rem;font-weight:700;color:<?= $tierColor ?>"><?= Html::encode(ucfirst((string) $reputation->tier)) ?></div>
                        </div>
                        <div style="flex:1">
                            <div style="background:rgba(255,255,255,.08);border-radius:4px;height:8px;overflow:hidden">
                                <div style="width:<?= $scorePct ?>%;height:100%;background:<?= $tierColor ?>;border-radius:4px;transition:width .4s"></div>
                            </div>
                        </div>
                    </div>
                    <div class="row g-2 text-center">
                        <?php foreach ([
                            [Yii::t('app', 'Played'),      $total,                       'var(--text-secondary)'],
                            [Yii::t('app', 'W'),           (int) $reputation->wins,       '#4ade80'],
                            [Yii::t('app', 'D'),           (int) $reputation->draws,      'var(--gold)'],
                            [Yii::t('app', 'L'),           (int) $reputation->losses,     '#f87171'],
                            [Yii::t('app', 'CS'),          (int) $reputation->clean_sheets, '#60a5fa'],
                            [Yii::t('app', 'Promotions'),  (int) $reputation->promotions, '#a78bfa'],
                        ] as [$label, $val, $color]): ?>
                            <div class="col-4 col-md-2">
                                <div style="background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.4rem;padding:.4rem .2rem">
                                    <div style="font-size:.95rem;font-weight:800;color:<?= $color ?>"><?= $val ?></div>
                                    <div style="font-size:.58rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.04em"><?= $label ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="text-muted-gm mb-0" style="font-size:.8rem"><?= Yii::t('app', 'No reputation data yet. Play more matches.') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Rivalità -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h5 text-white mb-3"><i class="bi bi-lightning-charge text-gold me-2"></i><?= Yii::t('app', 'Rivalries') ?></h3>

                <?php if (!empty($clubRivalries)): ?>
                    <div class="text-muted-gm mb-1" style="font-size:.62rem;text-transform:uppercase;letter-spacing:.07em"><?= Yii::t('app', 'Club rivalries') ?></div>
                    <?php foreach ($clubRivalries as $r): ?>
                        <div class="d-flex align-items-center justify-content-between mb-2 px-2 py-2 rounded-2" style="background:rgba(255,255,255,.04);border:1px solid var(--border)">
                            <div>
                                <span style="font-weight:700;font-size:.82rem;color:#fff"><?= Html::encode($r['opponent_name']) ?></span>
                                <span style="font-size:.65rem;color:var(--text-secondary);margin-left:.5rem"><?= $r['matches'] ?> <?= Yii::t('app', 'matches') ?> · <?= $r['goals'] ?> <?= Yii::t('app', 'goals') ?></span>
                            </div>
                            <div style="font-size:.72rem;font-weight:700;white-space:nowrap">
                                <span style="color:#4ade80"><?= $r['my_wins'] ?></span>
                                <span style="color:var(--text-secondary)"> - <?= $r['draws'] ?> - </span>
                                <span style="color:#f87171"><?= $r['opp_wins'] ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if (!empty($managerRivalries)): ?>
                    <div class="text-muted-gm mt-2 mb-1" style="font-size:.62rem;text-transform:uppercase;letter-spacing:.07em"><?= Yii::t('app', 'Manager rivalries') ?></div>
                    <?php foreach ($managerRivalries as $r): ?>
                        <div class="d-flex align-items-center justify-content-between mb-2 px-2 py-2 rounded-2" style="background:rgba(245,158,11,.05);border:1px solid rgba(245,158,11,.2)">
                            <div>
                                <span style="font-weight:700;font-size:.82rem;color:#fff"><?= Html::encode($r['opponent_name']) ?></span>
                                <span style="font-size:.65rem;color:var(--text-secondary);margin-left:.5rem"><?= $r['matches'] ?> <?= Yii::t('app', 'matches') ?> · <?= $r['goals'] ?> <?= Yii::t('app', 'goals') ?></span>
                            </div>
                            <div style="font-size:.72rem;font-weight:700;white-space:nowrap">
                                <span style="color:#4ade80"><?= $r['my_wins'] ?></span>
                                <span style="color:var(--text-secondary)"> - <?= $r['draws'] ?> - </span>
                                <span style="color:#f87171"><?= $r['opp_wins'] ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if (empty($clubRivalries) && empty($managerRivalries)): ?>
                    <p class="text-muted-gm mb-0" style="font-size:.8rem"><?= Yii::t('app', 'No rivalries yet. Play at least 2 matches against the same opponent.') ?></p>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>
