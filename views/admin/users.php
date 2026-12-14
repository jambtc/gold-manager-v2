<?php

/** @var yii\web\View $this */
/** @var app\models\User[] $managers */
/** @var app\models\Team[] $teamsByUser */

use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

$this->title = 'Managers';
?>

<div class="py-4">

    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0">
            <i class="bi bi-people text-gold me-2"></i><?= Yii::t('app', 'Managers') ?>
        </h1>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <div class="gm-card p-0" style="overflow:hidden">
        <table class="table-gm w-100 mb-0">
            <thead>
                <tr>
                    <th><?= Yii::t('app', 'Username') ?></th>
                    <th><?= Yii::t('app', 'Team') ?></th>
                    <th><?= Yii::t('app', 'League') ?></th>
                    <th><?= Yii::t('app', 'Registered') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($managers)): ?>
                <tr>
                    <td colspan="5" class="text-center text-muted-gm py-4"><?= Yii::t('app', 'No manager registered.') ?></td>
                </tr>
                <?php endif; ?>
                <?php foreach ($managers as $manager): ?>
                <?php $team = $teamsByUser[$manager->id] ?? null; ?>
                <?php
                $standing = $team
                    ? \app\models\Standing::find()->with('competition')->where(['team_id' => $team->id])->one()
                    : null;
                ?>
                <tr>
                    <td class="fw-semibold text-white"><?= Html::encode($manager->username) ?></td>
                    <td class="text-muted-gm"><?= $team ? Html::encode($team->name) : '—' ?></td>
                    <td class="text-muted-gm small"><?= $standing ? Html::encode($standing->competition->getLabel()) : '—' ?></td>
                    <td class="text-muted-gm small"><?= date('d/m/Y', $manager->created_at) ?></td>
                    <td class="text-end pe-4">
                        <button type="button"
                                class="btn btn-outline-danger btn-sm"
                                data-bs-toggle="modal"
                                data-bs-target="#confirmDelete"
                                data-user-id="<?= $manager->id ?>"
                                data-username="<?= Html::encode($manager->username) ?>"
                                data-team="<?= $team ? Html::encode($team->name) : '' ?>">
                            <i class="bi bi-trash3"></i>
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

</div>

<!-- Delete confirmation modal -->
<div class="modal fade" id="confirmDelete" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background:var(--bg-dark);border:1px solid var(--border)">
            <div class="modal-header" style="border-color:var(--border)">
                <h5 class="modal-title text-white"><i class="bi bi-trash3 text-danger me-2"></i><?= Yii::t('app', 'Delete manager') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="color:var(--text-secondary)">
                <p class="mb-2"><?= Yii::t('app', 'You are about to delete the manager') ?> <strong class="text-white" id="modal-username"></strong>.</p>
                <p class="mb-0 small" id="modal-team-line" style="color:var(--text-secondary)"></p>
            </div>
            <div class="modal-footer" style="border-color:var(--border)">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                <!-- Single form: hidden id field populated by JS -->
                <form id="delete-user-form" method="post" action="<?= Url::to(['/admin/delete-user']) ?>" style="display:inline">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
                    <input type="hidden" name="id" id="delete-user-id" value="">
                    <button type="submit" class="btn btn-danger btn-sm">
                        <i class="bi bi-trash3"></i> <?= Yii::t('app', 'Delete') ?>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
const TEAM_RELEASED_MSG = <?= Json::htmlEncode(Yii::t('app', 'Team "{name}" will be returned to CPU control.')) ?>;
const NO_TEAM_ASSIGNED_MSG = <?= Json::htmlEncode(Yii::t('app', 'This manager has no assigned team.')) ?>;
document.getElementById('confirmDelete').addEventListener('show.bs.modal', function (e) {
    const btn  = e.relatedTarget;
    document.getElementById('modal-username').textContent  = btn.dataset.username;
    document.getElementById('delete-user-id').value        = btn.dataset.userId;
    document.getElementById('modal-team-line').textContent = btn.dataset.team
        ? TEAM_RELEASED_MSG.replace('{name}', btn.dataset.team)
        : NO_TEAM_ASSIGNED_MSG;
});
</script>
