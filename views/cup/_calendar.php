<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\CupTournament $cup */
/** @var string $cupRoute */
/** @var array<int, app\models\CupTie[]> $rounds */
/** @var Closure(int, int): string $roundLabel */
/** @var int $selectedRound */
/** @var int|null $myTeamId */

use app\components\FixtureViewHelper;
use app\models\CupTie;
use app\models\Fixture;
use app\models\Team;
use yii\helpers\Html;

$ties = $rounds[$selectedRound] ?? [];
$totalRounds = max(1, (int) $cup->total_rounds);
$prevUrl = $selectedRound > 1
    ? [$cupRoute, 'season' => (int) $cup->season, 'mode' => 'calendar', 'round' => $selectedRound - 1]
    : null;
$nextUrl = $selectedRound < $totalRounds
    ? [$cupRoute, 'season' => (int) $cup->season, 'mode' => 'calendar', 'round' => $selectedRound + 1]
    : null;

$renderTeam = static function (?Team $team, bool $isMine): string {
    if ($team === null) {
        return '<span class="text-muted-gm">' . Html::encode(Yii::t('app', 'To be decided')) . '</span>';
    }

    $left = Team::sanitizeHexColor($team->color_left, Team::DEFAULT_COLOR_LEFT);
    $right = Team::sanitizeHexColor($team->color_right, Team::DEFAULT_COLOR_RIGHT);
    $letter = mb_substr((string) $team->name, 0, 1);

    return FixtureViewHelper::renderShieldSvg($left, $right, $letter, 22, 24, 'cupCalendar')
        . '<span class="' . ($isMine ? 'text-gold fw-bold' : 'text-white') . '">'
        . Html::encode($team->name)
        . '</span>';
};
?>

<section class="cup-calendar" aria-label="<?= Html::encode(Yii::t('app', 'Cup calendar')) ?>">
    <div class="cup-round-nav gm-card">
        <?php if ($prevUrl !== null): ?>
            <?= Html::a('<i class="bi bi-chevron-left"></i>', $prevUrl, [
                'class' => 'btn btn-outline-secondary btn-sm',
                'encode' => false,
                'aria-label' => Yii::t('app', 'Previous round'),
            ]) ?>
        <?php else: ?>
            <span class="btn btn-outline-secondary btn-sm disabled opacity-25"><i class="bi bi-chevron-left"></i></span>
        <?php endif; ?>

        <div class="text-center">
            <div class="fw-bold text-white"><?= Html::encode($roundLabel($selectedRound, $totalRounds)) ?></div>
            <div class="cup-round-progress"><?= Yii::t('app', 'Round {round} of {total}', ['round' => $selectedRound, 'total' => $totalRounds]) ?></div>
        </div>

        <?php if ($nextUrl !== null): ?>
            <?= Html::a('<i class="bi bi-chevron-right"></i>', $nextUrl, [
                'class' => 'btn btn-outline-secondary btn-sm',
                'encode' => false,
                'aria-label' => Yii::t('app', 'Next round'),
            ]) ?>
        <?php else: ?>
            <span class="btn btn-outline-secondary btn-sm disabled opacity-25"><i class="bi bi-chevron-right"></i></span>
        <?php endif; ?>
    </div>

    <?php if ($ties === []): ?>
        <div class="gm-card text-center py-5 text-muted-gm">
            <i class="bi bi-calendar-x d-block fs-1 mb-2 opacity-25"></i>
            <?= Yii::t('app', 'No matches in this round.') ?>
        </div>
    <?php else: ?>
        <div class="gm-card p-0 overflow-hidden">
            <div class="table-responsive">
                <table class="table-gm table-gm-sm cup-calendar-table w-100 mb-0">
                    <thead>
                        <tr>
                            <th><?= Yii::t('app', 'Date') ?></th>
                            <th class="text-end"><?= Yii::t('app', 'Home') ?></th>
                            <th class="text-center"><?= Yii::t('app', 'Result') ?></th>
                            <th><?= Yii::t('app', 'Away') ?></th>
                            <th class="text-center"><?= Yii::t('app', 'Status') ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ties as $tie):
                            $fixture = $tie->fixture;
                            $isMyHome = $myTeamId !== null && (int) $tie->home_team_id === $myTeamId;
                            $isMyAway = $myTeamId !== null && (int) $tie->away_team_id === $myTeamId;
                            $finished = $fixture !== null && (int) $fixture->status === Fixture::STATUS_FINISHED;
                            $route = $fixture !== null ? FixtureViewHelper::primaryMatchRoute($fixture) : null;
                        ?>
                            <tr class="<?= $isMyHome || $isMyAway ? 'is-my-match' : '' ?>">
                                <td class="cup-calendar-date">
                                    <?= $fixture !== null
                                        ? Yii::$app->formatter->asDatetime((int) $fixture->match_date, 'php:d/m H:i')
                                        : Yii::t('app', 'To be scheduled') ?>
                                </td>
                                <td>
                                    <div class="cup-calendar-team justify-content-end">
                                        <?= $renderTeam($tie->homeTeam, $isMyHome) ?>
                                    </div>
                                </td>
                                <td class="text-center">
                                    <?php if ($finished): ?>
                                        <span class="cup-calendar-score"><?= (int) $fixture->home_score ?>–<?= (int) $fixture->away_score ?></span>
                                        <?php if ($fixture->home_penalties !== null && $fixture->away_penalties !== null): ?>
                                            <span class="cup-calendar-penalties">
                                                <?= Html::encode(Yii::t('app', 'Penalties {home}-{away}', [
                                                    'home' => (int) $fixture->home_penalties,
                                                    'away' => (int) $fixture->away_penalties,
                                                ])) ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php elseif ($tie->status === CupTie::STATUS_BYE): ?>
                                        <span class="text-muted-gm"><?= Yii::t('app', 'Bye') ?></span>
                                    <?php elseif ($fixture !== null && (int) $fixture->status === Fixture::STATUS_PLAYING): ?>
                                        <span class="text-danger fw-black"><?= Yii::t('app', 'LIVE') ?></span>
                                    <?php else: ?>
                                        <span class="text-muted-gm">vs</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="cup-calendar-team">
                                        <?= $renderTeam($tie->awayTeam, $isMyAway) ?>
                                    </div>
                                </td>
                                <td class="text-center">
                                    <?php if ($tie->status === CupTie::STATUS_BYE): ?>
                                        <span class="badge bg-secondary"><?= Yii::t('app', 'Bye') ?></span>
                                    <?php elseif ($fixture !== null && (int) $fixture->status === Fixture::STATUS_PLAYING): ?>
                                        <span class="badge bg-danger pulse"><?= Yii::t('app', 'LIVE') ?></span>
                                    <?php elseif ($finished): ?>
                                        <span class="badge bg-secondary"><?= Yii::t('app', 'FINISHED') ?></span>
                                    <?php else: ?>
                                        <span class="cup-calendar-scheduled"><?= Yii::t('app', 'SCHEDULED') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <?php if ($fixture !== null && FixtureViewHelper::shouldOpenLive($fixture)): ?>
                                        <?= Html::a('<i class="bi bi-broadcast me-1"></i>' . Yii::t('app', 'Live'), $route, ['class' => 'btn btn-danger btn-sm', 'encode' => false]) ?>
                                    <?php elseif ($finished): ?>
                                        <div class="d-flex gap-1 justify-content-end">
                                            <?= Html::a(Yii::t('app', 'Report'), ['/fixture/view', 'id' => (int) $fixture->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                                            <?= Html::a('<i class="bi bi-play-circle"></i>', ['/fixture/replay', 'id' => (int) $fixture->id], [
                                                'class' => 'btn btn-outline-gold btn-sm',
                                                'encode' => false,
                                                'title' => Yii::t('app', 'Replay'),
                                            ]) ?>
                                        </div>
                                    <?php elseif ($route !== null): ?>
                                        <?= Html::a(Yii::t('app', 'Details'), $route, ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</section>
