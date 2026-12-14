<?php

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $username */
/** @var string $deletionDate */
/** @var string $loginUrl */
/** @var string $privacyUrl */

$displayName = $username !== '' ? $username : (string) $user->username;
?>

<p>Ciao <strong><?= \yii\helpers\Html::encode($displayName) ?></strong>,</p>

<p>Il tuo account Gold Manager risulta inattivo da diverso tempo.</p>

<p>
    Se non effettui l'accesso entro il <strong><?= \yii\helpers\Html::encode($deletionDate) ?></strong>,
    l'account sarà eliminato automaticamente.
</p>

<p>
    <a href="<?= \yii\helpers\Html::encode($loginUrl) ?>" style="display:inline-block;padding:.6rem 1.4rem;background:#d4a843;color:#000;text-decoration:none;border-radius:6px;font-weight:700">
        Accedi ora
    </a>
</p>

<p>È sufficiente effettuare il login per annullare la cancellazione: il tuo club e i tuoi dati resteranno al sicuro.</p>

<p>Per maggiori informazioni sulla conservazione dei dati, consulta la <a href="<?= \yii\helpers\Html::encode($privacyUrl) ?>">Privacy Policy</a>.</p>

<p>— Gold Manager</p>
