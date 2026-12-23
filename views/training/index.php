<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var array $skill   training_skill row */
/** @var array $tactic  training_tactic row */
/** @var array $tacticPlan training_tactic_plan row */
/** @var array $tacticDelta */
/** @var array $staffBonus */
/** @var int   $season */
/** @var bool  $matchSoon */
/** @var int   $offsideTrap */

use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\web\View;
use app\components\PlayerAttributeHelper;
use app\components\TacticalTrainingHelper;
use app\components\TrainingPlayerHelper;
use app\components\UiIconHelper;
use app\assets\TrainingProgressAsset;
use app\assets\TrainingStatsAsset;
use app\assets\TrainingViewAsset;

$this->title = Yii::t('app', 'Training');
$this->params['breadcrumbs'][] = $this->title;
TrainingViewAsset::register($this);

$tab = Yii::$app->request->get('tab', 'fisico');
$talentDefs = PlayerAttributeHelper::talentDefinitions();

$trainingFields = TrainingPlayerHelper::fields();
$trainingAllocLabels = [
    'alloc_forma' => Yii::t('app', 'Form'),
    'alloc_cond' => Yii::t('app', 'Condition'),
    'alloc_po' => Yii::t('app', 'Saves'),
    'alloc_df' => Yii::t('app', 'Defence'),
    'alloc_cn' => Yii::t('app', 'Tackles'),
    'alloc_pa' => Yii::t('app', 'Passes'),
    'alloc_rg' => Yii::t('app', 'Playmaker'),
    'alloc_cr' => Yii::t('app', 'Cross'),
    'alloc_tc' => Yii::t('app', 'Technique'),
    'alloc_tr' => Yii::t('app', 'Shot'),
    'alloc_calci_piazzati' => Yii::t('app', 'Set Pieces'),
    'alloc_creativita' => Yii::t('app', 'Creativity'),
    'alloc_dribbling' => Yii::t('app', 'Dribbling'),
    'alloc_velocita' => Yii::t('app', 'Speed'),
    'alloc_visione' => Yii::t('app', 'Vision'),
    'alloc_marcatura' => Yii::t('app', 'Marking'),
    'alloc_riflessi' => Yii::t('app', 'Reflexes'),
    'alloc_finalizzazione' => Yii::t('app', 'Finishing'),
    'alloc_freddezza' => Yii::t('app', 'Composure'),
    'alloc_colpo_di_testa' => Yii::t('app', 'Heading'),
];
$playerTrainingMap = [];
foreach (($trainingPlayers ?? []) as $p) {
    $playerTrainingMap[(int) $p->id] = $trainingRows[(int) $p->id] ?? TrainingPlayerHelper::seedFromLegacy($skill);
}
$selectedPlayer = $selectedPlayer ?? (!empty($trainingPlayers) ? $trainingPlayers[0] : null);
$selectedPlayerId = (int) ($selectedPlayerId ?? ($selectedPlayer ? (int) $selectedPlayer->id : 0));
$selectedPlayerTraining = $selectedPlayerTraining ?? TrainingPlayerHelper::seedFromLegacy($skill);
$selectedRolePreset = $selectedPlayer ? TrainingPlayerHelper::rolePreset((string) $selectedPlayer->position) : TrainingPlayerHelper::rolePreset('MF');
$selectedCurrentValues = $selectedPlayer ? TrainingPlayerHelper::currentValues($selectedPlayer) : [];

$statBar = function (int $val, string $color): string {
    return '<div style="background:rgba(255,255,255,.08);border-radius:2px;height:3px;overflow:hidden">'
        . '<div style="width:' . $val . '%;height:100%;background:' . $color . ';border-radius:2px"></div></div>';
};
// Same green/gold/red thresholds used for form/freshness/condition elsewhere (e.g. views/team/view.php):
// a continuous red→green RGB lerp passes through muddy olive/brown mid-tones that read as washed out.
$statColor = static fn(int $v): string => $v >= 80 ? 'var(--accent-green)' : ($v >= 55 ? 'var(--gold)' : 'var(--accent-red)');
$slider = function(string $name, int $val, string $label, string $desc, string $color = 'var(--gold)', bool $projected = false, bool $showProgress = false, ?int $currentValue = null, ?float $deltaValue = null): string {
    $val = (int) round($val / 5) * 5;
    $val = max(0, min(100, $val));
    $proj = '';
    if ($projected) {
        $net = $val - 5;
        $isGym = in_array($name, ['alloc_forma', 'alloc_cond'], true);
        $isOrganization = in_array($name, TacticalTrainingHelper::ORGANIZATION_FIELDS, true);
        if ($isOrganization) {
            $maintenance = TacticalTrainingHelper::organizationMaintenance((int) ($currentValue ?? 0));
            $organizationNet = $val - $maintenance;
            $organizationLevel = max(0, min(100, (int) ($currentValue ?? 0)));
            $atUpperLimit = $organizationLevel >= 100 && $organizationNet >= 0.0;
            $atLowerLimit = $organizationLevel <= 0 && $organizationNet <= 0.0;
            $isStable = $atUpperLimit || $atLowerLimit || abs($organizationNet) < 0.001;
            $projText = $isStable ? '=' : ($organizationNet > 0.0 ? '+' : '-');
            $projColor = !$isStable && $organizationNet > 0.0
                ? 'var(--accent-green)'
                : (!$isStable ? 'var(--accent-red)' : 'var(--text-secondary)');
            $projTitle = Html::encode(Yii::t('app', 'Maintenance threshold: {points}', [
                'points' => number_format($maintenance, 1, '.', ''),
            ]));
            $proj = '<span id="proj_' . $name . '" class="trn-slider-proj" title="' . $projTitle . '" style="color:' . $projColor . '">' . $projText . '</span>';
        } elseif ($isGym) {
            // alloc=50→+1.0/d, alloc=100→+2.1/d, alloc=0→-1.0/d
            $gymDelta = $net >= 0 ? ($net / 95.0) * (19.0 / 9.0) : ($net / 5.0);
            $projText  = ($gymDelta >= 0 ? '+' : '') . number_format($gymDelta, 1, '.', '') . '/d';
            $projColor = $gymDelta >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
        } elseif ($net > 0) {
            $sv = (int) ($currentValue ?? 50);
            $pm = $sv < 40 ? 1.35 : ($sv < 80 ? 1.0 : 0.45);
            $projText = '+' . round($net / 95.0 * $pm, 2) . '/w';
            $projColor = 'var(--accent-green)';
        } elseif ($net === 0) {
            $projText = '=';
            $projColor = 'var(--text-secondary)';
        } else {
            $projText = '-' . round(abs($net) / 5.0 * 0.5, 2) . '/w';
            $projColor = 'var(--accent-red)';
        }
        if (!$isOrganization) {
            $proj = '<span id="proj_' . $name . '" class="trn-slider-proj" style="color:' . $projColor . '">' . $projText . '</span>';
        }
    }
    $skillBar = '';
    $levelCell = '';
    if ($showProgress) {
        $displayVal = max(0, min(100, (int) ($currentValue ?? $val)));
        $deltaBadge = '';
        // Only show the delta when there is a real one to show: a hardcoded Δ0.0 next to
        // every skill would read as "training did nothing" rather than "no data".
        if ($deltaValue !== null) {
            $delta = (float) $deltaValue;
            $deltaColor = $delta > 0 ? 'var(--accent-green)' : ($delta < 0 ? 'var(--accent-red)' : 'var(--text-secondary)');
            $deltaText = ($delta > 0 ? '+' : '') . number_format($delta, 1, '.', '');
            $deltaBadge = '<span id="delta_' . $name . '" class="trn-slider-delta" style="color:' . $deltaColor . '">Δ' . $deltaText . '</span>';
        }
        // The level cell spans both grid rows (see .trn-g-level) so the current value,
        // the delta badge and the projection trend stack vertically centered between
        // the slider's name/skill-bar row and its description/control row — the
        // projection is not a description-row footnote, it belongs with the number.
        $levelCell = '<span id="lv_' . $name . '" class="trn-g-level-num">' . $displayVal . '</span>' . $deltaBadge . $proj;
        $skillBar = '<div class="trn-slider-bar-track"><div id="bar_' . $name . '" class="trn-slider-bar-fill" style="width:' . $displayVal . '%;background:' . $color . '"></div></div>';
    }
    // Seven grid items per slider, emitted in document order into a shared parent
    // `.trn-slider-grid` (4 columns × 2 rows): name/level/skill-bar/(empty) on row 1,
    // desc/control/output on row 2 — the level cell spans both rows (grid-row: span 2),
    // consuming its row-2 column so only one empty filler cell is needed (row 1 col 4).
    // This is what keeps every slider's name, level, bar, control and value aligned in
    // the same columns down the whole group, instead of each row sizing itself
    // independently.
    return '<div class="trn-g-name">' . $label . '</div>'
         . '<div class="trn-g-level">' . $levelCell . '</div>'
         . '<div class="trn-g-skillbar">' . $skillBar . '</div>'
         . '<div class="trn-g-cell"></div>'
         . '<div class="trn-g-desc">' . $desc . '</div>'
         . '<div class="trn-g-control"><input type="range" class="trn-slider-input" name="' . $name . '" id="sl_' . $name . '" value="' . $val . '" min="0" max="100" step="5"'
         . ' data-current-skill="' . ((int) ($currentValue ?? 50)) . '"'
         . ' style="accent-color:' . $color . '"'
         . ' oninput="updateSlider(\'' . $name . '\',this.value)"></div>'
         . '<div class="trn-g-value"><span id="lbl_' . $name . '" style="color:' . $color . '">' . $val . '</span></div>';
};
?>

<div class="py-2 training-view">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <h1 class="h3 fw-black mb-0"><?= Yii::t('app', 'Training') ?></h1>
        <?php if (!empty($staffBonus['tactical']) || !empty($staffBonus['physical'])): ?>
        <div style="font-size:.72rem;color:var(--text-secondary)">
            <?= Yii::t('app', 'Staff') ?> — <?= Yii::t('app', 'Physical') ?>: <span style="color:var(--gold)">+<?= $staffBonus['physical'] ?>%</span>
            · <?= Yii::t('app', 'Tactical') ?>: <span style="color:var(--accent-green)">+<?= $staffBonus['tactical'] ?>%</span>
        </div>
        <?php endif; ?>
    </div>

    <!-- Tab switcher -->
    <?php
    $trainingTabs = [
        'fisico' => ['icon' => 'bi-person-arms-up', 'label' => Yii::t('app', 'Physical')],
        'tattico' => ['icon' => 'bi-grid-3x3', 'label' => Yii::t('app', 'Tactical')],
        'statistiche' => ['icon' => 'bi-graph-up', 'label' => Yii::t('app', 'Statistics')],
    ];
    ?>
    <ul class="nav nav-tabs mb-4" role="tablist">
        <?php foreach ($trainingTabs as $tabId => $tabMeta): ?>
        <li class="nav-item" role="presentation">
            <a class="nav-link <?= $tab === $tabId ? 'active' : '' ?>"
               href="<?= Url::to(['/training/index', 'tab' => $tabId]) ?>">
                <i class="bi <?= Html::encode($tabMeta['icon']) ?> me-1"></i><?= Html::encode($tabMeta['label']) ?>
            </a>
        </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($tab === 'fisico' || $tab === 'tattico'): ?>
    <!-- SIP-0307 lotto 2: budget punti sempre visibile mentre scorri gli slider. -->
    <div class="trn-budget-bar">
        <?php if ($tab === 'fisico'): ?>
            <div class="trn-budget-item">
                <div class="trn-budget-head"><span class="trn-budget-name">💚 <?= Yii::t('app', 'Gym') ?></span><span id="gym-pts-sticky" class="trn-budget-val" style="color:var(--accent-green)">0/100</span></div>
                <div class="trn-budget-track"><span id="gym-bar-sticky" class="trn-budget-fill" style="width:0%;background:var(--accent-green)"></span></div>
            </div>
            <div class="trn-budget-item">
                <div class="trn-budget-head"><span class="trn-budget-name">🎯 <?= Yii::t('app', 'Technical') ?></span><span id="tech-pts-sticky" class="trn-budget-val" style="color:var(--gold)">0/100</span></div>
                <div class="trn-budget-track"><span id="tech-bar-sticky" class="trn-budget-fill" style="width:0%;background:var(--gold)"></span></div>
            </div>
        <?php else: ?>
            <div class="trn-budget-item">
                <div class="trn-budget-head"><span class="trn-budget-name">⚡ <?= Yii::t('app', 'Tactical focus') ?></span><span id="focus-pts-sticky" class="trn-budget-val" style="color:var(--gold)">0/100</span></div>
                <div class="trn-budget-track"><span id="focus-bar-sticky" class="trn-budget-fill" style="width:0%;background:var(--gold)"></span></div>
            </div>
            <div class="trn-budget-item">
                <div class="trn-budget-head"><span class="trn-budget-name">🛡️ <?= Yii::t('app', 'Defensive organization') ?></span><span id="organization-pts-sticky" class="trn-budget-val" style="color:var(--gold)">0/100</span></div>
                <div class="trn-budget-track"><span id="organization-bar-sticky" class="trn-budget-fill" style="width:0%;background:var(--gold)"></span></div>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'fisico'): ?>
    <!-- ── FISICO TAB ─────────────────────────────────── -->
    <?php
    $playerIds = array_map(fn($p) => (int) $p->id, $trainingPlayers ?? []);
    $talentsByPlayer = [];
    if (!empty($playerIds)) {
        $allTalents = \app\models\PlayerTalent::find()->where(['player_id' => $playerIds])->orderBy(['level' => SORT_DESC])->all();
        foreach ($allTalents as $t) {
            $talentsByPlayer[(int) $t->player_id][] = $t;
        }
    }
    ?>
    <?php
    // SIP-0211: head-coach "Rest Day" trait — grant a post-win rest that makes the
    // players who featured recover freshness (gym bypass) at the next training cycle.
    if (\app\components\CoachTraitService::teamTrait((int) $team->id) === \app\models\Staff::TRAIT_REST_DAY):
    ?>
        <div class="gm-card mb-3" style="border-left:3px solid var(--gold)">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div>
                    <div class="fw-bold text-white"><span class="me-1">😴</span><?= Yii::t('app', 'Rest Day') ?> <span class="text-muted-gm" style="font-size:.75rem">— <?= Html::encode(Yii::t('app', 'Head coach trait')) ?></span></div>
                    <div class="text-muted-gm" style="font-size:.8rem"><?= Yii::t('app', 'After a win, the players who featured rest (gym set to 0 for one cycle) and recover freshness — without changing their gym plan.') ?></div>
                </div>
                <div>
                    <?php if ((int) $team->coach_rest_pending === 1): ?>
                        <span class="badge bg-dark text-gold"><i class="bi bi-hourglass-split me-1"></i><?= Yii::t('app', 'Rest scheduled for next cycle') ?></span>
                    <?php elseif ((int) $team->coach_rest_available === 1): ?>
                        <?= Html::beginForm(['/team/coach-rest-day'], 'post') ?>
                            <?= Html::submitButton('<i class="bi bi-moon-stars me-1"></i>' . Yii::t('app', 'Grant rest day'), ['class' => 'btn btn-gold btn-sm', 'encode' => false]) ?>
                        <?= Html::endForm() ?>
                    <?php else: ?>
                        <span class="text-muted-gm" style="font-size:.78rem"><?= Yii::t('app', 'Available after your next win.') ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="gm-card" style="max-height:1080px;overflow:auto">
                <h3 class="h5 fw-bold text-white mb-3"><i class="bi bi-people text-gold me-2"></i><?= Yii::t('app', 'Players') ?></h3>
                <div class="d-grid gap-2">
                    <?php foreach (($trainingPlayers ?? []) as $idx => $p): ?>
                    <?php
                    $row = $playerTrainingMap[(int) $p->id] ?? TrainingPlayerHelper::seedFromLegacy($skill);
                    $isInjured = (int) ($p->injury_weeks ?? 0) > 0;
                    ?>
                    <button type="button"
                            class="btn btn-outline-secondary text-start player-train-item <?= (int) $p->id === $selectedPlayerId ? 'active' : '' ?>"
                            data-player-id="<?= (int) $p->id ?>"
                            data-injured="<?= $isInjured ? '1' : '0' ?>"
                            style="padding:.55rem .65rem;border-color:<?= $isInjured ? 'rgba(248,113,113,.9)' : 'var(--border)' ?>;<?= $isInjured ? 'box-shadow:inset 0 0 0 1px rgba(248,113,113,.2)' : '' ?>"
                            onclick="selectTrainingPlayer(<?= (int) $p->id ?>)">
                        <?php
                            $formColor  = $statColor((int) $p->form);
                            $freshColor = $statColor((int) $p->freshness);
                            $condColor  = $statColor((int) $p->condition);
                            $morColor   = $statColor((int) $p->morale);
                        ?>
                        <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.15rem">
                            <?= UiIconHelper::renderPositionBadge((string) $p->position, true, 10, 'font-size:.58rem;padding:.1rem .3rem') ?>
                            <span style="font-weight:700;font-size:.76rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= Html::encode($p->name) ?></span>
                            <?php if ($isInjured): ?>
                                <span class="text-danger"
                                      title="<?= Html::encode(Yii::t('app', 'Injured for {weeks} week(s). Training suspended.', ['weeks' => (int) $p->injury_weeks])) ?>">
                                    <i class="bi bi-bandaid-fill"></i>
                                </span>
                            <?php endif; ?>
                            <span style="margin-left:auto;font-weight:800;font-size:.72rem;color:var(--gold)"><?= (int) $p->getNaturalOverall() ?></span>
                        </div>
                        <div class="trn-pstat-grid">
                            <div>
                                <div class="trn-pstat-head">
                                    <span><?= Yii::t('app', 'Form') ?></span><span style="color:<?= $formColor ?>"><?= $p->form ?>%</span>
                                </div>
                                <?= $statBar($p->form, $formColor) ?>
                            </div>
                            <div>
                                <div class="trn-pstat-head">
                                    <span><?= Yii::t('app', 'Fresh.') ?></span><span style="color:<?= $freshColor ?>"><?= $p->freshness ?>%</span>
                                </div>
                                <?= $statBar($p->freshness, $freshColor) ?>
                            </div>
                            <div>
                                <div class="trn-pstat-head">
                                    <span><?= Yii::t('app', 'Cond.') ?></span><span style="color:<?= $condColor ?>"><?= $p->condition ?>%</span>
                                </div>
                                <?= $statBar($p->condition, $condColor) ?>
                            </div>
                            <div>
                                <div class="trn-pstat-head">
                                    <span><?= Yii::t('app', 'Mor.') ?></span><span style="color:<?= $morColor ?>"><?= $p->morale ?>%</span>
                                </div>
                                <?= $statBar($p->morale, $morColor) ?>
                            </div>
                        </div>
                        <?php $pTalents = $talentsByPlayer[(int) $p->id] ?? []; ?>
                        <?php if (!empty($pTalents)): ?>
                        <div style="display:flex;gap:.25rem;flex-wrap:wrap;margin-top:.2rem">
                            <?php foreach ($pTalents as $t):
                                $tLabel = Yii::t('app', $talentDefs[(string) $t->code]['label'] ?? ucfirst((string) $t->code));
                                $lvColor = (int) $t->level >= 3 ? 'var(--gold)' : ((int) $t->level >= 2 ? 'var(--accent-green)' : 'var(--text-secondary)');
                                $talentProgress = (int) round(max(0.0, min(1.0, (float) $t->progress_xp)) * 100);
                                $talentSignal = PlayerAttributeHelper::talentTrainingSignal((string) $t->code, (string) $p->position, $row);
                                $sourceParts = [];
                                foreach (PlayerAttributeHelper::talentTrainingSources((string) $t->code, (string) $p->position) as $field => $weight) {
                                    $sourceParts[] = ($trainingAllocLabels[$field] ?? $field) . ' ' . (int) round($weight * 100) . '%';
                                }
                                $talentTitle = Yii::t('app', 'Training sources: {sources}. Current signal: {signal}/100.', [
                                    'sources' => implode(', ', $sourceParts),
                                    'signal' => (int) round($talentSignal),
                                ]);
                            ?>
                            <span style="font-size:.5rem;background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.2);border-radius:.2rem;padding:0 .25rem;color:<?= $lvColor ?>"
                                  title="<?= Html::encode($talentTitle) ?>">
                                <?= Html::encode($tLabel) ?> <?= (int) $t->level ?> · <?= $talentProgress ?>%
                            </span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="gm-card">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                    <h3 class="trn-player-heading mb-0">
                        <i class="bi bi-person-arms-up text-gold me-2"></i><span id="selected-player-label"><?= Html::encode($selectedPlayer ? $selectedPlayer->name . ' (' . $selectedPlayer->position . ')' : '—') ?></span>
                    </h3>
                </div>

                <form method="post" action="<?= Url::to(['/training/save-skill']) ?>" id="player-training-form">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
                    <input type="hidden" name="player_id" id="training-player-id" value="<?= (int) $selectedPlayerId ?>">
                    <?php $selectedIsInjured = $selectedPlayer && (int) ($selectedPlayer->injury_weeks ?? 0) > 0; ?>
                    <div id="training-injury-notice"
                         class="mb-3"
                         style="<?= $selectedIsInjured ? 'display:flex' : 'display:none' ?>;align-items:center;gap:.5rem;padding:.55rem .75rem;border:1px solid rgba(248,113,113,.65);background:rgba(220,38,38,.12);border-radius:.45rem;color:#fca5a5;font-size:.78rem">
                        <i class="bi bi-bandaid-fill"></i>
                        <span id="training-injury-message">
                            <?= $selectedIsInjured
                                ? Html::encode(Yii::t('app', 'Injured for {weeks} week(s). Training suspended.', ['weeks' => (int) $selectedPlayer->injury_weeks]))
                                : '' ?>
                        </span>
                    </div>
                    <div id="training-slider-wrap">
                        <div style="margin-bottom:.5rem">
                            <div class="trn-group-head">
                                <span class="trn-group-icon"><i class="bi bi-heart-pulse text-accent-green"></i></span>
                                <span class="trn-group-title"><?= Yii::t('app', 'Gym') ?></span>
                            </div>
                            <div class="trn-slider-grid">
                            <?= $slider('alloc_forma', (int)($selectedPlayerTraining['alloc_forma'] ?? 50), Yii::t('app','Form'), Yii::t('app','Psycho-physical recovery'), 'var(--accent-green)', true, true, $selectedCurrentValues['alloc_forma'] ?? 50) ?>
                            <?= $slider('alloc_cond',  (int)($selectedPlayerTraining['alloc_cond']  ?? 50), Yii::t('app','Condition'), Yii::t('app','Athletic efficiency'), '#f97316', true, true, $selectedCurrentValues['alloc_cond'] ?? 50) ?>
                            </div>
                            <div class="trn-load-row">
                                <div class="trn-load-chip">
                                    <span class="trn-load-chip-label"><?= Yii::t('app', 'Load') ?></span>
                                    <span id="load-label" class="trn-load-chip-value">—</span>
                                </div>
                                <div class="trn-load-chip">
                                    <span class="trn-load-chip-label"><?= Yii::t('app', 'Daily freshness') ?></span>
                                    <span id="freshness-impact" class="trn-load-chip-value">—</span>
                                </div>
                            </div>
                        </div>
                        <div style="border-top:1px solid var(--border);padding-top:.5rem">
                            <div class="trn-group-head">
                                <span class="trn-group-icon"><i class="bi bi-dribbble text-gold"></i></span>
                                <span class="trn-group-title"><?= Yii::t('app', 'Technical') ?></span>
                            </div>
                            <div class="trn-slider-grid">
                            <?= $slider('alloc_po',    (int)($selectedPlayerTraining['alloc_po']    ?? 10), '<span class="trn-role-badge">PO</span> ' . Yii::t('app','Saves'), Yii::t('app','Goalkeeper ability'), '#ea580c', true, true, $selectedCurrentValues['alloc_po'] ?? 50) ?>
                            <?= $slider('alloc_df',    (int)($selectedPlayerTraining['alloc_df']    ?? 10), '<span class="trn-role-badge">DF</span> ' . Yii::t('app','Defence'), Yii::t('app','Defensive ability'), 'var(--accent-blue)', true, true, $selectedCurrentValues['alloc_df'] ?? 50) ?>
                            <?= $slider('alloc_cn',    (int)($selectedPlayerTraining['alloc_cn']    ?? 10), '<span class="trn-role-badge">CN</span> ' . Yii::t('app','Tackles'), Yii::t('app','Duels and aggression'), 'var(--accent-blue)', true, true, $selectedCurrentValues['alloc_cn'] ?? 50) ?>
                            <?= $slider('alloc_pa',    (int)($selectedPlayerTraining['alloc_pa']    ?? 10), '<span class="trn-role-badge">PA</span> ' . Yii::t('app','Passes'), Yii::t('app','Passing accuracy'), 'var(--accent-green)', true, true, $selectedCurrentValues['alloc_pa'] ?? 50) ?>
                            <?= $slider('alloc_rg',    (int)($selectedPlayerTraining['alloc_rg']    ?? 10), '<span class="trn-role-badge">RG</span> ' . Yii::t('app','Playmaker'), Yii::t('app','Vision and build-up'), 'var(--accent-green)', true, true, $selectedCurrentValues['alloc_rg'] ?? 50) ?>
                            <?= $slider('alloc_cr',    (int)($selectedPlayerTraining['alloc_cr']    ?? 10), '<span class="trn-role-badge">CR</span> ' . Yii::t('app','Cross'), Yii::t('app','Cross quality'), 'var(--gold)', true, true, $selectedCurrentValues['alloc_cr'] ?? 50) ?>
                            <?= $slider('alloc_tc',    (int)($selectedPlayerTraining['alloc_tc']    ?? 10), '<span class="trn-role-badge">TC</span> ' . Yii::t('app','Technique'), Yii::t('app','Ball control'), 'var(--gold)', true, true, $selectedCurrentValues['alloc_tc'] ?? 50) ?>
                            <?= $slider('alloc_tr',    (int)($selectedPlayerTraining['alloc_tr']    ?? 10), '<span class="trn-role-badge">TR</span> ' . Yii::t('app','Shot'), Yii::t('app','Power and precision'), 'var(--accent-red)', true, true, $selectedCurrentValues['alloc_tr'] ?? 50) ?>
                            </div>
                        </div>
                        <?php
                        $selectedPlayerTalents = $selectedPlayer ? ($talentsByPlayer[(int) $selectedPlayer->id] ?? []) : [];
                        $talentGateHints = [
                            'calci_piazzati' => Yii::t('app', 'Corner and free kick schemes — requires 50%'),
                            'riflessi' => Yii::t('app', 'Trains better when fresh'),
                            'velocita' => Yii::t('app', 'Trains better when fresh'),
                            'colpo_di_testa' => Yii::t('app', 'Trains better with high condition'),
                            'dribbling' => Yii::t('app', 'Trains better with high morale'),
                            'finalizzazione' => Yii::t('app', 'Trains better with high morale'),
                            'creativita' => Yii::t('app', 'Trains better with high morale'),
                            'visione' => Yii::t('app', 'Trains better with experience'),
                            'marcatura' => Yii::t('app', 'Trains better with experience'),
                            'freddezza' => Yii::t('app', 'Stalls during a prolonged confidence crisis'),
                        ];
                        ?>
                        <?php if (!empty($selectedPlayerTalents)): ?>
                        <div style="border-top:1px solid var(--border);padding-top:.5rem">
                            <div class="trn-group-head">
                                <span class="trn-group-icon"><i class="bi bi-stars text-gold"></i></span>
                                <span class="trn-group-title"><?= Yii::t('app', 'Talent training') ?></span>
                            </div>
                            <div class="trn-slider-grid">
                            <?php foreach ($selectedPlayerTalents as $t):
                                $code = (string) $t->code;
                                $field = 'alloc_' . $code;
                                $tLabel = '<span class="trn-role-badge">' . Yii::t('app', 'Lv. {level}', ['level' => (int) $t->level]) . '</span> '
                                    . Yii::t('app', $talentDefs[$code]['label'] ?? ucfirst($code));
                                $tProgress = (int) round(max(0.0, min(1.0, (float) $t->progress_xp)) * 100);
                                $tDesc = $talentGateHints[$code] ?? '';
                            ?>
                                <?= $slider($field, (int) ($selectedPlayerTraining[$field] ?? 10), $tLabel, $tDesc, 'var(--gold)', false, true, $tProgress) ?>
                            <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="d-flex align-items-center mt-4 pt-3 flex-wrap gap-3" style="border-top:1px solid var(--border)">
                        <div id="match-week-warning" style="display:none;font-size:.72rem;color:#f87171">
                            ⚠️ <?= Yii::t('app', 'Match within 3 days: heavy load reduces pre-match form') ?>.
                        </div>
                        <div class="d-flex gap-2 flex-wrap ms-auto">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="applyTrainingPreset('balanced')"><?= Yii::t('app', 'Balanced') ?></button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="applyTrainingPreset('role')"><?= Yii::t('app', 'Per role') ?></button>
                            <button type="submit" name="copy_role" value="1" class="btn btn-outline-secondary btn-sm"><?= Yii::t('app', 'Copy to same role') ?></button>
                            <button type="submit" class="btn btn-gold fw-bold px-4"><?= Yii::t('app', 'Save') ?></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
    $trainingPlayersCfg = [];
    foreach (($trainingPlayers ?? []) as $p) {
        $trainingPlayersCfg[(int) $p->id] = [
            'name' => (string) $p->name,
            'position' => (string) $p->position,
            'injured' => (int) ($p->injury_weeks ?? 0) > 0,
            'injuryLabel' => (int) ($p->injury_weeks ?? 0) > 0
                ? Yii::t('app', 'Injured for {weeks} week(s). Training suspended.', ['weeks' => (int) $p->injury_weeks])
                : '',
            'row' => $playerTrainingMap[(int) $p->id] ?? TrainingPlayerHelper::seedFromLegacy($skill),
            'current' => TrainingPlayerHelper::currentValues($p),
        ];
    }
    $this->registerJs(
        'window.GM_TRAINING_PLAYER_CFG = ' . Json::htmlEncode([
            'selectedPlayerId' => $selectedPlayerId,
            'fields' => $trainingFields,
            'players' => $trainingPlayersCfg,
            'presets' => [
                'balanced' => TrainingPlayerHelper::balancedPreset(),
                'GK' => TrainingPlayerHelper::rolePreset('GK'),
                'DF' => TrainingPlayerHelper::rolePreset('DF'),
                'MF' => TrainingPlayerHelper::rolePreset('MF'),
                'WG' => TrainingPlayerHelper::rolePreset('WG'),
                'FW' => TrainingPlayerHelper::rolePreset('FW'),
            ],
        ]) . ';',
        View::POS_HEAD
    );

    $progressUrl = Url::to(['/training/progress']);
    TrainingProgressAsset::register($this);
    $this->registerJs(
        'window.GM_TRAINING_PROGRESS_CFG = ' . Json::htmlEncode([
            'enabled'       => true,
            'progressUrl'   => $progressUrl,
            'firstPlayerId' => $selectedPlayerId,
            'labelAll'      => Yii::t('app', 'All'),
            'labelNoData'   => Yii::t('app', 'Not enough data (need at least 2 daily snapshots).'),
            'labelTechnical' => Yii::t('app', 'Technical'),
            'labelAthletic' => Yii::t('app', 'Athletic'),
            'statLabels'    => [
                'skill_po'      => 'PO',
                'skill_df'      => 'DF',
                'skill_cn'      => 'CN',
                'skill_pa'      => 'PA',
                'skill_rg'      => 'RG',
                'skill_cr'      => 'CR',
                'skill_tc'      => 'TC',
                'skill_tr'      => 'TR',
                'form'          => Yii::t('app', 'Form'),
                'freshness'     => Yii::t('app', 'Fresh.'),
                'condition_val' => Yii::t('app', 'Cond.'),
            ],
        ]) . ';',
        View::POS_HEAD
    );
    $this->registerCss(<<<CSS
.gm-preset-btn{background:transparent;border:1px solid var(--border);border-radius:.35rem;
  color:var(--text-secondary);font-size:.72rem;font-weight:600;padding:.18rem .5rem;cursor:pointer;transition:all .15s}
.gm-preset-btn.active,.gm-preset-btn:hover{border-color:rgba(245,158,11,.6);color:#f59e0b;background:rgba(245,158,11,.1)}
.gm-stat-toggle{background:transparent;border:1px solid var(--border);border-radius:.35rem;
  color:var(--text-secondary);font-size:.7rem;padding:.15rem .44rem;cursor:pointer;transition:all .15s}
.gm-stat-toggle:hover{border-color:rgba(255,255,255,.3);color:#fff}
CSS
    );
    ?>
    <div class="row g-4 mt-2">
        <div class="col-lg-8">
            <div class="gm-card h-100">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                    <h5 class="text-white fw-bold mb-0"><i class="bi bi-activity text-gold me-2"></i><?= Yii::t('app', 'Player progression') ?></h5>
                    <span class="text-muted-gm small"><?= Yii::t('app', 'Last 14 days') ?></span>
                </div>
                <div id="progress-player-name" class="text-white fw-semibold mb-2" style="font-size:.9rem">—</div>
                <div id="role-presets" class="d-flex flex-wrap gap-1 mb-2"></div>
                <div id="stat-toggles" class="mb-2"></div>
                <div style="position:relative;height:160px"><canvas id="playerChart"></canvas></div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="gm-card h-100">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                    <h5 class="text-white fw-bold mb-0"><i class="bi bi-graph-up-arrow text-gold me-2"></i><?= Yii::t('app', 'Seasonal forecast') ?></h5>
                    <div class="d-flex gap-1">
                        <button class="btn btn-sm btn-outline-secondary forecast-pill" style="font-size:.65rem;padding:.12rem .4rem" data-period="half">½ <?= Yii::t('app', 'Season') ?></button>
                        <button class="btn btn-sm btn-gold forecast-pill" style="font-size:.65rem;padding:.12rem .4rem" data-period="full"><?= Yii::t('app', 'End season') ?></button>
                    </div>
                </div>
                <div id="forecast-player-name" class="text-white fw-semibold mb-2" style="font-size:.9rem">—</div>
                <div id="forecastBody" class="small">
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'Select a player to see the forecast.') ?></p>
                </div>
            </div>
        </div>
    </div>
    <?php
    $forecastUrl = Url::to(['/training/forecast']);
    $forecastI18n = Json::htmlEncode([
        'labels' => [
            'skill_po' => 'PO',
            'skill_df' => 'DF',
            'skill_cn' => 'CN',
            'skill_pa' => 'PA',
            'skill_rg' => 'RG',
            'skill_cr' => 'CR',
            'skill_tc' => 'TC',
            'skill_tr' => 'TR',
            'form' => Yii::t('app', 'Form'),
            'freshness' => Yii::t('app', 'Freshness'),
            'condition' => Yii::t('app', 'Condition'),
        ],
        'veteranDeclineRisk' => Yii::t('app', 'Veteran - decline risk'),
        'loading' => Yii::t('app', 'Loading...'),
        'error' => Yii::t('app', 'Error.'),
    ]);
    $this->registerJs(<<<JS
    (function() {
        var forecastUrl = '{$forecastUrl}';
        var forecastI18n = {$forecastI18n};
        var activePeriod = 'full';
        var currentPlayerId = {$selectedPlayerId};

        function deltaColor(d) { return d > 0 ? '#4ade80' : d < 0 ? '#f87171' : 'rgba(255,255,255,.35)'; }

        function renderForecast(data) {
            var body = document.getElementById('forecastBody');
            if (!body) return;
            if (data.error) { body.innerHTML = '<p class="text-muted-gm small mb-0">' + data.error + '</p>'; return; }
            var nameEl = document.getElementById('forecast-player-name');
            if (nameEl && data.player_name) nameEl.textContent = data.player_name;
            var proj = data.projections || {};
            var labels = forecastI18n.labels;
            var html = '';
            if (data.decline_risk) html += '<p style="font-size:.65rem;color:#f87171;margin-bottom:.35rem"><i class="bi bi-exclamation-triangle-fill me-1"></i>' + forecastI18n.veteranDeclineRisk + '</p>';
            html += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.2rem .6rem">';
            Object.keys(labels).forEach(function(k) {
                var p = proj[k]; if (!p) return;
                var d = p.delta, sign = d > 0 ? '+' : '', col = deltaColor(d);
                html += '<div style="font-size:.7rem;line-height:1.6"><span style="color:rgba(255,255,255,.5);display:inline-block;width:2.2rem">' + labels[k] + '</span><span style="color:rgba(255,255,255,.8)">' + p.current + '</span><span style="color:rgba(255,255,255,.35)"> → </span><span style="color:' + col + ';font-weight:600">' + p.projected + '</span>' + (d !== 0 ? ' <span style="color:' + col + ';font-size:.6rem">(' + sign + d + ')</span>' : '') + '</div>';
            });
            html += '</div>';
            body.innerHTML = html;
        }

        function loadForecast(pid, period) {
            var body = document.getElementById('forecastBody');
            if (body) body.innerHTML = '<p class="text-muted-gm small mb-0">' + forecastI18n.loading + '</p>';
            fetch(forecastUrl + '?playerId=' + pid + '&period=' + period, {credentials:'same-origin'}).then(function(r){return r.json()}).then(renderForecast).catch(function(){
                var b = document.getElementById('forecastBody'); if(b) b.innerHTML='<p class="text-muted-gm small mb-0">' + forecastI18n.error + '</p>';
            });
        }

        document.querySelectorAll('.forecast-pill').forEach(function(btn) {
            btn.addEventListener('click', function() {
                activePeriod = this.dataset.period;
                document.querySelectorAll('.forecast-pill').forEach(function(b){b.classList.remove('btn-gold');b.classList.add('btn-outline-secondary')});
                this.classList.remove('btn-outline-secondary'); this.classList.add('btn-gold');
                loadForecast(currentPlayerId, activePeriod);
            });
        });

        window._gmLoadForecast = function(pid) { currentPlayerId = pid; loadForecast(pid, activePeriod); };
        if (currentPlayerId > 0) loadForecast(currentPlayerId, activePeriod);
    })();
JS, View::POS_READY);
    ?>

    <?php elseif ($tab === 'tattico'): ?>
    <!-- ── TATTICO TAB ─────────────────────────────────── -->
    <div class="row g-4">
        <div class="col-lg-12">
            <div class="gm-card">
                <h3 class="h5 fw-bold text-white mb-4"><i class="bi bi-grid-3x3 text-gold me-2"></i><?= Yii::t('app', 'Tactical Training') ?></h3>
                <p class="text-muted-gm small mb-4">
                    <?= Yii::t('app', 'Distribute up to 100 points in each independent training area.') ?>
                    <?= Yii::t('app', 'Each tactic also shows its current value (0–100)') ?>.
                    <?= Yii::t('app', 'Tactical training does not add physical load or consume freshness.') ?>
                </p>
                <form method="post" action="<?= Url::to(['/training/save-tactic']) ?>" id="tactic-plan-form">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
                    <div class="trn-group-head">
                        <span class="trn-group-icon"><i class="bi bi-diagram-3 text-gold"></i></span>
                        <span class="trn-group-title"><?= Yii::t('app', 'Tactical focus') ?></span>
                    </div>
                    <div class="trn-slider-grid">
                    <?= $slider('pressing',     (int)($tacticPlan['pressing']     ?? 15), Yii::t('app','Pressing'),         Yii::t('app','+8% mid duel'), 'var(--accent-red)',    false, true, (int)($tactic['pressing']     ?? 0), (float)($tacticDelta['pressing']     ?? 0)) ?>
                    <?= $slider('contropiede', (int)($tacticPlan['contropiede']  ?? 15), Yii::t('app','Counter-attack'),   Yii::t('app','+7.5% attack mult'),                '#f97316',             false, true, (int)($tactic['contropiede']  ?? 0), (float)($tacticDelta['contropiede']  ?? 0)) ?>
                    <?= $slider('possesso',    (int)($tacticPlan['possesso']     ?? 15), Yii::t('app','Ball Possession'),  Yii::t('app','+10% mid duel'), 'var(--accent-green)', false, true, (int)($tactic['possesso']     ?? 0), (float)($tacticDelta['possesso']     ?? 0)) ?>
                    <?= $slider('palla_bassa', (int)($tacticPlan['palla_bassa']  ?? 15), Yii::t('app','Low Ball'),         Yii::t('app','+5% attack mult'),          'var(--accent-blue)',  false, true, (int)($tactic['palla_bassa']  ?? 0), (float)($tacticDelta['palla_bassa']  ?? 0)) ?>
                    <?= $slider('lancio_lungo',(int)($tacticPlan['lancio_lungo'] ?? 10), Yii::t('app','Long Ball'),        Yii::t('app','20% bypass mid + 25% boost'),             'var(--gold)',         false, true, (int)($tactic['lancio_lungo'] ?? 0), (float)($tacticDelta['lancio_lungo'] ?? 0)) ?>
                    <?= $slider('catenaccio',  (int)($tacticPlan['catenaccio']   ?? 15), Yii::t('app','Catenaccio'),       Yii::t('app','+12% def at max'),                         'var(--accent-blue)',false, true, (int)($tactic['catenaccio']   ?? 0), (float)($tacticDelta['catenaccio']   ?? 0)) ?>
                    <?= $slider('ampiezza_fasce',   (int)($tacticPlan['ampiezza_fasce']    ??  8), Yii::t('app','Wing Play'),      Yii::t('app','+7% attack (wide)'),      '#a78bfa', false, true, (int)($tactic['ampiezza_fasce']    ?? 0), (float)($tacticDelta['ampiezza_fasce']    ?? 0)) ?>
                    <?= $slider('attacco_centrale', (int)($tacticPlan['attacco_centrale']  ??  7), Yii::t('app','Central Attack'), Yii::t('app','+8% attack (central)'),   '#38bdf8', false, true, (int)($tactic['attacco_centrale']  ?? 0), (float)($tacticDelta['attacco_centrale']  ?? 0)) ?>
                    </div>

                    <hr style="border-color:var(--border);margin:1rem 0 .75rem">
                    <div class="trn-group-head">
                        <span class="trn-group-icon"><i class="bi bi-shield-check text-gold"></i></span>
                        <span class="trn-group-title"><?= Yii::t('app', 'Defensive organization') ?></span>
                    </div>
                    <p class="text-muted-gm mb-2" style="font-size:.68rem"><?= Yii::t('app', 'Train marking systems and the offside trap in a separate 100-point pool. Only selected match settings are active.') ?></p>
                    <div class="trn-slider-grid">
                    <?= $slider('marcatura_uomo', (int)($tacticPlan['marcatura_uomo'] ?? 40), Yii::t('app','Man marking training'), Yii::t('app','Strong centrally, vulnerable on wide lanes'), '#3b82f6', true, true, (int)($tactic['marcatura_uomo'] ?? 100), (float)($tacticDelta['marcatura_uomo'] ?? 0)) ?>
                    <?= $slider('marcatura_zona', (int)($tacticPlan['marcatura_zona'] ?? 40), Yii::t('app','Zone marking training'), Yii::t('app','Stronger wide coverage and compact defensive shape'), '#22c55e', true, true, (int)($tactic['marcatura_zona'] ?? 100), (float)($tacticDelta['marcatura_zona'] ?? 0)) ?>
                    <?= $slider('fuorigioco', (int)($tacticPlan['fuorigioco'] ?? 20), Yii::t('app','Offside training'), Yii::t('app','Lv 50+ required · below 50 backfires'), 'var(--text-secondary)', true, true, (int)($tactic['fuorigioco'] ?? 0), (float)($tacticDelta['fuorigioco'] ?? 0)) ?>
                    </div>
                    <hr style="border-color:var(--border);margin:.75rem 0 1rem">

                    <div class="d-flex align-items-center justify-content-end mt-4 pt-3" style="border-top:1px solid var(--border)">
                        <button type="submit" class="btn btn-gold fw-bold px-4"><?= Yii::t('app', 'Save tactic') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php elseif ($tab === 'statistiche'): ?>
    <!-- ── STATISTICHE TAB ───────────────────────────────────── -->
    <?php
    $statsUrl = Url::to(['/training/stats']);
    $tacticLabels = [
        'pressing'    => Yii::t('app', 'Pressing'),
        'contropiede' => Yii::t('app', 'Counter-attack'),
        'possesso'    => Yii::t('app', 'Ball Possession'),
        'palla_bassa' => Yii::t('app', 'Low Ball'),
        'lancio_lungo'=> Yii::t('app', 'Long Ball'),
        'catenaccio'  => Yii::t('app', 'Catenaccio'),
        'ampiezza_fasce'   => Yii::t('app', 'Wing Play'),
        'attacco_centrale' => Yii::t('app', 'Central Attack'),
        'fuorigioco'       => Yii::t('app', 'Offside Trap'),
        'marcatura_uomo'   => Yii::t('app', 'Man Marking'),
        'marcatura_zona'   => Yii::t('app', 'Zone Marking'),
    ];
    ?>
    <div class="row g-4">
        <div class="col-lg-8">
            <div class="gm-card">
                <h5 class="text-white fw-bold mb-3"><i class="bi bi-activity text-gold me-2"></i><?= Yii::t('app', 'Team Form Trend (14 days)') ?></h5>
                <div style="position:relative;height:240px">
                    <canvas id="teamTrendChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="gm-card h-100">
                <h5 class="text-white fw-bold mb-3"><i class="bi bi-speedometer2 text-gold me-2"></i><?= Yii::t('app', 'KPI Today') ?></h5>
                <div id="kpi-today" class="d-grid gap-2">
                    <div class="text-muted-gm small"><?= Yii::t('app', 'Loading...') ?></div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h5 class="text-white fw-bold mb-3"><i class="bi bi-graph-up-arrow text-gold me-2"></i><?= Yii::t('app', 'Top Growth (7d)') ?></h5>
                <div id="top-growth"><p class="text-muted-gm small"><?= Yii::t('app', 'Loading...') ?></p></div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h5 class="text-white fw-bold mb-3"><i class="bi bi-graph-down-arrow text-gold me-2"></i><?= Yii::t('app', 'Top Decline (7d)') ?></h5>
                <div id="top-drop"><p class="text-muted-gm small"><?= Yii::t('app', 'Loading...') ?></p></div>
            </div>
        </div>
        <div class="col-12">
            <div class="gm-card">
                <h5 class="text-white fw-bold mb-3"><i class="bi bi-grid-3x3 text-gold me-2"></i><?= Yii::t('app', 'Team Tactics (level + 7d trend)') ?></h5>
                <div id="tactic-trend-table" class="table-responsive">
                    <p class="text-muted-gm small"><?= Yii::t('app', 'Loading...') ?></p>
                </div>
            </div>
        </div>
    </div>

    <?php
    TrainingStatsAsset::register($this);
    $this->registerJs(
        'window.GM_TRAINING_STATS_CFG = ' . Json::htmlEncode([
            'enabled' => true,
            'statsUrl' => $statsUrl,
                'labels' => [
                    'form' => Yii::t('app', 'Form'),
                    'condition' => Yii::t('app', 'Condition'),
                    'freshness' => Yii::t('app', 'Freshness'),
                    'avgForm' => Yii::t('app', 'Average form'),
                    'avgCondition' => Yii::t('app', 'Average condition'),
                    'avgFreshness' => Yii::t('app', 'Average freshness'),
                'tactic' => Yii::t('app', 'Tactic'),
                'level' => Yii::t('app', 'Level'),
                'delta7d' => Yii::t('app', 'Δ 7d'),
                    'allocToday' => Yii::t('app', 'Alloc today'),
                    'trend' => Yii::t('app', 'Trend'),
                    'noData' => Yii::t('app', 'No data available.'),
                    'noTacticData' => Yii::t('app', 'No tactical data available.'),
            ],
            'tacticLabels' => $tacticLabels,
        ]) . ';',
        View::POS_HEAD
    );
    ?>
    <?php endif; ?>
</div>

<?php
$organizationMaintenanceLabel = Json::htmlEncode(Yii::t('app', 'Maintenance threshold: {points}', [
    'points' => '{points}',
]));
$js = <<<JS
const MATCH_SOON = ("{$matchSoon}" === "1");
const CURRENT_TAB = "{$tab}";
const GYM_FIELDS = ['alloc_forma', 'alloc_cond'];
const TECH_FIELDS = ['alloc_po','alloc_df','alloc_cn','alloc_pa','alloc_rg','alloc_cr','alloc_tc','alloc_tr'];
const TALENT_FIELDS = ['alloc_calci_piazzati','alloc_creativita','alloc_dribbling','alloc_velocita','alloc_visione','alloc_marcatura','alloc_riflessi','alloc_finalizzazione','alloc_freddezza','alloc_colpo_di_testa'];
const GYM_CAP = 100;
const TECH_CAP = 100;
const TACTIC_CAP = 100;
const FOCUS_TACTIC_FIELDS = ['pressing','contropiede','possesso','palla_bassa','lancio_lungo','catenaccio','ampiezza_fasce','attacco_centrale'];
const ORGANIZATION_TACTIC_FIELDS = ['marcatura_uomo','marcatura_zona','fuorigioco'];
const ORGANIZATION_MAINTENANCE_LABEL = {$organizationMaintenanceLabel};
window.updateSlider = function(name, val) {
    val = parseInt(val) || 0;
    val = Math.max(0, Math.min(100, val));
    if (CURRENT_TAB === 'fisico' && TALENT_FIELDS.indexOf(name) < 0) {
        var isGym = GYM_FIELDS.indexOf(name) >= 0;
        var group = isGym ? GYM_FIELDS : TECH_FIELDS;
        var cap = isGym ? GYM_CAP : TECH_CAP;
        var others = 0;
        group.forEach(function(f){ if (f !== name) { var s = document.getElementById('sl_' + f); if (s) others += parseInt(s.value)||0; } });
        val = Math.min(val, Math.max(0, cap - others));
    } else if (CURRENT_TAB === 'tattico') {
        var group = FOCUS_TACTIC_FIELDS.indexOf(name) >= 0 ? FOCUS_TACTIC_FIELDS : ORGANIZATION_TACTIC_FIELDS;
        var others = 0;
        group.forEach(function(field) {
            if (field === name) return;
            var input = document.getElementById('sl_' + field);
            if (input) others += parseInt(input.value) || 0;
        });
        val = Math.min(val, Math.max(0, TACTIC_CAP - others));
    }
    var slider = document.getElementById('sl_' + name);
    if (slider) slider.value = val;
    var lbl = document.getElementById('lbl_' + name); if (lbl) lbl.textContent = val;
    window.updateTrainingProjection(name, val);
    window.recalc();
};
window.updateTrainingProjection = function(name, val) {
    val = parseInt(val) || 0;
    var proj = document.getElementById('proj_' + name);
    if (proj) {
        if (ORGANIZATION_TACTIC_FIELDS.indexOf(name) >= 0) {
            var organizationInput = document.getElementById('sl_' + name);
            var organizationLevel = organizationInput
                ? parseInt(organizationInput.getAttribute('data-current-skill') || '0', 10)
                : 0;
            var maintenance = 15 + Math.max(0, Math.min(100, organizationLevel)) * 0.20;
            var organizationNet = val - maintenance;
            var atUpperLimit = organizationLevel >= 100 && organizationNet >= 0;
            var atLowerLimit = organizationLevel <= 0 && organizationNet <= 0;
            var isStable = atUpperLimit || atLowerLimit || Math.abs(organizationNet) < 0.001;
            proj.textContent = isStable ? '=' : (organizationNet > 0 ? '+' : '-');
            proj.style.color = !isStable && organizationNet > 0
                ? 'var(--accent-green)'
                : (!isStable ? 'var(--accent-red)' : 'var(--text-secondary)');
            proj.title = ORGANIZATION_MAINTENANCE_LABEL.replace('{points}', maintenance.toFixed(1));
            return;
        }
        var net = val - 5;
        if (name === 'alloc_forma' || name === 'alloc_cond') {
            var gymDelta = net >= 0 ? (net / 95.0) * (19.0 / 9.0) : (net / 5.0);
            var sign = gymDelta >= 0 ? '+' : '';
            proj.textContent = sign + gymDelta.toFixed(1) + '/d';
            proj.style.color = gymDelta >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
        } else if (net > 0) {
            var base = net / 95;
            var slEl = document.getElementById('sl_' + name);
            var skillVal = slEl ? parseInt(slEl.getAttribute('data-current-skill')) || 50 : 50;
            var phaseMod = skillVal < 40 ? 1.35 : (skillVal < 80 ? 1.0 : 0.45);
            proj.textContent = '+' + (base * phaseMod).toFixed(2) + '/w';
            proj.style.color = 'var(--accent-green)';
        } else if (net === 0) {
            proj.textContent = '=';
            proj.style.color = 'var(--text-secondary)';
        } else {
            proj.textContent = '-' + (-net / 5 * 0.5).toFixed(2) + '/w';
            proj.style.color = 'var(--accent-red)';
        }
    }
};
window.setTrainingInjuryState = function(player) {
    var injured = !!(player && player.injured);
    var notice = document.getElementById('training-injury-notice');
    var message = document.getElementById('training-injury-message');
    if (notice) notice.style.display = injured ? 'flex' : 'none';
    if (message) message.textContent = injured ? (player.injuryLabel || '') : '';

    var form = document.getElementById('player-training-form');
    if (!form) return;
    form.querySelectorAll('input[type="range"], button').forEach(function(control) {
        control.disabled = injured;
    });
};
window.selectTrainingPlayer = function(playerId) {
    if (!window.GM_TRAINING_PLAYER_CFG || !window.GM_TRAINING_PLAYER_CFG.players) return;
    var cfg = window.GM_TRAINING_PLAYER_CFG;
    var player = cfg.players[playerId];
    if (!player) return;
    var row = player.row || {};
    var current = player.current || {};
    var hidden = document.getElementById('training-player-id');
    if (hidden) hidden.value = playerId;
    var label = document.getElementById('selected-player-label');
    if (label) label.textContent = player.name + ' (' + player.position + ')';
    cfg.fields.forEach(function(field) {
        var value = parseInt(row[field] || 0, 10) || 0;
        var cur = parseInt(current[field] ?? 50, 10) || 0;
        var slider = document.getElementById('sl_' + field);
        if (slider) {
            slider.value = value;
            slider.setAttribute('data-current-skill', cur);
        }
        var lbl = document.getElementById('lbl_' + field);
        if (lbl) lbl.textContent = value;
        // The Lv badge and its bar are rendered server-side for the player loaded with the
        // page: without this they would keep showing that player's skills after a switch.
        var lv = document.getElementById('lv_' + field);
        if (lv) lv.textContent = cur;
        var bar = document.getElementById('bar_' + field);
        if (bar) bar.style.width = cur + '%';
        window.updateTrainingProjection(field, value);
    });
    document.querySelectorAll('.player-train-item').forEach(function(btn) {
        btn.classList.toggle('active', parseInt(btn.dataset.playerId || '0', 10) === parseInt(playerId, 10));
    });
    window.setTrainingInjuryState(player);
    window.recalc();
    if (typeof window._gmLoadPlayerProgress === 'function') {
        window._gmLoadPlayerProgress(playerId);
    }
    if (typeof window._gmLoadForecast === 'function') {
        window._gmLoadForecast(playerId);
    }
};
window.applyTrainingPreset = function(mode) {
    if (!window.GM_TRAINING_PLAYER_CFG || !window.GM_TRAINING_PLAYER_CFG.players) return;
    var cfg = window.GM_TRAINING_PLAYER_CFG;
    var playerId = parseInt(document.getElementById('training-player-id')?.value || cfg.selectedPlayerId || 0, 10);
    var player = cfg.players[playerId];
    if (!player) return;
    var current = player.current || {};
    var preset = mode === 'role' ? (cfg.presets[player.position] || cfg.presets['MF']) : cfg.presets['balanced'];
    cfg.fields.forEach(function(field) {
        var value = parseInt(preset[field] || 0, 10) || 0;
        var slider = document.getElementById('sl_' + field);
        if (slider) {
            slider.value = value;
            slider.setAttribute('data-current-skill', parseInt(current[field] ?? 50, 10) || 0);
        }
        var lbl = document.getElementById('lbl_' + field);
        if (lbl) lbl.textContent = value;
        window.updateTrainingProjection(field, value);
    });
    window.recalc();
};
window.recalc = function() {
    if (CURRENT_TAB === 'fisico') {
        var gymT = 0, techT = 0;
        GYM_FIELDS.forEach(function(f){ var s = document.getElementById('sl_' + f); if (s) gymT += parseInt(s.value)||0; });
        TECH_FIELDS.forEach(function(f){ var s = document.getElementById('sl_' + f); if (s) techT += parseInt(s.value)||0; });
        var gymSticky = document.getElementById('gym-pts-sticky'); if (gymSticky) { gymSticky.textContent = gymT + '/100'; gymSticky.style.color = gymT > GYM_CAP ? 'var(--accent-red)' : 'var(--accent-green)'; }
        var techSticky = document.getElementById('tech-pts-sticky'); if (techSticky) { techSticky.textContent = techT + '/100'; techSticky.style.color = techT > TECH_CAP ? 'var(--accent-red)' : 'var(--gold)'; }
        var gymBarSticky = document.getElementById('gym-bar-sticky'); if (gymBarSticky) gymBarSticky.style.width = Math.min(100, gymT) + '%';
        var techBarSticky = document.getElementById('tech-bar-sticky'); if (techBarSticky) techBarSticky.style.width = Math.min(100, techT) + '%';

        var load = Math.min(100, gymT);
        var loadLabel = document.getElementById('load-label');
        var frLabel = document.getElementById('freshness-impact');
        var warn = document.getElementById('match-week-warning');
        if (loadLabel) {
            var txt = '';
            var col = 'var(--text-secondary)';
            if (load >= 70) { txt = 'Heavy'; col = 'var(--accent-red)'; }
            else if (load >= 45) { txt = 'Moderato'; col = 'var(--gold)'; }
            else if (load >= 20) { txt = 'Light'; col = 'var(--accent-green)'; }
            else { txt = 'Rest'; col = 'var(--accent-blue)'; }
            loadLabel.textContent = txt + ' (' + load + ')';
            loadLabel.style.color = col;
        }
        if (frLabel) {
            // Freshness delta = pure linear function of gym allocation (forma+cond).
            // Mirrors PhysicalHelper::dailyFreshnessDelta exactly: gym cap 100, 0→+10, 100→0.
            var phpRound = function(x) { return Math.sign(x) * Math.round(Math.abs(x)); };
            var gymSum = Math.max(0, Math.min(100, gymT));
            var delta = phpRound(10.0 - gymSum / 10.0);
            var sign = delta > 0 ? '+' : '';
            frLabel.textContent = sign + delta;
            frLabel.style.color = delta < 0 ? 'var(--accent-red)' : 'var(--accent-green)';
        }
        if (warn) {
            warn.style.display = (MATCH_SOON && load > 60) ? 'block' : 'none';
        }
        return;
    }
    if (CURRENT_TAB === 'tattico') {
        var sumGroup = function(fields) {
            return fields.reduce(function(total, field) {
                var input = document.getElementById('sl_' + field);
                return total + (input ? parseInt(input.value) || 0 : 0);
            }, 0);
        };
        var focus = sumGroup(FOCUS_TACTIC_FIELDS);
        var organization = sumGroup(ORGANIZATION_TACTIC_FIELDS);
        var focusSticky = document.getElementById('focus-pts-sticky'); if (focusSticky) { focusSticky.textContent = focus + '/100'; focusSticky.style.color = focus > TACTIC_CAP ? 'var(--accent-red)' : 'var(--gold)'; }
        var organizationSticky = document.getElementById('organization-pts-sticky'); if (organizationSticky) { organizationSticky.textContent = organization + '/100'; organizationSticky.style.color = organization > TACTIC_CAP ? 'var(--accent-red)' : 'var(--gold)'; }
        var focusBarSticky = document.getElementById('focus-bar-sticky'); if (focusBarSticky) focusBarSticky.style.width = Math.min(100, focus) + '%';
        var organizationBarSticky = document.getElementById('organization-bar-sticky'); if (organizationBarSticky) organizationBarSticky.style.width = Math.min(100, organization) + '%';
    }
};
if (CURRENT_TAB === 'fisico' && window.GM_TRAINING_PLAYER_CFG) {
    window.setTrainingInjuryState(
        window.GM_TRAINING_PLAYER_CFG.players[window.GM_TRAINING_PLAYER_CFG.selectedPlayerId] || null
    );
}
window.recalc();
JS;
$this->registerJs($js);
?>
