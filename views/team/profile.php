<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\User|null $manager */
/** @var app\models\ManagerTrophy[] $trophies */
/** @var app\models\ManagerReputation|null $reputation */
/** @var array<int, array{season:int, comp:string, position:int, points:int, tier:int}> $seasonHistory */
/** @var array<int, array{opponent_id:int,opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $clubRivalries */
/** @var array<int, array{competition:app\models\Competition, position:int, standing:app\models\Standing}> $standingRows */
/** @var app\models\ClubFixturesSearch|null $matchFilters */
/** @var yii\data\ActiveDataProvider|null $matchProvider */

use app\models\ManagerReputation;
use app\models\ManagerTrophy;
use yii\helpers\Html;

$this->title = Html::encode($team->name) . ' — ' . Yii::t('app', 'Club');

$crest = function (\app\models\Team $club, int $width = 48, int $height = 54): string {
    static $id = 0;
    $id++;
    $clipLeft = 'clubShieldL' . $id;
    $clipRight = 'clubShieldR' . $id;
    $left = \app\models\Team::sanitizeHexColor($club->color_left ?? null, \app\models\Team::DEFAULT_COLOR_LEFT);
    $right = \app\models\Team::sanitizeHexColor($club->color_right ?? null, \app\models\Team::DEFAULT_COLOR_RIGHT);
    $letter = mb_substr($club->name, 0, 1);

    return '<svg width="' . $width . '" height="' . $height . '" viewBox="0 0 36 40" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<defs>'
        . '<clipPath id="' . $clipLeft . '"><rect x="0" y="0" width="18" height="40"/></clipPath>'
        . '<clipPath id="' . $clipRight . '"><rect x="18" y="0" width="18" height="40"/></clipPath>'
        . '</defs>'
        . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="' . $left . '" clip-path="url(#' . $clipLeft . ')" opacity=".95"/>'
        . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="' . $right . '" clip-path="url(#' . $clipRight . ')" opacity=".95"/>'
        . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="none" stroke="rgba(255,255,255,.18)" stroke-width="1.2"/>'
        . '<path d="M18 5 L31 10 L31 22 Q31 32 18 37 Q5 32 5 22 L5 10 Z" fill="rgba(255,255,255,.08)"/>'
        . '<text x="18" y="24" text-anchor="middle" dominant-baseline="middle" fill="#fff" font-weight="900" font-size="13" font-family="system-ui">' . Html::encode($letter) . '</text>'
        . '</svg>';
};
?>

<style>
.team-profile .team-table {
    --bs-table-bg: transparent;
    --bs-table-color: #fff;
    --bs-table-border-color: rgba(255,255,255,.08);
    --bs-table-striped-bg: rgba(255,255,255,.02);
    --bs-table-striped-color: #fff;
    --bs-table-hover-bg: rgba(255,255,255,.04);
    --bs-table-hover-color: #fff;
    background: transparent;
}

.team-profile .team-table > :not(caption) > * > * {
    background-color: transparent !important;
    box-shadow: none !important;
}
</style>

<div class="team-profile">
    <div class="d-flex align-items-center gap-3 mb-4 flex-wrap">
        <span style="line-height:1"><?= $crest($team) ?></span>
        <div>
            <h1 class="mb-0"><?= Html::encode($team->name) ?></h1>
            <?php if ($team->user): ?>
                <p class="text-muted-gm mb-0">
                    <?= Yii::t('app', 'Managed by') ?>
                    <span class="text-gold"><?= Html::encode($team->user->username) ?></span>
                </p>
            <?php else: ?>
                <p class="text-muted-gm mb-0"><?= Yii::t('app', 'CPU-managed club') ?></p>
            <?php endif; ?>
        </div>
        <?php if ($matchProvider): ?>
            <?= Html::a('<i class="bi bi-calendar3 me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Club matches')), '#club-matches', ['class' => 'btn btn-sm btn-outline-gold']) ?>
        <?php endif; ?>
        <?php if ($manager && (int) $manager->id !== (int) Yii::$app->user->id): ?>
            <?= Html::a('<i class="bi bi-envelope"></i> ' . Yii::t('app', 'Send message'), ['/message/thread', 'userId' => (int) $manager->id], ['class' => 'btn btn-sm btn-gold', 'encode' => false]) ?>
        <?php endif; ?>
        <?php if (Yii::$app->user->identity?->isAdmin()): ?>
            <?= Html::a('<i class="bi bi-people"></i> ' . Yii::t('app', 'View roster'), ['/admin/team-roster', 'id' => (int) $team->id], ['class' => 'btn btn-sm btn-outline-light ms-auto', 'encode' => false]) ?>
        <?php endif; ?>
    </div>

    <div class="row g-4">

        <div class="col-lg-8">

            <!-- ── Current standings ── -->
            <div class="gm-card mb-4">
                <h3 class="h5 text-white mb-3"><?= Yii::t('app', 'Current Season') ?></h3>
                <?php if (empty($standingRows)): ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No standings available yet.') ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 team-table" style="font-size:.85rem">
                            <thead>
                                <tr class="text-muted-gm">
                                    <th><?= Yii::t('app', 'Competition') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Pos') ?></th>
                                    <th class="text-center">P</th>
                                    <th class="text-center">V</th>
                                    <th class="text-center">N</th>
                                    <th class="text-center">P</th>
                                    <th class="text-center">DR</th>
                                    <th class="text-center fw-bold text-gold">PT</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($standingRows as $row): ?>
                                    <?php $s = $row['standing']; $gd = $s->goals_for - $s->goals_against; ?>
                                    <tr>
                                        <td>
                                            <?= Html::a(Html::encode($row['competition']->getLabel()), ['/standing/index', 'competitionId' => $row['competition']->id], ['class' => 'text-decoration-none', 'style' => 'color:inherit']) ?>
                                        </td>
                                        <td class="text-center <?= $row['position'] <= 3 ? 'text-gold fw-bold' : '' ?>"><?= $row['position'] ?></td>
                                        <td class="text-center"><?= $s->played ?></td>
                                        <td class="text-center"><?= $s->won ?></td>
                                        <td class="text-center"><?= $s->drawn ?></td>
                                        <td class="text-center"><?= $s->lost ?></td>
                                        <td class="text-center <?= $gd >= 0 ? 'text-success' : 'text-danger' ?>"><?= ($gd > 0 ? '+' : '') . $gd ?></td>
                                        <td class="text-center fw-bold text-gold"><?= $s->points ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ── Trophy grid ── -->
            <div class="gm-card">
                <h3 class="h5 text-white mb-3"><?= Yii::t('app', 'Trophies') ?> <span class="badge bg-secondary"><?= count($trophies) ?></span></h3>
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
                <h3 class="h5 text-white mb-3"><?= Yii::t('app', 'Reputation') ?></h3>
                <?php
                $tierColors = [
                    ManagerReputation::TIER_UNKNOWN   => '#6c757d',
                    ManagerReputation::TIER_RISING    => '#0d6efd',
                    ManagerReputation::TIER_RELIABLE  => '#198754',
                    ManagerReputation::TIER_RESPECTED => '#fd7e14',
                    ManagerReputation::TIER_ELITE     => '#ffc107',
                ];
                $tc = $tierColors[(string) $reputation->tier] ?? '#6c757d';
                ?>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge" style="background:<?= $tc ?>"><?= Html::encode((string) $reputation->tier) ?></span>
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
                <h3 class="h5 text-white mb-3"><?= Yii::t('app', 'Season History') ?></h3>
                <?php if (empty($seasonHistory)): ?>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No archived seasons yet.') ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 team-table" style="font-size:.8rem">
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

    <?php if ($matchProvider && $matchFilters): ?>
        <?= $this->render('_matches', ['team' => $team, 'filters' => $matchFilters, 'provider' => $matchProvider]) ?>
    <?php endif; ?>

    <!-- ── Rivalries ── -->
    <div class="row g-4 mt-0">
        <div class="col-12">
            <div class="gm-card">
                <h3 class="h5 text-white mb-3"><i class="bi bi-lightning-charge text-gold me-2"></i><?= Yii::t('app', 'Rivalries') ?></h3>

                <?php if (!empty($clubRivalries)): ?>
                    <?php foreach ($clubRivalries as $r): ?>
                        <div class="d-flex align-items-center justify-content-between mb-2 px-2 py-2 rounded-2" style="background:rgba(255,255,255,.04);border:1px solid var(--border)">
                            <div>
                                <?= Html::a(Html::encode($r['opponent_name']), ['/team/profile', 'id' => $r['opponent_id']], ['style' => 'font-weight:700;font-size:.82rem;color:#fff;text-decoration:none']) ?>
                                <span style="font-size:.65rem;color:var(--text-secondary);margin-left:.5rem"><?= $r['matches'] ?> <?= Yii::t('app', 'matches') ?> · <?= $r['goals'] ?> <?= Yii::t('app', 'goals') ?></span>
                            </div>
                            <div style="font-size:.72rem;font-weight:700;white-space:nowrap">
                                <span style="color:#4ade80"><?= $r['my_wins'] ?></span>
                                <span style="color:var(--text-secondary)"> - <?= $r['draws'] ?> - </span>
                                <span style="color:#f87171"><?= $r['opp_wins'] ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="text-muted-gm mb-0" style="font-size:.8rem"><?= Yii::t('app', 'No rivalries yet. Play at least 2 matches against the same opponent.') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
