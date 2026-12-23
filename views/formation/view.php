<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Formation $formation */
/** @var app\models\FormationSlot[] $slots */
/** @var app\models\Player[] $players */
/** @var array<string, array> $roleSummary */
/** @var array<string, array{label:string,level:int}> $trainedTactics */
/** @var app\models\Fixture|null $nextFixture */
/** @var app\models\ManMarking[] $nextMarkings */
/** @var int $fuorigiocoLevel */
/** @var array{man:int,zone:int} $markingLevels */

use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;
use app\components\CharacterTraitHelper;
use app\components\FormationAutoHelper;
use app\components\FormationRoleHelper;
use app\components\FormationStrengthHelper;
use app\components\PitchZoneHelper;
use app\components\PlayerAttributeHelper;
use app\components\PlayerExperienceService;
use app\components\PlayerPositionFitHelper;
use app\components\QuadrantHelper;
use app\components\UiIconHelper;

$this->title = Yii::t('app', 'Tactic') . ': ' . $team->name;
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Team'), 'url' => ['/team/view']];
$this->params['breadcrumbs'][] = Yii::t('app', 'Tactic');

// activeSlots keyed by LEGACY zone code (1-63) or 64 for GK.
// Grid displays 7×9 = 63 outfield cells + 1 GK = 64 boxes total.
// IMPORTANT: zones 21-63 overlap with both legacy (1-63) and current (row*10+lane) systems.
// Check isCurrentZone FIRST so auto-assign new codes (21-63) convert correctly via toLegacyDisplayZone.
// Pure legacy-only zones (e.g. 1-20 excl. GK, 24-30, 34-40…) fall through to direct key.
$activeSlots = [];
foreach ($slots as $slot) {
    $rawZone = (int) $slot->zone;
    if (!PitchZoneHelper::isOnPitch($rawZone)) {
        continue;
    }
    if (PitchZoneHelper::isStoredDisplayZone($rawZone)) {
        $key = PitchZoneHelper::decodeStoredDisplayZone($rawZone); // 1..63 exact display cell
    } elseif (PitchZoneHelper::isGoalkeeperZone($rawZone)) {
        $key = PitchZoneHelper::DISPLAY_GK_ZONE; // 64
    } elseif (PitchZoneHelper::isCurrentZone($rawZone)) {
        // New zone code (row*10+lane); zones 21-63 fall here, not into legacy branch
        $key = PitchZoneHelper::toLegacyDisplayZone($rawZone);
    } elseif (PitchZoneHelper::isLegacyZone($rawZone)) {
        $key = $rawZone; // pure-legacy-only zone (no current-zone overlap)
    } else {
        continue; // unknown zone, skip
    }
    if (!isset($activeSlots[$key])) {
        $activeSlots[$key] = $slot;
        continue;
    }
    $existing  = $activeSlots[$key]->player;
    $candidate = $slot->player;
    if ($candidate && (!$existing || (int) $candidate->getNaturalOverall() > (int) $existing->getNaturalOverall())) {
        $activeSlots[$key] = $slot;
    }
}

$playerInSlot = [];
foreach ($slots as $s) {
    $playerInSlot[$s->player_id] = true;
}

// ── Team strength calculator ─────────────────────────────────────────
// Theoretical lineup strength: zone fit + readiness + tactic/focus coherence.
$strength = FormationStrengthHelper::calculate($formation, $slots, true);
$strengthNoStaff = FormationStrengthHelper::calculate($formation, $slots, false);
$deptAvg = $strength['dept'];
$overall = (int) $strength['overall'];
$startersCount = (int) $strength['starters'];
$quadrantData = $strength['quadrant'];
$quadrantDelta = [];
foreach (QuadrantHelper::ALL as $q) {
    $quadrantDelta[$q] = ($quadrantData[$q] ?? 0) - ($strengthNoStaff['quadrant'][$q] ?? 0);
}

$formationId = $formation->id;

$moduleOptions = FormationAutoHelper::moduleOptions();
$personalModules = \app\models\FormationModule::find()->where(['team_id' => $team->id])->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->all();
$tacticOptions = [
    'ultra_defensive' => Yii::t('app', 'Ultra Defensive'),
    'very_defensive' => Yii::t('app', 'Very Defensive'),
    'defensive' => Yii::t('app', 'Defensive'),
    'balanced' => Yii::t('app', 'Balanced'),
    'offensive' => Yii::t('app', 'Offensive'),
    'very_offensive' => Yii::t('app', 'Very Offensive'),
    'ultra_offensive' => Yii::t('app', 'Ultra Offensive'),
];

$currentModule = '4-4-2';
if (preg_match('/(\d-\d-\d(?:-\d)?w?)/', (string) $formation->name, $m) === 1) {
    $maybeModule = $m[1];
    if (in_array($maybeModule, $moduleOptions, true)) {
        $currentModule = $maybeModule;
    }
}
$currentTactic = in_array((string) $formation->tactic, array_keys($tacticOptions), true)
    ? (string) $formation->tactic
    : 'balanced';
if (str_starts_with((string) $formation->name, 'Custom ')) { $currentModule = 'current'; }
foreach ($personalModules as $personal) {
    if ((int) $formation->custom_module_id === (int) $personal->id) {
        $currentZones = array_map(static fn($slot): int => \app\components\PitchZoneHelper::toLegacyDisplayZone((int) $slot->zone), $slots);
        $moduleZones = array_column($personal->slots(), 'zone'); sort($currentZones); sort($moduleZones);
        $currentModule = $currentZones === $moduleZones ? $personal->key() : 'current';
    }
}
$tacticKeys = array_keys($tacticOptions);
$currentTacticIndex = (int) (array_search($currentTactic, $tacticKeys, true) !== false ? array_search($currentTactic, $tacticKeys, true) : 3);
$currentMarking = in_array((string) $formation->marking, ['zone', 'man'], true)
    ? (string) $formation->marking
    : 'zone';
$currentOffside = ((int) ($formation->offside_trap ?? 1)) > 0 ? 1 : 0;
$markingLevels = [
    'man' => max(0, min(100, (int) ($markingLevels['man'] ?? 0))),
    'zone' => max(0, min(100, (int) ($markingLevels['zone'] ?? 0))),
];
$fuorigiocoLevel = max(0, min(100, (int) ($fuorigiocoLevel ?? 0)));
$trainingLevelColor = static function (int $level): string {
    return match (true) {
        $level >= 75 => '#4ade80',
        $level >= 50 => 'var(--gold)',
        $level >= 25 => '#fb923c',
        default => '#f87171',
    };
};
$currentEffortLevel = in_array((int)($formation->effort_level ?? 50), [0, 25, 50, 75, 100], true)
    ? (int)$formation->effort_level
    : 50;
$trainedTactics = is_array($trainedTactics ?? null) ? $trainedTactics : [];
$currentTrainedTactic = (string) ($formation->trained_tactic ?? '');
if ($currentTrainedTactic === '' || !isset($trainedTactics[$currentTrainedTactic])) {
    $currentTrainedTactic = (string) (array_key_first($trainedTactics) ?? '');
}

$roleSummary = is_array($roleSummary ?? null) ? $roleSummary : (new FormationRoleHelper())->resolveRolePlayers($formation);

// SIP-0068: pre-load exp bonuses for all starters (no N+1)
// keyed by player_id => ['bonusQ' => float, 'bonusC' => float]
$starterExpBonus = [];
$expSvc = new PlayerExperienceService();
foreach ($activeSlots as $displayZone => $slot) {
    if (!$slot->player_id) continue;
    $pid = (int) $slot->player_id;
    // Determine engine zone for this slot
    $rawZ = (int) $slot->zone;
    $engineZone = PitchZoneHelper::normalizeToCurrent($rawZ);
    $quadrant   = QuadrantHelper::zoneToQuadrant($engineZone);
    $cellZone   = (int) $displayZone; // already legacy display zone
    $bQ = $expSvc->getQuadrantBonus($pid, $quadrant);
    $bC = $expSvc->getCellBonus($pid, $cellZone);
    $starterExpBonus[$pid] = ['bonusQ' => $bQ, 'bonusC' => $bC, 'displayZone' => $cellZone];
}
$roleIcons = [
    'captain'  => UiIconHelper::renderRoleIcon('captain', 12),
    'penalty'  => UiIconHelper::renderRoleIcon('penalty', 12),
    'freekick' => UiIconHelper::renderRoleIcon('freekick', 12),
    'corner'   => UiIconHelper::renderRoleIcon('corner', 12),
];
// Smaller set for the shirt badges only: at 12px the pill stood 16px tall against the
// 14px strength badge, and the two columns met with 0px to spare on a ~32px shirt.
// The assignment buttons keep the 12px icons.
$roleIconsPitch = [
    'captain'  => UiIconHelper::renderRoleIcon('captain', 10),
    'penalty'  => UiIconHelper::renderRoleIcon('penalty', 10),
    'freekick' => UiIconHelper::renderRoleIcon('freekick', 10),
    'corner'   => UiIconHelper::renderRoleIcon('corner', 10),
];
$roleLabels = [
    'captain'  => Yii::t('app', 'Captain'),
    'penalty'  => Yii::t('app', 'Penalty taker'),
    'freekick' => Yii::t('app', 'Free kicks'),
    'corner'   => Yii::t('app', 'Corners'),
];
$effectiveRoleByPlayer = [];
foreach ($roleSummary as $role => $data) {
    $pid = isset($data['effective_id']) ? (int) $data['effective_id'] : 0;
    if ($pid > 0) {
        $effectiveRoleByPlayer[$pid][] = $role;
    }
}

$shortPitchName = static function (string $fullName): string {
    $name = trim($fullName);
    if ($name === '') {
        return '—';
    }
    $parts = preg_split('/\s+/', $name) ?: [];
    if (count($parts) <= 1) {
        return $parts[0];
    }
    $firstInitial = strtoupper(substr((string) $parts[0], 0, 1));
    $lastName = (string) $parts[count($parts) - 1];
    return $firstInitial . '. ' . $lastName;
};

$progressColor = static function (int $value): string {
    $value = max(0, min(100, $value));
    $from = [239, 68, 68];   // red
    $to   = [34, 197, 94];   // green
    $mix = static function (int $a, int $b, float $t): int {
        return (int) round($a + (($b - $a) * $t));
    };
    $t = $value / 100;
    return sprintf(
        'rgb(%d,%d,%d)',
        $mix($from[0], $to[0], $t),
        $mix($from[1], $to[1], $t),
        $mix($from[2], $to[2], $t)
    );
};

// Jersey colors by position
$jerseyColors = [
    'GK' => ['body' => '#b45309', 'shine' => '#f59e0b', 'text' => '#fff'],
    'DF' => ['body' => '#1d4ed8', 'shine' => '#60a5fa', 'text' => '#fff'],
    'MF' => ['body' => '#15803d', 'shine' => '#4ade80', 'text' => '#fff'],
    'WG' => ['body' => '#6d28d9', 'shine' => '#a78bfa', 'text' => '#fff'],
    'FW' => ['body' => '#b91c1c', 'shine' => '#f87171', 'text' => '#fff'],
];

/**
 * Renders a jersey SVG with the player number.
 * viewBox 0 0 44 52
 */
$jersey = function (string $position, int $number, float $scale = 1.0) use ($jerseyColors): string {
    $c     = $jerseyColors[$position] ?? $jerseyColors['MF'];
    $body  = $c['body'];
    $shine = $c['shine'];
    $text  = $c['text'];
    $w     = round(44 * $scale);
    $h     = round(52 * $scale);
    return <<<SVG
<svg width="{$w}" height="{$h}" viewBox="0 0 44 52" xmlns="http://www.w3.org/2000/svg">
  <defs>
    <linearGradient id="jg{$number}{$position}" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0%" stop-color="{$shine}"/>
      <stop offset="100%" stop-color="{$body}"/>
    </linearGradient>
  </defs>
  <!-- shadow -->
  <ellipse cx="22" cy="51" rx="13" ry="1.5" fill="rgba(0,0,0,0.35)"/>
  <!-- left sleeve -->
  <path d="M1,11 L4,22 L15,19 L13,6" fill="url(#jg{$number}{$position})" stroke="rgba(0,0,0,0.25)" stroke-width="0.6"/>
  <!-- right sleeve -->
  <path d="M43,11 L40,22 L29,19 L31,6" fill="url(#jg{$number}{$position})" stroke="rgba(0,0,0,0.25)" stroke-width="0.6"/>
  <!-- body -->
  <path d="M13,6 L15,19 L12,48 L32,48 L29,19 L31,6 C26,10 18,10 13,6 Z" fill="url(#jg{$number}{$position})" stroke="rgba(0,0,0,0.25)" stroke-width="0.6"/>
  <!-- collar V -->
  <path d="M17,5 L22,13 L27,5" fill="{$body}" stroke="rgba(0,0,0,0.4)" stroke-width="0.8"/>
  <!-- number -->
  <text x="22" y="35" text-anchor="middle" dominant-baseline="middle"
        fill="{$text}" font-size="11" font-weight="900"
        font-family="system-ui,-apple-system,sans-serif"
        style="text-shadow:0 1px 2px rgba(0,0,0,0.5)">{$number}</text>
</svg>
SVG;
};

// ── Best-zone maps: absolute and role-safe hints for the formation board ───
$_allDz = array_merge(range(1, 63), [PitchZoneHelper::DISPLAY_GK_ZONE]);
$_bestZoneMap = [];
$_roleBestZoneMap = [];
$_bestZoneInfoMap = [];
// SIP-0215 phase 6: the zone labels ("r1 c6") and the current-cell score used to feed the
// fit card. The card now shows the engine breakdown instead, and the candidate cells are
// scored on the pitch itself, so the label helpers are gone with the rows they served.
$_zonesForRows = static function (array $_rows, ?array $_cols = null): array {
    $_zones = [];
    $_cols = $_cols ?: range(1, 7);
    foreach ($_rows as $_row) {
        foreach ($_cols as $_col) {
            $_zones[] = (($_row - 1) * 7) + $_col;
        }
    }
    return $_zones;
};
$_roleSafeZones = static function (string $_position) use ($_zonesForRows): array {
    return match (strtoupper(trim($_position))) {
        'GK' => [PitchZoneHelper::DISPLAY_GK_ZONE],
        'DF' => $_zonesForRows([7, 8, 9]),
        'MF' => $_zonesForRows([4, 5, 6]),
        'WG' => $_zonesForRows([1, 2, 3, 4, 5, 6], [1, 2, 6, 7]),
        'FW' => $_zonesForRows([1, 2, 3]),
        default => array_merge(range(1, 63), [PitchZoneHelper::DISPLAY_GK_ZONE]),
    };
};
$_bestFromZones = static function ($player, array $_zones): array {
    $_bestScore = PHP_INT_MIN;
    $_scores = [];
    foreach ($_zones as $_dz) {
        $_ez = PitchZoneHelper::normalizeDisplayZone((int) $_dz);
        $_sc = $player->getOverallForPosition($_ez);
        $_scores[(int) $_dz] = $_sc;
        if ($_sc > $_bestScore) {
            $_bestScore = $_sc;
        }
    }
    $_bestZones = [];
    foreach ($_scores as $_dz => $_sc) {
        if (round($_sc, 4) === round($_bestScore, 4)) {
            $_bestZones[] = (int) $_dz;
        }
    }
    return [$_bestZones, (float) $_bestScore];
};
foreach ($players as $_pl) {
    // Only the zones are still needed (they drive the pitch highlight); the scores they
    // came with were shown by the fit-card rows the engine block replaced.
    [$_bestZones] = $_bestFromZones($_pl, $_allDz);
    [$_roleBestZones] = $_bestFromZones($_pl, $_roleSafeZones((string) $_pl->position));
    if ($_bestZones) {
        $_bestZoneMap[$_pl->id] = $_bestZones;
    }
    if ($_roleBestZones) {
        $_roleBestZoneMap[$_pl->id] = $_roleBestZones;
    }
    $_bestZoneInfoMap[$_pl->id] = [
        'name' => (string) $_pl->name,
        'position' => (string) $_pl->position,
        'ovr' => (int) $_pl->getNaturalOverall(),
        'foot' => (string) ($_pl->foot ?: '-'),
    ];

    // SIP-0215 phase 6: the numbers above are relative fit (raw zone overall). These are
    // what the match engine actually scores, kept separate so the two are never confused.
    $_eng = $strength['players'][(int) $_pl->id] ?? null;
    if ($_eng !== null) {
        $_bestZoneInfoMap[$_pl->id] += [
            'engScore' => (int) $_eng['score'],
            'engCell' => (int) round((float) $_eng['base'] * (float) $_eng['role_fit'] * (float) $_eng['lane_fit']),
            'engLane' => (string) $_eng['lane'],
            'engLaneFit' => round((float) $_eng['lane_fit'], 2),
            'engExperience' => round((float) $_eng['experience'], 1),
            'engReadiness' => round((float) $_eng['readiness'], 2),
            'engStaff' => round((float) $_eng['staff_multiplier'], 2),
        ];
    }
}

// SIP-0144: position fit map — playerId → fitData (percent, current, min, max)
$_fitMap = PlayerPositionFitHelper::buildFitMap($activeSlots);

/**
 * SIP-0215 phase 6: the fit bar stays a RELATIVE percentage (how good this cell is for
 * this player, between his own worst and best), but the tooltip must also name the
 * absolute numbers — and say which one the match engine actually scores.
 */
$_fitTitle = static function (?array $fitD, int $fitPct, int $playerId, bool $includeEngine = true) use ($strength): string {
    if (!$fitD) {
        return '';
    }
    $parts = [
        Yii::t('app', 'Relative fit') . ': ' . $fitPct . '%',
        Yii::t('app', 'Cell') . ' ' . $fitD['current'],
        Yii::t('app', 'Best') . ' ' . $fitD['max'],
    ];
    $eng = $includeEngine ? ($strength['players'][$playerId] ?? null) : null;
    if ($eng !== null) {
        $parts[] = Yii::t('app', 'Effective (engine)') . ' ' . (int) $eng['score'];
    }

    return implode(' · ', $parts);
};
?>


<style>

    .formation-player-fit-card {
        margin: -.15rem 0 .45rem;
        padding: .5rem .65rem;
        background: rgba(15, 23, 42, .82);
        border: 1px solid rgba(56, 189, 248, .25);
        border-radius: .55rem;
        font-size: .68rem;
        color: var(--text-secondary);
        display: block;
        /* Sized for the tallest state (player on the pitch: 6 engine rows + note).
           5.35rem was the old 3-row card, so the box swung ~6.8rem as the mouse crossed
           between a starter and a bench player, which reads as flicker. */
        min-height: 12.1rem;
    }

    .formation-player-fit-card .fit-title {
        display: flex;
        justify-content: space-between;
        gap: .5rem;
        color: #fff;
        font-weight: 800;
        margin-bottom: .25rem;
    }

    .formation-player-fit-card .fit-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .45rem;
        line-height: 1.35;
    }

    .formation-player-fit-card .fit-row strong {
        color: #fff;
    }

    .formation-player-fit-card .fit-muted {
        color: rgba(148, 163, 184, .88);
    }

    .formation-player-fit-card .fit-dot {
        width: .5rem;
        height: .5rem;
        border-radius: 999px;
        display: inline-block;
        flex: 0 0 auto;
    }

    .formation-player-fit-card .fit-dot.gold {
        background: var(--gold);
        box-shadow: 0 0 8px rgba(245, 158, 11, .45);
    }

    .formation-player-fit-card .fit-dot.blue {
        background: #38bdf8;
        box-shadow: 0 0 8px rgba(56, 189, 248, .45);
    }

    .formation-player-fit-card .fit-dot.current {
        background: rgba(148, 163, 184, .95);
        box-shadow: 0 0 8px rgba(148, 163, 184, .32);
    }
</style>

<?php
$opponentFlash = Yii::$app->session->getFlash('opponent_applied');
if ($opponentFlash) {
    $flashData = json_decode((string) $opponentFlash, true);
    $appliedModule = htmlspecialchars((string) ($flashData['module'] ?? ''), ENT_QUOTES);
    $appliedTactic = htmlspecialchars((string) ($flashData['tactic'] ?? ''), ENT_QUOTES);
}
?>
<?php if ($opponentFlash): ?>
    <div id="opponent-applied-toast" style="background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.35);border-radius:.6rem;padding:.6rem 1rem;margin-bottom:1rem;display:flex;align-items:center;gap:.6rem;font-size:.8rem;color:#86efac">
        <i class="bi bi-check-circle-fill" style="font-size:1rem"></i>
        <span><?= Yii::t('app', 'Lineup applied') ?>: <strong><?= $appliedModule ?></strong> · <?= $appliedTactic ?></span>
        <button onclick="document.getElementById('opponent-applied-toast').remove()" style="margin-left:auto;background:none;border:none;color:#86efac;cursor:pointer;font-size:1rem">×</button>
    </div>
<?php endif; ?>
<div class="formation-view">
    <div class="row g-4">
        <!-- ── Lista giocatori (sx) ─── -->
        <div class="col-lg-4">
            <div class="gm-card h-100 d-flex flex-column" id="player-list-panel">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <h2 class="h5 mb-0 text-white fw-bold"><?= Yii::t('app', 'Team strength') ?></h2>
                    <span class="badge-gm px-2 py-1" id="team-strength-badge"
                        title="<?= Html::encode(Yii::t('app', 'Effective strength: the same value the match engine uses. Includes form, freshness, condition, foot/lane fit, experience and staff.')) ?>"
                        style="background:rgba(245,158,11,.15);color:var(--gold);border:1px solid rgba(245,158,11,.3);font-size:.72rem">
                        <?= $overall > 0 ? $overall : '—' ?>
                    </span>
                </div>
                <div class="mb-3" style="font-size:.6rem;color:var(--text-secondary)">
                    <?= Yii::t('app', 'Effective strength (live) — match engine value') ?>
                </div>
                <!-- Team strength calculator -->
                <div>
                    <?php foreach (
                        [
                            ['GK', Yii::t('app', 'Goalkeeper'),   'var(--accent-red)',   '#ea580c'],
                            ['DF', Yii::t('app', 'Defence'),      'var(--accent-blue)',  '#2563eb'],
                            ['MF', Yii::t('app', 'Midfield'), 'var(--accent-green)', '#15803d'],
                            ['FW', Yii::t('app', 'Attack'),    'var(--accent-red)',   '#b91c1c'],
                        ] as [$dept, $label, $color, $barColor]
                    ): ?>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span style="font-size:.65rem;width:66px;color:var(--text-secondary)"><?= $label ?></span>
                            <div style="flex:1;background:rgba(255,255,255,.06);border-radius:3px;height:6px;overflow:hidden">
                                <div id="dept-bar-<?= $dept ?>" style="height:100%;width:<?= $deptAvg[$dept] ?>%;background:<?= $barColor ?>;border-radius:3px;transition:width .4s ease"></div>
                            </div>
                            <span id="dept-val-<?= $dept ?>" data-color="<?= $color ?>" style="font-size:.7rem;font-weight:700;min-width:22px;text-align:right;color:<?= $deptAvg[$dept] > 0 ? $color : 'var(--text-secondary)' ?>">
                                <?= $deptAvg[$dept] > 0 ? $deptAvg[$dept] : '—' ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0 text-white fw-bold"><?= Yii::t('app', 'Squad') ?></h2>
                    <span class="badge-gm px-2 py-1" id="count-badge"
                        style="background:rgba(245,158,11,.15);color:var(--gold);border:1px solid rgba(245,158,11,.3);font-size:.72rem">
                        <?= $startersCount ?>/11
                    </span>
                </div>

                <div id="selection-status" class="mb-2" role="status" aria-live="polite">
                    <div style="padding:.4rem .8rem;background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.5rem;font-size:.75rem;color:var(--text-secondary)">
                        <i class="bi bi-hand-index"></i> <?= Yii::t('app', 'Tap a player, then tap a slot to place them.') ?>
                    </div>
                </div>
                <!-- Drop zone: trascina qui per rimuovere dal campo -->
                <div id="list-drop-zone"
                    ondragover="event.preventDefault();this.classList.add('list-dz-active')"
                    ondragleave="this.classList.remove('list-dz-active')"
                    ondrop="window.dropOnList(event);this.classList.remove('list-dz-active')"
                    class="player-list overflow-auto flex-grow-1"
                    style="max-height:560px;scrollbar-width:thin;scrollbar-color:var(--gold) transparent;
                            border:2px dashed transparent;border-radius:.6rem;transition:border-color .15s,background .15s;padding:2px">
                    <?php
                    $roleGroups = [
                        'GK' => Yii::t('app', 'Goalkeepers'),
                        'DF' => Yii::t('app', 'Defenders'),
                        'MF' => Yii::t('app', 'Midfielders'),
                        'WG' => Yii::t('app', 'Winger'),
                        'FW' => Yii::t('app', 'Forwards'),
                    ];
                    $groupOrder = ['GK', 'DF', 'MF', 'WG', 'FW'];
                    $groupedPlayers = [];
                    foreach ($players as $player) {
                        $key = array_key_exists($player->position, $roleGroups) ? $player->position : null;
                        if ($key === null) {
                            continue;
                        }
                        $groupedPlayers[$key][] = $player;
                    }
                    // SIP-0210 #3: within each role, sort by the DISPLAYED overall
                    // (getNaturalOverall) desc, then form, freshness, condition desc —
                    // general_skill (the DB order) differs from the shown OVR.
                    $ovrCache = [];
                    $rosterSort = static function (\app\models\Player $a, \app\models\Player $b) use (&$ovrCache): int {
                        $oa = $ovrCache[$a->id] ??= (int) $a->getNaturalOverall();
                        $ob = $ovrCache[$b->id] ??= (int) $b->getNaturalOverall();
                        return [$ob, (int) $b->form, (int) $b->freshness, (int) $b->condition]
                            <=> [$oa, (int) $a->form, (int) $a->freshness, (int) $a->condition];
                    };
                    $sorted = [];
                    foreach ($groupOrder as $roleCode) {
                        $group = $groupedPlayers[$roleCode] ?? [];
                        usort($group, $rosterSort);
                        foreach ($group as $p) {
                            $sorted[] = $p;
                        }
                    }
                    $currentGroup = null;
                    ?>
                    <?php
                    // ── SIP-0032 + SIP-0033 helpers ─────────────────────
                    $statBar = function (int $val, string $color): string {
                        return '<div style="background:rgba(255,255,255,.08);border-radius:2px;height:3px;overflow:hidden">'
                            . '<div style="width:' . $val . '%;height:100%;background:' . $color . ';border-radius:2px"></div>'
                            . '</div>';
                    };
                    $skillBadge = function (string $code, string $label, int $level): string {
                        $lvBadge = $level >= 2
                            ? '<span style="position:absolute;top:-4px;right:-4px;font-size:.45rem;line-height:1;background:var(--gold);color:#0f172a;border-radius:999px;padding:0 2.5px;font-weight:900">' . $level . '</span>'
                            : '';
                        return '<span class="gm-skill-badge" title="' . Html::encode($label . ' Lv' . $level) . '" style="position:relative;display:inline-flex;align-items:center;justify-content:center;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.15);border-radius:.25rem;padding:.12rem .22rem">'
                            . UiIconHelper::renderTalentTypeIcon($code, 14)
                            . $lvBadge
                            . '</span>';
                    };
                    $positionBadge = function (\app\models\Player $p): string {
                        $label = strtoupper((string) $p->position);
                        return '<span style="display:inline-flex;align-items:center;gap:.3rem;font-size:.62rem;font-weight:700;padding:.1rem .35rem;border-radius:.4rem;border:1px solid rgba(255,255,255,.15);background:rgba(255,255,255,.04);letter-spacing:.05em">'
                            . UiIconHelper::renderPositionIcon((string) $p->position, 16)
                            . '<span>' . Html::encode($label) . '</span></span>';
                    };
                    $footBadge = function (\app\models\Player $p): string {
                        $label = match ($p->foot) {
                            'LR' => Yii::t('app', 'Both'),
                            'L'  => Yii::t('app', 'Left'),
                            'R'  => Yii::t('app', 'Right'),
                            default => strtoupper((string) $p->foot),
                        };
                        return '<span style="display:inline-flex;align-items:center;gap:.2rem">'
                            . UiIconHelper::renderFootIcon((string) $p->foot, 14)
                            . '<span>' . Html::encode($label) . '</span></span>';
                    };
                    ?>
                    <?php foreach ($sorted as $player):
                        $groupKey = array_key_exists($player->position, $roleGroups) ? $player->position : null;
                        if ($groupKey !== $currentGroup) {
                            $currentGroup = $groupKey;
                            $groupLabel = $roleGroups[$groupKey] ?? '';
                            if ($groupLabel === '') {
                                continue;
                            }
                            echo '<div class="text-muted-gm mt-2 mb-1" style="font-size:.65rem;letter-spacing:.08em;text-transform:uppercase">'
                                . \yii\helpers\Html::encode($groupLabel)
                                . '</div>';
                        }
                        $inFormation = isset($playerInSlot[$player->id]);
                        $formColor   = $progressColor((int) $player->form);
                        $freshColor  = $progressColor((int) $player->freshness);
                        $condColor   = $progressColor((int) $player->condition);
                        // Talenti centralizzati (max 2, livello 1..3)
                        $badges = '';
                        foreach (PlayerAttributeHelper::talents($player, 2) as $talent) {
                            $badges .= $skillBadge(
                                (string) ($talent['code'] ?? ''),
                                (string) ($talent['label'] ?? ''),
                                (int) $talent['level']
                            );
                        }
                    ?>
                        <?php $isUnavailable = (($player->injury_weeks ?? 0) > 0) || (($player->suspended_matches ?? 0) > 0); ?>
                        <div draggable="<?= $isUnavailable ? 'false' : 'true' ?>"
                            class="gm-bench-player"
                            id="player-btn-<?= $player->id ?>"
                            data-player-id="<?= $player->id ?>"
                            <?php if (!$isUnavailable): ?>
                            onclick="window.tapSelect({type:'list',playerId:<?= $player->id ?>}, this)"
                            ondragstart="window.dragFromList(event,<?= $player->id ?>)"
                            <?php endif; ?>
                            style="width:100%;text-align:left;
                                background:<?= $inFormation ? 'rgba(245,158,11,0.06)' : 'rgba(255,255,255,0.02)' ?>;
                                border:1px solid <?= $isUnavailable ? 'rgba(248,113,113,0.78)' : ($inFormation ? 'rgba(245,158,11,0.25)' : 'var(--border)') ?>;
                                box-shadow:<?= $isUnavailable ? 'inset 0 0 0 1px rgba(248,113,113,.18), 0 0 0 1px rgba(248,113,113,.12)' : 'none' ?>;
                                border-radius:.6rem;padding:.5rem .65rem;margin-bottom:.3rem;
                                cursor:<?= $isUnavailable ? 'not-allowed' : 'grab' ?>;display:flex;align-items:center;gap:.5rem;
                                <?= $isUnavailable ? 'opacity:.62' : ($inFormation ? 'opacity:.65' : '') ?>">
                            <div style="flex-shrink:0"><?= $jersey($player->position, (int)$player->number, 0.5) ?></div>
                            <div style="flex:1;min-width:0">
                                <!-- Row 1: position badge + name + check -->
                                <div style="display:flex;align-items:center;gap:.35rem;margin-bottom:.1rem">
                                    <?= $positionBadge($player) ?>
                                    <span style="font-weight:700;font-size:.78rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= Html::encode($player->name) ?></span>
                                    <?php if ($inFormation): ?><i class="bi bi-check-circle-fill" style="color:var(--gold);font-size:.6rem;flex-shrink:0"></i><?php endif; ?>
                                </div>
                                <!-- Row 2: stat bars -->
                                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.25rem .5rem;margin-bottom:.15rem">
                                    <div>
                                        <div style="display:flex;justify-content:space-between;font-size:.55rem;color:var(--text-secondary);margin-bottom:1px">
                                            <span><?= Yii::t('app', 'Form') ?></span><span style="color:<?= $formColor ?>"><?= $player->form ?>%</span>
                                        </div>
                                        <?= $statBar($player->form, $formColor) ?>
                                    </div>
                                    <div>
                                        <div style="display:flex;justify-content:space-between;font-size:.55rem;color:var(--text-secondary);margin-bottom:1px">
                                            <span><?= Yii::t('app', 'Fresh.') ?></span><span style="color:<?= $freshColor ?>"><?= $player->freshness ?>%</span>
                                        </div>
                                        <?= $statBar($player->freshness, $freshColor) ?>
                                    </div>
                                    <div>
                                        <div style="display:flex;justify-content:space-between;font-size:.55rem;color:var(--text-secondary);margin-bottom:1px">
                                            <span><?= Yii::t('app', 'Cond.') ?></span><span style="color:<?= $condColor ?>"><?= $player->condition ?>%</span>
                                        </div>
                                        <?= $statBar($player->condition, $condColor) ?>
                                    </div>
                                </div>
                                <!-- Row 3: age/foot, badges -->
                                <div style="display:flex;align-items:center;gap:.3rem;flex-wrap:wrap">
                                    <span style="font-size:.6rem;color:var(--text-secondary);display:inline-flex;align-items:center;gap:.3rem">
                                        <?= $player->age ?>a · <?= $footBadge($player) ?>
                                    </span>
                                    <?php if (!empty($player->character)): ?>
                                        <span title="<?= Html::encode(CharacterTraitHelper::matchTooltip((string) $player->character)) ?>" style="font-size:.6rem;background:rgba(255,255,255,.06);border-radius:.2rem;padding:.05rem .3rem;color:var(--text-secondary)">
                                            🧠 <?= Html::encode(CharacterTraitHelper::display((string) $player->character)) ?>
                                        </span>
                                    <?php endif; ?>
                                    <?= $badges ?>
                                    <?php if (($player->injury_weeks ?? 0) > 0): ?>
                                        <?php $injLabel = match ($player->injury_type) {
                                            'medio' => '🩹',
                                            'grave' => '🚑',
                                            default => '🏥'
                                        }; ?>
                                        <span title="<?= Yii::t('app', 'Injured') ?>: <?= $player->injury_type ?> (<?= $player->injury_weeks ?> <?= Yii::t('app', 'wk.') ?>)" style="font-size:.6rem;background:rgba(220,38,38,.18);color:#fca5a5;border-radius:.2rem;padding:.05rem .35rem;font-weight:700"><?= $injLabel ?> <?= $player->injury_weeks ?><?= Yii::t('app', 'wk.') ?></span>
                                    <?php elseif (($player->suspended_matches ?? 0) > 0): ?>
                                        <span title="<?= Yii::t('app', 'Suspended for') ?> <?= $player->suspended_matches ?> <?= Yii::t('app', 'match(es)') ?>" style="font-size:.6rem;background:rgba(220,38,38,.18);color:#f87171;border-radius:.2rem;padding:.05rem .35rem;font-weight:700">🚫 <?= Yii::t('app', 'SQ') ?></span>
                                    <?php elseif (($player->yellow_cards ?? 0) >= 2): ?>
                                        <span title="<?= $player->yellow_cards ?> <?= Yii::t('app', 'seasonal yellows — at risk of suspension') ?>" style="font-size:.6rem;background:rgba(245,158,11,.15);color:#fbbf24;border-radius:.2rem;padding:.05rem .35rem;font-weight:700">⚠️ <?= $player->yellow_cards ?>🟨</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div style="flex-shrink:0;text-align:right">
                                <div style="font-weight:900;font-size:.9rem;color:var(--gold)"><?= $player->getNaturalOverall() ?></div>
                                <div style="font-size:.55rem;color:var(--text-secondary)">#<?= $player->number ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="mt-3 pt-3" style="border-top:1px solid var(--border)">
                    <button class="btn btn-outline-danger w-100 btn-sm" onclick="window.tapRemoveSelected()">
                        <i class="bi bi-trash3 me-1"></i><?= Yii::t('app', 'Remove from selected zone') ?>
                    </button>
                </div>
            </div>
        </div>

        <!-- ── Campo (dx) ─── -->
        <div class="col-lg-8">
            <div class="gm-card">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h2 class="h4 mb-0 text-white"><?= Yii::t('app', 'Pitch') ?></h2>
                    <span class="badge bg-gold text-dark"><?= count($slots) ?> / 11 <?= Yii::t('app', 'Players') ?></span>
                </div>
                <div class="row g-3">
                    <div class="col-xl-8">
                        <!-- Orientation label: attack -->
                        <div class="d-flex align-items-center justify-content-center gap-2 mb-1" style="font-size:.7rem;color:rgba(255,255,255,.45);letter-spacing:.08em;text-transform:uppercase">
                            <span style="flex:1;height:1px;background:rgba(255,255,255,.1)"></span>
                            <i class="bi bi-arrow-up-circle" style="color:var(--accent-red)"></i>
                            <span style="color:var(--accent-red)"><?= Yii::t('app', 'ATTACK') ?></span>
                            <span style="flex:1;height:1px;background:rgba(255,255,255,.1)"></span>
                        </div>

                        <?= $this->render('_pitch_3d', ['activeSlots' => $activeSlots]) ?>


                        <!-- Orientation label: defend -->
                        <div class="d-flex align-items-center justify-content-center gap-2 mt-1" style="font-size:.7rem;color:rgba(255,255,255,.45);letter-spacing:.08em;text-transform:uppercase">
                            <span style="flex:1;height:1px;background:rgba(255,255,255,.1)"></span>
                            <i class="bi bi-shield-fill" style="color:var(--accent-blue)"></i>
                            <span style="color:var(--accent-blue)"><?= Yii::t('app', 'DEFENCE') ?></span>
                            <span style="flex:1;height:1px;background:rgba(255,255,255,.1)"></span>
                        </div>

                        <p class="text-center text-muted-gm mt-2 mb-2" style="font-size:.7rem">
                            <i class="bi bi-info-circle"></i> <?= Yii::t('app', 'Click zone → select player') ?>
                        </p>

                        <?php // Sits under the pitch, with nothing below it: hovering across the squad
                        // used to resize this card and shove the whole player list up and down. 
                        ?>
                        <div id="player-fit-hint" class="formation-player-fit-card">
                            <div class="fit-title">
                                <span><?= Yii::t('app', 'Position guide') ?></span>
                                <span class="fit-muted"><?= Yii::t('app', 'No player selected') ?></span>
                            </div>
                            <div class="fit-muted" style="margin-top:.25rem"><?= Yii::t('app', 'Select a player to compare free placement and role-safe placement.') ?></div>
                        </div>
                    </div>

                    <!-- Colonna di destra-->
                    <div class="col-xl-4">
                        <!-- Allenatore -->
                        <?php
                        $headCoach = \app\models\Staff::find()->where(['team_id' => $team->id, 'role' => \app\models\Staff::ROLE_HEAD_COACH])->one();
                        if ($headCoach): ?>
                            <div class="p-3 rounded-3 mb-3" style="background:rgba(255,255,255,.03);border:1px solid var(--border)">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="text-gold"><?= UiIconHelper::renderStaffRoleIcon(\app\models\Staff::ROLE_HEAD_COACH, 14) ?></span>
                                    <div style="min-width:0">
                                        <div class="text-white fw-bold" style="font-size:.78rem"><?= Html::encode((string) $headCoach->name) ?></div>
                                        <div style="font-size:.65rem;color:var(--text-secondary)">
                                            <?= Yii::t('app', 'Eff.') ?> <?= (int) $headCoach->efficiency ?>
                                            <?php
                                            $tier = match (true) {
                                                (int) $headCoach->efficiency >= 80 => 4,
                                                (int) $headCoach->efficiency >= 60 => 3,
                                                (int) $headCoach->efficiency >= 35 => 2,
                                                (int) $headCoach->efficiency > 0   => 1,
                                                default => 0,
                                            };
                                            ?>
                                            <span class="badge ms-1" style="font-size:.55rem;background:rgba(245,158,11,.12);color:#fbbf24">T<?= $tier ?></span>
                                            <?php if (!empty($headCoach->playing_style)): ?>
                                                <span class="badge ms-1" style="font-size:.55rem;background:<?= \app\models\Staff::styleColor((string) $headCoach->playing_style) ?>20;color:<?= \app\models\Staff::styleColor((string) $headCoach->playing_style) ?>;border:1px solid <?= \app\models\Staff::styleColor((string) $headCoach->playing_style) ?>40"><?= \app\models\Staff::styleIcon((string) $headCoach->playing_style) ?> <?= \app\models\Staff::styleLabel((string) $headCoach->playing_style) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center mt-3" style="font-size:.7rem">
                                    <label class="form-check form-switch mb-0" style="min-height:auto">
                                        <input class="form-check-input" type="checkbox" id="staff-overlay-toggle" style="cursor:pointer">
                                        <span class="text-muted-gm" style="cursor:pointer"><?= Yii::t('app', 'Show staff effect') ?></span>
                                    </label>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php /* SIP-0307 lotto 2: controls touched every lineup stay open in a gold-bordered box;
                                 rarely changed ones (trained tactic, marking, offside, special roles) are collapsed
                                 into a native <details>. Nothing removed: every id/data-* used by formation.js is kept. */ ?>
                        <div class="fm-box fm-primary-box p-3 rounded-3 mb-3">
                            <div class="fm-eyebrow fm-eyebrow-gold"><?= Yii::t('app', 'Every lineup') ?></div>
                            <!-- Formazione -->
                            <div class="mb-2">
                                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Formation') ?></label>
                                <div class="d-flex gap-1 align-items-center">
                                    <?php $moduleLabels = ['4-3-3w' => '4-3-3 WG', '4-4-2w' => '4-4-2 WG', '3-5-2w' => '3-5-2 WG', '4-2-3-1w' => '4-2-3-1 WG', '4-5-1w' => '4-5-1 WG', '3-4-3w' => '3-4-3 WG']; ?>
                                    <select id="auto-module" class="form-select form-select-sm bg-dark text-white border-secondary flex-grow-1">
                                        <?php if ($currentModule === 'current'): ?><option value="current" selected><?= Yii::t('app', 'Current layout') ?></option><?php endif; ?>
                                        <optgroup label="<?= Html::encode(Yii::t('app', 'Standard modules')) ?>">
                                        <?php foreach ($moduleOptions as $module): ?>
                                            <option value="<?= Html::encode($module) ?>" <?= $currentModule === $module ? 'selected' : '' ?>>
                                                <?= Html::encode($moduleLabels[$module] ?? strtoupper($module)) ?>
                                            </option>
                                        <?php endforeach; ?>
                                        </optgroup>
                                        <optgroup id="personal-module-options" label="<?= Html::encode(Yii::t('app', 'Personal modules')) ?>">
                                        <?php foreach ($personalModules as $personal): ?>
                                            <option value="<?= Html::encode($personal->key()) ?>" <?= $currentModule === $personal->key() ? 'selected' : '' ?>><?= Html::encode($personal->name) ?></option>
                                        <?php endforeach; ?>
                                        </optgroup>
                                    </select>
                                    <button type="button" class="btn btn-outline-gold btn-sm px-2 flex-shrink-0" onclick="window.autoAssignFormation()" title="<?= Yii::t('app', 'Auto lineup') ?>">
                                        <i class="bi bi-magic"></i>
                                    </button>
                                    <button type="button" id="best-lineup-btn" class="btn btn-outline-gold btn-sm px-2 flex-shrink-0" onclick="window.autoBestFormation()" title="<?= Yii::t('app', 'Best lineup') ?>">
                                        <i class="bi bi-stars"></i>
                                    </button>
                                </div>
                                <div class="d-flex gap-1 align-items-center mt-2" id="personal-module-tools">
                                    <span class="text-muted-gm small me-auto"><?= Yii::t('app', 'Personal modules') ?></span>
                                    <?php foreach (['save' => ['bi-bookmark-plus', 'Save personal module'], 'rename' => ['bi-pencil', 'Rename'], 'replace' => ['bi-arrow-repeat', 'Replace saved positions'], 'delete' => ['bi-trash', 'Delete']] as $mode => [$icon, $label]): ?>
                                        <button type="button" class="btn btn-outline-secondary btn-sm" data-module-action="<?= $mode ?>" title="<?= Html::encode(Yii::t('app', $label)) ?>" aria-label="<?= Html::encode(Yii::t('app', $label)) ?>"><i class="bi <?= $icon ?>"></i></button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <!-- Stile gara -->
                            <div class="mb-2">
                                <label class="form-label text-muted-gm small mb-1">
                                    <?= Yii::t('app', 'Match style') ?>
                                    <span id="tactic-style-label" class="text-gold ms-1 fw-bold"><?= Html::encode($tacticOptions[$currentTactic]) ?></span>
                                </label>
                                <input type="hidden" id="auto-tactic" value="<?= Html::encode($currentTactic) ?>">
                                <input type="range" id="tactic-style-slider"
                                    class="form-range" min="0" max="6" step="1"
                                    value="<?= $currentTacticIndex ?>"
                                    style="accent-color:var(--gold)">
                                <?php /* SIP-0241: clear anchors instead of cryptic UD/VD/D/BAL/O/VO/UO ticks — the selected tactic is already named in full above. */ ?>
                                <div class="d-flex justify-content-between" style="font-size:.60rem;color:var(--text-secondary);margin-top:.1rem">
                                    <span><?= Yii::t('app', 'Defensive') ?></span>
                                    <span><?= Yii::t('app', 'Balanced') ?></span>
                                    <span><?= Yii::t('app', 'Offensive') ?></span>
                                </div>
                            </div>

                            <!-- Effort in gara -->
                            <div class="mb-2">
                                <label class="form-label text-muted-gm small mb-1">
                                    <?= Yii::t('app', 'Effort') ?>
                                    <span id="effort-level-label" class="text-gold ms-1 fw-bold"><?= $currentEffortLevel ?>%</span>
                                </label>
                                <input type="range" id="effort-level-input"
                                    class="form-range" min="0" max="100" step="25"
                                    value="<?= $currentEffortLevel ?>"
                                    style="accent-color:var(--gold)">
                                <div class="d-flex justify-content-between" style="font-size:.65rem;color:var(--text-secondary);margin-top:.1rem">
                                    <span>0%</span><span>25%</span><span>50%</span><span>75%</span><span>100%</span>
                                </div>
                            </div>
                        </div>

                        <section class="fm-box p-3 rounded-3 mb-3" aria-labelledby="formation-presets-title">
                            <h2 id="formation-presets-title" class="fm-eyebrow"><?= Yii::t('app', 'Saved lineups') ?></h2>
                            <div id="formation-preset-list"></div>
                            <p id="formation-preset-status" class="small text-danger mb-0" role="status" aria-live="polite"></p>
                        </section>

                        <details class="fm-advanced" id="formation-advanced-settings">
                            <summary>
                                <?= Yii::t('app', 'Advanced settings') ?>
                                <span class="fm-advanced-hint"><?= Yii::t('app', 'trained tactic, marking, offside trap, roles') ?></span>
                            </summary>
                            <div class="fm-advanced-inner">
                            <!-- Tattica allenata -->
                            <div class="mb-2">
                                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Focus trained tactic') ?></label>
                                <select id="trained-tactic" class="form-select form-select-sm bg-dark text-white border-secondary">
                                    <?php foreach ($trainedTactics as $key => $info): ?>
                                        <option value="<?= Html::encode($key) ?>" <?= $currentTrainedTactic === $key ? 'selected' : '' ?>>
                                            <?= Html::encode($info['label']) ?> (<?= (int) $info['level'] ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Marking -->
                            <?php if ($nextFixture): ?>
                                <div class="mb-2">
                                    <label class="form-label text-muted-gm small mb-1 d-flex align-items-center gap-2">
                                        <?= Yii::t('app', 'Marking') ?>
                                        <span id="marking-current-badge"
                                              class="badge bg-dark"
                                              data-man-level="<?= $markingLevels['man'] ?>"
                                              data-zone-level="<?= $markingLevels['zone'] ?>"
                                              style="font-size:.6rem;color:<?= $trainingLevelColor($markingLevels[$currentMarking]) ?>">
                                            Lv <?= $markingLevels[$currentMarking] ?>
                                        </span>
                                    </label>
                                    <input type="hidden" id="marking-type" value="<?= Html::encode($currentMarking) ?>">
                                    <div class="btn-group w-100" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Marking')) ?>">
                                        <button type="button"
                                            id="marking-btn-man"
                                            class="btn btn-sm py-1 <?= $currentMarking === 'man' ? 'btn-gold' : 'btn-outline-gold' ?>"
                                            style="font-size:.72rem"
                                            data-marking-choice="man">
                                            <?= Yii::t('app', 'Man') ?>
                                        </button>
                                        <button type="button"
                                            id="marking-btn-zone"
                                            class="btn btn-sm py-1 <?= $currentMarking === 'zone' ? 'btn-gold' : 'btn-outline-gold' ?>"
                                            style="font-size:.72rem"
                                            data-marking-choice="zone">
                                            <?= Yii::t('app', 'Zone') ?>
                                        </button>
                                    </div>
                                </div>

                                <div id="marking-details" class="mb-3" style="<?= $currentMarking === 'man' ? 'display:flex' : 'display:none' ?>;flex-direction:column;gap:.35rem">
                                    <?php if (empty($nextMarkings)): ?>
                                        <div style="padding:.4rem .8rem;background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.5rem;font-size:.75rem;color:var(--text-secondary)">
                                            <?= Yii::t('app', 'Click button below to add markings') ?>
                                        </div>
                                    <?php else: ?>
                                        <?php foreach ($nextMarkings as $m): ?>
                                            <div style="display:flex;align-items:center;justify-content:space-between;padding:.3rem 0;border-bottom:1px solid rgba(255,255,255,.03)">
                                                <div style="font-size:.72rem">
                                                    <span class="fw-bold text-white"><?= Html::encode($m->marker?->name ?? '#' . $m->marker_id) ?></span>
                                                    <span class="text-muted-gm mx-2">→</span>
                                                    <span style="color:var(--accent-red)"><?= Html::encode($m->marked?->name ?? '#' . $m->marked_id) ?></span>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>

                                <?= Html::a('<i class="bi bi-shield-fill text-gold me-1"></i>' . Yii::t('app', 'Configure markings'), ['/marking/index', 'fixtureId' => $nextFixture->id], [
                                    'id' => 'configure-markings-btn',
                                    'class' => 'btn btn-sm btn-outline-gold w-100',
                                    'style' => $currentMarking === 'man' ? '' : 'display:none',
                                ]) ?>

                            <?php endif; ?>

                            <!-- Fuorigioco -->
                            <div class="mb-3">
                                <label class="form-label text-muted-gm small mb-1 d-flex align-items-center gap-2">
                                    <?= Yii::t('app', 'Offside trap') ?>
                                    <span class="badge bg-dark" style="font-size:.6rem;color:<?= $trainingLevelColor($fuorigiocoLevel) ?>">Lv <?= $fuorigiocoLevel ?></span>
                                </label>
                                <input type="hidden" id="offside-trap" value="<?= $currentOffside ?>">
                                <div class="btn-group w-100" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Offside trap')) ?>">
                                    <button type="button"
                                        id="offside-btn-yes"
                                        class="btn btn-sm py-1 <?= $currentOffside === 1 ? 'btn-gold' : 'btn-outline-gold' ?>"
                                        style="font-size:.72rem"
                                        data-offside-choice="1">
                                        <?= Yii::t('app', 'Yes') ?>
                                    </button>
                                    <button type="button"
                                        id="offside-btn-no"
                                        class="btn btn-sm py-1 <?= $currentOffside === 0 ? 'btn-gold' : 'btn-outline-gold' ?>"
                                        style="font-size:.72rem"
                                        data-offside-choice="0">
                                        <?= Yii::t('app', 'No') ?>
                                    </button>
                                </div>
                                <?php if ($currentOffside === 1 && ($fuorigiocoLevel ?? 0) < 50): ?>
                                    <div id="offside-warning" style="font-size:.65rem;color:#f87171;margin-top:.3rem;display:flex;align-items:center;gap:.3rem">
                                        <i class="bi bi-exclamation-triangle-fill"></i>
                                        <?= Yii::t('app', 'Offside trap trained at {level}/50 — may backfire in match', ['level' => $fuorigiocoLevel ?? 0]) ?>
                                    </div>
                                <?php else: ?>
                                    <div id="offside-warning" style="font-size:.65rem;color:#f87171;margin-top:.3rem;display:none;align-items:center;gap:.3rem">
                                        <i class="bi bi-exclamation-triangle-fill"></i>
                                        <?= Yii::t('app', 'Offside trap trained at {level}/50 — may backfire in match', ['level' => $fuorigiocoLevel ?? 0]) ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="fm-advanced-roles">
                            <div class="fm-eyebrow"><?= Yii::t('app', 'Special roles') ?></div>
                            <div id="role-hint" style="display:none;font-size:.68rem;background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.4);border-radius:.4rem;padding:.3rem .5rem;color:var(--gold);margin-bottom:.5rem;text-align:center"></div>
                            <?php foreach (['captain', 'penalty', 'freekick', 'corner'] as $r):
                                $item = $roleSummary[$r] ?? [];
                                $player = $item['effective_player'] ?? null;
                                $isAuto = (bool) ($item['is_auto'] ?? false);
                            ?>
                                <div class="d-flex align-items-center justify-content-between mb-1" style="cursor:pointer"
                                    id="role-row-<?= $r ?>"
                                    onclick="window.activateRoleMode('<?= $r ?>')"
                                    title="<?= Yii::t('app', 'Click to assign') ?> <?= $roleLabels[$r] ?>">
                                    <span style="font-size:.72rem;font-weight:600;color:var(--text-secondary)"
                                        id="role-btn-<?= $r ?>"><span style="display:inline-flex;align-items:center;gap:.28rem"><?= $roleIcons[$r] ?> <?= $roleLabels[$r] ?></span></span>
                                    <span style="font-size:.68rem;color:#e2e8f0;max-width:60%;text-align:right;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                                        <?php if ($player): ?>
                                            <?= Html::encode($player->name) ?><?= $isAuto ? ' <em style="color:var(--text-secondary);font-size:.6rem">(auto)</em>' : '' ?>
                                        <?php else: ?>
                                            <span style="color:var(--text-secondary)">—</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                            </div>
                            </div>
                        </details>

                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

<div class="modal fade" id="best-lineup-modal" tabindex="-1" aria-labelledby="best-lineup-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content best-lineup-modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="best-lineup-modal-title">
                        <?= Yii::t('app', 'Best lineups') ?> · <?= Yii::t('app', 'Score') ?> <span id="best-lineup-score">--</span>
                    </h5>
                    <div class="best-lineup-count" id="best-lineup-count"></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('app', 'Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table best-lineup-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th><?= Yii::t('app', 'Formation') ?></th>
                                <th><?= Yii::t('app', 'Match style') ?></th>
                                <th class="text-center">PO</th>
                                <th class="text-center">DIF</th>
                                <th class="text-center">CEN</th>
                                <th class="text-center">ATT</th>
                            </tr>
                        </thead>
                        <tbody id="best-lineup-rows"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Close') ?></button>
            </div>
        </div>
    </div>
</div>

<?php
$saveUrl   = \yii\helpers\Url::to(['formation/save-slot']);
$autoUrl   = Url::to(['formation/auto-assign']);
$autoBestUrl = Url::to(['formation/auto-best']);
$saveSettingsUrl = Url::to(['formation/save-settings']);
$setRoleUrl = Url::to(['formation/set-role']);
$csrfName  = Yii::$app->request->csrfParam;
$csrfToken = Yii::$app->request->getCsrfToken();
$captainRoleId  = (int) ($roleSummary['captain']['effective_id']  ?? 0);
$penaltyRoleId  = (int) ($roleSummary['penalty']['effective_id']  ?? 0);
$freekickRoleId = (int) ($roleSummary['freekick']['effective_id'] ?? 0);
$cornerRoleId   = (int) ($roleSummary['corner']['effective_id']   ?? 0);
$bestZoneLabels = [
    'ovr' => Yii::t('app', 'OVR'),
    'foot' => Yii::t('app', 'Foot'),
    'guide' => Yii::t('app', 'Position guide'),
    'none' => Yii::t('app', 'No player selected'),
    'empty' => Yii::t('app', '--'),
    'defaultNote' => Yii::t('app', 'Select a player to compare free placement and role-safe placement.'),
    'note' => Yii::t('app', 'Yellow: absolute cell. Blue: recommended for natural role.'),
    'engTitle' => Yii::t('app', 'Match engine'),
    'engBench' => Yii::t('app', 'Not on the pitch: effective strength depends on the cell (role, lane/foot, experience).'),
    'engCell' => Yii::t('app', 'Cell strength'),
    'engScore' => Yii::t('app', 'Effective strength'),
    'engLane' => Yii::t('app', 'Lane / foot'),
    'engExperience' => Yii::t('app', 'Experience'),
    'engReadiness' => Yii::t('app', 'Readiness'),
    'engStaff' => Yii::t('app', 'Staff'),
    'laneL' => Yii::t('app', 'Left lane'),
    'laneC' => Yii::t('app', 'Central lane'),
    'laneR' => Yii::t('app', 'Right lane'),
];

// SIP-0242: JS moved to web/bundles/formation/formation.js (FormationViewAsset).
// Data is handed to the static bundle via window.GM_FORMATION (registered before it runs).
$pitchSlots = [];
foreach ($activeSlots as $zone => $slot) {
    $player = $slot->player;
    if (!$player) {
        continue;
    }
    $fit = $_fitMap[(int) $player->id] ?? null;
    $fitPercent = $fit ? $fit['percent'] : (int) $player->getNaturalOverall();
    $roles = array_map(static fn ($role): string => $roleLabels[$role], $effectiveRoleByPlayer[(int) $player->id] ?? []);
    $bonus = $starterExpBonus[(int) $player->id] ?? ['bonusQ' => 0, 'bonusC' => 0];
    $pitchSlots[] = ['zone' => (int) $zone, 'player_id' => (int) $player->id, 'name' => (string) $player->name,
        'number' => (int) $player->number, 'position' => (string) $player->position,
        'score' => (int) ($strength['players'][(int) $player->id]['score'] ?? 0), 'fit' => $fitPercent,
        'roles' => $roles, 'bonus' => round($bonus['bonusQ'] + $bonus['bonusC'], 1),
        'detail' => $_fitTitle($fit, (int) $fitPercent, (int) $player->id, false)];
}
$gmData = [
    'slots' => $pitchSlots,
    'quadrants' => $quadrantData,
    'quadrantDelta' => $quadrantDelta,
    'formationId'     => (int) $formationId,
    'moduleSaveUrl' => Url::to(['/formation-module/save']),
    'moduleListUrl' => Url::to(['/formation-module/index']),
    'moduleDeleteUrl' => Url::to(['/formation-module/delete']),
    'presetUrls' => [
        'save' => Url::to(['/formation-preset/save']), 'load' => Url::to(['/formation-preset/load']),
        'rename' => Url::to(['/formation-preset/rename']), 'clear' => Url::to(['/formation-preset/clear']),
        'preview' => Url::to(['/formation-preset/preview']),
    ],
    'presetSlots' => (new \app\components\FormationPresetService())->listing((int) $team->id),
    'positionBadges' => array_combine(['GK', 'DF', 'MF', 'WG', 'FW'], array_map(
        static fn(string $position): string => UiIconHelper::renderPositionBadge($position, true, 10, 'font-size:.62rem;padding:.14rem .34rem;letter-spacing:0'),
        ['GK', 'DF', 'MF', 'WG', 'FW']
    )),
    'presetSettingLabels' => [
        'tactic' => Yii::t('app', 'Match style'), 'marking' => Yii::t('app', 'Marking'),
        'offside_trap' => Yii::t('app', 'Offside trap'), 'trained_tactic' => Yii::t('app', 'Focus trained tactic'),
        'effort_level' => Yii::t('app', 'Effort'),
    ],
    'presetRoleLabels' => ['captain_player_id' => Yii::t('app', 'Captain'), 'penalty_player_id' => Yii::t('app', 'Penalty taker'),
        'freekick_player_id' => Yii::t('app', 'Free kick taker'), 'corner_player_id' => Yii::t('app', 'Corner taker')],
    'presetFocusLabels' => array_map(static fn($focus): string => (string) $focus['label'], $trainedTactics),
    'personalModules' => array_map(static fn($m): array => ['id' => (int) $m->id, 'name' => $m->name, 'version' => (int) $m->version], $personalModules),
    'csrfToken'       => $csrfToken,
    'csrfName'        => $csrfName,
    'saveUrl'         => $saveUrl,
    'autoUrl'         => $autoUrl,
    'autoBestUrl'     => $autoBestUrl,
    'saveSettingsUrl' => $saveSettingsUrl,
    'setRoleUrl'      => $setRoleUrl,
    'roleCurrentIds'  => [
        'captain'  => $captainRoleId,
        'penalty'  => $penaltyRoleId,
        'freekick' => $freekickRoleId,
        'corner'   => $cornerRoleId,
    ],
    'i18n' => [
        'tapHint'  => Yii::t('app', 'Tap a player, then tap a slot to place them.'),
        'selected' => Yii::t('app', 'Selected'),
        'bestError' => Yii::t('app', 'Unable to calculate the best lineups.'),
        'moduleName' => Yii::t('app', 'What would you like to call this module?'),
        'moduleReplace' => Yii::t('app', 'Replace saved positions with the current layout?'),
        'moduleDelete' => Yii::t('app', 'Delete this personal module?'),
        'moduleError' => Yii::t('app', 'Unable to save this module. Reload and retry.'),
        'moduleSave' => Yii::t('app', 'Save'),
        'moduleCancel' => Yii::t('app', 'Cancel'),
        'presetEmpty' => Yii::t('app', 'Empty'),
        'presetTitle' => Yii::t('app', 'Saved lineups'),
        'presetSave' => Yii::t('app', 'Save lineup'),
        'presetLoad' => Yii::t('app', 'Load lineup'),
        'presetRename' => Yii::t('app', 'Rename'),
        'presetClear' => Yii::t('app', 'Clear slot'),
        'presetName' => Yii::t('app', 'Lineup name'),
        'presetYes' => Yii::t('app', 'Yes'),
        'presetNo' => Yii::t('app', 'No'),
        'presetAuto' => Yii::t('app', 'Auto'),
        'presetMan' => Yii::t('app', 'Man marking'),
        'presetZone' => Yii::t('app', 'Zonal marking'),
        'presetOverwrite' => Yii::t('app', 'Overwrite this saved lineup?'),
        'presetClearConfirm' => Yii::t('app', 'Clear this slot? Active lineup will not change.'),
        'presetError' => Yii::t('app', 'Unable to update saved lineup. Reload and retry.'),
        'currentLayout' => Yii::t('app', 'Current layout'),
        'bestCount' => Yii::t('app', '{count} equivalent lineups'),
        'saveError' => Yii::t('app', 'Error saving lineup.'),
        'networkError' => Yii::t('app', 'Network error.'),
        'sessionError' => Yii::t('app', 'Session expired. Reload and sign in again.'),
        'responseError' => Yii::t('app', 'Unable to read the server response. Reload and retry.'),
        'zone' => Yii::t('app', 'Zone'),
        'engine' => Yii::t('app', 'Effective (engine)'),
    ],
    'tacticFull'    => $tacticOptions,
    'tacticKeys'    => $tacticKeys,
    'tacticLabels'  => array_values($tacticOptions),
    'bestZone'       => $_bestZoneMap,
    'roleBestZone'   => $_roleBestZoneMap,
    'bestZoneInfo'   => $_bestZoneInfoMap,
    'bestZoneLabels' => $bestZoneLabels,
];
$this->registerJs(
    'window.GM_FORMATION = ' . Json::htmlEncode($gmData) . ';',
    \yii\web\View::POS_HEAD
);
\app\assets\FormationViewAsset::register($this);
\app\assets\FormationControlsAsset::register($this);
?>
<div class="modal fade" id="formation-preset-modal" tabindex="-1" aria-labelledby="formation-preset-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content bg-dark text-white">
        <form id="formation-preset-form">
            <div class="modal-header"><h2 class="modal-title fs-6" id="formation-preset-title"><?= Yii::t('app', 'Saved lineups') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('app', 'Close')) ?>"></button></div>
            <div class="modal-body">
                <label id="formation-preset-name-label" for="formation-preset-name" class="form-label"><?= Yii::t('app', 'Lineup name') ?></label>
                <input id="formation-preset-name" class="form-control bg-dark text-white" required maxlength="60">
                <p id="formation-preset-confirm" class="small mt-3"></p>
                <div id="formation-preset-preview"></div>
                <p id="formation-preset-error" class="text-danger small mt-2 mb-0" role="status" aria-live="polite"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                <button type="submit" id="formation-preset-submit" class="btn btn-gold"><?= Yii::t('app', 'Save') ?></button>
            </div>
        </form>
    </div></div>
</div>
<div class="modal fade" id="personal-module-modal" tabindex="-1" aria-labelledby="personal-module-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content bg-dark text-white">
        <form id="personal-module-form">
            <div class="modal-header"><h2 class="modal-title fs-6" id="personal-module-title"><?= Yii::t('app', 'Personal modules') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('app', 'Close')) ?>"></button></div>
            <div class="modal-body">
                <label for="personal-module-name" class="form-label"><?= Yii::t('app', 'What would you like to call this module?') ?></label>
                <input id="personal-module-name" class="form-control bg-dark text-white" name="name" required maxlength="60">
                <p id="personal-module-confirm" class="small mt-3 mb-0"></p>
                <p id="personal-module-error" class="text-danger small mt-2 mb-0" role="status" aria-live="polite"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                <button type="submit" id="personal-module-submit" class="btn btn-gold"><?= Yii::t('app', 'Save') ?></button>
            </div>
        </form>
    </div></div>
</div>
