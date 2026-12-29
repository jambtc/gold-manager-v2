<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var string $scope */
/** @var app\models\CupTournament|null $cup */
/** @var app\models\CupTournament[] $available */
/** @var int|null $myTeamId */
/** @var bool $qualified */
/** @var int $currentSeason */
/** @var int|null $upcomingSeason current season whose cup is not drawn yet */
/** @var int|null $upcomingOpensAt expected first round of that cup (unix time) */
/** @var string $mode */
/** @var int $selectedRound */

use app\assets\CupAsset;
use app\components\CupCompetitionService;
use app\components\FixtureViewHelper;
use app\components\FormatHelper;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Url;

CupAsset::register($this);

$isNational = $scope === CupTournament::SCOPE_NATIONAL;
$this->title = $isNational ? Yii::t('app', 'National Cup') : Yii::t('app', 'Champions Cup');
$this->params['breadcrumbs'][] = $this->title;
$cupRoute = $isNational ? '/cup/national' : '/cup/champions';

// Issue #81: the current season's cup is not drawn yet.
$upcomingText = null;
if ($upcomingSeason !== null) {
    $upcomingText = $upcomingOpensAt !== null
        ? Yii::t('app', 'The Season {season} cup starts on {date}.', [
            'season' => $upcomingSeason,
            'date' => Yii::$app->formatter->asDate($upcomingOpensAt, 'long'),
        ])
        : Yii::t('app', 'The Season {season} cup has not been drawn yet.', ['season' => $upcomingSeason]);
}
$isPastEdition = $cup !== null && (int) $cup->season < $currentSeason;

$roundLabel = static function (int $round, int $totalRounds): string {
    $remaining = $totalRounds - $round;
    if ($remaining === 0) {
        return Yii::t('app', 'Final');
    }
    if ($remaining === 1) {
        return Yii::t('app', 'Semi-finals');
    }
    if ($remaining === 2) {
        return Yii::t('app', 'Quarter-finals');
    }
    return Yii::t('app', 'Round of {teams}', ['teams' => 2 ** ($remaining + 1)]);
};

$renderTeam = static function (?Team $team, ?int $score, ?int $penalties, bool $winner): string {
    if ($team === null) {
        return '<div class="cup-team"><span></span><span class="cup-team-name">' . Html::encode(Yii::t('app', 'To be decided')) . '</span><span></span></div>';
    }
    $left = Team::sanitizeHexColor($team->color_left, Team::DEFAULT_COLOR_LEFT);
    $right = Team::sanitizeHexColor($team->color_right, Team::DEFAULT_COLOR_RIGHT);
    $letter = mb_substr((string) $team->name, 0, 1);
    $value = $score === null ? '' : (string) $score;
    if ($penalties !== null) {
        $value .= '<span class="cup-team-penalties">(' . $penalties . ')</span>';
    }

    return '<div class="cup-team' . ($winner ? ' is-winner' : '') . '">'
        . FixtureViewHelper::renderShieldSvg($left, $right, $letter, 19, 21, 'cupTeam')
        . '<span class="cup-team-name">' . Html::encode($team->name) . '</span>'
        . '<span class="cup-team-score">' . $value . '</span>'
        . '</div>';
};

$renderTie = static function (?CupTie $tie) use ($myTeamId, $renderTeam): string {
    if ($tie === null) {
        return '<div class="cup-match is-placeholder">'
            . $renderTeam(null, null, null, false)
            . $renderTeam(null, null, null, false)
            . '</div>';
    }

    $fixture = $tie->fixture;
    $finished = $fixture !== null && (int) $fixture->status === Fixture::STATUS_FINISHED;
    $homeWinner = (int) $tie->winner_team_id > 0 && (int) $tie->winner_team_id === (int) $tie->home_team_id;
    $awayWinner = (int) $tie->winner_team_id > 0 && (int) $tie->winner_team_id === (int) $tie->away_team_id;
    $isMine = $myTeamId !== null && in_array($myTeamId, [(int) $tie->home_team_id, (int) $tie->away_team_id], true);
    $classes = 'cup-match' . ($isMine ? ' is-mine' : '') . ($tie->status === CupTie::STATUS_BYE ? ' is-bye' : '');
    $url = $fixture !== null ? Url::to(FixtureViewHelper::primaryMatchRoute($fixture)) : null;
    $content = $renderTeam(
        $tie->homeTeam,
        $finished ? (int) $fixture->home_score : null,
        $finished && $fixture->home_penalties !== null ? (int) $fixture->home_penalties : null,
        $homeWinner
    );
    $content .= $renderTeam(
        $tie->awayTeam,
        $finished ? (int) $fixture->away_score : null,
        $finished && $fixture->away_penalties !== null ? (int) $fixture->away_penalties : null,
        $awayWinner
    );

    if ($tie->status === CupTie::STATUS_BYE) {
        $meta = Yii::t('app', 'Bye');
    } elseif ($fixture !== null) {
        $meta = $finished
            ? Yii::t('app', 'Finished')
            : Yii::$app->formatter->asDatetime((int) $fixture->match_date, 'php:d/m H:i');
    } else {
        $meta = Yii::t('app', 'To be scheduled');
    }
    $content .= '<div class="cup-match-meta">' . Html::encode($meta) . '</div>';

    return $url === null
        ? '<div class="' . $classes . '">' . $content . '</div>'
        : '<a class="' . $classes . '" href="' . Html::encode($url) . '">' . $content . '</a>';
};
?>

<div class="cup-page">
    <header class="cup-heading">
        <div>
            <div class="cup-kicker text-uppercase text-muted-gm"><?= Yii::t('app', 'Knockout competition') ?></div>
            <h1 class="fw-black mb-1"><?= Html::encode($this->title) ?></h1>
            <div class="text-muted-gm">
                <?= $isNational
                    ? Yii::t('app', 'One national cup for Serie A, B and C. Single-match knockout rounds.')
                    : Yii::t('app', 'International cup for the best Serie A clubs. Single-match knockout rounds.') ?>
            </div>
        </div>
        <div class="cup-heading-actions">
            <?= Html::a('<i class="bi bi-stars"></i>', ['/hall-of-fame/index', 'kind' => $scope], ['class' => 'btn btn-outline-gold btn-sm', 'title' => Yii::t('app', 'Hall of Fame')]) ?>
            <div class="btn-group btn-group-sm" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Competition view')) ?>">
                <?= Html::a(
                    '<i class="bi bi-calendar3 me-1"></i>' . Yii::t('app', 'Calendar'),
                    [$cupRoute, 'season' => $cup?->season, 'mode' => 'calendar', 'round' => $selectedRound],
                    ['class' => 'btn ' . ($mode === 'calendar' ? 'btn-gold' : 'btn-outline-secondary'), 'encode' => false]
                ) ?>
                <?= Html::a(
                    '<i class="bi bi-diagram-3 me-1"></i>' . Yii::t('app', 'Bracket'),
                    [$cupRoute, 'season' => $cup?->season, 'mode' => 'bracket'],
                    ['class' => 'btn ' . ($mode === 'bracket' ? 'btn-gold' : 'btn-outline-secondary'), 'encode' => false]
                ) ?>
            </div>
            <?php if (count($available) > 1 || ($upcomingSeason !== null && $available !== [])): ?>
                <form method="get" class="d-flex align-items-center gap-2">
                    <?= Html::hiddenInput('mode', $mode) ?>
                    <label for="cup-season" class="text-muted-gm small"><?= Yii::t('app', 'Season') ?></label>
                    <select id="cup-season" name="season" class="form-select form-select-sm" data-cup-season-select>
                        <?php if ($upcomingSeason !== null): ?>
                            <option value="<?= $upcomingSeason ?>" disabled>
                                <?= Html::encode(Yii::t('app', 'Season {season} (upcoming)', ['season' => $upcomingSeason])) ?>
                            </option>
                        <?php endif; ?>
                        <?php foreach ($available as $option): ?>
                            <option value="<?= (int) $option->season ?>" <?= $cup !== null && (int) $cup->season === (int) $option->season ? 'selected' : '' ?>>
                                <?= Html::encode(Yii::t('app', 'Season {season}', ['season' => (int) $option->season])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
        </div>
    </header>

    <?php if ($cup === null): ?>
        <div class="gm-card text-center py-5">
            <i class="bi bi-hourglass-split fs-1 text-gold d-block mb-3"></i>
            <h2 class="h5 text-white"><?= Yii::t('app', 'Competition not started') ?></h2>
            <p class="text-muted-gm mb-0">
                <?php if ($upcomingText !== null): ?>
                    <?= Html::encode($upcomingText) ?>
                <?php else: ?>
                    <?= $isNational
                        ? Yii::t('app', 'The national cup draw has not been generated yet.')
                        : Yii::t('app', 'Champions Cup qualification is frozen when every Serie A league has finished.') ?>
                <?php endif; ?>
            </p>
        </div>
    <?php else: ?>
        <?php if ($upcomingText !== null): ?>
            <div class="cup-upcoming" role="status">
                <i class="bi bi-calendar-event" aria-hidden="true"></i>
                <div>
                    <strong><?= Html::encode($upcomingText) ?></strong>
                    <span><?= Html::encode($cup->status === CupTournament::STATUS_COMPLETED
                        ? Yii::t('app', 'Below: the Season {season} edition, completed.', ['season' => (int) $cup->season])
                        : Yii::t('app', 'Below: the Season {season} edition.', ['season' => (int) $cup->season])) ?></span>
                </div>
            </div>
        <?php endif; ?>
        <?php
        $participantCount = count($cup->participants);
        $winnerPrize = CupCompetitionService::prizeFor($scope, true);
        $rounds = [];
        foreach ($cup->ties as $tie) {
            $rounds[(int) $tie->round_no][] = $tie;
        }
        $height = max(560, (int) ceil(CupCompetitionService::bracketSize($participantCount) / 2) * 86);
        ?>
        <section class="cup-summary" aria-label="<?= Html::encode(Yii::t('app', 'Competition status')) ?>">
            <div class="cup-summary-item"><div class="cup-summary-label"><?= Yii::t('app', 'Status') ?></div><div class="cup-summary-value"><?= $cup->status === CupTournament::STATUS_COMPLETED ? Yii::t('app', 'Completed') : Yii::t('app', 'In progress') ?></div></div>
            <div class="cup-summary-item"><div class="cup-summary-label"><?= Yii::t('app', 'Teams') ?></div><div class="cup-summary-value"><?= $participantCount ?></div></div>
            <div class="cup-summary-item"><div class="cup-summary-label"><?= Yii::t('app', 'Current round') ?></div><div class="cup-summary-value"><?= Html::encode($roundLabel((int) $cup->current_round, (int) $cup->total_rounds)) ?></div></div>
            <div class="cup-summary-item"><div class="cup-summary-label"><?= Yii::t('app', 'Winner prize') ?></div><div class="cup-summary-value"><?= FormatHelper::eur($winnerPrize) ?></div></div>
        </section>

        <div class="cup-status-bar">
            <div class="<?= $qualified ? 'text-success' : 'text-muted-gm' ?>">
                <i class="bi <?= $qualified ? 'bi-check-circle' : 'bi-info-circle' ?> me-1"></i>
                <?php if ($isPastEdition): ?>
                    <?= $qualified
                        ? Yii::t('app', 'Your team took part in the Season {season} edition.', ['season' => (int) $cup->season])
                        : Yii::t('app', 'Your team was not in the Season {season} edition.', ['season' => (int) $cup->season]) ?>
                <?php else: ?>
                    <?= $qualified ? Yii::t('app', 'Your team is qualified.') : Yii::t('app', 'Your team is not in this edition.') ?>
                <?php endif; ?>
            </div>
            <?php if ($cup->winnerTeam): ?>
                <div class="text-gold fw-bold"><i class="bi bi-trophy me-1"></i><?= Html::encode(Yii::t('app', 'Winner: {team}', ['team' => $cup->winnerTeam->name])) ?></div>
            <?php endif; ?>
        </div>

        <?php if ($mode === 'calendar'): ?>
            <?= $this->render('_calendar', [
                'cup' => $cup,
                'cupRoute' => $cupRoute,
                'rounds' => $rounds,
                'roundLabel' => $roundLabel,
                'selectedRound' => $selectedRound,
                'myTeamId' => $myTeamId,
            ]) ?>
        <?php else: ?>
        <div class="cup-bracket-scroll" aria-label="<?= Html::encode(Yii::t('app', 'Knockout bracket')) ?>">
            <div class="cup-bracket" style="--cup-height:<?= $height ?>px">
                <div class="cup-wing cup-wing-left">
                    <?php for ($round = 1; $round < (int) $cup->total_rounds; $round++):
                        $expected = (int) (CupCompetitionService::bracketSize($participantCount) / (2 ** $round));
                        $ties = $rounds[$round] ?? [];
                        $sideCount = (int) ceil($expected / 2);
                    ?>
                        <section class="cup-round">
                            <div class="cup-round-title"><?= Html::encode($roundLabel($round, (int) $cup->total_rounds)) ?></div>
                            <?php if ($sideCount > 1): ?>
                                <?php for ($i = 0; $i < $sideCount; $i += 2): ?>
                                    <div class="cup-pair">
                                        <?= $renderTie($ties[$i] ?? null) ?>
                                        <?= $renderTie($ties[$i + 1] ?? null) ?>
                                    </div>
                                <?php endfor; ?>
                            <?php else: ?>
                                <?= $renderTie($ties[0] ?? null) ?>
                            <?php endif; ?>
                        </section>
                    <?php endfor; ?>
                </div>

                <section class="cup-final">
                    <div class="cup-round-title"><?= Yii::t('app', 'Final') ?></div>
                    <i class="bi bi-trophy-fill cup-trophy"></i>
                    <?= $renderTie(($rounds[(int) $cup->total_rounds] ?? [])[0] ?? null) ?>
                </section>

                <div class="cup-wing cup-wing-right">
                    <?php for ($round = 1; $round < (int) $cup->total_rounds; $round++):
                        $expected = (int) (CupCompetitionService::bracketSize($participantCount) / (2 ** $round));
                        $ties = $rounds[$round] ?? [];
                        $start = (int) ceil($expected / 2);
                        $sideCount = (int) floor($expected / 2);
                    ?>
                        <section class="cup-round">
                            <div class="cup-round-title"><?= Html::encode($roundLabel($round, (int) $cup->total_rounds)) ?></div>
                            <?php if ($sideCount > 1): ?>
                                <?php for ($i = 0; $i < $sideCount; $i += 2): ?>
                                    <div class="cup-pair">
                                        <?= $renderTie($ties[$start + $i] ?? null) ?>
                                        <?= $renderTie($ties[$start + $i + 1] ?? null) ?>
                                    </div>
                                <?php endfor; ?>
                            <?php else: ?>
                                <?= $renderTie($ties[$start] ?? null) ?>
                            <?php endif; ?>
                        </section>
                    <?php endfor; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
