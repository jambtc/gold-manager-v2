<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\User|null $manager */
/** @var app\models\ManagerTrophy[] $trophies */
/** @var app\models\ManagerReputation|null $reputation */
/** @var array<int, array{season:int, comp:string, position:int, points:int, tier:int}> $seasonHistory */
/** @var array<int, array{opponent_id:int,opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $clubRivalries */
/** @var array<int, array{competition:app\models\Competition, position:?int, standing:app\models\Standing}> $standingRows */
/** @var app\models\ClubFixturesSearch|null $matchFilters */
/** @var yii\data\ActiveDataProvider|null $matchProvider */

use app\assets\TeamProfileAsset;
use app\models\ManagerReputation;
use app\models\ManagerTrophy;
use yii\helpers\Html;

$this->title = Html::encode($team->name) . ' — ' . Yii::t('app', 'Club');
TeamProfileAsset::register($this);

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

<div class="team-profile">
    <div class="tp-idbar">
        <span class="tp-idbar-crest"><?= $crest($team) ?></span>
        <div class="tp-idbar-main">
            <div class="tp-idbar-name"><?= Html::encode($team->name) ?></div>
            <?php if ($team->user): ?>
                <div class="tp-idbar-meta"><?= Yii::t('app', 'Managed by') ?> <span class="text-gold"><?= Html::encode($team->user->username) ?></span></div>
            <?php else: ?>
                <div class="tp-idbar-meta"><?= Yii::t('app', 'CPU-managed club') ?></div>
            <?php endif; ?>
        </div>
        <?php if ($reputation): ?>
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
            <div class="tp-idbar-rep">
                <span class="tp-idbar-badge-tier" style="background:<?= $tc ?>20;color:<?= $tc ?>;border:1px solid <?= $tc ?>40">
                    <i class="bi bi-award-fill"></i> <?= Html::encode((string) $reputation->tier) ?> · <?= (int) $reputation->score ?>/100
                </span>
                <div class="tp-idbar-wdl">
                    <b><?= (int) $reputation->wins ?></b><?= Yii::t('app', 'W') ?> &nbsp;
                    <b><?= (int) $reputation->draws ?></b><?= Yii::t('app', 'D') ?> &nbsp;
                    <b><?= (int) $reputation->losses ?></b><?= Yii::t('app', 'L') ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="tp-idbar-actions">
            <?php if ($matchProvider): ?>
                <?= Html::a('<i class="bi bi-calendar3 me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Club matches')), '#club-matches', ['class' => 'btn btn-sm btn-outline-gold']) ?>
            <?php endif; ?>
            <?php if ($manager && (int) $manager->id !== (int) Yii::$app->user->id): ?>
                <?= Html::a('<i class="bi bi-envelope"></i> ' . Yii::t('app', 'Send message'), ['/message/thread', 'userId' => (int) $manager->id], ['class' => 'btn btn-sm btn-gold', 'encode' => false]) ?>
            <?php endif; ?>
            <?php $viewer = Yii::$app->user->identity; ?>
            <?php if ($viewer instanceof \app\models\User && $viewer->isAdmin()): ?>
                <?= Html::a('<i class="bi bi-people"></i> ' . Yii::t('app', 'View roster'), ['/admin/team-roster', 'id' => (int) $team->id], ['class' => 'btn btn-sm btn-outline-light', 'encode' => false]) ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Current standings ── -->
            <div class="gm-card mb-4">
                <h3 class="h5 text-white mb-3"><?= Yii::t('app', 'Current Season') ?></h3>
                <?php if (empty($standingRows)): ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No standings available yet.') ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table-gm table-gm-sm mb-0 team-table" style="font-size:.85rem">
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
                                        <td class="text-center <?= $row['position'] !== null && $row['position'] <= 3 ? 'text-gold fw-bold' : '' ?>"><?= $row['position'] ?? '—' ?></td>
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

            <?php if ($matchProvider && $matchFilters): ?>
                <?= $this->render('_matches', ['team' => $team, 'filters' => $matchFilters, 'provider' => $matchProvider]) ?>
            <?php endif; ?>

    <!-- ── Riferimento: trofei, storico stagioni, rivalità ── -->
    <div class="tp-ref-grid">
        <div class="tp-ref-card">
            <h4><i class="bi bi-trophy" style="color:var(--text-secondary)"></i> <?= Yii::t('app', 'Trophies') ?> <span class="tp-ref-badge"><?= count($trophies) ?></span></h4>
            <?php if (empty($trophies)): ?>
                <p class="text-muted-gm mb-0" style="font-size:.78rem"><?= Yii::t('app', 'No trophies yet.') ?></p>
            <?php else: ?>
                <?php foreach ($trophies as $trophy): ?>
                    <?php $meta = ManagerTrophy::meta($trophy->type); ?>
                    <div class="tp-trophy-chip">
                        <span class="tp-trophy-ic"><?= $meta['icon'] ?></span> <strong><?= Html::encode($meta['label']) ?></strong>
                        <div style="font-size:.68rem;color:var(--text-secondary)"><?= Html::encode($trophy->description) ?> · S<?= (int) $trophy->season ?> · <?= date('d/m/Y', (int) $trophy->earned_at) ?></div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="tp-ref-card">
            <h4><i class="bi bi-clock-history" style="color:var(--text-secondary)"></i> <?= Yii::t('app', 'Season History') ?></h4>
            <?php if (empty($seasonHistory)): ?>
                <p class="text-muted-gm mb-0" style="font-size:.78rem"><?= Yii::t('app', 'No archived seasons yet.') ?></p>
            <?php else: ?>
                <table class="tp-table">
                    <thead>
                        <tr>
                            <th><?= Yii::t('app', 'S') ?></th>
                            <th><?= Yii::t('app', 'League') ?></th>
                            <th class="c"><?= Yii::t('app', 'Pos') ?></th>
                            <th class="c"><?= Yii::t('app', 'Pts') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($seasonHistory as $row): ?>
                        <tr>
                            <td class="text-muted-gm"><?= (int) $row['season'] ?></td>
                            <td><?= Html::encode($row['comp']) ?></td>
                            <td class="c <?= (int)$row['position'] === 1 ? 'text-warning fw-bold' : '' ?>"><?= (int) $row['position'] ?></td>
                            <td class="c"><?= (int) $row['points'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="tp-ref-card">
            <h4><i class="bi bi-lightning-charge" style="color:var(--text-secondary)"></i> <?= Yii::t('app', 'Rivalries') ?></h4>
            <?php if (!empty($clubRivalries)): ?>
                <?php foreach ($clubRivalries as $r): ?>
                    <div class="tp-rival-row">
                        <div>
                            <?= Html::a(Html::encode($r['opponent_name']), ['/team/profile', 'id' => $r['opponent_id']], ['style' => 'font-weight:700;font-size:.82rem;color:#fff;text-decoration:none']) ?>
                            <div style="color:var(--text-secondary);font-size:.68rem"><?= $r['matches'] ?> <?= Yii::t('app', 'matches') ?> · <?= $r['goals'] ?> <?= Yii::t('app', 'goals') ?></div>
                        </div>
                        <div style="font-weight:700">
                            <span style="color:#4ade80"><?= $r['my_wins'] ?></span>
                            <span style="color:var(--text-secondary)"> - <?= $r['draws'] ?> - </span>
                            <span style="color:#f87171"><?= $r['opp_wins'] ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted-gm mb-0" style="font-size:.78rem"><?= Yii::t('app', 'No rivalries yet. Play at least 2 matches against the same opponent.') ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>
