<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var app\models\MatchState|null $state */
/** @var app\models\MatchEvent[] $events */
/** @var app\models\ClubRivalry|null $rivalry */

use app\models\Fixture;
use app\components\FixtureViewHelper;
use app\components\FormatHelper;
use yii\helpers\Html;

\app\assets\FixtureViewAsset::register($this);

$this->title = $fixture->homeTeam->name . ' vs ' . $fixture->awayTeam->name;
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Calendar'), 'url' => ['index']];
$this->params['breadcrumbs'][] = Yii::t('app', 'Report');

// Compute event-based stats
$goals = ['home' => 0, 'away' => 0];
$saves = ['home' => 0, 'away' => 0];
$nearMisses = 0;
$significantTypes = [
    'goal', 'gk_save', 'near_miss', 'substitution', 'half_time', 'full_time',
    'extra_time_interval', 'extra_time_start', 'extra_time_half_time', 'extra_time_second_half_start', 'penalty_shootout_wait',
    'penalty_shootout_start', 'penalty_shootout_taker', 'penalty_shootout_goal', 'penalty_shootout_saved', 'penalty_shootout_miss', 'penalty_shootout',
    'kickoff', 'second_half_start', 'yellow_card', 'red_card', 'injury',
    'corner', 'freekick', 'penalty_awarded', 'penalty_miss', 'setpiece_setup',
    'offside', // SIP-0306 Phase 4
];

foreach ($events as $ev) {
    if ($ev->type === 'goal') {
        $goals[$ev->team_side === 'home' ? 'home' : 'away']++;
    }
    if ($ev->type === 'gk_save') {
        // team_side identifies the attacking side; the opposite goalkeeper made the save.
        $saves[$ev->team_side === 'home' ? 'away' : 'home']++;
    }
    if ($ev->type === 'near_miss') {
        $nearMisses++;
    }
}

$isFinished  = $fixture->status === Fixture::STATUS_FINISHED;
$isPlaying   = $fixture->status === Fixture::STATUS_PLAYING;
$isScheduled = $fixture->status === Fixture::STATUS_SCHEDULED;

// Match revenue (gate receipts) for the home team, based on the spectators recorded for this fixture.
$matchSpectators = null;
$matchRevenue = null;
if ($isFinished) {
    foreach ($events as $ev) {
        if ($ev->type === 'pre_match' && $ev->detail) {
            $preMatchDetail = json_decode($ev->detail, true) ?: [];
            $matchSpectators = isset($preMatchDetail['spectators']) ? (int) $preMatchDetail['spectators'] : null;
            break;
        }
    }
    $homeStadium = $fixture->homeTeam->stadium;
    if ($matchSpectators !== null && $homeStadium) {
        $ticketPrice = $fixture->competition?->type === 'friendly'
            ? $homeStadium->friendly_ticket_price
            : $homeStadium->ticket_price;
        $matchRevenue = (int) ($matchSpectators * $ticketPrice);
    }
}

$statusLabel = match ($fixture->status) {
    Fixture::STATUS_FINISHED  => Yii::t('app', 'Concluded'),
    Fixture::STATUS_PLAYING   => Yii::t('app', 'In progress'),
    Fixture::STATUS_SCHEDULED => Yii::t('app', 'Scheduled'),
    default => '—',
};
$statusColor = match ($fixture->status) {
    Fixture::STATUS_FINISHED  => '#6b7280',
    Fixture::STATUS_PLAYING   => '#ef4444',
    Fixture::STATUS_SCHEDULED => '#f59e0b',
    default => '#6b7280',
};

$eventIcons = [
    'goal'               => '⚽',
    'gk_save'            => '🧤',
    'near_miss'          => '💨',
    'substitution'       => '🔄',
    'half_time'          => '🔔',
    'full_time'          => '🏁',
    'kickoff'            => '🎯',
    'second_half_start'  => '▶️',
    'extra_time_start'   => '⏱️',
    'extra_time_interval' => '⏳',
    'extra_time_half_time' => '🔔',
    'extra_time_second_half_start' => '▶️',
    'penalty_shootout_wait' => '⏳',
    'penalty_shootout_start' => '🥅',
    'penalty_shootout_taker' => '👤',
    'penalty_shootout_goal' => '✅',
    'penalty_shootout_saved' => '🧤',
    'penalty_shootout_miss' => '❌',
    'penalty_shootout'   => '🥅',
    'tactic_change'      => '📋',
    'yellow_card'        => '🟨',
    'red_card'           => '🟥',
    'injury'             => '🩹',
    'corner'             => '🚩',
    'freekick'           => '🎯',
    'penalty_awarded'    => '⚠️',
    'penalty_miss'       => '❌',
    'setpiece_setup'     => '🧍',
];

// Filter to significant events for display
$displayEvents = array_filter($events, fn($e) => in_array($e->type, $significantTypes, true) || str_starts_with((string) $e->type, 'talent_'));
$homeColorLeft = \app\models\Team::sanitizeHexColor($fixture->homeTeam->color_left ?? null, \app\models\Team::DEFAULT_COLOR_LEFT);
$homeColorRight = \app\models\Team::sanitizeHexColor($fixture->homeTeam->color_right ?? null, \app\models\Team::DEFAULT_COLOR_RIGHT);
$awayColorLeft = \app\models\Team::sanitizeHexColor($fixture->awayTeam->color_left ?? null, \app\models\Team::DEFAULT_COLOR_LEFT);
$awayColorRight = \app\models\Team::sanitizeHexColor($fixture->awayTeam->color_right ?? null, \app\models\Team::DEFAULT_COLOR_RIGHT);
$homeLetter = mb_substr((string)$fixture->homeTeam->name, 0, 1);
$awayLetter = mb_substr((string)$fixture->awayTeam->name, 0, 1);
$myTeamForSide = Yii::$app->user->isGuest
    ? null
    : \app\models\Team::findOne(['user_id' => Yii::$app->user->id]);
$userSide = $myTeamForSide
    ? ((int) $myTeamForSide->id === (int) $fixture->home_team_id
        ? 'home'
        : ((int) $myTeamForSide->id === (int) $fixture->away_team_id ? 'away' : null))
    : null;
$opponentAnalysisUrl = $isScheduled && $userSide !== null
    ? ['opponent-analysis', 'id' => $fixture->id]
    : null;
$homeStrength = \app\components\FormationStrengthHelper::forFixtureSide($fixture, $state, 'home');
$awayStrength = \app\components\FormationStrengthHelper::forFixtureSide($fixture, $state, 'away');
// SIP-0215 phase 6: this is the live StrengthProfile the match engine scores with,
// not a separate UI estimate — say so on hover.
$strengthBadge = static fn(int $value, string $title): string => Html::tag('span', (string) $value, [
    'class' => 'scoreboard-strength-badge',
    'title' => $title,
]);
$homeStrengthTitle = \app\components\FormationStrengthHelper::strengthTitle($homeStrength);
$awayStrengthTitle = \app\components\FormationStrengthHelper::strengthTitle($awayStrength);
?>

<div class="fixture-view fixture-live">

    <!-- Score header -->
    <div class="gm-card scoreboard text-center mb-4" style="background:linear-gradient(135deg,rgba(15,23,42,.9),rgba(30,41,59,.7))">
        <div class="text-muted-gm small text-uppercase mb-3" style="letter-spacing:.08em">
            <?= Html::encode($fixture->competition->name) ?> · <?= date('d M Y', $fixture->match_date) ?>
        </div>

        <div class="scoreboard-mobile-crests">
            <div class="scoreboard-side-crest">
                <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 58, 64, 'viewShield') ?>
                <?= $strengthBadge((int) $homeStrength['overall'], $homeStrengthTitle) ?>
            </div>
            <div class="scoreboard-side-crest">
                <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 58, 64, 'viewShield') ?>
                <?= $strengthBadge((int) $awayStrength['overall'], $awayStrengthTitle) ?>
            </div>
        </div>
        <div class="row align-items-center mb-4 g-2">
            <div class="col-md-2 d-none d-md-flex justify-content-start">
                <div class="scoreboard-side-crest">
                    <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 96, 108, 'viewShield') ?>
                    <?= $strengthBadge((int) $homeStrength['overall'], $homeStrengthTitle) ?>
                </div>
            </div>
            <div class="col-12 col-md-8">
                <div class="row align-items-center">
                    <div class="col-5 text-end">
                        <div class="team-name-live text-white mb-1"><?= Html::encode($fixture->homeTeam->name) ?></div>
                        <div class="mt-1" style="margin-left:auto">
                            <?= FixtureViewHelper::renderStrengthBar('GK', (int)($homeStrength['dept']['GK'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('DEF', (int)($homeStrength['dept']['DF'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('MID', (int)($homeStrength['dept']['MF'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('ATT', (int)($homeStrength['dept']['FW'] ?? 0)) ?>
                        </div>
                    </div>
                    <div class="col-2 text-center">
                        <?php if ($isFinished || $isPlaying): ?>
                            <div class="fw-black" style="font-size:3rem;color:var(--gold);line-height:1">
                                <?= $fixture->home_score ?>–<?= $fixture->away_score ?>
                            </div>
                            <?php if ($fixture->home_penalties !== null && $fixture->away_penalties !== null): ?>
                                <div class="text-muted-gm" style="font-size:.7rem"><?= Html::encode(Yii::t('app', 'Penalties {home}-{away}', ['home' => (int) $fixture->home_penalties, 'away' => (int) $fixture->away_penalties])) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="fw-bold text-muted-gm" style="font-size:1.5rem">vs</div>
                            <div class="text-muted-gm small"><?= date('H:i', $fixture->match_date) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="col-5 text-start">
                        <div class="team-name-live text-white mb-1"><?= Html::encode($fixture->awayTeam->name) ?></div>
                        <div class="mt-1">
                            <?= FixtureViewHelper::renderStrengthBar('GK', (int)($awayStrength['dept']['GK'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('DEF', (int)($awayStrength['dept']['DF'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('MID', (int)($awayStrength['dept']['MF'] ?? 0)) ?>
                            <?= FixtureViewHelper::renderStrengthBar('ATT', (int)($awayStrength['dept']['FW'] ?? 0)) ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 d-none d-md-flex justify-content-end">
                <div class="scoreboard-side-crest">
                    <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 96, 108, 'viewShield') ?>
                    <?= $strengthBadge((int) $awayStrength['overall'], $awayStrengthTitle) ?>
                </div>
            </div>
        </div>

        <span class="badge-gm px-3 py-1" style="background:<?= $statusColor ?>22;color:<?= $statusColor ?>;border:1px solid <?= $statusColor ?>44;font-size:.72rem;letter-spacing:.06em;text-transform:uppercase">
            <?php if ($isPlaying): ?><span class="pulse me-1" style="display:inline-block;width:6px;height:6px;border-radius:50%;background:<?= $statusColor ?>"></span><?php endif; ?>
            <?= $statusLabel ?>
            <?php if ($isPlaying && $state): ?> — <?= $state->current_minute ?>'<?php endif; ?>
        </span>

        <div>
            <?= $this->render('_rivalry_summary', [
                'fixture' => $fixture,
                'rivalry' => $rivalry ?? null,
            ]) ?>
        </div>
    </div>

    <?php if ($isScheduled && $opponentAnalysisUrl): ?>
        <div class="fixture-today-zone mb-4">
            <div class="fixture-today-zone-text">
                <i class="bi bi-clipboard-data"></i>
                <div>
                    <strong><?= Yii::t('app', 'Pre-match analysis available') ?></strong>
                    <small><?= Yii::t('app', 'Opponent weaknesses, likely formation, lineup suggestions') ?></small>
                </div>
            </div>
            <?= Html::a('<i class="bi bi-clipboard-data"></i> ' . Yii::t('app', 'Open analysis'), $opponentAnalysisUrl, ['class' => 'btn btn-gold', 'encode' => false]) ?>
        </div>
    <?php elseif ($isPlaying): ?>
        <div class="fixture-today-zone fixture-today-zone-live mb-4">
            <div class="fixture-today-zone-text">
                <i class="bi bi-broadcast"></i>
                <div>
                    <strong><?= Yii::t('app', 'Match in progress') ?><?php if ($state): ?> &mdash; <?= $state->current_minute ?>'<?php endif; ?></strong>
                    <small><?= Yii::t('app', 'Follow live events and change tactics in real time') ?></small>
                </div>
            </div>
            <?= Html::a('<i class="bi bi-broadcast"></i> ' . Yii::t('app', 'Go to Live'), ['live', 'id' => $fixture->id], ['class' => 'btn btn-danger', 'encode' => false]) ?>
        </div>
    <?php elseif ($isFinished):
        // SIP-0319: youth matches keep only goals, cards, substitutions and saves: no replay, no analysis.
        $isYouthFixture = $fixture->competition->type === \app\models\Competition::TYPE_YOUTH;
        ?>
        <div class="fixture-today-zone fixture-today-zone-finished mb-4">
            <div class="fixture-today-zone-text">
                <i class="bi bi-<?= $isYouthFixture ? 'flag' : 'play-circle' ?>"></i>
                <div>
                    <strong><?= Yii::t('app', 'Match concluded') ?></strong>
                    <small><?= $isYouthFixture
                        ? Yii::t('app', 'Goals, cards and player ratings are below.')
                        : Yii::t('app', 'Review the action or open the post-match analysis') ?></small>
                </div>
            </div>
            <div class="fixture-actions-row">
                <?php if (!$isYouthFixture): ?>
                    <?= Html::a('<i class="bi bi-play-circle"></i> ' . Yii::t('app', 'Watch Replay'), ['replay', 'id' => $fixture->id], ['class' => 'btn btn-gold', 'encode' => false]) ?>
                    <?= Html::a('<i class="bi bi-clipboard-data"></i> ' . Yii::t('app', 'Post-match analysis'), ['post-match-analysis', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold', 'encode' => false]) ?>
                <?php endif; ?>
                <?= $this->render('_share-button', ['fixture' => $fixture]) ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($isFinished):
        $playerStats = Yii::$app->db->createCommand(
            'SELECT ps.player_id, ps.team_id, ps.goals, ps.assists, ps.minutes_played,
                    ps.yellow_cards, ps.red_cards, ps.saves, ps.rating,
                    p.name AS player_name, p.position
             FROM {{%player_stat}} ps
             JOIN {{%player}} p ON p.id = ps.player_id
             WHERE ps.fixture_id = :fid AND ps.minutes_played > 0
             ORDER BY ps.team_id ASC, ps.rating DESC',
            [':fid' => $fixture->id]
        )->queryAll();

        $statsHome = array_filter($playerStats, fn($r) => (int)$r['team_id'] === $fixture->home_team_id);
        $statsAway = array_filter($playerStats, fn($r) => (int)$r['team_id'] === $fixture->away_team_id);

        $motmAll  = !empty($playerStats) ? array_reduce($playerStats, fn($carry, $r) => (!$carry || (float)$r['rating'] > (float)$carry['rating']) ? $r : $carry) : null;

        if (!empty($playerStats)): ?>
            <div class="gm-card mb-4">
                <h3 class="h5 mb-3 text-white">
                    <i class="bi bi-person-lines-fill text-gold me-2"></i><?= Yii::t('app', 'Player Ratings') ?>
                    <?php if ($motmAll): ?>
                        <span class="ms-2 badge" style="background:rgba(245,158,11,.15);color:var(--gold);font-size:.68rem;border:1px solid rgba(245,158,11,.3)">
                            ⭐ <?= Html::encode($motmAll['player_name']) ?> <?= FormatHelper::dec((float) $motmAll['rating']) ?>
                        </span>
                    <?php endif; ?>
                </h3>
                <div class="row g-3">
                    <?php foreach (['home' => $statsHome, 'away' => $statsAway] as $side => $sideStats): ?>
                        <div class="col-md-6">
                            <div class="text-muted-gm small mb-2 text-uppercase fw-semibold" style="font-size:.7rem;letter-spacing:.06em">
                                <?= $side === 'home' ? Html::encode($fixture->homeTeam->name) : Html::encode($fixture->awayTeam->name) ?>
                            </div>
                            <div style="display:flex;flex-direction:column;gap:.25rem">
                                <?php foreach ($sideStats as $r): ?>
                                    <?php
                                    $rat = (float)$r['rating'];
                                    $ratColor = $rat >= 8.0 ? 'var(--gold)' : ($rat >= 7.0 ? '#34d399' : ($rat < 5.0 ? '#f87171' : '#94a3b8'));
                                    $pEvents = [];
                                    if ((int)$r['goals'])       $pEvents[] = '⚽×' . $r['goals'];
                                    if ((int)$r['assists'])     $pEvents[] = '🅰×' . $r['assists'];
                                    if ((int)$r['saves'])       $pEvents[] = '🧤×' . $r['saves'];
                                    if ((int)$r['yellow_cards']) $pEvents[] = '🟨';
                                    if ((int)$r['red_cards'])    $pEvents[] = '🟥';
                                    ?>
                                    <div style="display:flex;align-items:center;gap:.4rem;padding:.2rem .35rem;border-radius:.3rem;background:rgba(255,255,255,.03)">
                                        <span style="color:<?= $ratColor ?>;font-weight:700;font-size:.85rem;min-width:2.2rem;text-align:right"><?= FormatHelper::dec($rat) ?></span>
                                        <span style="flex:1;font-size:.78rem;color:#e2e8f0"><?= Html::encode($r['player_name']) ?></span>
                                        <span style="font-size:.7rem;color:#64748b"><?= Html::encode($r['position']) ?></span>
                                        <?php if ($events): ?>
                                            <span style="font-size:.72rem"><?= implode(' ', $pEvents) ?></span>
                                        <?php endif; ?>
                                        <span style="font-size:.7rem;color:#64748b"><?= $r['minutes_played'] ?>'</span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
    <?php endif;
    endif; ?>

    <div class="row g-4">

        <?php
            $eventsSheet = \app\components\ScorerSheetService::buildEventsFromEvents($events);
        ?>

        <!-- Events timeline -->
        <div class="col-lg-8">
            <div class="gm-card h-100">
                <h3 class="h5 mb-4 text-white">
                    <i class="bi bi-list-stars text-gold me-2"></i><?= Yii::t('app', 'Highlights') ?>
                </h3>

                <?php if ($isScheduled || empty($displayEvents)): ?>
                    <div class="text-center py-5 text-muted-gm">
                        <i class="bi bi-calendar-x d-block fs-1 mb-2 opacity-25"></i>
                        <?= $isScheduled ? Yii::t('app', 'Match not yet played.') : Yii::t('app', 'No events to report.') ?>
                    </div>
                <?php else: ?>
                    <?php foreach ($displayEvents as $event): ?>
                        <div class="event-item">
                            <div class="event-time"><?= \app\components\MatchClock::format((int) $event->minute, (int) $event->added_minute) ?>'</div>
                            <div class="report-event-icon">
                                <?php $eventDetail = $event->detail ? (json_decode((string) $event->detail, true) ?: []) : []; ?>
                                <?= \app\components\UiIconHelper::renderMatchEventIcon((string) $event->type, isset($eventDetail['talent']) ? (string) $eventDetail['talent'] : null, 18) ?: ($eventIcons[$event->type] ?? '·') ?>
                            </div>
                            <div style="flex:1">
                                <div class="text-white fw-semibold small" style="text-transform:uppercase;letter-spacing:.04em">
                                    <?= Html::encode(FixtureViewHelper::eventLabel((string) $event->type)) ?>
                                    <?php $creditedSide = FixtureViewHelper::creditedSide((string) $event->type, $event->team_side); ?>
                                    <?php if ($creditedSide !== null): ?>
                                    <span class="text-muted-gm fw-normal" style="font-size:.7rem;text-transform:none">
                                        (<?= Html::encode($creditedSide === 'home' ? $fixture->homeTeam->name : $fixture->awayTeam->name) ?>)
                                    </span>
                                    <?php endif; ?>
                                </div>
                                <?php $detailText = FixtureViewHelper::renderEventHighlightDetail(
                                    $event,
                                    (string) ($event->player->name ?? '')
                                ); ?>
                                <?php if ($detailText): ?>
                                    <div class="text-muted-gm" style="font-size:.78rem"><?= $detailText ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Stats panel -->
        <div class="col-lg-4 d-flex flex-column gap-4">
            <!-- events -->
            <?= $this->render('_match_events_card', [
                'eventsSheet' => $eventsSheet,
                'userSide' => $userSide,
            ]) ?>

            <!-- Match stats -->
            <div class="gm-card">
                <h3 class="h5 mb-3 text-white">
                    <i class="bi bi-pie-chart text-gold me-2"></i><?= Yii::t('app', 'Statistics') ?>
                </h3>
                <?php if ($isScheduled): ?>
                    <ul class="attribute-list">
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Status') ?></span>
                            <span class="text-white"><?= Yii::t('app', 'Awaiting kick-off') ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Time') ?></span>
                            <span class="text-white"><?= date('d/m/Y H:i', $fixture->match_date) ?></span>
                        </li>
                        <?php if (($weatherIcon = \app\components\MatchWeather::icon($fixture->weather)) !== null): ?>
                            <li>
                                <span class="text-muted-gm"><?= Yii::t('app', 'Weather') ?></span>
                                <span class="text-white gm-weather-inline">
                                    <i class="bi <?= Html::encode($weatherIcon) ?>" aria-hidden="true"></i><?= Html::encode((string) \app\components\MatchWeather::label($fixture->weather)) ?>
                                </span>
                            </li>
                        <?php endif; ?>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Stadium') ?></span>
                            <span class="text-white"><?= Html::encode((string)($fixture->homeTeam->stadium->name ?? '—')) ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Stadium capacity') ?></span>
                            <span class="text-white">
                                <?= $fixture->homeTeam->stadium ? FormatHelper::int($fixture->homeTeam->stadium->capacity) : '—' ?>
                            </span>
                        </li>
                    </ul>
                <?php else: ?>
                    <ul class="attribute-list">
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Home goals') ?></span>
                            <span class="text-white fw-bold"><?= $goals['home'] ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Away goals') ?></span>
                            <span class="text-white fw-bold"><?= $goals['away'] ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Home saves') ?></span>
                            <span class="text-white"><?= $saves['home'] ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Away saves') ?></span>
                            <span class="text-white"><?= $saves['away'] ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Shots off target') ?></span>
                            <span class="text-white"><?= $nearMisses ?></span>
                        </li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Stadium capacity') ?></span>
                            <span class="text-white">
                                <?= $fixture->homeTeam->stadium ? FormatHelper::int($fixture->homeTeam->stadium->capacity) : '—' ?>
                            </span>
                        </li>
                        <?php if ($matchSpectators !== null): ?>
                            <li>
                                <span class="text-muted-gm"><?= Yii::t('app', 'Spectators') ?></span>
                                <span class="text-white"><?= number_format($matchSpectators, 0, ',', '.') ?></span>
                            </li>
                        <?php endif; ?>
                        <?php if ($matchRevenue !== null): ?>
                            <li>
                                <span class="text-muted-gm"><?= Yii::t('app', 'Match revenue') ?></span>
                                <span class="fw-bold" style="color:var(--accent-green)">€<?= number_format($matchRevenue, 0, ',', '.') ?></span>
                            </li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <!-- State info (if available) -->
            <?php if (($isFinished || $isPlaying) && $state): ?>
                <div class="gm-card">
                    <h3 class="h5 mb-3 text-white">
                        <i class="bi bi-info-circle text-gold me-2"></i><?= Yii::t('app', 'Match Status') ?>
                    </h3>
                    <ul class="attribute-list">
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Minute') ?></span> <span class="text-white"><?= $state->current_minute ?>'</span></li>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Phase') ?></span> <span class="text-white"><?= Html::encode($state->phase) ?></span></li>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Home subs') ?></span> <span class="text-white"><?= $state->home_subs_used ?>/5</span></li>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Away subs') ?></span> <span class="text-white"><?= $state->away_subs_used ?>/5</span></li>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
