<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var string $content */

use app\assets\AdminAsset;
use app\assets\LayoutAsset;
use app\assets\SweetAlert2Asset;
use yii\helpers\Html;
use yii\helpers\Json;

// SIP-0305/SIP-0307: il manager autenticato (non admin) ha la barra a icone,
// che occupa spazio nel flusso (sticky) invece di sovrapporsi come la navbar
// Bootstrap fixed-top di admin/ospite: niente padding-top di compensazione.
$mainIdentity = Yii::$app->user->identity;
$usesIconNav = $mainIdentity && !$mainIdentity->isAdmin();
// SIP-0307 lot 13: the admin gets its own shell (bar + grouped side menu) on every page.
$usesAdminShell = $mainIdentity && $mainIdentity->isAdmin();
if ($usesAdminShell) {
    AdminAsset::register($this);
}
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="<?= Yii::$app->language ?>" class="h-100">
<head>
    <?= $this->render('_head') ?>
</head>
<body class="d-flex flex-column h-100<?= $usesAdminShell ? ' gm-admin' : '' ?>"
      data-authenticated="<?= Yii::$app->user->isGuest ? '0' : '1' ?>"
      data-i18n-confirm-operation="<?= Html::encode(Yii::t('app', 'Confirm operation?')) ?>"
      data-i18n-confirm="<?= Html::encode(Yii::t('app', 'Confirm')) ?>"
      data-i18n-cancel="<?= Html::encode(Yii::t('app', 'Cancel')) ?>"
      data-i18n-expired="<?= Html::encode(Yii::t('app', 'Expired')) ?>"
      data-i18n-expires-in="<?= Html::encode(Yii::t('app', 'Expires in {time}')) ?>">
<?php $this->beginBody() ?>

<?= $this->render('_header') ?>

<div id="pwa-update-banner" class="d-none" style="position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.72);display:flex;align-items:center;justify-content:center;padding:1rem;" aria-modal="true" role="dialog" aria-labelledby="pwa-update-title"
     data-update-message="<?= Html::encode(Yii::t('app', 'A new version of Gold Manager is available. Reload to continue.')) ?>">
    <div style="background:#1a1d27;border:1px solid rgba(245,158,11,.35);border-radius:.75rem;padding:2rem 1.75rem;max-width:380px;width:100%;text-align:center;box-shadow:0 8px 40px rgba(0,0,0,.6);">
        <div style="font-size:2rem;margin-bottom:.75rem;">⟳</div>
        <h5 id="pwa-update-title" style="color:#f59e0b;font-size:1rem;font-weight:700;margin:0 0 .6rem;"><?= Yii::t('app', 'Update available') ?></h5>
        <p id="pwa-update-msg" style="color:#94a3b8;font-size:.85rem;margin:0 0 1.25rem;line-height:1.5;"></p>
        <button id="pwa-reload-btn" type="button" style="background:#f59e0b;color:#000;border:0;border-radius:.375rem;padding:.5rem 1.5rem;font-size:.875rem;font-weight:700;cursor:pointer;width:100%;"><?= Yii::t('app', 'Reload now') ?></button>
    </div>
</div>
<div id="pwa-offline-banner" class="d-none" style="position:fixed;bottom:0;left:0;right:0;z-index:9999;background:rgba(239,68,68,.12);border-top:1px solid rgba(239,68,68,.3);padding:.4rem 1rem;text-align:center;font-size:.8rem;color:#fca5a5;" aria-live="polite">
    <?= Yii::t('app', 'No connection. Some features may not be available.') ?>
</div>

<?php if ($usesAdminShell): ?>
<div class="ad-shell flex-grow-1">
    <?= $this->render('_admin_side') ?>
    <main id="main" class="ad-main" role="main">
        <?= $content ?>
    </main>
</div>
<?php else: ?>
<main id="main" class="flex-grow-1<?= $usesIconNav ? ' gm-has-bottom-nav' : ' pt-5' ?>" role="main">
    <div class="<?= $usesIconNav ? 'container-fluid' : 'container' ?> pt-4 mb-5">

        <div class="animate__animated animate__fadeIn">
            <?= $content ?>
        </div>
    </div>
</main>

<?= $this->render('_footer') ?>
<?php endif; ?>

<?php
SweetAlert2Asset::register($this);
LayoutAsset::register($this);

$flashMap = [
    'success' => 'success',
    'error'   => 'error',
    'danger'  => 'error',
    'warning' => 'warning',
    'info'    => 'info',
];
$flashes = [];
foreach ($flashMap as $key => $icon) {
    $msg = Yii::$app->session->getFlash($key);
    if ($msg !== null) {
        foreach ((array) $msg as $text) {
            // SweetAlert's `text` option escapes DOM output itself. Encoding here
            // would display entities literally (for example d&#039;Argento).
            $flashes[] = ['icon' => $icon, 'text' => (string) $text];
        }
    }
}
if ($flashes) {
    $json = Json::htmlEncode($flashes);
    $this->registerJs(<<<JS
(function(){
    var msgs = {$json};
    msgs.forEach(function(m, i) {
        setTimeout(function() {
            Swal.fire({
                icon: m.icon,
                text: m.text,
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 4000,
                timerProgressBar: true,
                background: 'var(--card-bg)',
                color: '#fff',
                customClass: { popup: 'gm-swal-toast' }
            });
        }, i * 300);
    });
})();
JS);
}
?>
<?php $this->endBody() ?>
<div class="modal fade" id="gmConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content gm-card" style="border:1px solid var(--border);background:var(--card-bg)">
            <div class="modal-header border-0 pb-0">
                <h2 class="modal-title h5 text-white"><?= Yii::t('app', 'Confirm action') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= Yii::t('app', 'Close') ?>"></button>
            </div>
            <div class="modal-body">
                <p id="gmConfirmMessage" class="mb-0 text-muted-gm"></p>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                <button type="button" class="btn btn-gold btn-sm" id="gmConfirmOk"><?= Yii::t('app', 'Confirm') ?></button>
            </div>
        </div>
    </div>
</div>
</body>
</html>
<?php $this->endPage() ?>
