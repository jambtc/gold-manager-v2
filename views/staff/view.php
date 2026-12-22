<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Staff[] $staff */
/** @var app\models\StaffMarket[] $market */
/** @var app\models\StaffHistory[] $history */
/** @var array<int, app\models\MarketBid> $pendingByCandidate */
/** @var array<int, array{bid: app\models\MarketBid, candidate: app\models\StaffMarket|null}> $pendingOffers */
/** @var app\models\MarketBid[] $resolvedBids */
/** @var int $currentSeason */

use app\assets\StaffViewAsset;
use app\models\Staff;
use app\components\UiIconHelper;
use yii\helpers\Html;

StaffViewAsset::register($this);

$this->title = Yii::t('app', 'Staff Management');
$this->params['breadcrumbs'][] = $this->title;

$roleLabel = static function (string $role): string {
    return match ($role) {
        Staff::ROLE_HEAD_COACH => Yii::t('app', 'Coach'),
        Staff::ROLE_ASSISTANT_COACH => Yii::t('app', 'Deputy'),
        Staff::ROLE_GOALKEEPING_COACH => Yii::t('app', 'GK Coach'),
        Staff::ROLE_DOCTOR => Yii::t('app', 'Doctor'),
        Staff::ROLE_FITNESS_COACH => Yii::t('app', 'Physiotherapist'),
        Staff::ROLE_SCOUT => Yii::t('app', 'Scout'),
        Staff::ROLE_MATCH_ANALYST => Yii::t('app', 'Match Analyst'),
        Staff::ROLE_YOUTH_COACH => Yii::t('app', 'Youth Coach'),
        default => $role,
    };
};
$roleIcon = static fn(string $role): string => UiIconHelper::renderStaffRoleIcon($role, 13);
$dotAttempts = static function (int $n): string {
    $full = str_repeat('●', max(0, min(4, $n)));
    $empty = str_repeat('○', max(0, 4 - max(0, min(4, $n))));
    return $full . $empty;
};
$detailTier = static fn(int $efficiency): int => Staff::efficiencyTier($efficiency);
$tierBadge = static function (int $efficiency) use ($detailTier): string {
    $tier = $detailTier($efficiency);
    return sprintf(
        '<span class="badge" style="background:rgba(245,158,11,.12);color:#fbbf24;font-size:.74rem">T%s</span>',
        $tier
    );
};
$staffWages = (int) array_sum(array_map(static fn($s) => (int) $s->salary, $staff));
$staffByRole = [];
foreach ($staff as $member) {
    $staffByRole[$member->role] = $member;
}
$orderedRoles = [
    Staff::ROLE_HEAD_COACH,
    Staff::ROLE_ASSISTANT_COACH,
    Staff::ROLE_GOALKEEPING_COACH,
    Staff::ROLE_DOCTOR,
    Staff::ROLE_FITNESS_COACH,
    Staff::ROLE_SCOUT,
    Staff::ROLE_MATCH_ANALYST,
    Staff::ROLE_YOUTH_COACH,
];
?>

<div class="staff-view">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Negotiate, hire, renew and manage your staff.') ?></p>
        </div>
        <div class="text-end">
            <small class="d-block text-muted-gm"><?= Yii::t('app', 'Staff wages / month') ?></small>
            <span class="h4 text-gold">€<?= number_format((int) round($staffWages / 12), 0, ',', '.') ?></span>
            <small class="d-block text-muted-gm">€<?= number_format($staffWages, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?></small>
        </div>
    </div>

    <?php
    // SIP-0307 lotto 8 (Club): contratti in scadenza e offerte d'asta vicine alla
    // chiusura diventano una zona dominante in cima, invece di un badge nella
    // card o un conto alla rovescia dentro la tabella del mercato.
    $expiringStaff = array_values(array_filter($staff, static fn($s) => $s->isExpiring($currentSeason)));
    $auctionClosingSoonSeconds = 3 * 3600;
    $closingSoonOffers = array_values(array_filter($pendingOffers, static function ($po) use ($auctionClosingSoonSeconds) {
        $cand = $po['candidate'];
        if (!$cand) {
            return false;
        }
        $remaining = (int) $cand->expires_at - time();
        return $remaining > 0 && $remaining <= $auctionClosingSoonSeconds;
    }));
    ?>
    <?php if (!empty($expiringStaff) || !empty($closingSoonOffers)): ?>
        <section class="staff-today">
            <h2><i class="bi bi-hourglass-split"></i> <?= Yii::t('app', 'Expiring contracts and auctions closing soon') ?></h2>
            <?php foreach ($expiringStaff as $member): ?>
                <div class="staff-today-row">
                    <div class="ic"><?= $roleIcon((string) $member->role) ?></div>
                    <div>
                        <h3>
                            <?= Html::encode((string) $member->name) ?>
                            <span class="badge staff-badge-expiring"><?= Yii::t('app', 'Expiring') ?></span>
                        </h3>
                        <div class="sub">
                            <?= Html::encode($roleLabel((string) $member->role)) ?> · <?= Yii::t('app', 'Eff.') ?> <?= (int) $member->efficiency ?> (T<?= $detailTier((int) $member->efficiency) ?>) · <?= Yii::t('app', 'End') ?>: S<?= (int) $member->contract_ends ?>
                        </div>
                    </div>
                    <div class="meta meta-wage">
                        <?= Yii::t('app', 'Wage') ?><strong>€<?= number_format((int) round((int) $member->salary / 12), 0, ',', '.') ?>/<?= Yii::t('app', 'mo') ?></strong>
                    </div>
                    <div class="act">
                        <?= Html::beginForm(['/staff/renew', 'id' => $member->id], 'post', ['class' => 'd-inline-flex gap-1 align-items-center']) ?>
                            <?= Html::hiddenInput('seasons', 2) ?>
                            <?= Html::submitButton('<i class="bi bi-arrow-repeat"></i> ' . Yii::t('app', 'Renew'), ['class' => 'btn btn-gold btn-sm text-nowrap', 'encode' => false]) ?>
                        <?= Html::endForm() ?>
                        <a class="btn btn-outline-secondary btn-sm js-staff-goto-card" href="#staff-card-<?= Html::encode((string) $member->role) ?>" data-card="staff-card-<?= Html::encode((string) $member->role) ?>"><?= Yii::t('app', 'Details') ?></a>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php foreach ($closingSoonOffers as $po):
                /** @var \app\models\MarketBid $bid */
                $bid = $po['bid'];
                $cand = $po['candidate'];
            ?>
                <div class="staff-today-row" data-expire-lock="order">
                    <div class="ic"><i class="bi bi-binoculars"></i></div>
                    <div>
                        <h3>
                            <?= Yii::t('app', 'Offer for {name}', ['name' => Html::encode((string) $cand->name)]) ?>
                            <span class="badge staff-badge-auction"><?= Yii::t('app', 'Auction') ?></span>
                        </h3>
                        <div class="sub">
                            <?= Html::encode($roleLabel((string) $cand->role)) ?> · <?= Yii::t('app', 'Your') ?>: €<?= number_format((int) $bid->bid_amount, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?>
                            · <span class="auction-countdown" data-expires="<?= (int) $cand->expires_at ?>" data-prefix="<?= Yii::t('app', 'scade tra ') ?>">--</span>
                        </div>
                    </div>
                    <div class="meta meta-request">
                        <?= Yii::t('app', 'Request') ?><strong>€<?= number_format((int) $cand->salary, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?></strong>
                    </div>
                    <div class="act">
                        <button type="button"
                                class="btn btn-gold btn-sm js-bid-open"
                                data-candidate="<?= Html::encode((string) $cand->name) ?>"
                                data-role="<?= Html::encode($roleLabel((string) $cand->role)) ?>"
                                data-action="<?= Html::encode(\yii\helpers\Url::to(['/staff/negotiate', 'id' => (int) $cand->id])) ?>"
                                data-ask="<?= (int) $cand->salary ?>"
                                data-current-bid="<?= (int) $bid->bid_amount ?>"
                                data-expires="<?= (int) $cand->expires_at ?>">
                            <i class="bi bi-pencil"></i> <?= Yii::t('app', 'Edit offer') ?>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <ul class="nav nav-tabs mb-4" id="staffTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="current-tab" data-bs-toggle="tab" data-bs-target="#current" type="button" role="tab">
                <?= Yii::t('app', 'Current Staff') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="market-tab" data-bs-toggle="tab" data-bs-target="#market" type="button" role="tab">
                <?= Yii::t('app', 'Staff Market') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="bids-tab" data-bs-toggle="tab" data-bs-target="#bids" type="button" role="tab">
                <?= Yii::t('app', 'My bids') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="history-tab" data-bs-toggle="tab" data-bs-target="#history" type="button" role="tab">
                <?= Yii::t('app', 'History') ?>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade show active" id="current" role="tabpanel" aria-labelledby="current-tab">
            <div class="row g-3">
                <?php foreach ($orderedRoles as $role):
                    $member = $staffByRole[$role] ?? null;
                ?>
                    <div class="col-lg-6">
                        <div class="gm-card h-100" id="staff-card-<?= Html::encode($role) ?>">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <div>
                                    <div class="fw-bold text-white">
                                        <span class="text-gold me-1"><?= $roleIcon($role) ?></span>
                                        <?= Html::encode($roleLabel($role)) ?>
                                    </div>
                                    <div class="text-muted-gm small">
                                        <?php if ($member): ?>
                                            <?php if (!empty($member->nationality)): ?><?= UiIconHelper::flagImg((string)$member->nationality, 14) ?> <?php endif; ?><?= Html::encode((string) $member->name) ?>
                                        <?php else: ?><?= Yii::t('app', 'None') ?><?php endif; ?>
                                    </div>
                                </div>
                                <div class="text-end">
                                    <?php if ($member): ?>
                                        <div class="text-gold fw-bold"><?= Yii::t('app', 'Eff.') ?> <?= (int) $member->efficiency ?> <?= $tierBadge((int) $member->efficiency) ?></div>
                                        <div class="text-muted-gm" style="font-size:.72rem">
                                            <?= Yii::t('app', 'End') ?>: S<?= (int) $member->contract_ends ?>
                                            <?php if ($member->isExpiring($currentSeason)): ?>
                                                <span class="badge staff-badge-expiring"><?= Yii::t('app', 'Expiring') ?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-muted-gm small"><?= Yii::t('app', 'No contract') ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($member): ?>
                                <div class="small text-muted-gm mb-3">
                                    <?= Yii::t('app', 'Skills') ?> <?= (int) $member->ability ?> · <?= Yii::t('app', 'Motivation') ?> <?= (int) $member->motivation ?> · <?= Yii::t('app', 'Experience') ?> <?= (int) $member->experience ?>
                                    <?php if ($role === Staff::ROLE_HEAD_COACH && !empty($member->playing_style)): ?>
                                        <span class="ms-2 badge" style="font-size:.72rem;background:<?= Staff::styleColor((string) $member->playing_style) ?>20;color:<?= Staff::styleColor((string) $member->playing_style) ?>;border:1px solid <?= Staff::styleColor((string) $member->playing_style) ?>40" title="<?= Html::encode(Staff::styleLabel((string) $member->playing_style)) ?>"><?= Staff::styleIcon((string) $member->playing_style) ?> <?= Staff::styleLabel((string) $member->playing_style) ?></span>
                                    <?php endif; ?>
                                    <?php if ($role === Staff::ROLE_HEAD_COACH && !empty($member->trait)): ?>
                                        <span class="ms-1 badge" style="font-size:.72rem;background:rgba(245,158,11,.14);color:var(--gold);border:1px solid rgba(245,158,11,.35)" title="<?= Html::encode(Staff::traitDescription((string) $member->trait)) ?>">★ <?= Html::encode(Staff::traitLabel((string) $member->trait)) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($role === Staff::ROLE_HEAD_COACH && (string) ($member->trait ?? '') === Staff::TRAIT_MOTIVATOR): ?>
                                    <div class="mt-2">
                                        <?php if ((int) $team->coach_motivator_cd === 0): ?>
                                            <?= Html::beginForm(['/team/coach-motivator'], 'post') ?>
                                                <?= Html::submitButton('<i class="bi bi-megaphone me-1"></i>' . Yii::t('app', 'Motivate the squad'), ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
                                            <?= Html::endForm() ?>
                                        <?php else: ?>
                                            <span class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'On cooldown: {n} game(s) left.', ['n' => (int) $team->coach_motivator_cd]) ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php $proFee = $member->currentTerminationFee($currentSeason) ?>
                                <div class="d-flex justify-content-between align-items-center">
                                    <div class="small">
                                        <span class="text-muted-gm"><?= Yii::t('app', 'Wage') ?>:</span>
                                        <span class="text-white fw-bold">€<?= number_format((int) round((int) $member->salary / 12), 0, ',', '.') ?>/<?= Yii::t('app', 'mo') ?></span>
                                        <span class="text-muted-gm" style="font-size:.72rem">(€<?= number_format((int) $member->salary, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?>)</span>
                                        <?php if ($proFee > 0): ?>
                                        <br><span class="text-muted-gm" style="font-size:.70rem"><?= Yii::t('app', 'Term. fee') ?>: <span class="text-warning">€<?= number_format($proFee, 0, ',', '.') ?></span></span>
                                        <?php endif ?>
                                    </div>
                                    <div class="d-flex gap-1 align-items-center">
                                        <!-- SIP-0252: rinnovo contratto staff (in stile giocatori). -->
                                        <?= Html::beginForm(['/staff/renew', 'id' => $member->id], 'post', ['class' => 'd-inline-flex gap-1 align-items-center']) ?>
                                            <?= Html::dropDownList('seasons', 2, [1 => '1', 2 => '2', 3 => '3'], ['class' => 'form-select form-select-sm', 'style' => 'width:auto', 'title' => Yii::t('app', 'Seasons')]) ?>
                                            <?= Html::submitButton('<i class="bi bi-arrow-repeat"></i> ' . Yii::t('app', 'Renew'), ['class' => 'btn btn-outline-gold btn-sm text-nowrap', 'encode' => false]) ?>
                                        <?= Html::endForm() ?>
                                        <?= Html::beginForm(['/staff/fire', 'id' => $member->id], 'post', ['class' => 'd-inline']) ?>
                                            <button type="button"
                                                    class="btn btn-outline-danger btn-sm"
                                                    onclick="window.gmConfirm(<?= Html::encode(json_encode(Yii::t('app', 'Fire {name}? Termination fee: €{fee}', ['name' => $member->name, 'fee' => number_format($proFee, 0, ',', '.')]))) ?>).then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                                                <?= Yii::t('app', 'Fire') ?>
                                            </button>
                                        <?= Html::endForm() ?>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="text-muted-gm small mb-3"><?= Yii::t('app', 'Assign a') ?> <?= strtolower($roleLabel($role)) ?> <?= Yii::t('app', 'from the market') ?>.</div>
                                <a class="btn btn-outline-gold btn-sm" href="#" onclick="document.getElementById('market-tab').click();return false;"><?= Yii::t('app', 'Go to market') ?></a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="market" role="tabpanel" aria-labelledby="market-tab">
            <?php if (empty($market)): ?>
                <div class="gm-card text-muted-gm"><?= Yii::t('app', 'No candidates available.') ?></div>
            <?php else: ?>
                <div class="gm-card p-0 overflow-hidden">
                    <div class="table-responsive">
                        <table class="table-gm w-100 mb-0">
                            <thead>
                                <tr>
                                    <th><?= Yii::t('app', 'Candidate') ?></th>
                                    <th><?= Yii::t('app', 'Role') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Ab') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Exp') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Mot') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Eff.') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Tier') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Sea.') ?></th>
                                    <th><?= Yii::t('app', 'Expiry') ?></th>
                                    <th class="text-end"><?= Yii::t('app', 'Request') ?> (€/<?= Yii::t('app', 'yr') ?>)</th>
                                    <th class="text-end"><?= Yii::t('app', 'Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($market as $cand): ?>
                                <?php $pendingBid = $pendingByCandidate[(int) $cand->id] ?? null; ?>
                                <tr<?= ((int) $cand->expires_at > 0) ? ' data-expire-lock="order"' : '' ?>>
                                    <td>
                                        <div class="fw-bold text-white"><?php if (!empty($cand->nationality)): ?><?= UiIconHelper::flagImg((string)$cand->nationality, 14) ?> <?php endif; ?><?= Html::encode((string) $cand->name) ?></div>
                                        <div class="text-muted-gm small"><?= Yii::t('app', 'Attempts') ?>: <span class="text-gold fw-bold"><?= $dotAttempts((int) $cand->negotiations) ?></span></div>
                                    </td>
                                    <td>
                                        <span class="me-1 text-gold"><?= $roleIcon((string) $cand->role) ?></span>
                                        <?= Html::encode($roleLabel((string) $cand->role)) ?>
                                        <?php if ((string) $cand->role === Staff::ROLE_HEAD_COACH && !empty($cand->playing_style)): ?>
                                            <span class="badge ms-1" style="font-size:.72rem;background:<?= Staff::styleColor((string) $cand->playing_style) ?>20;color:<?= Staff::styleColor((string) $cand->playing_style) ?>;border:1px solid <?= Staff::styleColor((string) $cand->playing_style) ?>40" title="<?= Html::encode(Staff::styleLabel((string) $cand->playing_style)) ?>"><?= Staff::styleIcon((string) $cand->playing_style) ?> <?= Staff::styleLabel((string) $cand->playing_style) ?></span>
                                        <?php endif; ?>
                                        <?php if ((string) $cand->role === Staff::ROLE_HEAD_COACH && !empty($cand->trait)): ?>
                                            <span class="badge ms-1" style="font-size:.72rem;background:rgba(245,158,11,.14);color:var(--gold);border:1px solid rgba(245,158,11,.35)" title="<?= Html::encode(Staff::traitDescription((string) $cand->trait)) ?>">★ <?= Html::encode(Staff::traitLabel((string) $cand->trait)) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center"><?= (int) $cand->ability ?></td>
                                    <td class="text-center"><?= (int) $cand->experience ?></td>
                                    <td class="text-center"><?= (int) $cand->motivation ?></td>
                                    <td class="text-center text-gold fw-bold"><?= number_format($cand->getEfficiencyPreview(), 1) ?></td>
                                    <td class="text-center"><?= $tierBadge((int) round($cand->getEfficiencyPreview())) ?></td>
                                    <td class="text-center"><?= (int) $cand->contract_length ?></td>
                                    <td>
                                        <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'expires') ?> <?= date('d/m/Y H:i', (int) $cand->expires_at) ?></div>
                                        <div class="auction-countdown text-warning" data-expires="<?= (int) $cand->expires_at ?>" data-prefix="<?= Yii::t('app', 'tra ') ?>" data-expire-lock="order">--</div>
                                        <?php if ($pendingBid): ?>
                                            <div class="text-warning" style="font-size:.72rem">
                                                <?= Yii::t('app', 'Your') ?>: €<?= number_format((int) $pendingBid->bid_amount, 0, ',', '.') ?>
                                                · <span class="auction-countdown" data-expires="<?= (int) $pendingBid->expires_at ?>" data-prefix="<?= Yii::t('app', 'scade tra ') ?>">--</span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-white fw-bold">€<?= number_format((int) $cand->salary, 0, ',', '.') ?></td>
                                    <td class="text-end">
                                        <button type="button"
                                                class="btn btn-gold btn-sm js-bid-open"
                                                data-candidate="<?= Html::encode((string) $cand->name) ?>"
                                                data-role="<?= Html::encode($roleLabel((string) $cand->role)) ?>"
                                                data-action="<?= Html::encode(\yii\helpers\Url::to(['/staff/negotiate', 'id' => (int) $cand->id])) ?>"
                                                data-ask="<?= (int) $cand->salary ?>"
                                                data-current-bid="<?= $pendingBid ? (int) $pendingBid->bid_amount : 0 ?>"
                                                data-expires="<?= (int) $cand->expires_at ?>">
                                            <?= $pendingBid ? Yii::t('app', 'Edit offer') : Yii::t('app', 'Bid') ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

        </div>

        <div class="tab-pane fade" id="bids" role="tabpanel" aria-labelledby="bids-tab">
            <?php if (empty($pendingOffers) && empty($resolvedBids)): ?>
                <div class="gm-card text-muted-gm"><?= Yii::t('app', 'No bids yet.') ?></div>
            <?php else: ?>
            <div class="gm-card">
                <?php foreach ($pendingOffers as $po):
                    /** @var \app\models\MarketBid $bid */
                    $bid = $po['bid'];
                    $cand = $po['candidate'];
                    $candName = $cand?->name ?: Yii::t('app', 'Auction #{id}', ['id' => (int) $bid->market_ref_id]);
                ?>
                <div class="d-flex justify-content-between align-items-center py-2 border-bottom" style="border-color:var(--border)!important">
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <?php if ($cand): ?>
                                <span class="text-gold"><?= $roleIcon((string) $cand->role) ?></span>
                                <span class="text-white small fw-bold"><?= Html::encode($candName) ?></span>
                                <span class="text-muted-gm small">(<?= Html::encode($roleLabel((string) $cand->role)) ?>)</span>
                            <?php else: ?>
                                <span class="text-white small fw-bold"><?= Html::encode($candName) ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="text-muted-gm" style="font-size:.72rem">
                            <?= Yii::t('app', 'Your bid') ?>: <span class="text-warning fw-bold">€<?= number_format((int) $bid->bid_amount, 0, ',', '.') ?></span>
                            <?php if (!$cand): ?>
                                <br>
                                <span class="text-warning"><?= Yii::t('app', 'Auction source no longer visible. Result pending resolution.') ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($cand && (int) $cand->expires_at > time()): ?>
                        <span class="auction-countdown text-warning" data-expires="<?= (int) $cand->expires_at ?>" data-prefix="<?= Yii::t('app', 'tra ') ?>">--</span>
                    <?php else: ?>
                        <span class="badge" style="background:rgba(251,191,36,.15);color:#fbbf24"><?= Yii::t('app', 'Auction expired, result pending') ?></span>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php foreach ($resolvedBids as $bid): ?>
                <div class="d-flex justify-content-between align-items-center py-2 border-bottom" style="border-color:var(--border)!important">
                    <div class="small">
                        <?php if ($bid->status === \app\models\MarketBid::STATUS_WON): ?>
                            <span class="badge" style="background:rgba(52,211,153,.15);color:#34d399">✅ <?= Yii::t('app', 'Won') ?></span>
                        <?php else: ?>
                            <span class="badge" style="background:rgba(248,113,113,.15);color:#f87171">❌ <?= Yii::t('app', 'Lost') ?></span>
                        <?php endif; ?>
                        <span class="text-white ms-2"><?= Html::encode((string) ($bid->result_note ?? '')) ?></span>
                    </div>
                    <div class="text-muted-gm" style="font-size:.72rem">
                        <?= $bid->resolved_at ? date('d/m H:i', (int) $bid->resolved_at) : '' ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="tab-pane fade" id="history" role="tabpanel" aria-labelledby="history-tab">
            <?php if (empty($history)): ?>
                <div class="gm-card text-muted-gm"><?= Yii::t('app', 'Staff history empty.') ?></div>
            <?php else: ?>
                <div class="gm-card">
                    <div class="table-responsive">
                        <table class="table-gm w-100 mb-0">
                            <?php
                            $reasonBadge = static function (string $reason): string {
                                return match ($reason) {
                                    'hired'   => '<span class="badge" style="background:rgba(34,197,94,.15);color:#22c55e;font-size:.72rem">↗ ' . Yii::t('app', 'Hired') . '</span>',
                                    'fired'   => '<span class="badge" style="background:rgba(239,68,68,.12);color:#ef4444;font-size:.72rem">↙ ' . Yii::t('app', 'Fired') . '</span>',
                                    'expired' => '<span class="badge" style="background:rgba(156,163,175,.10);color:#9ca3af;font-size:.72rem">⏱ ' . Yii::t('app', 'Expired') . '</span>',
                                    default   => Html::encode($reason),
                                };
                            };
                            ?>
                            <thead>
                                <tr>
                                    <th><?= Yii::t('app', 'Name') ?></th>
                                    <th><?= Yii::t('app', 'Role') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Eff.') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Season') ?></th>
                                    <th class="text-end"><?= Yii::t('app', 'Event') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($history as $row): ?>
                                <tr>
                                    <td><?= Html::encode((string) $row->name) ?></td>
                                    <td><?= Html::encode($roleLabel((string) $row->role)) ?></td>
                                    <td class="text-center text-gold fw-bold"><?= (int) $row->efficiency ?></td>
                                    <td class="text-center"><?= $tierBadge((int) $row->efficiency) ?></td>
                                    <td class="text-center text-muted-gm">S<?= (int) $row->left_season ?></td>
                                    <td class="text-end"><?= $reasonBadge((string) $row->left_reason) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="staffBidModal" tabindex="-1"
     aria-labelledby="staffBidModalLabel" aria-hidden="true"
     data-expired-text="<?= Html::encode(Yii::t('app', 'expired')) ?>">
    <div class="modal-dialog modal-sm">
        <div class="modal-content" style="background:#1a2235;border:1px solid var(--border)">
            <div class="modal-header border-0 pb-0">
                <div>
                    <h5 class="modal-title text-white mb-0" id="staffBidModalLabel">—</h5>
                    <div class="text-muted-gm" style="font-size:.72rem" id="staffBidModalRole"></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="staffBidModalForm" method="post">
                <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->csrfToken ?>">
                <input type="hidden" name="offered_fee" id="staffBidModalFee" value="0">
                <input type="hidden" name="contract_length" id="staffBidModalContractLength" value="1">
                <div class="modal-body pt-3">
                    <div class="d-flex justify-content-between mb-3 pb-2" style="border-bottom:1px solid var(--border)">
                        <div>
                            <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Base salary requested') ?> (€/<?= Yii::t('app', 'yr') ?>)</div>
                            <div class="text-gold fw-bold fs-5" id="staffBidModalAsk">—</div>
                        </div>
                        <div id="staffBidModalCurrentWrap" style="display:none;text-align:right">
                            <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Your current offer') ?> (€/<?= Yii::t('app', 'yr') ?>)</div>
                            <div class="text-warning fw-bold fs-5" id="staffBidModalCurrent">—</div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Contract duration') ?></div>
                        <div class="btn-group w-100" id="staffContractLengthGroup">
                            <button type="button" class="btn btn-gold btn-sm js-contract-len" data-len="1" data-discount="1.00">1 <?= Yii::t('app', 'season') ?></button>
                            <button type="button" class="btn btn-outline-secondary btn-sm js-contract-len" data-len="2" data-discount="0.90">2 <?= Yii::t('app', 'seasons') ?> <span class="text-success small">−10%</span></button>
                            <button type="button" class="btn btn-outline-secondary btn-sm js-contract-len" data-len="3" data-discount="0.82">3 <?= Yii::t('app', 'seasons') ?> <span class="text-success small">−18%</span></button>
                        </div>
                    </div>

                    <label class="text-muted-gm small d-block mb-1" for="staffBidModalAmount"><?= Yii::t('app', 'Your offer (€/year)') ?></label>
                    <input type="number" id="staffBidModalAmount" min="1" step="1000" value="0"
                           class="form-control bg-dark text-white border-secondary">

                    <div class="d-flex justify-content-between mt-2" style="font-size:.72rem;color:var(--text-secondary)">
                        <span><?= Yii::t('app', 'Est. termination fee') ?>: <span id="staffBidFeePreview" class="text-warning">—</span></span>
                        <span><?= Yii::t('app', 'Total') ?>: <span id="staffBidTotalPreview" class="text-gold">—</span></span>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0 gap-1">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                    <button type="button" class="btn btn-outline-gold btn-sm" id="staffBidRaise15">+15%</button>
                    <button type="button" class="btn btn-gold btn-sm" id="staffBidModalConfirm"><?= Yii::t('app', 'Confirm') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- JS in web/bundles/staff/view.js via StaffViewAsset -->
