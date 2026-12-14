<?php

use app\models\ModerationEvent;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var ModerationEvent[] $pending */
/** @var ModerationEvent[] $recent */

$this->title = Yii::t('app', 'Moderation queue');

$fmt = static fn(?int $ts): string => $ts ? date('d/m H:i', $ts) : '—';

$badge = static function (string $status): string {
    [$cls, $label] = match ($status) {
        ModerationEvent::STATUS_CONFIRMED => ['bg-danger', 'confirmed'],
        ModerationEvent::STATUS_DISMISSED => ['bg-secondary', 'dismissed'],
        default                           => ['bg-warning text-dark', 'pending'],
    };
    return '<span class="badge ' . $cls . '">' . $label . '</span>';
};
?>

<div class="container-xxl py-4">
    <div class="d-flex align-items-center gap-3 mb-4">
        <div>
            <h1 class="h3 fw-black mb-0"><?= Yii::t('app', 'Moderation queue') ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Blocked UGC attempts (SIP-0207) — deduplicated, awaiting review') ?></p>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left"></i> ' . Yii::t('app', 'Admin'), ['/admin/index'], ['class' => 'btn btn-sm btn-outline-light ms-auto', 'encode' => false]) ?>
    </div>

    <h2 class="h5 text-white mb-2"><?= Yii::t('app', 'Pending') ?> <span class="badge bg-secondary"><?= count($pending) ?></span></h2>
    <?php if (empty($pending)): ?>
        <div class="gm-card text-muted-gm small py-3 px-4"><?= Yii::t('app', 'Nothing to review. 🎉') ?></div>
    <?php else: ?>
        <div class="gm-card p-0 mb-4" style="overflow:auto">
            <table class="table-gm w-100 mb-0">
                <thead>
                    <tr>
                        <th style="width:5rem"><?= Yii::t('app', 'When') ?></th>
                        <th><?= Yii::t('app', 'User') ?></th>
                        <th><?= Yii::t('app', 'Field') ?></th>
                        <th><?= Yii::t('app', 'Reason') ?></th>
                        <th><?= Yii::t('app', 'Attempted') ?></th>
                        <th class="text-center" title="<?= Yii::t('app', 'Repeated attempts') ?>">×</th>
                        <th class="text-end"><?= Yii::t('app', 'Actions') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pending as $ev): ?>
                        <?php $frm = 'mev' . (int) $ev->id; ?>
                        <tr>
                            <td class="text-muted-gm small"><?= $fmt((int) $ev->updated_at) ?></td>
                            <td>
                                <?php if ($ev->user): ?>
                                    <span class="text-white"><?= Html::encode((string) $ev->user->username) ?></span>
                                    <span class="text-muted-gm small">#<?= (int) $ev->user_id ?></span>
                                <?php else: ?>
                                    <span class="text-muted-gm">—</span>
                                <?php endif; ?>
                                <?php if ($ev->team): ?>
                                    <div class="text-muted-gm small"><?= Html::encode((string) $ev->team->name) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-muted-gm small"><code><?= Html::encode((string) $ev->field) ?></code></td>
                            <td class="small">
                                <span class="text-white"><?= Html::encode((string) $ev->reason) ?></span>
                                <?php if ($ev->matched_term): ?>
                                    <div class="text-danger small">“<?= Html::encode((string) $ev->matched_term) ?>”</div>
                                <?php endif; ?>
                            </td>
                            <td class="small" style="max-width:22rem;word-break:break-word">
                                <?= Html::encode(mb_strimwidth((string) $ev->attempted_value, 0, 120, '…')) ?>
                            </td>
                            <td class="text-center <?= (int) $ev->occurrences > 1 ? 'text-danger fw-bold' : 'text-muted-gm' ?>"><?= (int) $ev->occurrences ?></td>
                            <td class="text-end" style="white-space:nowrap">
                                <?= Html::beginForm(['/admin/moderation-resolve'], 'post', ['id' => $frm, 'class' => 'd-inline']) ?>
                                    <?= Html::hiddenInput('id', (int) $ev->id) ?>
                                    <?= Html::hiddenInput('op', '', ['id' => $frm . '_op']) ?>
                                <?= Html::endForm() ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary"
                                        onclick="document.getElementById('<?= $frm ?>_op').value='dismiss';document.getElementById('<?= $frm ?>').submit();"
                                        title="<?= Yii::t('app', 'False positive') ?>"><?= Yii::t('app', 'Dismiss') ?></button>
                                <button type="button" class="btn btn-sm btn-outline-warning"
                                        onclick="document.getElementById('<?= $frm ?>_op').value='confirm';document.getElementById('<?= $frm ?>').submit();"
                                        title="<?= Yii::t('app', 'Mark as a real violation') ?>"><?= Yii::t('app', 'Confirm') ?></button>
                                <?php if ($ev->field !== 'chat' && $ev->team_id): ?>
                                    <button type="button" class="btn btn-sm btn-outline-info"
                                            onclick="window.gmConfirm('<?= Html::encode(Yii::t('app', 'Reset this name to a neutral placeholder?')) ?>').then(function(ok){if(ok){document.getElementById('<?= $frm ?>_op').value='force_rename';document.getElementById('<?= $frm ?>').submit();}})"><?= Yii::t('app', 'Force rename') ?></button>
                                <?php endif; ?>
                                <?php if ($ev->user_id): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger"
                                            onclick="window.gmConfirm('<?= Html::encode(Yii::t('app', 'Suspend this user? They will not be able to log in.')) ?>').then(function(ok){if(ok){document.getElementById('<?= $frm ?>_op').value='ban';document.getElementById('<?= $frm ?>').submit();}})"><?= Yii::t('app', 'Ban') ?></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if (!empty($recent)): ?>
        <h2 class="h5 text-white mb-2"><?= Yii::t('app', 'Recently resolved') ?></h2>
        <div class="gm-card p-0" style="overflow:auto">
            <table class="table-gm w-100 mb-0">
                <thead>
                    <tr>
                        <th style="width:5rem"><?= Yii::t('app', 'When') ?></th>
                        <th><?= Yii::t('app', 'User') ?></th>
                        <th><?= Yii::t('app', 'Field') ?></th>
                        <th><?= Yii::t('app', 'Attempted') ?></th>
                        <th class="text-end"><?= Yii::t('app', 'Status') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent as $ev): ?>
                        <tr>
                            <td class="text-muted-gm small"><?= $fmt((int) $ev->resolved_at) ?></td>
                            <td class="small"><?= $ev->user ? Html::encode((string) $ev->user->username) : '—' ?></td>
                            <td class="text-muted-gm small"><code><?= Html::encode((string) $ev->field) ?></code></td>
                            <td class="small text-muted-gm"><?= Html::encode(mb_strimwidth((string) $ev->attempted_value, 0, 80, '…')) ?></td>
                            <td class="text-end"><?= $badge((string) $ev->status) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
