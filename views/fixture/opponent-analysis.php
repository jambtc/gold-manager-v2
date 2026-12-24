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
use app\components\FormationStrengthHelper;
use app\components\MatchWeather;
use app\components\OpponentAnalysisService;
use app\components\PitchZoneHelper;
use app\models\Fixture;
use app\models\Staff;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

OpponentAnalysisAsset::register($this);

$this->title = Yii::t('app', 'Opponent analysis');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Calendar'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

$sides = [];
foreach (['home' => $fixture->homeTeam, 'away' => $fixture->awayTeam] as $key => $team) {
    $sides[$key] = [
        'name' => (string) $team->name,
        'shield' => FixtureViewHelper::renderShieldSvg(
            Team::sanitizeHexColor($team->color_left ?? null, Team::DEFAULT_COLOR_LEFT),
            Team::sanitizeHexColor($team->color_right ?? null, Team::DEFAULT_COLOR_RIGHT),
            mb_substr((string) $team->name, 0, 1),
            54,
            60,
            'viewShield'
        ),
        // SIP-0215 phase 6: the live StrengthProfile the match engine scores with.
        'strength' => (int) (FormationStrengthHelper::forTeam((int) $team->id)['overall'] ?? 0),
    ];
}
$strengthTitle = Yii::t('app', 'Effective strength (live) — match engine value');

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
$analystPresent = !empty($analysis['analyst']['present']);

// SIP-0216: suggestions exist only once the analyst has been asked, so they come from the
// persisted request payload, not from the page-load build.
$bestLineup = is_array($aiPayload['best_lineup'] ?? null) ? $aiPayload['best_lineup'] : [];
$recommendations = is_array($bestLineup['recommendations'] ?? null) ? array_values($bestLineup['recommendations']) : [];
$blTier = (int) ($bestLineup['tier'] ?? 0);
// Keyed by suggestion id (1-based); missing entries just render no rationale.
$lineupRationale = is_array($aiPayload['lineup_rationale'] ?? null) ? $aiPayload['lineup_rationale'] : [];
$aiSummary = trim((string) ($aiPayload['summary'] ?? ''));
$fixtureScheduled = (int) $fixture->status === Fixture::STATUS_SCHEDULED;
// Status, not payload: a FAILED analysis still writes a fallback payload, and a READY one
// is never asked again.
$requestWindowOpen = OpponentAnalysisService::isRequestWindowOpen($fixture);
$canAsk = $analystPresent && $requestWindowOpen && $requestStatus !== 'pending' && $requestStatus !== 'ready';
$askForm = static function () use ($fixture, $side): string {
    return Html::beginForm(['/fixture/request-opponent-analysis', 'id' => $fixture->id], 'post')
        . Html::hiddenInput('side', $side)
        . Html::submitButton(
            '<i class="bi bi-stars me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Ask Match Analyst')),
            ['class' => 'btn btn-gold']
        )
        . Html::endForm();
};

// The same tier-filtered slots feed the 3D scene and the textual list.
$showLineup = $detailTier >= 1 && !empty($opponentSlots);
$sortedSlots = [];
if ($showLineup) {
    $roleOrder = ['GK' => 0, 'DF' => 1, 'MF' => 2, 'WG' => 3, 'FW' => 4];
    $sortedSlots = array_values($opponentSlots);
    usort($sortedSlots, static fn($a, $b) => ($roleOrder[$a['position']] ?? 5) <=> ($roleOrder[$b['position']] ?? 5));
    $pitchSlots = [];
    foreach ($opponentSlots as $zone => $slot) {
        $pitchSlots[] = ['zone' => (int) $zone, 'name' => $slot['name'], 'number' => (int) $slot['number'], 'position' => (string) $slot['position']];
    }
    $pitchData = ['slots' => $pitchSlots, 'gkZone' => PitchZoneHelper::DISPLAY_GK_ZONE, 'side' => $side];
}

$expertBlocks = [];
if ($aiPayload !== null) {
    $expertSources = [
        ['strengths', Yii::t('app', 'Strong points'), 0, null],
        ['weaknesses', Yii::t('app', 'Weak spots'), 0, null],
        ['counter_measures', Yii::t('app', 'Counter measures'), 3, null],
        ['danger_players', Yii::t('app', 'Danger players'), 3, null],
        // SIP-0105: reading the opposing coach is scout work (tier-3 analyst); qualitative by
        // design, the minutes live in the engine.
        ['coach_read', Yii::t('app', 'Reading the coach'), 3, 'bi-person-vcard'],
    ];
    foreach ($expertSources as [$key, $label, $minTier, $icon]) {
        $items = array_filter(array_map('strval', (array) ($aiPayload[$key] ?? [])), static fn(string $s): bool => trim($s) !== '');
        if ($detailTier >= $minTier && $items !== []) {
            $expertBlocks[] = ['label' => $label, 'icon' => $icon, 'items' => $items];
        }
    }
}
$specialRoles = [];
if ($detailTier >= 2) {
    foreach ((array) ($analysis['special_roles'] ?? []) as $role => $info) {
        if (!is_array($info) || empty($info['name'])) {
            continue;
        }
        $specialRoles[] = match ((string) $role) {
            'captain' => Yii::t('app', 'Captain'),
            'penalty' => Yii::t('app', 'Penalty taker'),
            'freekick' => Yii::t('app', 'Free kick taker'),
            'corner' => Yii::t('app', 'Corner taker'),
            default => ucfirst((string) $role),
        } . ': ' . (string) $info['name'];
    }
}
$formLabels = ['W' => Yii::t('app', 'Win'), 'D' => Yii::t('app', 'Draw'), 'L' => Yii::t('app', 'Loss')];
$strengths = array_filter(array_map('strval', (array) ($analysis['strengths'] ?? [])));
$weaknesses = array_filter(array_map('strval', (array) ($analysis['weaknesses'] ?? [])));
$buildSummary = trim((string) ($analysis['summary'] ?? ''));
?>

<div class="fx-an">
    <h1 class="visually-hidden"><?= Html::encode($this->title) ?></h1>

    <section class="an-board" aria-label="<?= Html::encode(Yii::t('app', 'Match')) ?>">
        <div class="an-board-meta">
            <?= Html::encode($fixture->competition->name) ?> · <?= Html::encode(Yii::$app->formatter->asDate($fixture->match_date, 'medium')) ?>
        </div>
        <div class="an-board-row">
            <?php foreach (['home', 'away'] as $key): ?>
                <?php if ($key === 'away'): ?>
                    <div class="an-vs">VS<small><?= Html::encode(Yii::$app->formatter->asTime($fixture->match_date, 'short')) ?></small></div>
                <?php endif; ?>
                <div class="an-side<?= $key === 'away' ? ' right' : '' ?>">
                    <?php if ($key === 'home'): ?><?= $sides[$key]['shield'] ?><?php endif; ?>
                    <div>
                        <strong><?= Html::encode($sides[$key]['name']) ?></strong>
                        <span class="an-str" title="<?= Html::encode($strengthTitle) ?>"><?= $sides[$key]['strength'] ?></span>
                    </div>
                    <?php if ($key === 'away'): ?><?= $sides[$key]['shield'] ?><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <?php if ($fixtureScheduled && ($weatherHint = MatchWeather::tacticHint(
        $fixture->weather,
        $side === 'home' && MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id)
    )) !== null): ?>
        <div class="an-weather"><?= $this->render('_weather_hint', ['hint' => $weatherHint]) ?></div>
    <?php endif; ?>

    <section class="an-today" aria-labelledby="oa-analyst-h">
        <div class="an-today-head">
            <h2 id="oa-analyst-h"><i class="bi bi-robot" aria-hidden="true"></i> <?= Yii::t('app', 'Match Analyst') ?></h2>
            <?php if ($analystPresent): ?>
                <span class="an-who"><?= Html::encode((string) ($analysis['analyst']['name'] ?? '')) ?> · <?= Html::encode($tierHint) ?></span>
            <?php endif; ?>
        </div>

        <?php if (!$analystPresent): ?>
            <div class="an-empty">
                <p><?= Yii::t('app', 'Hire a Match Analyst to unlock opponent analysis. Detail tier only changes the amount of detail.') ?></p>
                <?= Html::a('<i class="bi bi-person-plus" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Go to staff')), ['/staff/view'], ['class' => 'btn btn-outline-gold']) ?>
            </div>
        <?php else: ?>
            <?php if ($aiSummary !== ''): ?>
                <p class="an-summary"><?= Html::encode($aiSummary) ?></p>
            <?php endif; ?>

            <?php if ($recommendations !== []): ?>
                <?php if (!$fixtureScheduled): ?>
                    <p class="an-locked"><i class="bi bi-lock me-1" aria-hidden="true"></i><?= Yii::t('app', 'Match already started — lineup cannot be changed.') ?></p>
                <?php endif; ?>
                <ol class="an-rec-list" id="lineup-recs"
                    data-apply-url="<?= Html::encode(Url::to(['/formation/apply-from-opponent'])) ?>"
                    data-fixture-id="<?= (int) $fixture->id ?>"
                    data-csrf-param="<?= Html::encode(Yii::$app->request->csrfParam) ?>"
                    data-csrf-token="<?= Html::encode(Yii::$app->request->getCsrfToken()) ?>"
                    data-busy-label="<?= Html::encode(Yii::t('app', 'Applying…')) ?>"
                    data-error-label="<?= Html::encode(Yii::t('app', 'The lineup could not be applied.')) ?>"
                    data-network-label="<?= Html::encode(Yii::t('app', 'Network error.')) ?>">
                    <?php foreach ($recommendations as $i => $rec): ?>
                        <?php
                        $isTop = $i === 0;
                        $why = trim((string) ($lineupRationale[$i + 1] ?? ''));
                        $myAtt = (int) ($rec['my_att'] ?? 0);
                        $oppDef = (int) ($rec['opp_def'] ?? 0);
                        ?>
                        <li<?= $isTop ? ' class="top"' : '' ?>>
                            <div class="an-rec-main">
                                <span class="an-rank"><?= $i + 1 ?></span>
                                <div>
                                    <strong><?= Html::encode((string) ($rec['module_name'] ?? $rec['module'] ?? '')) ?> · <?= Html::encode((string) ($rec['tactic_label'] ?? '')) ?></strong>
                                    <?php if ($blTier >= 2 && ($myAtt > 0 || $oppDef > 0)): ?>
                                        <small><?= Html::encode(Yii::t('app', 'ATT {myAtt} vs DEF {oppDef} opp. · DEF {myDef} vs ATT {oppAtt} opp.', [
                                            'myAtt' => $myAtt, 'oppDef' => $oppDef,
                                            'myDef' => (int) ($rec['my_def'] ?? 0), 'oppAtt' => (int) ($rec['opp_att'] ?? 0),
                                        ])) ?></small>
                                    <?php endif; ?>
                                    <?php if ($why !== ''): ?>
                                        <em><i class="bi bi-robot" aria-hidden="true"></i><?= Html::encode($why) ?></em>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <button type="button" class="btn <?= $isTop ? 'btn-gold' : 'btn-outline-gold btn-sm' ?>"
                                data-apply-module="<?= Html::encode((string) ($rec['module'] ?? '')) ?>"
                                data-apply-tactic="<?= Html::encode((string) ($rec['tactic'] ?? '')) ?>"
                                <?= $fixtureScheduled ? '' : 'disabled' ?>><?= Yii::t('app', 'Apply') ?></button>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p id="lineup-apply-status" class="an-apply-status" role="status" aria-live="polite"></p>
            <?php endif; ?>

            <?php if ($requestStatus === 'pending'): ?>
                <div class="an-empty">
                    <p><i class="bi bi-hourglass-split an-queued" aria-hidden="true"></i><?= Yii::t('app', 'The Match Analyst is studying the opponent…') ?> <?= Yii::t('app', 'Match analysis queued. You will get a notification when ready.') ?></p>
                </div>
            <?php elseif ($requestStatus === 'failed'): ?>
                <div class="an-empty">
                    <p class="an-warn"><?= Html::encode((string) ($request?->ai_error ?: Yii::t('app', 'Match Analyst not available right now.'))) ?></p>
                    <?= $canAsk ? $askForm() : '' ?>
                </div>
            <?php elseif ($requestStatus === 'ready'): ?>
                <?php if ($aiSummary === '' && $recommendations === []): ?>
                    <p class="an-hint"><?= Yii::t('app', 'No Match Analyst comment yet.') ?></p>
                <?php endif; ?>
            <?php elseif ($canAsk): ?>
                <div class="an-empty">
                    <p><?= Yii::t('app', 'Ask the Match Analyst to get the formations recommended against this opponent.') ?></p>
                    <?= $askForm() ?>
                </div>
            <?php endif; ?>

            <?php if (!$requestWindowOpen && $requestStatus !== 'ready' && $requestStatus !== 'pending'): ?>
                <p class="an-hint"><?= Yii::t('app', 'The pre-match analysis request window is closed.') ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <div class="an-ref">
        <?php if ($showLineup || $detailTier === 0): ?>
            <section class="gm-card an-lineup" aria-labelledby="oa-lineup-h">
                <h2 id="oa-lineup-h"><i class="bi bi-diagram-3" aria-hidden="true"></i> <?= Yii::t('app', 'Probable lineup') ?>
                    <?php if ($showLineup): ?>
                        <span class="meta"><?= Html::encode((string) ($analysis['formation']['module'] ?? '')) ?> · <?= Html::encode((string) ($analysis['formation']['name'] ?? '')) ?></span>
                    <?php endif; ?>
                </h2>
                <?php if (!$showLineup): ?>
                    <p class="an-hint"><?= Yii::t('app', 'Hire a Match Analyst to see the probable lineup.') ?></p>
                <?php else: ?>
                    <script type="application/json" id="oa-pitch-data"><?= Json::htmlEncode($pitchData) ?></script>
                    <div class="an-lineup-body">
                        <div class="an-pitch">
                            <div id="oa-pitch-3d-wrap" hidden>
                                <div id="oa-pitch-3d-canvas" class="an-pitch-canvas"></div>
                            </div>
                            <p id="oa-pitch-unavailable" role="status"><?= Yii::t('app', '3D view unavailable. Data remains available below.') ?></p>
                        </div>
                        <table class="an-roster">
                            <thead>
                                <tr>
                                    <th scope="col">#</th>
                                    <th scope="col"><?= Yii::t('app', 'Player') ?></th>
                                    <th scope="col">OVR</th>
                                    <?php if ($detailTier >= 2): ?><th scope="col"><?= Yii::t('app', 'Cond') ?></th><?php endif; ?>
                                    <?php if ($detailTier >= 3): ?><th scope="col"><?= Yii::t('app', 'Age') ?></th><?php endif; ?>
                                    <?php if ($detailTier >= 4): ?><th scope="col"><?= Yii::t('app', 'Form') ?></th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $cols = 3 + ($detailTier >= 2 ? 1 : 0) + ($detailTier >= 3 ? 1 : 0) + ($detailTier >= 4 ? 1 : 0);
                                $prevRole = null;
                                foreach ($sortedSlots as $s):
                                    $pos = (string) ($s['position'] ?? '');
                                    $ovr = (int) ($s['ovr'] ?? 0);
                                    $cond = (int) ($s['condition'] ?? 100);
                                    $age = (int) ($s['age'] ?? 0);
                                    $form = (int) ($s['form'] ?? 50);
                                ?>
                                    <?php if ($pos !== $prevRole): $prevRole = $pos; ?>
                                        <tr class="sep"><td colspan="<?= $cols ?>"><?= Html::encode($pos) ?></td></tr>
                                    <?php endif; ?>
                                    <tr>
                                        <td><?= (int) ($s['number'] ?? 0) ?></td>
                                        <td><?= Html::encode((string) ($s['name'] ?? '')) ?></td>
                                        <td class="<?= $ovr >= 75 ? 'hi' : ($ovr >= 60 ? 'mid' : 'dim') ?>"><?= $ovr > 0 ? $ovr : '—' ?></td>
                                        <?php if ($detailTier >= 2): ?><td class="<?= $cond >= 80 ? 'ok' : ($cond >= 60 ? 'warn' : 'low') ?>"><?= $cond ?>%</td><?php endif; ?>
                                        <?php if ($detailTier >= 3): ?><td><?= $age > 0 ? $age : '—' ?></td><?php endif; ?>
                                        <?php if ($detailTier >= 4): ?><td class="<?= $form >= 70 ? 'ok' : ($form >= 45 ? 'dim' : 'low') ?>"><?= $form ?></td><?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($specialRoles !== []): ?>
                        <div class="an-roles">
                            <span class="lbl"><?= Yii::t('app', 'Special roles') ?></span>
                            <?php foreach ($specialRoles as $roleText): ?>
                                <span class="an-chip"><?= Html::encode($roleText) ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="an-ref-side">
            <section class="gm-card" aria-labelledby="oa-setup-h">
                <h2 id="oa-setup-h"><i class="bi bi-sliders" aria-hidden="true"></i> <?= Yii::t('app', 'Opponent setup') ?></h2>
                <dl class="an-facts">
                    <div><dt><?= Yii::t('app', 'Formation') ?></dt><dd><?= Html::encode((string) ($analysis['formation']['module'] ?? '—')) ?> <span>· <?= Html::encode((string) ($analysis['formation']['name'] ?? '')) ?></span></dd></div>
                    <div><dt><?= Yii::t('app', 'Tactic') ?></dt><dd><?= Html::encode((string) ($analysis['formation']['tactic'] ?? '—')) ?></dd></div>
                    <div><dt><?= Yii::t('app', 'Marking') ?></dt><dd><?= Html::encode((string) ($analysis['formation']['marking'] ?? '—')) ?></dd></div>
                    <div><dt><?= Yii::t('app', 'Offside trap') ?></dt><dd><?= Html::encode((string) ($analysis['formation']['offside_trap'] ?? '—')) ?></dd></div>
                    <div><dt><?= Yii::t('app', 'Effort') ?></dt><dd><?= (int) ($analysis['formation']['effort_level'] ?? 50) ?></dd></div>
                </dl>
                <h3><?= Yii::t('app', 'Department strength') ?></h3>
                <div class="an-bars">
                    <?php foreach (['GK', 'DF', 'MF', 'FW'] as $dept):
                        $v = max(0, min(100, (int) ($analysis['strength']['dept'][$dept] ?? 0))); ?>
                        <div><span><?= $dept ?></span><i style="--v:<?= $v ?>%" aria-hidden="true"></i><b><?= $v > 0 ? $v : '—' ?></b></div>
                    <?php endforeach; ?>
                </div>
            </section>

            <?php if (!empty($coach['present'])):
                $coachStyle = (string) ($coach['style'] ?? '');
                $coachTrait = (string) ($coach['trait'] ?? '');
                $styleColor = $coachStyle !== '' ? Staff::styleColor($coachStyle) : 'var(--gold)';
            ?>
                <!-- SIP-0105: the man on the touchline decides when a CPU side chases a game. -->
                <section class="gm-card" aria-labelledby="oa-coach-h" style="--coach-color:<?= Html::encode($styleColor) ?>">
                    <h2 id="oa-coach-h"><i class="bi bi-person-vcard" aria-hidden="true"></i> <?= Yii::t('app', 'Coach') ?></h2>
                    <p class="an-coach">
                        <strong><?= Html::encode((string) $coach['name']) ?></strong>
                        <?php if ($coachStyle !== ''): ?>
                            <span class="an-chip an-style" title="<?= Html::encode(Staff::styleLabel($coachStyle)) ?>"><?= Staff::styleIcon($coachStyle) ?> <?= Html::encode(Staff::styleLabel($coachStyle)) ?></span>
                        <?php endif; ?>
                        <?php if ($coachTrait !== ''): ?>
                            <span class="an-chip" title="<?= Html::encode(Staff::traitDescription($coachTrait)) ?>"><i class="bi bi-star-fill" aria-hidden="true"></i> <?= Html::encode(Staff::traitLabel($coachTrait)) ?></span>
                        <?php endif; ?>
                    </p>
                    <?php if ($detailTier >= 2): ?>
                        <p class="an-coach-meta">
                            <?= Yii::t('app', 'Skills') ?> <?= (int) $coach['ability'] ?> ·
                            <?= Yii::t('app', 'Experience') ?> <?= (int) $coach['experience'] ?> ·
                            <?= Yii::t('app', 'Efficiency') ?> <b><?= (int) $coach['efficiency'] ?></b>
                        </p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>

        <?php if (!empty($standingsWindow)): ?>
            <!-- SIP-0209 #13: standings for the two teams of this match. -->
            <section class="gm-card" aria-labelledby="oa-standings-h">
                <h2 id="oa-standings-h"><i class="bi bi-list-ol" aria-hidden="true"></i> <?= Yii::t('app', 'Standings') ?></h2>
                <table class="an-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= Yii::t('app', 'Pos') ?></th>
                            <th scope="col" class="l"><?= Yii::t('app', 'Team') ?></th>
                            <th scope="col"><?= Yii::t('app', 'Goal difference abbreviation') ?></th>
                            <th scope="col"><?= Yii::t('app', 'Points abbreviation') ?></th>
                            <th scope="col"><?= Yii::t('app', 'Form') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($standingsWindow as $r):
                            $isFixtureTeam = in_array((int) $r['team_id'], [(int) $fixture->home_team_id, (int) $fixture->away_team_id], true);
                            $gd = (int) $r['gd']; ?>
                            <tr<?= $isFixtureTeam ? ' class="me"' : '' ?>>
                                <td><?= (int) $r['position'] ?></td>
                                <td class="l"><?= Html::encode($r['name']) ?></td>
                                <td class="<?= $gd >= 0 ? 'pos' : 'neg' ?>"><?= ($gd > 0 ? '+' : '') . $gd ?></td>
                                <td class="pt"><?= (int) $r['points'] ?></td>
                                <td>
                                    <?php foreach ($r['form'] as $res):
                                        $res = in_array($res, ['W', 'D', 'L'], true) ? $res : 'D'; ?>
                                        <span class="an-form <?= strtolower($res) ?>" title="<?= Html::encode($formLabels[$res]) ?>"><span class="visually-hidden"><?= Html::encode($formLabels[$res]) ?></span></span>
                                    <?php endforeach; ?>
                                    <?php if (empty($r['form'])): ?>—<?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <?php if ($recentFormations !== []): ?>
            <section class="gm-card" aria-labelledby="oa-recent-h">
                <h2 id="oa-recent-h"><i class="bi bi-clock-history" aria-hidden="true"></i> <?= Yii::t('app', 'Recent formations') ?>
                    <span class="meta"><?= Yii::t('app', 'Latest completed matches available to this analyst.') ?></span></h2>
                <ul class="an-recent">
                    <?php foreach ($recentFormations as $previous): ?>
                        <li>
                            <span class="d"><?= Html::encode(Yii::$app->formatter->asDate((int) ($previous['match_date'] ?? 0), 'short')) ?></span>
                            <span class="v"><?= (string) ($previous['venue'] ?? '') === 'home' ? Yii::t('app', 'Home') : Yii::t('app', 'Away') ?></span>
                            <strong><?= Html::encode((string) ($previous['module'] ?? '—')) ?></strong>
                            <span class="o"><?= Html::encode((string) ($previous['opponent'] ?? '')) ?></span>
                            <b><?= (int) ($previous['goals_for'] ?? 0) ?>–<?= (int) ($previous['goals_against'] ?? 0) ?></b>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($buildSummary !== '' || $strengths !== [] || $weaknesses !== []): ?>
            <section class="gm-card an-sw" aria-labelledby="oa-sw-h">
                <h2 id="oa-sw-h" class="visually-hidden"><?= Yii::t('app', 'Strong points and weak spots') ?></h2>
                <?php if ($buildSummary !== ''): ?>
                    <p class="an-lead"><?= Html::encode($buildSummary) ?></p>
                <?php endif; ?>
                <div>
                    <h3><i class="bi bi-arrow-up-circle up" aria-hidden="true"></i> <?= Yii::t('app', 'Strong points') ?></h3>
                    <?php if ($strengths !== []): ?>
                        <ul><?php foreach ($strengths as $item): ?><li><?= Html::encode($item) ?></li><?php endforeach; ?></ul>
                    <?php else: ?>
                        <p class="an-hint">—</p>
                    <?php endif; ?>
                </div>
                <div>
                    <h3><i class="bi bi-arrow-down-circle down" aria-hidden="true"></i> <?= Yii::t('app', 'Weak spots') ?></h3>
                    <?php if ($weaknesses !== []): ?>
                        <ul><?php foreach ($weaknesses as $item): ?><li><?= Html::encode($item) ?></li><?php endforeach; ?></ul>
                    <?php else: ?>
                        <p class="an-hint">—</p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($expertBlocks !== []): ?>
            <section class="gm-card an-expert" aria-labelledby="oa-expert-h">
                <h2 id="oa-expert-h"><i class="bi bi-chat-square-text" aria-hidden="true"></i> <?= Yii::t('app', 'Expert comment') ?></h2>
                <div class="an-expert-grid">
                    <?php foreach ($expertBlocks as $block): ?>
                        <div>
                            <h3><?php if ($block['icon']): ?><i class="bi <?= $block['icon'] ?> me-1" aria-hidden="true"></i><?php endif; ?><?= Html::encode($block['label']) ?></h3>
                            <ul><?php foreach ($block['items'] as $item): ?><li><?= Html::encode($item) ?></li><?php endforeach; ?></ul>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    </div>

    <div class="an-back">
        <?= Html::a('<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Back to match')), ['view', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold']) ?>
    </div>
</div>
