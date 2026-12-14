<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\User $other */
/** @var app\models\ManagerMessage[] $messages */
/** @var int $me */
/** @var int $remaining */

use app\models\ManagerMessage;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Html::encode($other->username) . ' — ' . Yii::t('app', 'Messages');

$lastFromOther = null;
foreach (array_reverse($messages) as $m) {
    if ((int) $m->from_user_id === (int) $other->id) {
        $lastFromOther = $m;
        break;
    }
}

\app\assets\MessageAsset::register($this);
?>

<div class="messages-thread">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h4 fw-black mb-0 d-flex align-items-center">
            <?= Html::a('<i class="bi bi-arrow-left"></i>', ['/message/inbox'], ['class' => 'btn btn-sm btn-outline-secondary me-2', 'encode' => false]) ?>
            <i class="bi bi-envelope text-gold me-2"></i>
            <?= Html::a(Html::encode($other->username), ['/user/public-profile', 'username' => $other->username], ['style' => 'color:#fff;text-decoration:none']) ?>
        </h1>
        <span class="text-muted-gm small"><?= Yii::t('app', '{n} messages left today', ['n' => $remaining]) ?></span>
    </div>

    <div class="gm-card mb-3" id="gm-message-thread" data-confirm-message="<?= Html::encode(Yii::t('app', 'Report this message as spam/abuse?')) ?>" style="max-height:60vh;overflow-y:auto;display:flex;flex-direction:column;gap:.5rem">
        <?php if (empty($messages)): ?>
            <p class="text-muted-gm text-center mb-0"><?= Yii::t('app', 'No messages yet. Say hello!') ?></p>
        <?php endif; ?>
        <?php foreach ($messages as $msg): ?>
            <?php $mine = (int) $msg->from_user_id === $me; ?>
            <div class="d-flex flex-column" style="align-items:<?= $mine ? 'flex-end' : 'flex-start' ?>">
                <div class="p-2 px-3 rounded-3" style="max-width:75%;background:<?= $mine ? 'var(--gold)' : 'rgba(255,255,255,.06)' ?>;color:<?= $mine ? '#1a1a1a' : '#fff' ?>">
                    <?php if ($msg->subject): ?>
                        <div class="fw-bold small mb-1"><?= Html::encode($msg->subject) ?></div>
                    <?php endif; ?>
                    <div style="white-space:pre-wrap"><?= Html::encode($msg->body) ?></div>
                </div>
                <div class="text-muted-gm d-flex align-items-center gap-2 mt-1" style="font-size:.65rem">
                    <?= date('d/m/Y H:i', $msg->created_at) ?>
                    <?php if (!$mine): ?>
                        <?php if ($msg->is_flagged): ?>
                            <span class="text-danger"><?= Yii::t('app', 'Reported') ?></span>
                        <?php else: ?>
                            <button type="button" class="btn btn-link btn-sm p-0 text-muted-gm gm-report-btn" data-message-id="<?= (int) $msg->id ?>" style="font-size:.65rem"><?= Yii::t('app', 'Report message') ?></button>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if (Yii::$app->session->hasFlash('error')): ?>
        <div class="alert alert-danger small"><?= Html::encode((string) Yii::$app->session->getFlash('error')) ?></div>
    <?php endif; ?>
    <?php if (Yii::$app->session->hasFlash('success')): ?>
        <div class="alert alert-success small"><?= Html::encode((string) Yii::$app->session->getFlash('success')) ?></div>
    <?php endif; ?>

    <div class="gm-card">
        <?php if ($remaining > 0): ?>
        <form method="post" action="<?= Url::to(['/message/send']) ?>">
            <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
            <input type="hidden" name="to_user_id" value="<?= (int) $other->id ?>">
            <?php if ($lastFromOther): ?>
                <input type="hidden" name="reply_to_id" value="<?= (int) $lastFromOther->id ?>">
            <?php endif; ?>
            <?php if (empty($messages)): ?>
            <input type="text" name="subject" class="form-control form-control-sm mb-2" maxlength="120" placeholder="<?= Yii::t('app', 'Subject (optional)') ?>">
            <?php endif; ?>
            <textarea name="body" class="form-control form-control-sm mb-2" rows="2" maxlength="2000" required placeholder="<?= Yii::t('app', 'Write a message…') ?>"></textarea>
            <button type="submit" class="btn btn-gold btn-sm"><i class="bi bi-send"></i> <?= Yii::t('app', 'Send') ?></button>
        </form>
        <?php else: ?>
            <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'Daily message limit reached ({limit}/day).', ['limit' => ManagerMessage::DAILY_LIMIT]) ?></p>
        <?php endif; ?>
    </div>
</div>

<form id="gm-report-form" method="post" action="<?= Url::to(['/message/report']) ?>" style="display:none">
    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
    <input type="hidden" name="id" id="gm-report-id" value="">
</form>
