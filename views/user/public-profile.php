<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var app\models\Team|null $team */
/** @var app\models\ManagerTrophy[] $trophies */
/** @var app\models\ManagerReputation|null $reputation */
/** @var array<int, array{season:int, comp:string, position:int, points:int, tier:int}> $seasonHistory */
/** @var array<int, array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $clubRivalries */
/** @var array<int, array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $managerRivalries */

use app\models\ManagerTrophy;
use app\models\ManagerReputation;
use yii\helpers\Html;

$this->title = Html::encode($user->username) . ' — ' . Yii::t('app', 'Manager Profile');
?>

<div class="user-public-profile">
    <div class="d-flex align-items-start justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($user->username) ?></h1>
            <?php if ($team): ?>
                <p class="text-muted-gm"><?= Html::encode($team->name) ?></p>
            <?php endif; ?>
        </div>
        <?php if ((int) $user->id !== (int) Yii::$app->user->id): ?>
            <?= Html::a('<i class="bi bi-envelope"></i> ' . Yii::t('app', 'Send message'), ['/message/thread', 'userId' => $user->id], ['class' => 'btn btn-sm btn-gold', 'encode' => false]) ?>
        <?php endif; ?>
    </div>

    <div class="row g-4">

        <!-- ── Trophy grid ── -->
        <div class="col-lg-8">
            <div class="gm-card">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Trophies') ?> <span class="badge bg-secondary"><?= count($trophies) ?></span></h2>
                <?php if (empty($trophies)): ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No trophies yet.') ?></p>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($trophies as $trophy): ?>
                            <?php $meta = ManagerTrophy::meta($trophy->type); ?>
                            <div class="col-sm-6 col-md-4">
                                <div class="p-3 rounded" style="background:rgba(255,255,255,.05);border:1px solid var(--border)">
                                    <div class="fs-2 mb-1"><?= $meta['icon'] ?></div>
                                    <div class="text-white fw-bold small"><?= Html::encode($meta['label']) ?></div>
                                    <div class="text-muted-gm small mb-1"><?= Html::encode($trophy->description) ?></div>
                                    <div class="text-muted-gm" style="font-size:.7rem">S<?= (int) $trophy->season ?> · <?= date('d/m/Y', (int) $trophy->earned_at) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Sidebar ── -->
        <div class="col-lg-4">

            <?php if ($reputation): ?>
            <div class="gm-card mb-4">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Reputation') ?></h2>
                <?php
                $tierColors = [
                    ManagerReputation::TIER_UNKNOWN   => '#6c757d',
                    ManagerReputation::TIER_RISING    => '#0d6efd',
                    ManagerReputation::TIER_RELIABLE  => '#198754',
                    ManagerReputation::TIER_RESPECTED => '#fd7e14',
                    ManagerReputation::TIER_ELITE     => '#ffc107',
                ];
                $tierTextColors = [
                    ManagerReputation::TIER_RESPECTED => '#1a1a1a',
                    ManagerReputation::TIER_ELITE     => '#1a1a1a',
                ];
                $tc = $tierColors[(string) $reputation->tier] ?? '#6c757d';
                $tcText = $tierTextColors[(string) $reputation->tier] ?? '#fff';
                ?>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge" style="background:<?= $tc ?>;color:<?= $tcText ?>"><?= Html::encode((string) $reputation->tier) ?></span>
                    <span class="text-muted-gm small"><?= (int) $reputation->score ?>/100</span>
                </div>
                <div class="row g-2 text-center">
                    <div class="col-4">
                        <div class="text-white fw-bold"><?= (int) $reputation->wins ?></div>
                        <div class="text-muted-gm" style="font-size:.7rem"><?= Yii::t('app', 'W') ?></div>
                    </div>
                    <div class="col-4">
                        <div class="text-white fw-bold"><?= (int) $reputation->draws ?></div>
                        <div class="text-muted-gm" style="font-size:.7rem"><?= Yii::t('app', 'D') ?></div>
                    </div>
                    <div class="col-4">
                        <div class="text-white fw-bold"><?= (int) $reputation->losses ?></div>
                        <div class="text-muted-gm" style="font-size:.7rem"><?= Yii::t('app', 'L') ?></div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="gm-card">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Season History') ?></h2>
                <?php if (empty($seasonHistory)): ?>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No archived seasons yet.') ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0" style="color:#fff;font-size:.8rem">
                            <thead>
                                <tr class="text-muted-gm">
                                    <th><?= Yii::t('app', 'S') ?></th>
                                    <th><?= Yii::t('app', 'League') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Pos') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Pts') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($seasonHistory as $row): ?>
                                <tr>
                                    <td class="text-muted-gm"><?= (int) $row['season'] ?></td>
                                    <td><?= Html::encode($row['comp']) ?></td>
                                    <td class="text-center <?= (int)$row['position'] === 1 ? 'text-warning fw-bold' : '' ?>"><?= (int) $row['position'] ?></td>
                                    <td class="text-center"><?= (int) $row['points'] ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>

    <!-- ── Rivalries ── -->
    <div class="row g-4 mt-0">
        <div class="col-12">
            <div class="gm-card">
                <h2 class="h5 text-white mb-3"><i class="bi bi-lightning-charge text-gold me-2"></i><?= Yii::t('app', 'Rivalries') ?></h2>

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
