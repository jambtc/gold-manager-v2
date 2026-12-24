<?php

declare(strict_types=1);

/**
 * "Today" box in the first days of a new season, until the first league match:
 * how the previous season ended for the manager and for the whole country.
 *
 * @var yii\web\View $this
 * @var array<string, mixed> $review  SeasonStatusService::reviewForTeam()
 */

use app\components\SeasonStatusService;
use app\models\Competition;
use yii\helpers\Html;

/** @var Competition $newCompetition */
$newCompetition = $review['new_competition'];
$division = Competition::TIER_NAMES[(int) $newCompetition->tier] ?? $newCompetition->getLabel();
$season = (int) $review['season'];
$headline = match ($review['outcome']) {
    SeasonStatusService::OUTCOME_PROMOTED => Yii::t('app', 'Season {season}: promoted to {division}', ['season' => $season, 'division' => $division]),
    SeasonStatusService::OUTCOME_RELEGATED => Yii::t('app', 'Season {season}: relegated to {division}', ['season' => $season, 'division' => $division]),
    SeasonStatusService::OUTCOME_STAYED => Yii::t('app', 'Season {season}: you stay in {division}', ['season' => $season, 'division' => $division]),
    SeasonStatusService::OUTCOME_REPLACED => Yii::t('app', 'Season {season}: a new club for you', ['season' => $season]),
    default => Yii::t('app', 'Season {season} is over', ['season' => $season]),
};
/** @var Competition|null $previous */
$previous = $review['previous_competition'];
/** @var app\models\Fixture|null $first */
$first = $review['first_match'];
$moveLabel = static fn (array $move): string => match ($move['kind']) {
    SeasonStatusService::MOVE_UP => Yii::t('app', 'Up to {division}', ['division' => Competition::TIER_NAMES[(int) $move['to_tier']] ?? '']),
    SeasonStatusService::MOVE_DOWN => Yii::t('app', 'Down to {division}', ['division' => Competition::TIER_NAMES[(int) $move['to_tier']] ?? '']),
    default => Yii::t('app', 'Out of the league'),
};
$teamList = static function (array $teams): string {
    $items = array_map(
        static fn (array $t): string => $t['is_you']
            ? Html::tag('strong', Html::encode($t['name']), ['class' => 'is-you'])
            : Html::encode($t['name']),
        $teams
    );
    return implode(', ', $items);
};
?>
<section class="dash-season-end dash-season-review" aria-labelledby="season-review-title">
    <div>
        <h3 id="season-review-title" class="is-<?= Html::encode((string) ($review['outcome'] ?? 'over')) ?>"><?= Html::encode($headline) ?></h3>
        <p class="result">
            <?php if ($review['position'] !== null && $previous !== null): ?>
                <?= Html::encode(Yii::t('app', '{position}th place in {league}, {points} points.', [
                    'position' => $review['position'],
                    'league' => $previous->getLabel(),
                    'points' => $review['points'],
                ])) ?>
            <?php elseif ($review['outcome'] === SeasonStatusService::OUTCOME_REPLACED): ?>
                <?= Html::encode(Yii::t('app', 'Your former club left the league. You now manage this club in {division}.', ['division' => $division])) ?>
            <?php endif; ?>
        </p>
        <div class="restart">
            <i class="bi bi-calendar-check" aria-hidden="true"></i>
            <div>
                <strong><?= Html::encode(Yii::t('app', 'Season {season} has started in {division}', ['season' => $season + 1, 'division' => $newCompetition->getLabel()])) ?></strong>
                <?php if ($first !== null): ?>
                    <span><?= Html::encode(Yii::t('app', 'First match {when}: {home} vs {away}', [
                        'when' => SeasonStatusService::whenLabel((int) $first->match_date),
                        'home' => $first->homeTeam->name ?? '?',
                        'away' => $first->awayTeam->name ?? '?',
                    ])) ?></span>
                <?php else: ?>
                    <span><?= Yii::t('app', 'The new calendar is not ready yet.') ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php if ($review['tiers'] !== []): ?>
        <div>
            <h4><?= Yii::t('app', 'How season {season} ended', ['season' => $season]) ?></h4>
            <div class="review-tiers">
                <?php foreach ($review['tiers'] as $tier): ?>
                    <div class="review-tier">
                        <h5><?= Html::encode(Competition::TIER_NAMES[$tier['tier']] ?? '') ?></h5>
                        <dl>
                            <?php foreach ($tier['champions'] as $champion): ?>
                                <dt><i class="bi bi-trophy" aria-hidden="true"></i><?= $champion['group'] > 1
                                    ? Html::encode(Yii::t('app', 'Champion, group {group}', ['group' => $champion['group']]))
                                    : Yii::t('app', 'Champion') ?></dt>
                                <dd><?= $teamList([$champion]) ?></dd>
                            <?php endforeach; ?>
                            <?php foreach ($tier['moves'] as $move): ?>
                                <dt class="is-<?= Html::encode($move['kind']) ?>"><i class="bi <?= match ($move['kind']) {
                                    SeasonStatusService::MOVE_UP => 'bi-arrow-up',
                                    SeasonStatusService::MOVE_DOWN => 'bi-arrow-down',
                                    default => 'bi-box-arrow-right',
                                } ?>" aria-hidden="true"></i><?= Html::encode($moveLabel($move)) ?></dt>
                                <dd><?= $teamList($move['teams']) ?></dd>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</section>
