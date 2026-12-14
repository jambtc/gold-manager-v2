<?php

declare(strict_types=1);

use yii\helpers\Html;

/** @var yii\web\View $this */

$this->title = Yii::t('app', 'Privacy Policy');
$this->params['breadcrumbs'][] = $this->title;

$contactEmail = (string) (Yii::$app->params['adminEmail'] ?? '');
$privacyUrl = (string) (Yii::$app->params['privacyUrl'] ?? '');
?>

<div class="py-2">
    <h1 class="h3 fw-black mb-4"><i class="bi bi-shield-lock text-gold me-2"></i><?= Yii::t('app', 'Privacy Policy') ?></h1>

    <div class="gm-card mb-3">
        <h2 class="h5 text-white fw-bold mb-2"><?= Yii::t('app', 'Account data') ?></h2>
        <p class="text-muted-gm small mb-0">
            <?= Yii::t('app', 'To provide the game we store account data such as username, email address, password hash and the club associated with your account.') ?>
        </p>
    </div>

    <div class="gm-card mb-3">
        <h2 class="h5 text-white fw-bold mb-2"><?= Yii::t('app', 'Access logs') ?></h2>
        <p class="text-muted-gm small mb-2">
            <?= Yii::t('app', 'For security, abuse prevention and inactive account management, we record your IP address, browser/device user agent, and the date, time and outcome of each login.') ?>
        </p>
        <p class="text-muted-gm small mb-0">
            <?= Yii::t('app', 'Full IP addresses and access logs are kept for a maximum of 180 days, after which they are deleted or anonymized.') ?>
        </p>
    </div>

    <div class="gm-card mb-3">
        <h2 class="h5 text-white fw-bold mb-2"><?= Yii::t('app', 'Inactive account deletion') ?></h2>
        <p class="text-muted-gm small mb-2">
            <?= Yii::t('app', 'Accounts that remain inactive for 6 months may be automatically deleted.') ?>
        </p>
        <p class="text-muted-gm small mb-2">
            <?= Yii::t('app', 'We will send an email notice 15 days before deletion.') ?>
        </p>
        <p class="text-muted-gm small mb-0">
            <?= Yii::t('app', 'Logging in again before that deadline cancels the scheduled deletion and keeps your account active.') ?>
        </p>
    </div>

    <div class="gm-card mb-3">
        <h2 class="h5 text-white fw-bold mb-2"><?= Yii::t('app', 'Game data') ?></h2>
        <p class="text-muted-gm small mb-0">
            <?= Yii::t('app', 'Sporting data such as fixtures, standings, historical statistics and trophies may be retained in a form not directly linked to a deleted account, in order to preserve the persistent game world.') ?>
        </p>
    </div>

    <div class="gm-card">
        <h2 class="h5 text-white fw-bold mb-2"><?= Yii::t('app', 'Contacts') ?></h2>
        <p class="text-muted-gm small mb-0">
            <?= Yii::t('app', 'For privacy-related requests, contact us at {email}.', ['email' => Html::mailto(Html::encode($contactEmail), $contactEmail, ['class' => 'text-gold'])]) ?>
        </p>
        <?php if ($privacyUrl !== ''): ?>
            <p class="text-muted-gm small mt-2 mb-0">
                <?= Yii::t('app', 'Read the {link}.', ['link' => Html::a(Yii::t('app', 'full privacy notice'), $privacyUrl, ['class' => 'text-gold', 'rel' => 'noopener'])]) ?>
            </p>
        <?php endif; ?>
    </div>
</div>
