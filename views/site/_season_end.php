<?php

declare(strict_types=1);

/**
 * Issue #38: "Today" box when the league season is over and the next one has not started.
 *
 * @var yii\web\View $this
 * @var array{competition: app\models\Competition, season: int, position: int, teams: int, played: int, matches: int, ended: bool, outcome: ?string, moves: bool, restart_at: ?int, next_fixture: ?app\models\Fixture, expiring_contracts: int} $status
 */

use app\components\SeasonStatusService;
use app\models\Competition;
use yii\helpers\Html;

$tier = (int) $status['competition']->tier;
$outcome = match ($status['outcome']) {
    SeasonStatusService::OUTCOME_PROMOTED => Yii::t('app', 'promoted to {division}', ['division' => Competition::TIER_NAMES[$tier - 1] ?? '']),
    SeasonStatusService::OUTCOME_RELEGATED => Yii::t('app', 'relegated to {division}', ['division' => Competition::TIER_NAMES[$tier + 1] ?? '']),
    SeasonStatusService::OUTCOME_REPLACED => Yii::t('app', 'out of the league: you get a new club'),
    default => null,
};
$restartAt = $status['restart_at'];
$hoursLeft = $restartAt !== null ? max(1, (int) round(($restartAt - time()) / 3600)) : null;
?>
<div class="dash-season-end">
    <div>
        <h3><?= Yii::t('app', 'Season {season} is over', ['season' => $status['season']]) ?></h3>
        <p class="result">
            <?= Html::encode(Yii::t('app', '{position}th place in {league}', ['position' => $status['position'], 'league' => $status['competition']->getLabel()])) ?><?php if ($outcome !== null): ?> — <strong class="is-<?= Html::encode((string) $status['outcome']) ?>"><?= Html::encode($outcome) ?></strong><?php endif; ?>.
        </p>
        <div class="restart">
            <i class="bi bi-clock-history" aria-hidden="true"></i>
            <?php if ($restartAt !== null): ?>
                <div>
                    <strong><?= Html::encode(Yii::t('app', 'Season {season} starts {when}', ['season' => $status['season'] + 1, 'when' => SeasonStatusService::whenLabel($restartAt)])) ?></strong>
                    <span><?= Yii::t('app', 'In about {hours, plural, one{# hour} other{# hours}}. No league matches until then.', ['hours' => $hoursLeft]) ?></span>
                </div>
            <?php else: ?>
                <div>
                    <strong><?= Html::encode(Yii::t('app', 'Season {season} starts once the other leagues have finished', ['season' => $status['season'] + 1])) ?></strong>
                    <span><?= Yii::t('app', 'The change of season runs on its own. No league matches until then.') ?></span>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div>
        <h4><?= Yii::t('app', 'At the change of season') ?></h4>
        <ul class="rollover-list">
            <?php if ($status['moves']): ?>
                <li><i class="bi bi-arrow-down-up" aria-hidden="true"></i><span><?= Yii::t('app', 'The top 3 go up and the bottom 3 go down.') ?></span></li>
            <?php endif; ?>
            <li><i class="bi bi-trophy" aria-hidden="true"></i><span><?= Yii::t('app', 'The league prize arrives, with the verdict on the board objective.') ?></span></li>
            <?php if ($status['expiring_contracts'] > 0): ?>
                <li><i class="bi bi-file-earmark-x" aria-hidden="true"></i><span><?= Yii::t('app', 'Expiring contracts end: {n, plural, one{<strong># player</strong> leaves} other{<strong># players</strong> leave}} the squad unless you renew them.', ['n' => $status['expiring_contracts']]) ?></span></li>
            <?php endif; ?>
            <li><i class="bi bi-graph-up" aria-hidden="true"></i><span><?= Yii::t('app', 'Everyone gets a year older: some improve, some decline, the oldest may retire.') ?></span></li>
            <li><i class="bi bi-calendar3" aria-hidden="true"></i><span><?= Yii::t('app', 'New budget, new calendar, cards reset.') ?></span></li>
        </ul>
    </div>
</div>
