<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture|null $fixture */
/** @var app\models\Team $team */
/** @var Closure $crest */
/** @var string $title */
/** @var string $icon */
/** @var string $emptyText */

use app\components\FixtureViewHelper;
use app\models\Fixture;
use yii\helpers\Html;

?>
<div class="gm-card mb-4">
    <h5 class="mb-3 fw-bold"><i class="bi <?= Html::encode($icon) ?> text-gold me-2"></i><?= Html::encode($title) ?></h5>
    <?php if ($fixture): ?>
        <?php
        $sides = FixtureViewHelper::orderedSides($fixture, (int) $team->id);
        $isLive = (int) $fixture->status === Fixture::STATUS_PLAYING;
        $isLiveWindow = FixtureViewHelper::shouldOpenLive($fixture);
        $route = FixtureViewHelper::primaryMatchRoute($fixture);
        $daysLeft = max(0, (int) round((mktime(
            0,
            0,
            0,
            (int) date('n', $fixture->match_date),
            (int) date('j', $fixture->match_date),
            (int) date('Y', $fixture->match_date)
        ) - mktime(0, 0, 0)) / 86400));
        ?>
        <div class="text-center py-2">
            <div class="mb-3">
                <span class="badge border border-secondary text-gold bg-dark">
                    <?= Html::encode(FixtureViewHelper::competitionLabel($fixture)) ?>
                </span>
            </div>
            <div class="d-flex align-items-center justify-content-center gap-3 mb-3">
                <div class="text-center">
                    <div class="mb-1"><?= $crest($sides['home'], 42, 47) ?></div>
                    <div class="small fw-bold text-truncate <?= $sides['homeIsMine'] ? 'text-gold' : 'text-white' ?>" style="max-width:100px">
                        <?= Html::encode($sides['home']->name) ?>
                    </div>
                </div>
                <div class="text-muted-gm fw-black fs-5">VS</div>
                <div class="text-center">
                    <div class="mb-1"><?= $crest($sides['away'], 42, 47) ?></div>
                    <div class="small fw-bold text-truncate <?= $sides['awayIsMine'] ? 'text-gold' : 'text-white' ?>" style="max-width:100px">
                        <?= Html::encode($sides['away']->name) ?>
                    </div>
                </div>
            </div>
            <?php if ($isLive): ?>
                <div class="text-danger fw-bold mb-1"><?= Yii::t('app', 'Live now') ?></div>
                <div class="text-muted-gm small"><?= Yii::t('app', 'Open the live view to follow the action.') ?></div>
            <?php else: ?>
                <div class="text-gold fw-bold mb-1"><?= date('d M Y — H:i', $fixture->match_date) ?></div>
                <div class="text-muted-gm small">
                    <?= $daysLeft === 0
                        ? Yii::t('app', 'Today!')
                        : Yii::t('app', 'in {days} {unit}', [
                            'days' => $daysLeft,
                            'unit' => $daysLeft === 1 ? Yii::t('app', 'day') : Yii::t('app', 'days'),
                        ]) ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="mt-3 d-grid gap-2">
            <?= Html::a(
                $isLiveWindow ? Yii::t('app', 'Live') . ' →' : Yii::t('app', 'Match details'),
                $route,
                ['class' => ($isLiveWindow ? 'btn btn-danger' : 'btn btn-outline-gold') . ' btn-sm']
            ) ?>
        </div>
    <?php else: ?>
        <div class="text-center py-4">
            <i class="bi bi-calendar-x text-muted-gm fs-1 d-block mb-2"></i>
            <span class="text-muted-gm small"><?= Html::encode($emptyText) ?></span>
        </div>
    <?php endif; ?>
</div>
