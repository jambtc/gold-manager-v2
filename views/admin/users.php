<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\User[] $managers */
/** @var array<int,app\models\Team> $teamsByUser */
/** @var array<int,string|null> $leagueByTeam */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Managers');
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-people" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Managers')) ?></h1>
    </div>
</div>

<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'Username')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Team')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'League')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Registered')) ?></th>
                <th><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Actions')) ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($managers)): ?>
            <tr><td colspan="5" class="ad-empty"><?= Html::encode(Yii::t('app', 'No manager registered.')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($managers as $manager):
                $team = $teamsByUser[$manager->id] ?? null;
                $league = $team !== null ? ($leagueByTeam[(int) $team->id] ?? null) : null;
                // SIP-0307 lot 13: the confirm says what happens to the team before deleting.
                $confirm = $team !== null
                    ? Yii::t('app', 'Delete manager {name}? Team "{team}" will be returned to CPU control.', ['name' => $manager->username, 'team' => $team->name])
                    : Yii::t('app', 'Delete manager {name}? This manager has no assigned team.', ['name' => $manager->username]);
            ?>
            <tr>
                <td class="strong"><?= Html::a(Html::encode($manager->username), ['/user/public-profile', 'username' => $manager->username], ['style' => 'color:#fff']) ?></td>
                <td><?= $team !== null ? Html::a(Html::encode($team->name), ['/admin/team-roster', 'id' => (int) $team->id], ['style' => 'color:var(--text-primary)']) : '<span class="muted">—</span>' ?></td>
                <td class="muted"><?= Html::encode($league ?? '—') ?></td>
                <td class="muted"><?= date('d/m/Y', (int) $manager->created_at) ?></td>
                <td class="acts">
                    <?= Html::beginForm(['/admin/delete-user'], 'post') ?>
                    <?= Html::hiddenInput('id', (int) $manager->id) ?>
                    <?= Html::submitButton('<i class="bi bi-trash3" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Delete')), [
                        'class' => 'ad-btn-mini danger',
                        'data-gm-confirm' => $confirm,
                    ]) ?>
                    <?= Html::endForm() ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
