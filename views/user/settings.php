<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var app\models\Team|null $team */
/** @var app\models\ManagerReputation|null $reputation */
/** @var array<int,array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $clubRivalries */
/** @var array<int,array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}> $managerRivalries */

use app\components\AccountDeletionRequestService;
use app\models\ManagerReputation;
use app\models\NewsItem;
use app\models\User;
use yii\helpers\Html;
use yii\helpers\Json;

$this->title = Yii::t('app', 'Settings');
$this->params['breadcrumbs'][] = $this->title;

$inputStyle = 'background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem';
?>

<div class="user-profile">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm"><?= Yii::t('app', 'Account and linked club data.') ?></p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?php if ($team): ?>
                <?= Html::a('<i class="bi bi-trophy me-1"></i>' . Yii::t('app', 'Club'), ['/club/' . (int) $team->id], ['class' => 'btn btn-outline-warning btn-sm', 'encode' => false]) ?>
            <?php endif; ?>
            <?= Html::a('<i class="bi bi-target me-1"></i>' . Yii::t('app', 'Objectives'), ['/site/objectives'], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
            <span class="role-badge"><?= Html::encode((string) $user->role) ?></span>
        </div>
    </div>

    <div class="row g-4">

        <!-- ── Account ── -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Account') ?></h2>
                <div class="d-flex justify-content-between py-2 border-bottom border-secondary">
                    <span class="text-muted-gm"><?= Yii::t('app', 'Username') ?></span>
                    <span class="text-white fw-bold"><?= Html::encode($user->username) ?></span>
                </div>
                <div class="d-flex justify-content-between py-2 border-bottom border-secondary">
                    <span class="text-muted-gm"><?= Yii::t('app', 'Status') ?></span>
                    <span class="text-white"><?= Html::encode((string) $user->status) ?></span>
                </div>
                <div class="d-flex justify-content-between py-2">
                    <span class="text-muted-gm"><?= Yii::t('app', 'Created on') ?></span>
                    <span class="text-white"><?= date('d/m/Y H:i', (int) $user->created_at) ?></span>
                </div>
            </div>
        </div>

        <!-- ── Club ── -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h2 class="h5 text-white mb-3"><?= Yii::t('app', 'Club') ?></h2>
                <?php if ($team): ?>
                    <div class="d-flex justify-content-between py-2 border-bottom border-secondary">
                        <span class="text-muted-gm"><?= Yii::t('app', 'Team') ?></span>
                        <span class="text-white fw-bold"><?= Html::encode($team->name) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom border-secondary">
                        <span class="text-muted-gm"><?= Yii::t('app', 'Budget') ?></span>
                        <span class="text-gold fw-bold"><?= \app\components\FormatHelper::eur((int) $team->budget) ?></span>
                    </div>
                    <div class="pt-3">
                        <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'Club settings') ?></div>
                        <?= Html::beginForm(['/user/settings'], 'post', ['class' => 'row g-2 align-items-end']) ?>
                            <div class="col-12">
                                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Team name') ?></label>
                                <input type="text" name="team_name" value="<?= Html::encode((string) $team->name) ?>" class="form-control" maxlength="255" style="<?= $inputStyle ?>">
                            </div>
                            <div class="col-6">
                                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Left color') ?></label>
                                <input type="color" name="color_left" value="<?= Html::encode((string) $team->color_left) ?>" class="form-control form-control-color w-100" style="height:2.25rem;max-width:none">
                            </div>
                            <div class="col-6">
                                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Right color') ?></label>
                                <input type="color" name="color_right" value="<?= Html::encode((string) $team->color_right) ?>" class="form-control form-control-color w-100" style="height:2.25rem;max-width:none">
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn btn-outline-gold btn-sm mt-1"><?= Yii::t('app', 'Save club') ?></button>
                            </div>
                        <?= Html::endForm() ?>
                    </div>
                <?php else: ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No team assigned.') ?></p>
                <?php endif; ?>
            </div>
        </div>

    </div><!-- /row -->

    <!-- SIP-0237: reputation + rivalries moved to /user/profile -->
    <?php if (false): ?>
    <div class="row g-4 mt-0">

        <!-- Reputazione -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h5 text-white mb-3"><i class="bi bi-award text-gold me-2"></i><?= Yii::t('app', 'Manager reputation') ?></h3>
                <?php if ($reputation): ?>
                    <?php
                    $tierColors = [
                        ManagerReputation::TIER_ELITE     => '#f59e0b',
                        ManagerReputation::TIER_RESPECTED => '#60a5fa',
                        ManagerReputation::TIER_RELIABLE  => '#4ade80',
                        ManagerReputation::TIER_RISING    => '#a78bfa',
                        ManagerReputation::TIER_UNKNOWN   => 'var(--text-secondary)',
                    ];
                    $tierColor = $tierColors[$reputation->tier] ?? 'var(--text-secondary)';
                    $scorePct  = max(0, min(100, (int) $reputation->score));
                    $total     = (int) $reputation->wins + (int) $reputation->draws + (int) $reputation->losses;
                    ?>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div style="font-size:2rem;font-weight:900;color:<?= $tierColor ?>;line-height:1"><?= $scorePct ?></div>
                        <div>
                            <div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em"><?= Yii::t('app', 'Score') ?></div>
                            <div style="font-size:.85rem;font-weight:700;color:<?= $tierColor ?>"><?= Html::encode(ucfirst((string) $reputation->tier)) ?></div>
                        </div>
                        <div style="flex:1">
                            <div style="background:rgba(255,255,255,.08);border-radius:4px;height:8px;overflow:hidden">
                                <div style="width:<?= $scorePct ?>%;height:100%;background:<?= $tierColor ?>;border-radius:4px;transition:width .4s"></div>
                            </div>
                        </div>
                    </div>
                    <div class="row g-2 text-center">
                        <?php foreach ([
                            [Yii::t('app', 'Played'),      $total,                       'var(--text-secondary)'],
                            [Yii::t('app', 'W'),           (int) $reputation->wins,       '#4ade80'],
                            [Yii::t('app', 'D'),           (int) $reputation->draws,      'var(--gold)'],
                            [Yii::t('app', 'L'),           (int) $reputation->losses,     '#f87171'],
                            [Yii::t('app', 'CS'),          (int) $reputation->clean_sheets, '#60a5fa'],
                            [Yii::t('app', 'Promotions'),  (int) $reputation->promotions, '#a78bfa'],
                        ] as [$label, $val, $color]): ?>
                            <div class="col-4 col-md-2">
                                <div style="background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.4rem;padding:.4rem .2rem">
                                    <div style="font-size:.95rem;font-weight:800;color:<?= $color ?>"><?= $val ?></div>
                                    <div style="font-size:.58rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.04em"><?= $label ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="text-muted-gm mb-0" style="font-size:.8rem"><?= Yii::t('app', 'No reputation data yet. Play more matches.') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Rivalità -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h5 text-white mb-3"><i class="bi bi-lightning-charge text-gold me-2"></i><?= Yii::t('app', 'Rivalries') ?></h3>

                <?php if (!empty($clubRivalries)): ?>
                    <div class="text-muted-gm mb-1" style="font-size:.62rem;text-transform:uppercase;letter-spacing:.07em"><?= Yii::t('app', 'Club rivalries') ?></div>
                    <?php foreach ($clubRivalries as $r): ?>
                        <div class="d-flex align-items-center justify-content-between mb-2 px-2 py-2 rounded-2" style="background:rgba(255,255,255,.04);border:1px solid var(--border)">
                            <div>
                                <span style="font-weight:700;font-size:.82rem;color:#fff"><?= Html::encode($r['opponent_name']) ?></span>
                                <span style="font-size:.65rem;color:var(--text-secondary);margin-left:.5rem"><?= $r['matches'] ?> <?= Yii::t('app', 'matches') ?> · <?= $r['goals'] ?> <?= Yii::t('app', 'goals') ?></span>
                            </div>
                            <div style="font-size:.72rem;font-weight:700;white-space:nowrap">
                                <span style="color:#4ade80"><?= $r['my_wins'] ?></span>
                                <span style="color:var(--text-secondary)"> - <?= $r['draws'] ?> - </span>
                                <span style="color:#f87171"><?= $r['opp_wins'] ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if (!empty($managerRivalries)): ?>
                    <div class="text-muted-gm mt-2 mb-1" style="font-size:.62rem;text-transform:uppercase;letter-spacing:.07em"><?= Yii::t('app', 'Manager rivalries') ?></div>
                    <?php foreach ($managerRivalries as $r): ?>
                        <div class="d-flex align-items-center justify-content-between mb-2 px-2 py-2 rounded-2" style="background:rgba(245,158,11,.05);border:1px solid rgba(245,158,11,.2)">
                            <div>
                                <span style="font-weight:700;font-size:.82rem;color:#fff"><?= Html::encode($r['opponent_name']) ?></span>
                                <span style="font-size:.65rem;color:var(--text-secondary);margin-left:.5rem"><?= $r['matches'] ?> <?= Yii::t('app', 'matches') ?> · <?= $r['goals'] ?> <?= Yii::t('app', 'goals') ?></span>
                            </div>
                            <div style="font-size:.72rem;font-weight:700;white-space:nowrap">
                                <span style="color:#4ade80"><?= $r['my_wins'] ?></span>
                                <span style="color:var(--text-secondary)"> - <?= $r['draws'] ?> - </span>
                                <span style="color:#f87171"><?= $r['opp_wins'] ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if (empty($clubRivalries) && empty($managerRivalries)): ?>
                    <p class="text-muted-gm mb-0" style="font-size:.8rem"><?= Yii::t('app', 'No rivalries yet. Play at least 2 matches against the same opponent.') ?></p>
                <?php endif; ?>
            </div>
        </div>

    </div><!-- /rivalry row -->
    <?php endif; ?>

    <!-- ── Settings: email + language ── -->
    <div class="gm-card mt-4">
        <h2 class="h5 text-white mb-3"><i class="bi bi-gear text-gold me-2"></i><?= Yii::t('app', 'Settings') ?></h2>
        <div class="row g-4">

            <!-- Email -->
            <div class="col-lg-6">
                <div class="small text-muted-gm fw-bold text-uppercase mb-2" style="letter-spacing:.05em"><?= Yii::t('app', 'Email') ?></div>
                <?= Html::beginForm(['/user/settings'], 'post', ['class' => 'd-flex gap-2']) ?>
                    <input type="hidden" name="_action" value="email">
                    <input type="email" name="email" value="<?= Html::encode((string) ($user->email ?? '')) ?>"
                           class="form-control form-control-sm flex-grow-1" placeholder="your@email.com"
                           style="<?= $inputStyle ?>" required>
                    <button type="submit" class="btn btn-outline-gold btn-sm flex-shrink-0"><?= Yii::t('app', 'Save') ?></button>
                <?= Html::endForm() ?>
                <?php if (!$user->email): ?>
                <div class="small text-warning mt-1"><i class="bi bi-exclamation-triangle me-1"></i><?= Yii::t('app', 'Set your email to enable password reset.') ?></div>
                <?php endif; ?>
            </div>

            <!-- Language -->
            <div class="col-lg-6">
                <div class="small text-muted-gm fw-bold text-uppercase mb-2" style="letter-spacing:.05em"><?= Yii::t('app', 'Language') ?></div>
                <?= Html::beginForm(['/user/settings'], 'post', ['class' => 'd-flex gap-2 align-items-center']) ?>
                    <select name="language" class="form-select form-select-sm" style="<?= $inputStyle ?>;min-width:160px">
                        <option value="it-IT" <?= ($user->language ?? 'it-IT') === 'it-IT' ? 'selected' : '' ?>>🇮🇹 Italiano</option>
                        <option value="en-US" <?= ($user->language ?? 'it-IT') === 'en-US' ? 'selected' : '' ?>>🇺🇸 English</option>
                    </select>
                    <button type="submit" class="btn btn-outline-gold btn-sm flex-shrink-0"><?= Yii::t('app', 'Save') ?></button>
                <?= Html::endForm() ?>
            </div>

            <!-- Timezone -->
            <div class="col-lg-6">
                <div class="small text-muted-gm fw-bold text-uppercase mb-2" style="letter-spacing:.05em"><?= Yii::t('app', 'Timezone') ?></div>
                <?= Html::beginForm(['/user/settings'], 'post', ['class' => 'd-flex gap-2 align-items-center']) ?>
                    <select name="timezone" class="form-select form-select-sm" style="<?= $inputStyle ?>;min-width:160px">
                        <?php $currentTz = $user->timezone ?? \app\components\UserTimezoneService::DEFAULT_TIMEZONE; ?>
                        <?php foreach (\app\components\UserTimezoneService::groupedTimezones() as $region => $zones): ?>
                            <optgroup label="<?= Html::encode($region) ?>">
                                <?php foreach ($zones as $tz): ?>
                                    <option value="<?= Html::encode($tz) ?>" <?= $tz === $currentTz ? 'selected' : '' ?>><?= Html::encode($tz) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-outline-gold btn-sm flex-shrink-0"><?= Yii::t('app', 'Save') ?></button>
                <?= Html::endForm() ?>
                <div class="small text-muted-gm mt-1"><?= Yii::t('app', 'Match times and dates are shown in this timezone.') ?></div>
            </div>

        </div>
    </div>

    <!-- ── Change password ── -->
    <div class="gm-card mt-4">
        <h2 class="h5 text-white mb-3"><i class="bi bi-lock text-gold me-2"></i><?= Yii::t('app', 'Change password') ?></h2>
        <?= Html::beginForm(['/user/change-password'], 'post', ['class' => 'row g-3']) ?>
            <div class="col-md-4">
                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Current password') ?></label>
                <input type="password" name="current_password" class="form-control" style="<?= $inputStyle ?>" required>
            </div>
            <div class="col-md-4">
                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'New password') ?></label>
                <input type="password" name="new_password" class="form-control" style="<?= $inputStyle ?>" minlength="6" required>
            </div>
            <div class="col-md-4">
                <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Confirm new password') ?></label>
                <input type="password" name="confirm_password" class="form-control" style="<?= $inputStyle ?>" required>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-outline-gold btn-sm"><?= Yii::t('app', 'Update password') ?></button>
            </div>
        <?= Html::endForm() ?>
    </div>

    <!-- ── Account deletion ── -->
    <div class="gm-card mt-4">
        <h2 class="h5 text-white mb-3"><i class="bi bi-exclamation-octagon text-danger me-2"></i><?= Yii::t('app', 'Account deletion') ?></h2>

        <?php if ($user->scheduled_deletion_at): ?>
            <?php if ($user->scheduled_deletion_reason === User::DELETION_REASON_USER_REQUEST): ?>
                <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-3 mb-0">
                    <div>
                        <?= Yii::t('app', 'You have requested account deletion. Your account will be deleted on {date}.', ['date' => date('d/m/Y', (int) $user->scheduled_deletion_at)]) ?>
                    </div>
                    <?= Html::beginForm(['/user/cancel-deletion'], 'post', ['class' => 'mb-0']) ?>
                        <button type="button" class="btn btn-outline-gold btn-sm"
                                onclick="window.gmConfirm('<?= Html::encode(Yii::t('app', 'Cancel the account deletion request?')) ?>').then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                            <?= Yii::t('app', 'Cancel request') ?>
                        </button>
                    <?= Html::endForm() ?>
                </div>
            <?php else: ?>
                <div class="alert alert-info mb-0">
                    <?= Yii::t('app', 'Your account is scheduled for automatic deletion due to inactivity on {date}. Logging in cancels this automatically.', ['date' => date('d/m/Y', (int) $user->scheduled_deletion_at)]) ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <p class="text-muted-gm small">
                <?= Yii::t('app', 'Requesting deletion starts a {days}-day grace period during which you can cancel. After that, your account and personal data will be removed or anonymized.', ['days' => AccountDeletionRequestService::graceDays()]) ?>
            </p>
            <?= Html::beginForm(['/user/request-deletion'], 'post', ['class' => 'row g-3', 'id' => 'frmRequestDeletion']) ?>
                <div class="col-12">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="confirm_delete" value="1" id="confirmDeleteCheck" required>
                        <label class="form-check-label text-muted-gm small" for="confirmDeleteCheck">
                            <?= Yii::t('app', 'I understand my account will be permanently deleted after the grace period.') ?>
                        </label>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Current password') ?></label>
                    <input type="password" name="current_password" class="form-control" style="<?= $inputStyle ?>" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label text-muted-gm small mb-1"><?= Yii::t('app', 'Type ELIMINA to confirm') ?></label>
                    <input type="text" name="confirm_text" class="form-control" style="<?= $inputStyle ?>" placeholder="ELIMINA" required>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button type="button" class="btn btn-outline-danger btn-sm w-100"
                            onclick="window.gmConfirm('<?= Html::encode(Yii::t('app', 'Your account will be deleted in {days} days unless you cancel the request. Continue?', ['days' => AccountDeletionRequestService::graceDays()])) ?>').then(function(ok){if(ok)document.getElementById('frmRequestDeletion').submit();})">
                        <?= Yii::t('app', 'Request account deletion') ?>
                    </button>
                </div>
            <?= Html::endForm() ?>
        <?php endif; ?>
    </div>

</div><!-- /user-profile -->

<?php if ($team !== null): ?>
<?php
/* ── Telegram Notifications ──────────────────────────────────────────── */
$tgToken  = trim((string) ($user->telegram_bot_token ?? ''));
$tgChatId = trim((string) ($user->telegram_chat_id   ?? ''));
$tgLinked = $tgToken !== '' && $tgChatId !== '';
$tgEnabled = (bool) ($user->telegram_enabled ?? true);
$tgGeneralCategories = [
    NewsItem::CAT_TRANSFER   => ['icon' => '💸', 'label' => Yii::t('app', 'Transfers')],
    NewsItem::CAT_STAFF      => ['icon' => '👨‍💼', 'label' => Yii::t('app', 'Staff')],
    NewsItem::CAT_FINANCE    => ['icon' => '💰', 'label' => Yii::t('app', 'Finance')],
    NewsItem::CAT_SYSTEM     => ['icon' => '⚙️', 'label' => Yii::t('app', 'System')],
];

$tgMatchCategories = [
    'league' => [
        'label' => Yii::t('app', 'League matches'),
        'items' => [
            'start'       => ['icon' => '⏰', 'label' => Yii::t('app', 'Kick-off')],
            'goals'       => ['icon' => '⚽', 'label' => Yii::t('app', 'Goals')],
            'injuries'    => ['icon' => '🏥', 'label' => Yii::t('app', 'Injuries')],
            'suspensions' => ['icon' => '🟥', 'label' => Yii::t('app', 'Suspensions')],
            'results'     => ['icon' => '🔔', 'label' => Yii::t('app', 'Half / full time')],
        ],
    ],
    'friendly' => [
        'label' => Yii::t('app', 'Friendlies'),
        'items' => [
            'start'       => ['icon' => '⏰', 'label' => Yii::t('app', 'Kick-off')],
            'goals'       => ['icon' => '⚽', 'label' => Yii::t('app', 'Goals')],
            'injuries'    => ['icon' => '🏥', 'label' => Yii::t('app', 'Injuries')],
            'suspensions' => ['icon' => '🟥', 'label' => Yii::t('app', 'Suspensions')],
            'results'     => ['icon' => '🔔', 'label' => Yii::t('app', 'Half / full time')],
        ],
    ],
    'youth' => [
        'label' => Yii::t('app', 'Primavera'),
        'items' => [
            'start'       => ['icon' => '⏰', 'label' => Yii::t('app', 'Kick-off')],
            'goals'       => ['icon' => '⚽', 'label' => Yii::t('app', 'Goals')],
            'injuries'    => ['icon' => '🏥', 'label' => Yii::t('app', 'Injuries')],
            'suspensions' => ['icon' => '🟥', 'label' => Yii::t('app', 'Suspensions')],
            'results'     => ['icon' => '🔔', 'label' => Yii::t('app', 'Half / full time')],
        ],
    ],
];
?>
<div class="gm-card mt-4"
     id="tg-root"
     data-csrf-param="<?= Html::encode(Yii::$app->request->csrfParam) ?>"
     data-csrf-token="<?= Html::encode(Yii::$app->request->getCsrfToken()) ?>"
     data-verify-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-verify'])) ?>"
     data-link-start-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-link-start'])) ?>"
     data-link-confirm-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-link-confirm'])) ?>"
     data-test-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-test'])) ?>"
     data-revoke-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-revoke'])) ?>"
     data-toggle-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-toggle'])) ?>"
     data-notify-prefs-url="<?= Html::encode(\yii\helpers\Url::to(['/user/telegram-notify-prefs'])) ?>"
     data-i18n="<?= Html::encode(Json::encode([
         'networkError' => Yii::t('app', 'Network error: {error}'),
         'show' => Yii::t('app', 'Show'),
         'hide' => Yii::t('app', 'Hide'),
         'enterToken' => Yii::t('app', 'Enter the token.'),
         'verifying' => Yii::t('app', 'Verifying...'),
         'botVerified' => Yii::t('app', 'Bot verified: @{username}'),
         'error' => Yii::t('app', 'Error'),
         'verifyFirst' => Yii::t('app', 'Verify the bot first.'),
         'generatingLink' => Yii::t('app', 'Generating link...'),
         'openStartConfirm' => Yii::t('app', 'Open the link, send /start to the bot, then click Confirm.'),
         'generateFirst' => Yii::t('app', 'Generate the link first.'),
         'findingChatId' => Yii::t('app', 'Looking for chat ID...'),
         'chatFound' => Yii::t('app', 'Chat ID found: {chatId}'),
         'chatNotFound' => Yii::t('app', 'Chat ID not found. Did you send /start to the bot?'),
         'sendingTest' => Yii::t('app', 'Sending test message...'),
         'testSent' => Yii::t('app', 'Message sent. Check Telegram.'),
         'sendFailed' => Yii::t('app', 'Send failed: {error}'),
         'revokeConfirm' => Yii::t('app', 'Revoke the Telegram connection?'),
         'active' => Yii::t('app', 'Active'),
         'disabled' => Yii::t('app', 'Disabled'),
     ])) ?>">

    <div class="d-flex align-items-center justify-content-between mb-3">
        <h2 class="h5 text-white mb-0"><i class="bi bi-telegram text-gold me-2"></i><?= Yii::t('app', 'Telegram notifications') ?></h2>
        <?php if ($tgLinked): ?>
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" id="tg-toggle" <?= $tgEnabled ? 'checked' : '' ?>>
            <label class="form-check-label text-muted-gm" for="tg-toggle"><?= $tgEnabled ? Yii::t('app', 'Active') : Yii::t('app', 'Disabled') ?></label>
        </div>
        <?php endif; ?>
    </div>

    <div class="text-muted-gm small mb-3 p-3 rounded-3" style="background:rgba(255,255,255,.03);border:1px solid var(--border)">
        <ol class="mb-0 ps-3" style="line-height:1.8">
            <li><?= Yii::t('app', 'Open Telegram') ?> → <code>@BotFather</code> → <code>/newbot</code> → <?= Yii::t('app', 'copy the API token') ?></li>
            <li><?= Yii::t('app', 'Paste the token and click') ?> <strong>1) <?= Yii::t('app', 'Verify') ?></strong></li>
            <li><?= Yii::t('app', 'Click') ?> <strong>2) <?= Yii::t('app', 'Generate link') ?></strong> → <strong><?= Yii::t('app', 'Open') ?></strong> → <?= Yii::t('app', 'send') ?> <code>/start</code> <?= Yii::t('app', 'to the bot') ?></li>
            <li><?= Yii::t('app', 'Click') ?> <strong>3) <?= Yii::t('app', 'Confirm') ?></strong> <?= Yii::t('app', 'to register the chat_id') ?></li>
            <li><?= Yii::t('app', 'Click') ?> <strong>4) <?= Yii::t('app', 'Test') ?></strong> <?= Yii::t('app', 'to verify receipt') ?></li>
        </ol>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-md-8">
            <label class="text-muted-gm small d-block mb-1"><?= Yii::t('app', 'Telegram bot token') ?></label>
            <div class="d-flex gap-2">
                <input type="password" id="tg-token" value="<?= Html::encode($tgToken) ?>"
                       class="form-control" style="background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem"
                       placeholder="123456:ABCDEF..." autocomplete="new-password">
                <button type="button" class="btn btn-outline-secondary btn-sm px-3" id="tg-token-show"><?= Yii::t('app', 'Show') ?></button>
            </div>
        </div>
        <div class="col-md-4">
            <label class="text-muted-gm small d-block mb-1"><?= Yii::t('app', 'Chat ID') ?></label>
            <input type="text" id="tg-chat-id" value="<?= Html::encode($tgChatId) ?>"
                   class="form-control" style="background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem"
                   placeholder="-1001234567890" readonly>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="tg-btn-verify">1) <?= Yii::t('app', 'Verify bot') ?></button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="tg-btn-link-start">2) <?= Yii::t('app', 'Generate link') ?></button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="tg-btn-confirm">3) <?= Yii::t('app', 'Confirm /start') ?></button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="tg-btn-test">4) <?= Yii::t('app', 'Test') ?></button>
        <?php if ($tgLinked): ?>
        <button type="button" class="btn btn-outline-danger btn-sm" id="tg-btn-revoke"><?= Yii::t('app', 'Revoke') ?></button>
        <?php endif; ?>
    </div>

    <div id="tg-link-wrap" style="display:none" class="mb-3">
        <label class="text-muted-gm small d-block mb-1"><?= Yii::t('app', 'One-time deep link') ?></label>
        <div class="d-flex gap-2">
            <input type="text" id="tg-deep-link" class="form-control"
                   style="background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem" readonly>
            <a href="#" id="tg-deep-link-open" class="btn btn-gold btn-sm px-3" target="_blank"><?= Yii::t('app', 'Open') ?></a>
        </div>
    </div>

    <div id="tg-status" class="text-muted-gm small">
        <?= $tgLinked
            ? '<span style="color:var(--accent-green)">✅ ' . Yii::t('app', 'Telegram connected') . ($tgEnabled ? ' ' . Yii::t('app', 'and active') : ' (' . Yii::t('app', 'notifications disabled') . ')') . '</span>'
            : Yii::t('app', 'Use the buttons above to connect your Telegram bot.') ?>
    </div>

    <?php if ($tgLinked): ?>
    <div class="mt-3 pt-3" style="border-top:1px solid var(--border)">
        <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'Notification types') ?></div>

        <div class="mb-3">
            <div class="text-muted-gm small mb-2"><?= Yii::t('app', 'General') ?></div>
            <div class="row g-2">
                <?php foreach ($tgGeneralCategories as $cat => $info):
                    $colName = 'tg_notify_' . $cat;
                    $active  = (bool) ($user->$colName ?? true);
                ?>
                <div class="col-6 col-md-3">
                    <div class="d-flex align-items-center justify-content-between px-2 py-2 rounded-2" style="background:rgba(255,255,255,.04);border:1px solid var(--border)">
                        <span class="small"><?= $info['icon'] ?> <?= Html::encode($info['label']) ?></span>
                        <label class="tg-pill-switch ms-2 mb-0">
                            <input type="checkbox" data-cat="<?= Html::encode($cat) ?>" <?= $active ? 'checked' : '' ?>>
                            <span class="tg-pill-track"><span class="tg-pill-thumb"></span></span>
                        </label>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="row g-3">
            <?php foreach ($tgMatchCategories as $scope => $scopeInfo): ?>
            <div class="col-12 col-lg-4">
                <div class="p-3 rounded-3" style="background:rgba(255,255,255,.03);border:1px solid var(--border)">
                    <div class="text-muted-gm small mb-2"><?= Html::encode($scopeInfo['label']) ?></div>
                    <div class="d-grid gap-2">
                        <?php foreach ($scopeInfo['items'] as $event => $info):
                            $cat = 'match_' . $scope . '_' . $event;
                            $active = (bool) ($user->$cat ?? true);
                        ?>
                        <div class="d-flex align-items-center justify-content-between px-2 py-2 rounded-2" style="background:rgba(255,255,255,.04);border:1px solid var(--border)">
                            <span class="small"><?= $info['icon'] ?> <?= Html::encode($info['label']) ?></span>
                            <label class="tg-pill-switch ms-2 mb-0">
                                <input type="checkbox" data-cat="<?= Html::encode($cat) ?>" <?= $active ? 'checked' : '' ?>>
                                <span class="tg-pill-track"><span class="tg-pill-thumb"></span></span>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php \app\assets\ProfileAsset::register($this); ?>
<?php endif; ?>
