<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var string $side */
/** @var app\models\FixtureOpponentAnalysis|null $request */
/** @var array<int,array{name:string,number:int,position:string}> $opponentSlots */
/** @var array<string,mixed> $analysis */
/** @var array<string,mixed>|null $aiData */
/** @var int $userFormationId */
/** @var list<array{team_id:int,name:string,position:int,points:int,gd:int,form:list<string>}> $standingsWindow */

use app\assets\OpponentAnalysisAsset;
use app\components\FixtureViewHelper;
use app\components\PitchZoneHelper;
use app\models\Staff;
use yii\helpers\Html;
use yii\helpers\Json;

OpponentAnalysisAsset::register($this);

$this->title = Yii::t('app', 'Opponent analysis');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Calendar'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

$opponent = $side === 'away' ? $fixture->awayTeam : $fixture->homeTeam;
$homeColorLeft = \app\models\Team::sanitizeHexColor($fixture->homeTeam->color_left ?? null, \app\models\Team::DEFAULT_COLOR_LEFT);
$homeColorRight = \app\models\Team::sanitizeHexColor($fixture->homeTeam->color_right ?? null, \app\models\Team::DEFAULT_COLOR_RIGHT);
$awayColorLeft = \app\models\Team::sanitizeHexColor($fixture->awayTeam->color_left ?? null, \app\models\Team::DEFAULT_COLOR_LEFT);
$awayColorRight = \app\models\Team::sanitizeHexColor($fixture->awayTeam->color_right ?? null, \app\models\Team::DEFAULT_COLOR_RIGHT);
$homeLetter = mb_substr((string) $fixture->homeTeam->name, 0, 1);
$awayLetter = mb_substr((string) $fixture->awayTeam->name, 0, 1);
$homeStrength = \app\components\FormationStrengthHelper::forTeam((int) $fixture->home_team_id);
$awayStrength = \app\components\FormationStrengthHelper::forTeam((int) $fixture->away_team_id);
// SIP-0215 phase 6: this is the live StrengthProfile the match engine scores with,
// not a separate UI estimate — say so on hover.
$strengthBadge = static fn(int $value): string => Html::tag('span', (string) $value, [
    'class' => 'scoreboard-strength-badge',
    'title' => Yii::t('app', 'Effective strength (live) — match engine value'),
]);
$requestStatus = (string) ($request->ai_status ?? 'idle');
$aiPayload = is_array($aiData ?? null) ? $aiData : null;
$coach = is_array($analysis['coach'] ?? null) ? $analysis['coach'] : [];
$recentFormations = is_array($analysis['recent_formations'] ?? null) ? $analysis['recent_formations'] : [];
$detailTier = (int) ($analysis['formation']['detail_tier'] ?? 0);
$tierHint = match (true) {
    $detailTier <= 0 => Yii::t('app', 'Tier 0: no tactical report.'),
    $detailTier === 1 => Yii::t('app', 'Tier 1: summary, strengths and weaknesses.'),
    $detailTier === 2 => Yii::t('app', 'Tier 2: adds lineup depth and special roles.'),
    $detailTier === 3 => Yii::t('app', 'Tier 3: adds counter measures and danger players.'),
    default => Yii::t('app', 'Tier 4: full scout-level analysis with individual player data.'),
};

$this->registerCss(<<<CSS
.analysis-pills .badge-gm { font-size:.68rem; }
.fixture-analysis .scoreboard-side-crest {
    display:inline-flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    gap:.35rem;
    opacity:.95;
}
.fixture-analysis .scoreboard-strength-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-width:2rem;
    padding:.12rem .42rem;
    border-radius:.35rem;
    background:rgba(245,158,11,.15);
    color:var(--gold);
    font-size:.7rem;
    font-weight:800;
    line-height:1;
    border:1px solid rgba(245,158,11,.3);
}
@media (max-width: 767.98px) {
    .analysis-grid .gm-card { margin-bottom: 1rem; }
}
CSS);
?>

<div class="fixture-view fixture-analysis">
    <div class="gm-card scoreboard text-center mb-4" style="background:linear-gradient(135deg,rgba(15,23,42,.9),rgba(30,41,59,.7))">
        <div class="text-muted-gm small text-uppercase mb-3" style="letter-spacing:.08em">
            <?= Html::encode($fixture->competition->name) ?> · <?= date('d M Y', $fixture->match_date) ?>
        </div>

        <div class="row align-items-center mb-4 g-2">
            <div class="col-md-2 d-none d-md-flex justify-content-start">
                <div class="scoreboard-side-crest">
                    <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 96, 108, 'viewShield') ?>
                    <?= $strengthBadge((int) $homeStrength['overall']) ?>
                </div>
            </div>
            <div class="col-12 col-md-8">
                <div class="row align-items-center">
                    <div class="col-5 text-end">
                        <div class="fw-black" style="font-size:1.3rem;line-height:1.1"><?= Html::encode($fixture->homeTeam->name) ?></div>
                    </div>
                    <div class="col-2 text-center">
                        <div class="fw-bold text-gold" style="font-size:1.4rem">VS</div>
                        <div class="text-muted-gm small"><?= date('H:i', $fixture->match_date) ?></div>
                    </div>
                    <div class="col-5 text-start">
                        <div class="fw-black" style="font-size:1.3rem;line-height:1.1"><?= Html::encode($fixture->awayTeam->name) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 d-none d-md-flex justify-content-end">
                <div class="scoreboard-side-crest">
                    <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 96, 108, 'viewShield') ?>
                    <?= $strengthBadge((int) $awayStrength['overall']) ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4 analysis-grid">
        <div class="col-lg-8">
            <div class="gm-card h-100">
                <div class="mb-3">
                    <h3 class="h5 mb-1 text-white">
                        <i class="bi bi-binoculars text-gold me-2"></i><?= Yii::t('app', 'Opponent analysis') ?>
                    </h3>
                    <?php if (!empty($analysis['analyst']['present'])): ?>
                        <div class="text-muted-gm small mb-1">
                            <?= Yii::t('app', 'Match Analyst') ?>: <?= Html::encode((string) ($analysis['analyst']['name'] ?? '')) ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($coach['present'])):
                        $coachStyle = (string) ($coach['style'] ?? '');
                        $coachTrait = (string) ($coach['trait'] ?? '');
                        $styleColor = $coachStyle !== '' ? Staff::styleColor($coachStyle) : 'var(--gold)';
                    ?>
                        <!-- SIP-0105: the man on the touchline. He decides when a CPU side chases
                         a game or shuts it down, so he is worth a line of scouting. -->
                        <div class="d-flex align-items-center flex-wrap gap-2 mt-3 mb-2 pb-2"
                            style="border-bottom:1px solid rgba(148,163,184,.15)">
                            <span class="text-muted-gm small">
                                <i class="bi bi-person-vcard me-1"></i><?= Yii::t('app', 'Coach') ?>
                            </span>
                            <span class="text-white fw-bold small"><?= Html::encode((string) $coach['name']) ?></span>

                            <?php if ($coachStyle !== ''): ?>
                                <span class="badge" style="font-size:.62rem;background:<?= $styleColor ?>20;color:<?= $styleColor ?>;border:1px solid <?= $styleColor ?>40"
                                    title="<?= Html::encode(Staff::styleLabel($coachStyle)) ?>">
                                    <?= Staff::styleIcon($coachStyle) ?> <?= Html::encode(Staff::styleLabel($coachStyle)) ?>
                                </span>
                            <?php endif; ?>

                            <?php if ($coachTrait !== ''): ?>
                                <span class="badge" style="font-size:.62rem;background:rgba(245,158,11,.14);color:var(--gold);border:1px solid rgba(245,158,11,.35)"
                                    title="<?= Html::encode(Staff::traitDescription($coachTrait)) ?>">
                                    ★ <?= Html::encode(Staff::traitLabel($coachTrait)) ?>
                                </span>
                            <?php endif; ?>

                            <?php if ($detailTier >= 2): ?>
                                <span class="text-muted-gm" style="font-size:.72rem">
                                    <?= Yii::t('app', 'Skills') ?> <?= (int) $coach['ability'] ?> ·
                                    <?= Yii::t('app', 'Experience') ?> <?= (int) $coach['experience'] ?> ·
                                    <?= Yii::t('app', 'Efficiency') ?>
                                    <span class="fw-bold" style="color:<?= $styleColor ?>"><?= (int) $coach['efficiency'] ?></span>
                                </span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($standingsWindow)): ?>
                        <!-- SIP-0209 #13: standings for the two teams (same style as the standings page) -->
                        <div class="table-responsive mb-2">
                            <table class="table-gm w-100 mb-0" style="font-size:.85rem">
                                <thead>
                                    <tr>
                                        <th class="text-center" style="width:48px"><?= Yii::t('app', 'Pos') ?></th>
                                        <th><?= Yii::t('app', 'Team') ?></th>
                                        <th class="text-center"><?= Yii::t('app', 'Goal difference abbreviation') ?></th>
                                        <th class="text-center fw-bold text-gold"><?= Yii::t('app', 'Points abbreviation') ?></th>
                                        <th class="text-center"><?= Yii::t('app', 'Form') ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($standingsWindow as $r):
                                        $isFixtureTeam = in_array((int) $r['team_id'], [(int) $fixture->home_team_id, (int) $fixture->away_team_id], true);
                                    ?>
                                        <tr <?= $isFixtureTeam ? 'style="background: rgba(245, 158, 11, 0.1);"' : '' ?>>
                                            <td class="text-center">
                                                <span class="fw-bold <?= $r['position'] <= 3 ? 'text-gold' : 'text-white' ?>"><?= (int) $r['position'] ?></span>
                                            </td>
                                            <td>
                                                <span class="<?= $isFixtureTeam ? 'fw-bold text-gold' : 'text-white' ?>"><?= Html::encode($r['name']) ?></span>
                                            </td>
                                            <?php $gd = (int) $r['gd']; ?>
                                            <td class="text-center <?= $gd >= 0 ? 'text-success' : 'text-danger' ?>"><?= ($gd > 0 ? '+' : '') . $gd ?></td>
                                            <td class="text-center fw-bold text-gold"><?= (int) $r['points'] ?></td>
                                            <td class="text-center">
                                                <div class="d-flex gap-1 justify-content-center">
                                                    <?php foreach ($r['form'] as $res): ?>
                                                        <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:<?= $res === 'W' ? '#22c55e' : ($res === 'D' ? '#94a3b8' : '#ef4444') ?>"></span>
                                                    <?php endforeach; ?>
                                                    <?php if (empty($r['form'])): ?><span class="text-muted-gm">—</span><?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>



                    <div class="text-muted-gm small">
                        <?= Html::encode((string) ($analysis['summary'] ?? '')) ?>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <ul class="attribute-list">
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Formation') ?></span><span class="text-white"><?= Html::encode((string) ($analysis['formation']['module'] ?? '—')) ?> <span class="text-muted-gm">· <?= Html::encode((string) ($analysis['formation']['name'] ?? '')) ?></span></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Tactic') ?></span><span class="text-white"><?= Html::encode((string) ($analysis['formation']['tactic'] ?? '—')) ?></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Marking') ?></span><span class="text-white"><?= Html::encode((string) ($analysis['formation']['marking'] ?? '—')) ?></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Offside trap') ?></span><span class="text-white"><?= Html::encode((string) ($analysis['formation']['offside_trap'] ?? '—')) ?></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Effort') ?></span><span class="text-white"><?= (int) ($analysis['formation']['effort_level'] ?? 50) ?></span></li>
                        </ul>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'Department strength') ?></div>
                        <div class="d-flex flex-column gap-2">
                            <?= FixtureViewHelper::renderStrengthBar('GK', (int) ($analysis['strength']['dept']['GK'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('DF', (int) ($analysis['strength']['dept']['DF'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('MF', (int) ($analysis['strength']['dept']['MF'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('FW', (int) ($analysis['strength']['dept']['FW'] ?? 0)) ?>
                        </div>
                    </div>
                </div>

                <?php if ($recentFormations !== []): ?>
                    <div class="mt-3">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <div class="text-muted-gm small">
                                <i class="bi bi-clock-history me-1 text-gold"></i><?= Yii::t('app', 'Recent formations') ?>
                            </div>
                            <span class="text-muted-gm" style="font-size:.62rem">
                                <?= Yii::t('app', 'Latest completed matches available to this analyst.') ?>
                            </span>
                        </div>
                        <div class="d-flex flex-column gap-1">
                            <?php foreach ($recentFormations as $previous): ?>
                                <?php
                                $venueLabel = (string) ($previous['venue'] ?? '') === 'home'
                                    ? Yii::t('app', 'Home')
                                    : Yii::t('app', 'Away');
                                ?>
                                <div class="d-flex align-items-center gap-2 py-1 px-2" style="border:1px solid rgba(255,255,255,.07);border-radius:.35rem;background:rgba(255,255,255,.02);font-size:.7rem">
                                    <span class="text-muted-gm" style="min-width:4.5rem">
                                        <?= Yii::$app->formatter->asDate((int) ($previous['match_date'] ?? 0), 'short') ?>
                                    </span>
                                    <span class="badge-gm" style="font-size:.58rem"><?= Html::encode($venueLabel) ?></span>
                                    <strong class="text-gold" style="min-width:3.4rem"><?= Html::encode((string) ($previous['module'] ?? '—')) ?></strong>
                                    <span class="text-white flex-grow-1 text-truncate"><?= Html::encode((string) ($previous['opponent'] ?? '')) ?></span>
                                    <span class="text-white fw-bold">
                                        <?= (int) ($previous['goals_for'] ?? 0) ?>–<?= (int) ($previous['goals_against'] ?? 0) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($detailTier >= 1 && !empty($opponentSlots)): ?>
                    <?php
                    $jerseyColors = [
                        'GK' => ['body' => '#b45309', 'shine' => '#f59e0b', 'text' => '#fff'],
                        'DF' => ['body' => '#1d4ed8', 'shine' => '#60a5fa', 'text' => '#fff'],
                        'MF' => ['body' => '#15803d', 'shine' => '#4ade80', 'text' => '#fff'],
                        'WG' => ['body' => '#6d28d9', 'shine' => '#a78bfa', 'text' => '#fff'],
                        'FW' => ['body' => '#b91c1c', 'shine' => '#f87171', 'text' => '#fff'],
                    ];
                    $gkZone = PitchZoneHelper::DISPLAY_GK_ZONE;
                    $roleOrder = ['GK' => 0, 'DF' => 1, 'MF' => 2, 'WG' => 3, 'FW' => 4];
                    $sortedSlots = array_values($opponentSlots);
                    usort(
                        $sortedSlots,
                        fn($a, $b) => ($roleOrder[$a['position']] ?? 5) <=> ($roleOrder[$b['position']] ?? 5)
                    );

                    // The same tier-filtered slots feed the 3D scene and the textual list.
                    $oaSlotsExport = [];
                    foreach ($opponentSlots as $oaZone => $oaSlot) {
                        $oaSlotsExport[] = [
                            'zone'     => (int) $oaZone,
                            'name'     => $oaSlot['name'],
                            'number'   => (int) $oaSlot['number'],
                            'position' => (string) $oaSlot['position'],
                        ];
                    }
                    $this->registerJs(
                        'window.GM_OPPONENT_SLOTS = ' . Json::htmlEncode($oaSlotsExport) . ';'
                        . 'window.GM_OPPONENT_GK_ZONE = ' . $gkZone . ';'
                        . 'window.GM_OPPONENT_SIDE = ' . Json::htmlEncode($side) . ';',
                        \yii\web\View::POS_HEAD
                    );
                    ?>
                    <div class="mt-3">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <div class="text-muted-gm small"><?= Yii::t('app', 'Probable lineup') ?></div>
                        </div>
                        <div class="d-flex gap-3 align-items-start flex-wrap flex-md-nowrap">
                            <div class="oap-wrap" style="flex-shrink:0;width:315px;max-width:100%">
                                <div id="oa-pitch-3d-wrap" hidden>
                                    <div id="oa-pitch-3d-canvas" style="width:100%;aspect-ratio:2/3;border-radius:.5rem;overflow:hidden"></div>
                                </div>
                                <p id="oa-pitch-unavailable" class="text-muted-gm small" role="status"><?= Yii::t('app', '3D view unavailable. Data remains available below.') ?></p>
                            </div>
                            <!-- Lista giocatori per ruolo -->
                            <div class="flex-grow-1" style="font-size:1.2rem;line-height:1.8">
                                <!-- thead -->
                                <div class="d-flex align-items-center gap-1 mb-1" style="font-size:.56rem;color:rgba(255,255,255,.3);text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid rgba(255,255,255,.08);padding-bottom:2px">
                                    <span style="min-width:14px">#</span>
                                    <span class="flex-grow-1"><?= Yii::t('app', 'Player') ?></span>
                                    <?php if ($detailTier >= 1): ?><span style="min-width:22px;text-align:right">OVR</span><?php endif; ?>
                                    <?php if ($detailTier >= 2): ?><span style="min-width:26px;text-align:right"><?= Yii::t('app', 'Cond') ?></span><?php endif; ?>
                                    <?php if ($detailTier >= 3): ?><span style="min-width:18px;text-align:right"><?= Yii::t('app', 'Age') ?></span><?php endif; ?>
                                    <?php if ($detailTier >= 4): ?><span style="min-width:22px;text-align:right"><?= Yii::t('app', 'Form') ?></span><?php endif; ?>
                                </div>
                                <?php
                                $prevRole = null;
                                foreach ($sortedSlots as $s):
                                    $pos  = (string) ($s['position'] ?? '');
                                    $c    = $jerseyColors[$pos] ?? $jerseyColors['MF'];
                                    $ovr  = (int) ($s['ovr'] ?? 0);
                                    $cond = (int) ($s['condition'] ?? 100);
                                    $age  = (int) ($s['age'] ?? 0);
                                    $form = (int) ($s['form'] ?? 50);
                                    $num  = (int) ($s['number'] ?? 0);
                                    $ovrColor  = $ovr >= 75 ? 'var(--accent-green)' : ($ovr >= 60 ? 'var(--gold)' : 'var(--text-secondary)');
                                    $condColor = $cond >= 80 ? 'var(--accent-green)' : ($cond >= 60 ? 'var(--gold)' : 'var(--accent-red)');
                                    $formColor = $form >= 70 ? 'var(--accent-green)' : ($form >= 45 ? 'rgba(255,255,255,.4)' : 'var(--accent-red)');
                                ?>
                                    <?php if ($pos !== $prevRole): ?>
                                        <?php if ($prevRole !== null): ?><div style="height:5px"></div><?php endif; ?>
                                        <div style="font-size:.58rem;color:<?= $c['shine'] ?>;font-weight:700;text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid rgba(255,255,255,.06);margin-bottom:2px"><?= Html::encode($pos) ?></div>
                                        <?php $prevRole = $pos; ?>
                                    <?php endif; ?>
                                    <div class="d-flex align-items-center gap-1" style="padding:1px 0">
                                        <span style="min-width:14px;color:rgba(255,255,255,.35);font-size:.62rem"><?= $num ?></span>
                                        <span class="flex-grow-1 text-white" style="font-size:.7rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= Html::encode((string) ($s['name'] ?? '')) ?></span>
                                        <?php if ($detailTier >= 1 && $ovr > 0): ?>
                                            <span style="font-size:.62rem;font-weight:700;color:<?= $ovrColor ?>;min-width:22px;text-align:right"><?= $ovr ?></span>
                                        <?php endif; ?>
                                        <?php if ($detailTier >= 2): ?>
                                            <span style="font-size:.58rem;color:<?= $condColor ?>;min-width:26px;text-align:right" title="Condition"><?= $cond ?>%</span>
                                        <?php endif; ?>
                                        <?php if ($detailTier >= 3 && $age > 0): ?>
                                            <span style="font-size:.56rem;color:rgba(255,255,255,.3);min-width:18px;text-align:right"><?= $age ?>y</span>
                                        <?php endif; ?>
                                        <?php if ($detailTier >= 4): ?>
                                            <span style="font-size:.58rem;color:<?= $formColor ?>;min-width:22px;text-align:right" title="Form"><?= $form ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php elseif ($detailTier === 0): ?>
                    <div class="mt-3 text-muted-gm small">
                        <?= Yii::t('app', 'Hire a Match Analyst to see the probable lineup.') ?>
                    </div>
                <?php endif; ?>

                <?php if ($detailTier >= 2 && !empty($analysis['special_roles'])): ?>
                    <div class="mt-3 analysis-pills">
                        <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'Special roles') ?></div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ((array) $analysis['special_roles'] as $role => $info): ?>
                                <?php if (!is_array($info) || empty($info['name'])) continue; ?>
                                <?php
                                $roleTitle = match ((string) $role) {
                                    'captain' => Yii::t('app', 'Captain'),
                                    'penalty' => Yii::t('app', 'Penalty taker'),
                                    'freekick' => Yii::t('app', 'Free kick taker'),
                                    'corner' => Yii::t('app', 'Corner taker'),
                                    default => ucfirst((string) $role),
                                };
                                ?>
                                <span class="badge-gm" style="font-size:.68rem;background:rgba(245,158,11,.10);color:var(--gold);border:1px solid rgba(245,158,11,.25)">
                                    <?= Html::encode($roleTitle) ?>: <?= Html::encode((string) $info['name']) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="row g-3 mt-1">
                    <div class="col-md-6">
                        <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'Strong points') ?></div>
                        <ul class="mb-0 ps-3 text-white small">
                            <?php foreach ((array) ($analysis['strengths'] ?? []) as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'Weak spots') ?></div>
                        <ul class="mb-0 ps-3 text-white small">
                            <?php foreach ((array) ($analysis['weaknesses'] ?? []) as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4 d-flex flex-column gap-4">
            <?php
            // SIP-0216: suggestions are shown only once the AI analyst has been asked,
            // so they come from the persisted request payload, not from the page-load build.
            $bestLineup = is_array($aiPayload['best_lineup'] ?? null) ? $aiPayload['best_lineup'] : [];
            $recommendations = is_array($bestLineup['recommendations'] ?? null) ? $bestLineup['recommendations'] : [];
            $blTier = (int) ($bestLineup['tier'] ?? 0);
            // Gate the "hire an analyst" hint on the live tier: the payload tier only
            // exists after a request, and would otherwise scold a manager who has one.
            $analystTier = (int) ($analysis['analyst']['detail_tier'] ?? 0);
            // Keyed by suggestion id (1-based); missing entries just render no rationale.
            $lineupRationale = is_array($aiPayload['lineup_rationale'] ?? null) ? $aiPayload['lineup_rationale'] : [];
            $fixtureScheduled = (int) $fixture->status === \app\models\Fixture::STATUS_SCHEDULED;
            $applyUrl = \yii\helpers\Url::to(['/formation/apply-from-opponent']);
            $csrfName  = Yii::$app->request->csrfParam;
            $csrfToken = Yii::$app->request->csrfToken;
            ?>
            <div class="gm-card">
                <h3 class="h5 mb-3 text-white">
                    <i class="bi bi-lightning-charge text-gold me-2"></i><?= Yii::t('app', 'Recommended lineup') ?>
                </h3>

                <?php if ($analystTier <= 0): ?>
                    <p class="text-muted-gm small mb-0">
                        <?= Yii::t('app', 'Hire a Match Analyst to unlock lineup recommendations.') ?>
                    </p>
                <?php elseif (empty($recommendations)): ?>
                    <p class="text-muted-gm small mb-0">
                        <?= $requestStatus === 'pending'
                            ? Yii::t('app', 'The Match Analyst is studying the opponent…')
                            : Yii::t('app', 'Ask the Match Analyst to get the formations recommended against this opponent.') ?>
                    </p>
                <?php else: ?>
                    <?php if (!$fixtureScheduled): ?>
                        <div class="alert-gm mb-3" style="background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);border-radius:.5rem;padding:.5rem .75rem;font-size:.72rem;color:#f87171">
                            <?= Yii::t('app', 'Match already started — lineup cannot be changed.') ?>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex flex-column gap-2" id="lineup-recs">
                        <?php foreach ($recommendations as $i => $rec): ?>
                            <?php
                            $module      = Html::encode((string) ($rec['module_name'] ?? $rec['module'] ?? ''));
                            $tacticLabel = Html::encode((string) ($rec['tactic_label'] ?? ''));
                            $myAtt  = (int) ($rec['my_att']  ?? 0);
                            $myDef  = (int) ($rec['my_def']  ?? 0);
                            $oppAtt = (int) ($rec['opp_att'] ?? 0);
                            $oppDef = (int) ($rec['opp_def'] ?? 0);
                            $isTop  = $i === 0;
                            ?>
                            <div style="background:rgba(255,255,255,<?= $isTop ? '.06' : '.03' ?>);border:1px solid rgba(255,255,255,<?= $isTop ? '.12' : '.06' ?>);border-radius:.6rem;padding:.6rem .8rem">
                                <div class="d-flex align-items-center justify-content-between mb-1">
                                    <span style="font-size:.8rem;font-weight:700;color:<?= $isTop ? 'var(--gold)' : '#fff' ?>">
                                        <?= $module ?> · <?= $tacticLabel ?>
                                    </span>
                                    <?php if ($isTop): ?>
                                        <span style="font-size:.6rem;background:rgba(245,158,11,.15);color:var(--gold);border:1px solid rgba(245,158,11,.3);border-radius:3px;padding:1px 5px">#1</span>
                                    <?php else: ?>
                                        <span style="font-size:.6rem;color:var(--text-secondary)">#<?= $i + 1 ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($blTier >= 2 && ($myAtt > 0 || $oppDef > 0)): ?>
                                    <div style="font-size:.65rem;color:var(--text-secondary);margin-bottom:.4rem">
                                        ATT <?= $myAtt ?> vs DEF <?= $oppDef ?> opp
                                        · DEF <?= $myDef ?> vs ATT <?= $oppAtt ?> opp
                                    </div>
                                <?php endif; ?>
                                <?php $why = trim((string) ($lineupRationale[$i + 1] ?? '')); ?>
                                <?php if ($why !== ''): ?>
                                    <div style="font-size:.65rem;color:var(--text-secondary);margin-bottom:.4rem;font-style:italic;opacity:.85">
                                        <i class="bi bi-robot me-1"></i><?= Html::encode($why) ?>
                                    </div>
                                <?php endif; ?>
                                <button
                                    class="btn btn-gold w-100"
                                    style="font-size:.72rem;padding:.25rem .5rem"
                                    <?= !$fixtureScheduled ? 'disabled' : '' ?>
                                    onclick="gmApplyLineup(<?= (int) $fixture->id ?>, <?= Html::encode(json_encode((string)($rec['module'] ?? ''))) ?>, <?= Html::encode(json_encode((string)($rec['tactic'] ?? ''))) ?>)">
                                    <?= Yii::t('app', 'Apply') ?>
                                </button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="gm-card">
                <h3 class="h5 mb-3 text-white">
                    <i class="bi bi-robot text-gold me-2"></i><?= Yii::t('app', 'Match Analyst') ?>
                </h3>

                <?php if (!empty($analysis['analyst']['present'])): ?>
                    <?php if (!$request): ?>
                        <div class="text-muted-gm small mb-3">
                            <?= Yii::t('app', 'Ask the Match Analyst for a tactical summary and counter measures. Higher detail tiers unlock more depth.') ?>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <span class="badge-gm" style="font-size:.68rem;background:rgba(255,255,255,.05);color:var(--text-secondary);border:1px solid rgba(255,255,255,.1)">
                            <?= Html::encode($requestStatus) ?>
                        </span>
                    </div>

                    <?php if (!empty($aiPayload['summary'] ?? '')): ?>
                        <p class="text-white small mb-3"><?= Html::encode((string) $aiPayload['summary']) ?></p>
                    <?php elseif ($requestStatus === 'pending'): ?>
                        <div class="text-muted-gm small"><?= Yii::t('app', 'Match analysis queued. You will get a notification when ready.') ?></div>
                    <?php elseif ($requestStatus === 'failed'): ?>
                        <div class="text-muted-gm small text-warning"><?= Html::encode((string) ($request?->ai_error ?? Yii::t('app', 'Match Analyst not available right now.'))) ?></div>
                    <?php else: ?>
                        <div class="text-muted-gm small"><?= Yii::t('app', 'No Match Analyst comment yet.') ?></div>
                    <?php endif; ?>

                    <div class="d-grid gap-2 mt-3">
                        <?php
                        // Status, not payload: a FAILED analysis still writes a fallback
                        // payload, which used to hide the button and strand the manager with
                        // no way to ask again. And a READY one is never re-asked.
                        $requestWindowOpen = \app\components\OpponentAnalysisService::isRequestWindowOpen($fixture);
                        $canAsk = $requestWindowOpen
                            && $requestStatus !== 'pending'
                            && $requestStatus !== 'ready';
                        ?>
                        <?php if ($canAsk): ?>
                            <?= Html::beginForm(['/fixture/request-opponent-analysis', 'id' => $fixture->id], 'post') ?>
                            <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->csrfToken ?>">
                            <input type="hidden" name="side" value="<?= Html::encode($side) ?>">
                            <button type="submit" class="btn btn-gold w-100">
                                <?= Yii::t('app', 'Ask Match Analyst') ?>
                            </button>
                            <?= Html::endForm() ?>
                        <?php elseif (!$requestWindowOpen && $requestStatus !== 'ready'): ?>
                            <div class="text-muted-gm small">
                                <?= Yii::t('app', 'The pre-match analysis request window is closed.') ?>
                            </div>
                        <?php endif; ?>
                        <?= Html::a(Yii::t('app', 'Back to match'), ['view', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold w-100']) ?>
                    </div>
                <?php else: ?>
                    <div class="text-muted-gm small mb-3">
                        <?= Yii::t('app', 'Hire a Match Analyst to unlock opponent analysis. Detail tier only changes the amount of detail.') ?>
                    </div>
                    <div class="d-grid gap-2 mt-3">
                        <?= Html::a(Yii::t('app', 'Back to match'), ['view', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold w-100']) ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($aiPayload)): ?>
                <div class="gm-card">
                    <h3 class="h5 mb-3 text-white">
                        <i class="bi bi-chat-square-text text-gold me-2"></i><?= Yii::t('app', 'Expert comment') ?>
                    </h3>
                    <?php if (!empty($aiPayload['strengths'])): ?>
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Strong points') ?></div>
                        <ul class="mb-2 ps-3 text-white small">
                            <?php foreach ((array) $aiPayload['strengths'] as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($aiPayload['weaknesses'])): ?>
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Weak spots') ?></div>
                        <ul class="mb-2 ps-3 text-white small">
                            <?php foreach ((array) $aiPayload['weaknesses'] as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($detailTier >= 3 && !empty($aiPayload['counter_measures'])): ?>
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Counter measures') ?></div>
                        <ul class="mb-0 ps-3 text-white small">
                            <?php foreach ((array) $aiPayload['counter_measures'] as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($detailTier >= 3 && !empty($aiPayload['danger_players'])): ?>
                        <div class="text-muted-gm small mb-1 mt-2"><?= Yii::t('app', 'Danger players') ?></div>
                        <ul class="mb-0 ps-3 text-white small">
                            <?php foreach ((array) $aiPayload['danger_players'] as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($detailTier >= 3 && !empty($aiPayload['coach_read'])): ?>
                        <!-- SIP-0105: reading the opposing coach is scout work, so it costs an
                             AI request and a tier-3 analyst. Qualitative by design: the minutes
                             live in the engine, and only the engine may claim them. -->
                        <div class="text-muted-gm small mb-1 mt-2">
                            <i class="bi bi-person-vcard me-1"></i><?= Yii::t('app', 'Reading the coach') ?>
                        </div>
                        <ul class="mb-0 ps-3 text-white small">
                            <?php foreach ((array) $aiPayload['coach_read'] as $item): ?>
                                <li><?= Html::encode((string) $item) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
    function gmApplyLineup(fixtureId, module, tactic) {
        var btn = event.currentTarget;
        btn.disabled = true;
        btn.textContent = '...';
        fetch(<?= json_encode($applyUrl) ?>, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: <?= json_encode($csrfName) ?> + '=' + encodeURIComponent(<?= json_encode($csrfToken) ?>) +
                    '&fixture_id=' + fixtureId +
                    '&module=' + encodeURIComponent(module) +
                    '&tactic=' + encodeURIComponent(tactic)
            })
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                if (data.success && data.redirect) {
                    window.location.href = data.redirect;
                } else {
                    alert(data.message || 'Errore');
                    btn.disabled = false;
                    btn.textContent = <?= json_encode(Yii::t('app', 'Apply')) ?>;
                }
            })
            .catch(function() {
                alert('Errore di rete');
                btn.disabled = false;
                btn.textContent = <?= json_encode(Yii::t('app', 'Apply')) ?>;
            });
    }
</script>
