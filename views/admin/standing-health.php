<?php

/** @var yii\web\View $this */
/** @var array<int,array<string,mixed>> $rows */
/** @var bool $recoveryEnabled */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Standings health');
?>

<div class="py-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="h3 fw-black mb-1"><?= Html::encode($this->title) ?></h1>
            <div class="text-muted-gm small"><?= Yii::t('app', 'Current standings compared with completed fixtures from each current season.') ?></div>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <div class="gm-card p-0" style="overflow:hidden">
        <table class="table-gm w-100 mb-0">
            <thead><tr>
                <th><?= Yii::t('app', 'Competition') ?></th>
                <th><?= Yii::t('app', 'Season') ?></th>
                <th class="text-center"><?= Yii::t('app', 'Completed matches') ?></th>
                <th class="text-center"><?= Yii::t('app', 'Standing rows played') ?></th>
                <th class="text-center"><?= Yii::t('app', 'Expected') ?></th>
                <th class="text-center"><?= Yii::t('app', 'Teams') ?></th>
                <th><?= Yii::t('app', 'Status') ?></th>
                <th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $competition = $row['competition']; ?>
                <tr>
                    <td class="text-white fw-semibold"><?= Html::encode($competition->country_code . ' · ' . $competition->name) ?></td>
                    <td><?= (int) $competition->season ?></td>
                    <td class="text-center"><?= (int) $row['finished'] ?></td>
                    <td class="text-center"><?= (int) $row['standing_played'] ?></td>
                    <td class="text-center"><?= (int) $row['expected_played'] ?></td>
                    <td class="text-center"><?= (int) $row['standing_teams'] ?> / <?= (int) $row['expected_teams'] ?></td>
                    <td><span class="badge <?= $row['healthy'] ? 'bg-success' : 'bg-danger' ?>"><?= $row['healthy'] ? 'OK' : Yii::t('app', 'Drift') ?></span></td>
                    <td class="text-end pe-3">
                        <?php if (!$row['healthy'] && $recoveryEnabled): ?>
                            <?= Html::beginForm(['/admin/rebuild-standing'], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::hiddenInput('competition_id', (int) $competition->id) ?>
                            <?= Html::submitButton('<i class="bi bi-arrow-repeat"></i> ' . Yii::t('app', 'Rebuild'), [
                                'class' => 'btn btn-outline-danger btn-sm',
                                'data-confirm' => Yii::t('app', 'Rebuild this current-season standing from completed fixtures?'),
                            ]) ?>
                            <?= Html::endForm() ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
