<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var app\models\ManagerTrophy[] $trophies */
/** @var int $trophyCount */
/** @var array<int, array{season:int, comp:string, position:int, points:int, tier:int}> $seasonHistory */
/** @var app\models\ManagerReputation|null $reputation */

use app\models\ManagerTrophy;
use app\models\ManagerReputation;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Trophy Room');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Profile'), 'url' => ['/user/profile']];
$this->params['breadcrumbs'][] = $this->title;
?>

<div class="user-trophies">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm"><?= Html::encode($user->username) ?> &mdash; <?= Html::encode(Yii::t('app', '{n, plural, one{# trophy} other{# trophies}}', ['n' => (int) $trophyCount])) ?></p>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left me-1"></i>' . Yii::t('app', 'Back to profile'), ['/user/profile'], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
    </div>

    <div class="row g-4">

        <!-- ── Trophy grid ── -->
        <div class="col-lg-8">
            <div class="gm-card">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Trophies') ?></h2>

                <?php if (empty($trophies)): ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No trophies yet. Win a league title or earn promotion to get your first one!') ?></p>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($trophies as $trophy): ?>
                            <?php $meta = ManagerTrophy::meta($trophy->type); ?>
                            <div class="col-sm-6 col-md-4">
                                <div class="p-3 rounded" style="background:rgba(255,255,255,.05);border:1px solid var(--border)">
                                    <div class="fs-2 mb-1"><?= $meta['icon'] ?></div>
                                    <div class="text-white fw-bold small"><?= Html::encode($meta['label']) ?></div>
                                    <div class="text-muted-gm small mb-1"><?= Html::encode($trophy->description) ?></div>
                                    <div class="text-muted-gm" style="font-size:.7rem"><?= date('d/m/Y', (int) $trophy->earned_at) ?> &bull; S<?= (int) $trophy->season ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Sidebar ── -->
        <div class="col-lg-4">

            <!-- Reputation -->
            <?php if ($reputation): ?>
            <div class="gm-card mb-4">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Reputation') ?></h2>
                <?php
                $tierColors = [
                    ManagerReputation::TIER_UNKNOWN  => '#6c757d',
                    ManagerReputation::TIER_RISING   => '#0d6efd',
                    ManagerReputation::TIER_RELIABLE => '#198754',
                    ManagerReputation::TIER_RESPECTED=> '#fd7e14',
                    ManagerReputation::TIER_ELITE    => '#ffc107',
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

            <!-- Season history -->
            <div class="gm-card">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Season History') ?></h2>
                <?php if (empty($seasonHistory)): ?>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No archived seasons yet.') ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table-gm table-gm-sm mb-0" style="font-size:.8rem">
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
</div>
