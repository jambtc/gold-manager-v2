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
use app\components\FormatHelper;
use app\components\PlayerAttributeHelper;
use app\components\TacticalTrainingHelper;
use app\components\TrainingPlayerHelper;
use app\components\UiIconHelper;
use app\assets\TrainingIndexAsset;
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
                'points' => FormatHelper::dec($maintenance),
            ]));
            $proj = '<span id="proj_' . $name . '" class="trn-slider-proj" title="' . $projTitle . '" style="color:' . $projColor . '">' . $projText . '</span>';
        } elseif ($isGym) {
            // alloc=50→+1.0/d, alloc=100→+2.1/d, alloc=0→-1.0/d
            $gymDelta = $net >= 0 ? ($net / 95.0) * (19.0 / 9.0) : ($net / 5.0);
            $projText  = ($gymDelta >= 0 ? '+' : '') . FormatHelper::dec($gymDelta) . '/' . Yii::t('app', 'd');
            $projColor = $gymDelta >= 0 ? 'var(--accent-green)' : 'var(--accent-red)';
        } elseif ($net > 0) {
            $sv = (int) ($currentValue ?? 50);
            $pm = $sv < 40 ? 1.35 : ($sv < 80 ? 1.0 : 0.45);
            $projText = '+' . FormatHelper::dec($net / 95.0 * $pm, 2) . '/' . Yii::t('app', 'wk');
            $projColor = 'var(--accent-green)';
        } elseif ($net === 0) {
            $projText = '=';
            $projColor = 'var(--text-secondary)';
        } else {
            $projText = '-' . FormatHelper::dec(abs($net) / 5.0 * 0.5, 2) . '/' . Yii::t('app', 'wk');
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
            $deltaText = ($delta > 0 ? '+' : '') . FormatHelper::dec($delta);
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
    // Issue #84: the slider takes its accessible name from the visible row label.
    return '<div class="trn-g-name" id="lbn_' . $name . '">' . $label . '</div>'
         . '<div class="trn-g-level">' . $levelCell . '</div>'
         . '<div class="trn-g-skillbar">' . $skillBar . '</div>'
         . '<div class="trn-g-cell"></div>'
         . '<div class="trn-g-desc">' . $desc . '</div>'
         . '<div class="trn-g-control"><input type="range" class="trn-slider-input" name="' . $name . '" id="sl_' . $name . '" aria-labelledby="lbn_' . $name . '" value="' . $val . '" min="0" max="100" step="5"'
         . ' data-current-skill="' . ((int) ($currentValue ?? 50)) . '"'
         . ' style="accent-color:' . $color . '"'
         . '></div>'
         . '<div class="trn-g-value"><span id="lbl_' . $name . '" style="color:' . $color . '">' . $val . '</span></div>';
};
?>

<div class="py-2 training-view"
     data-tab="<?= Html::encode((string) $tab) ?>"
     data-match-soon="<?= $matchSoon ? '1' : '0' ?>"
     data-organization-maintenance-label="<?= Html::encode(Yii::t('app', 'Maintenance threshold: {points}', ['points' => '{points}'])) ?>"
     data-unit-day="<?= Html::encode(Yii::t('app', 'd')) ?>"
     data-unit-week="<?= Html::encode(Yii::t('app', 'wk')) ?>">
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
                            style="padding:.55rem .65rem;border-color:<?= $isInjured ? 'rgba(248,113,113,.9)' : 'var(--border)' ?>;<?= $isInjured ? 'box-shadow:inset 0 0 0 1px rgba(248,113,113,.2)' : '' ?>">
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
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-training-preset="balanced"><?= Yii::t('app', 'Balanced') ?></button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-training-preset="role"><?= Yii::t('app', 'Per role') ?></button>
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
    ?>
    <script type="application/json" id="gm-training-player-cfg" data-gm-global="GM_TRAINING_PLAYER_CFG"><?= Json::htmlEncode([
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
            'loadLabels' => [
                'heavy' => Yii::t('app', 'Heavy'),
                'moderate' => Yii::t('app', 'Moderate'),
                'light' => Yii::t('app', 'Light'),
                'rest' => Yii::t('app', 'Rest'),
            ],
        ]) ?></script>
    <?php
    $progressUrl = Url::to(['/training/progress']);
    TrainingProgressAsset::register($this);
    ?>
    <script type="application/json" id="gm-training-progress-cfg" data-gm-global="GM_TRAINING_PROGRESS_CFG"><?= Json::htmlEncode([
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
        ]) ?></script>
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
            <div class="gm-card h-100" id="training-forecast-panel"
                 data-selected-player-id="<?= (int) $selectedPlayerId ?>"
                 data-forecast-url="<?= Html::encode(Url::to(['/training/forecast'])) ?>"
                 data-forecast-i18n="<?= Html::encode(Json::encode([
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
                 ])) ?>">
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
    ?>
    <script type="application/json" id="gm-training-stats-cfg" data-gm-global="GM_TRAINING_STATS_CFG"><?= Json::htmlEncode([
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
        ]) ?></script>
    <?php endif; ?>
</div>

<?php TrainingIndexAsset::register($this); ?>
