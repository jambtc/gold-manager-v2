<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\BankLoan[] $activeLoans */
/** @var app\models\BankLoan[] $defaultedLoans */
/** @var app\models\BankLoanOffer[] $pendingOffers */
/** @var array<int, array{type:string,id:int,label:string,market_value:int,bank_value:int,mortgaged:bool}> $assets */
/** @var int $creditRating */
/** @var int $weeklyDebt */
/** @var float $dscr */
/** @var int $totalDebt */
/** @var int $activeCount */

use app\assets\BankIndexAsset;
use app\models\BankLoan;
use yii\helpers\Html;

BankIndexAsset::register($this);

$this->title = Yii::t('app', 'Club Bank');
$this->params['breadcrumbs'][] = $this->title;

$canRequest = $activeCount < BankLoan::MAX_ACTIVE_LOANS;
$freeAssets = array_filter($assets, static fn (array $a) => !$a['mortgaged']);

$ratingColor = $creditRating >= 70 ? 'success' : ($creditRating >= 40 ? 'warning' : 'danger');
$dscrColor   = $dscr >= 1.2 ? 'success' : ($dscr >= 0.8 ? 'warning' : 'danger');

// SIP-0307 lotto 7: the pending offer closest to expiry is surfaced as the
// dominant zone above the tabs (it has a real deadline). Same data and same
// accept/reject forms as the Pending Offers tab, which stays unchanged.
$featuredOffer = null;
if (!empty($pendingOffers)) {
    $byExpiry = $pendingOffers;
    usort($byExpiry, static fn ($a, $b) => (int) $a->expires_at <=> (int) $b->expires_at);
    $featuredOffer = $byExpiry[0];
}
?>

<div class="bank-index">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0">🏦 <?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Apply for loans, manage repayments, and monitor your club finances.') ?></p>
        </div>
        <div class="text-end text-gold">
            <small class="d-block text-muted-gm"><?= Yii::t('app', 'Budget') ?></small>
            <span class="h4">€<?= number_format((int) $team->budget, 0, ',', '.') ?></span>
        </div>
    </div>

    <?php if ($featuredOffer !== null): ?>
        <?php
        $featuredDaysLeft = max(1, (int) ceil(((int) $featuredOffer->expires_at - time()) / 86400));
        $otherOffers = count($pendingOffers) - 1;
        ?>
        <section class="bank-today mb-4">
            <h2 class="bank-today-title">
                <i class="bi bi-hourglass-split me-1"></i><?= Yii::t('app', 'Pending offer, expires on {date}', ['date' => date('d/m/Y', (int) $featuredOffer->expires_at)]) ?>
            </h2>
            <div class="bank-offer">
                <div>
                    <div class="bank-offer-name"><?= Html::encode($featuredOffer->bank->name ?? '?') ?></div>
                    <div class="bank-offer-type"><?= Html::encode($featuredOffer->bank !== null ? $featuredOffer->bank->typeLabel() : '') ?></div>
                    <div class="bank-offer-expires">
                        <i class="bi bi-clock-history me-1"></i><?= Yii::t('app', 'Expires in {n, plural, one{# day} other{# days}}', ['n' => $featuredDaysLeft]) ?>
                    </div>
                    <?php if ($otherOffers > 0): ?>
                        <div class="bank-offer-more"><?= Yii::t('app', '{n, plural, one{# more offer} other{# more offers}} in the Pending Offers tab.', ['n' => $otherOffers]) ?></div>
                    <?php endif ?>
                </div>
                <dl class="bank-offer-details">
                    <dt><?= Yii::t('app', 'Amount') ?></dt><dd class="text-gold">€<?= number_format((int) $featuredOffer->approved_amount, 0, ',', '.') ?></dd>
                    <dt><?= Yii::t('app', 'Rate') ?></dt><dd><?= number_format($featuredOffer->nominal_annual_rate * 100, 2) ?>%</dd>
                    <dt><?= Yii::t('app', 'Weekly payment') ?></dt><dd class="text-warning">€<?= number_format((int) $featuredOffer->weekly_payment, 0, ',', '.') ?></dd>
                    <dt><?= Yii::t('app', 'Term') ?></dt><dd><?= $featuredOffer->term_weeks ?> <?= Yii::t('app', 'weeks') ?></dd>
                    <dt><?= Yii::t('app', 'Fee') ?></dt><dd>€<?= number_format((int) $featuredOffer->origination_fee, 0, ',', '.') ?></dd>
                    <dt><?= Yii::t('app', 'Net received') ?></dt><dd class="text-success">€<?= number_format((int) $featuredOffer->approved_amount - (int) $featuredOffer->origination_fee, 0, ',', '.') ?></dd>
                    <dt><?= Yii::t('app', 'LTV') ?></dt><dd><?= number_format($featuredOffer->ltv * 100, 1) ?>%</dd>
                    <dt><?= Yii::t('app', 'Collateral') ?></dt><dd><?= Html::encode($featuredOffer->collateral_label ?? '-') ?></dd>
                </dl>
                <div class="bank-offer-actions">
                    <?= Html::beginForm(['/bank/accept'], 'post') ?>
                        <?= Html::hiddenInput('offer_id', $featuredOffer->id) ?>
                        <?= Html::submitButton('<i class="bi bi-check2 me-1"></i>' . Yii::t('app', 'Accept'), ['class' => 'btn btn-gold w-100']) ?>
                    <?= Html::endForm() ?>
                    <?= Html::beginForm(['/bank/reject'], 'post') ?>
                        <?= Html::hiddenInput('offer_id', $featuredOffer->id) ?>
                        <?= Html::submitButton(Yii::t('app', 'Reject'), ['class' => 'btn btn-outline-secondary w-100']) ?>
                    <?= Html::endForm() ?>
                </div>
            </div>
        </section>
    <?php endif ?>

    <!-- Credit summary strip -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="gm-card text-center py-3">
                <div class="small text-muted-gm"><?= Yii::t('app', 'Credit Rating') ?></div>
                <div class="h3 text-<?= $ratingColor ?>"><?= $creditRating ?>/100</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="gm-card text-center py-3">
                <div class="small text-muted-gm"><?= Yii::t('app', 'Weekly Debt') ?></div>
                <div class="h3 <?= $weeklyDebt > 0 ? 'text-warning' : 'text-muted-gm' ?>">€<?= number_format($weeklyDebt, 0, ',', '.') ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="gm-card text-center py-3">
                <div class="small text-muted-gm"><?= Yii::t('app', 'DSCR') ?></div>
                <div class="h3 text-<?= $dscrColor ?>"><?= number_format($dscr, 2) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="gm-card text-center py-3">
                <div class="small text-muted-gm"><?= Yii::t('app', 'Total Debt') ?></div>
                <div class="h3 <?= $totalDebt > 0 ? 'text-danger' : 'text-muted-gm' ?>">€<?= number_format($totalDebt, 0, ',', '.') ?></div>
            </div>
        </div>
    </div>

    <ul class="nav nav-tabs mb-4" id="bankTabs">
        <li class="nav-item">
            <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-loans" type="button">
                <?= Yii::t('app', 'Active Loans') ?>
                <?php if ($activeCount > 0): ?>
                    <span class="badge bg-warning text-dark ms-1"><?= $activeCount ?></span>
                <?php endif ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link<?= !empty($pendingOffers) ? '' : '' ?>" data-bs-toggle="tab" data-bs-target="#tab-offers" id="offersTab" type="button">
                <?= Yii::t('app', 'Pending Offers') ?>
                <?php if (!empty($pendingOffers)): ?>
                    <span class="badge bg-gold text-dark ms-1"><?= count($pendingOffers) ?></span>
                <?php endif ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-request" type="button">
                <?= Yii::t('app', 'Request Loan') ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-calc" type="button">
                <?= Yii::t('app', 'Calculator') ?>
            </button>
        </li>
    </ul>

    <div class="tab-content">

        <!-- ═══ ACTIVE LOANS ════════════════════════════════════════ -->
        <div class="tab-pane fade show active" id="tab-loans">
            <?php if (empty($activeLoans)): ?>
                <div class="gm-card text-center py-5 text-muted-gm">
                    <?= Yii::t('app', 'No active loans. Use the Request Loan tab to apply.') ?>
                </div>
            <?php else: ?>
                <?php foreach ($activeLoans as $loan): ?>
                    <?php
                    $progress = $loan->term_weeks > 0 ? min(100, (int) ($loan->installments_paid / $loan->term_weeks * 100)) : 0;
                    $col = $loan->collaterals[0] ?? null;
                    ?>
                    <div class="gm-card mb-3">
                        <div class="row align-items-center">
                            <div class="col-md-4">
                                <div class="fw-bold text-white"><?= Html::encode($loan->bank->name ?? '?') ?></div>
                                <div class="small text-muted-gm"><?= Html::encode(ucfirst((string) $loan->purpose)) ?></div>
                            </div>
                            <div class="col-md-5">
                                <div class="d-flex justify-content-between small text-muted-gm mb-1">
                                    <span><?= Yii::t('app', 'Repaid') ?> <?= $loan->installments_paid ?>/<?= $loan->term_weeks ?></span>
                                    <span>€<?= number_format((int) $loan->remaining_principal, 0, ',', '.') ?> <?= Yii::t('app', 'remaining') ?></span>
                                </div>
                                <div class="progress" style="height:6px">
                                    <div class="progress-bar bg-success" style="width:<?= $progress ?>%"></div>
                                </div>
                                <?php if ($loan->missed_installments > 0): ?>
                                    <div class="small text-warning mt-1">⚠️ <?= $loan->missed_installments ?> <?= Yii::t('app', 'missed') ?></div>
                                <?php endif ?>
                            </div>
                            <div class="col-md-3 text-end">
                                <div class="text-gold fw-bold">€<?= number_format((int) $loan->weekly_payment, 0, ',', '.') ?>/<?= Yii::t('app', 'wk') ?></div>
                                <div class="small text-muted-gm"><?= number_format($loan->nominal_annual_rate * 100, 1) ?>% <?= Yii::t('app', 'p.a.') ?></div>
                                <?php if ($col): ?>
                                    <div class="small text-muted-gm">🏠 <?= Html::encode($col->asset_label) ?></div>
                                <?php endif ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach ?>
            <?php endif ?>

            <?php if (!empty($defaultedLoans)): ?>
                <h5 class="text-danger mt-4"><?= Yii::t('app', 'Defaulted Loans') ?></h5>
                <?php foreach ($defaultedLoans as $loan): ?>
                    <div class="gm-card mb-2 border border-danger">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="fw-bold text-danger"><?= Html::encode($loan->bank->name ?? '?') ?></div>
                                <div class="small text-muted-gm">€<?= number_format((int) $loan->remaining_principal, 0, ',', '.') ?> <?= Yii::t('app', 'at default') ?></div>
                            </div>
                            <div class="small text-muted-gm">
                                <?= date('d/m/Y', (int) $loan->defaulted_at) ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach ?>
            <?php endif ?>
        </div>

        <!-- ═══ PENDING OFFERS ═══════════════════════════════════════ -->
        <div class="tab-pane fade" id="tab-offers">
            <?php if (empty($pendingOffers)): ?>
                <div class="gm-card text-center py-5 text-muted-gm">
                    <?= Yii::t('app', 'No pending offers. Request a loan to get offers from the banks.') ?>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($pendingOffers as $offer): ?>
                        <div class="col-md-6">
                            <div class="gm-card h-100">
                                <div class="d-flex justify-content-between mb-2">
                                    <div>
                                        <div class="fw-bold text-white"><?= Html::encode($offer->bank->name ?? '?') ?></div>
                                        <div class="small text-muted-gm"><?= Html::encode($offer->bank->typeLabel()) ?></div>
                                    </div>
                                    <div class="text-end">
                                        <div class="text-gold fw-bold">€<?= number_format((int) $offer->approved_amount, 0, ',', '.') ?></div>
                                        <div class="small text-muted-gm"><?= Yii::t('app', 'approved') ?></div>
                                    </div>
                                </div>
                                <table class="table table-sm table-borderless text-white small mb-3">
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Rate') ?></td><td><?= number_format($offer->nominal_annual_rate * 100, 2) ?>%</td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Term') ?></td><td><?= $offer->term_weeks ?> <?= Yii::t('app', 'weeks') ?></td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Weekly payment') ?></td><td class="text-warning">€<?= number_format((int) $offer->weekly_payment, 0, ',', '.') ?></td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Fee') ?></td><td>€<?= number_format((int) $offer->origination_fee, 0, ',', '.') ?></td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Net received') ?></td><td class="text-success">€<?= number_format((int) $offer->approved_amount - (int) $offer->origination_fee, 0, ',', '.') ?></td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'LTV') ?></td><td><?= number_format($offer->ltv * 100, 1) ?>%</td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Collateral') ?></td><td><?= Html::encode($offer->collateral_label ?? '-') ?></td></tr>
                                    <tr><td class="text-muted-gm"><?= Yii::t('app', 'Expires') ?></td><td><?= date('d/m/Y', (int) $offer->expires_at) ?></td></tr>
                                </table>
                                <div class="d-flex gap-2">
                                    <?= Html::beginForm(['/bank/accept'], 'post') ?>
                                        <?= Html::hiddenInput('offer_id', $offer->id) ?>
                                        <?= Html::submitButton('✅ ' . Yii::t('app', 'Accept'), ['class' => 'btn btn-success btn-sm flex-fill']) ?>
                                    <?= Html::endForm() ?>
                                    <?= Html::beginForm(['/bank/reject'], 'post') ?>
                                        <?= Html::hiddenInput('offer_id', $offer->id) ?>
                                        <?= Html::submitButton('✕ ' . Yii::t('app', 'Reject'), ['class' => 'btn btn-outline-danger btn-sm flex-fill']) ?>
                                    <?= Html::endForm() ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>

        <!-- ═══ REQUEST LOAN ════════════════════════════════════════ -->
        <div class="tab-pane fade" id="tab-request">
            <?php if (!$canRequest): ?>
                <div class="gm-card text-center py-4 text-warning">
                    <?= Yii::t('app', 'Maximum of {max} active loans reached. Repay existing loans before requesting a new one.', ['max' => BankLoan::MAX_ACTIVE_LOANS]) ?>
                </div>
            <?php elseif (empty($freeAssets)): ?>
                <div class="gm-card text-center py-4 text-muted-gm">
                    <?= Yii::t('app', 'No free collateral available. All assets are already mortgaged or your club has no assets to pledge.') ?>
                </div>
            <?php else: ?>
                <div class="gm-card">
                    <h5 class="text-white mb-3"><?= Yii::t('app', 'Request a Loan') ?></h5>
                    <?= Html::beginForm(['/bank/request-offers'], 'post', ['id' => 'loan-request-form']) ?>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label text-muted-gm"><?= Yii::t('app', 'Amount Requested (€)') ?></label>
                                <?= Html::input('number', 'amount', '', ['class' => 'form-control gm-input', 'min' => 10000, 'max' => 5000000, 'step' => 10000, 'required' => true, 'id' => 'req-amount']) ?>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label text-muted-gm"><?= Yii::t('app', 'Term (weeks)') ?></label>
                                <?= Html::dropDownList('term_weeks', 52, [
                                    26  => '26 wk (~6 months)',
                                    52  => '52 wk (1 year)',
                                    78  => '78 wk (18 months)',
                                    104 => '104 wk (2 years)',
                                    156 => '156 wk (3 years)',
                                    208 => '208 wk (4 years)',
                                ], ['class' => 'form-select gm-input', 'id' => 'req-term']) ?>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label text-muted-gm"><?= Yii::t('app', 'Purpose') ?></label>
                                <?= Html::dropDownList('purpose', 'general', [
                                    'general'        => Yii::t('app', 'General use'),
                                    'infrastructure' => Yii::t('app', 'Infrastructure upgrade (better rate)'),
                                    'market'         => Yii::t('app', 'Transfer market'),
                                    'wages'          => Yii::t('app', 'Wage cover (higher risk rate)'),
                                ], ['class' => 'form-select gm-input']) ?>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label text-muted-gm"><?= Yii::t('app', 'Collateral Asset') ?></label>
                                <?= Html::dropDownList('_asset_sel', '', array_reduce($freeAssets, static function (array $carry, array $a): array {
                                    $carry[$a['type'] . ':' . $a['id']] = $a['label'] . ' — €' . number_format($a['bank_value'], 0, ',', '.');
                                    return $carry;
                                }, [''  => '— ' . Yii::t('app', 'Select asset') . ' —']), ['class' => 'form-select gm-input', 'id' => 'asset-sel', 'required' => true]) ?>
                                <?= Html::hiddenInput('asset_type', '', ['id' => 'hidden-asset-type']) ?>
                                <?= Html::hiddenInput('asset_id', '', ['id' => 'hidden-asset-id']) ?>
                            </div>
                            <div class="col-12">
                                <div class="p-3 rounded" style="background:var(--gm-surface-2)">
                                    <div class="small text-muted-gm mb-1"><?= Yii::t('app', 'Collateral details') ?></div>
                                    <div id="collateral-info" class="text-muted-gm small"><?= Yii::t('app', 'Select an asset to see details.') ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="mt-3">
                            <?= Html::submitButton('🔍 ' . Yii::t('app', 'Get Offers'), ['class' => 'btn btn-gold']) ?>
                        </div>
                    <?= Html::endForm() ?>
                </div>

                <div class="gm-card mt-3">
                    <h5 class="text-white mb-3"><?= Yii::t('app', 'Available Collateral') ?></h5>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover small">
                            <thead><tr>
                                <th><?= Yii::t('app', 'Asset') ?></th>
                                <th class="text-end"><?= Yii::t('app', 'Market Value') ?></th>
                                <th class="text-end"><?= Yii::t('app', 'Bank Value') ?></th>
                                <th><?= Yii::t('app', 'Status') ?></th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($assets as $a): ?>
                                    <tr>
                                        <td><?= Html::encode($a['label']) ?></td>
                                        <td class="text-end">€<?= number_format($a['market_value'], 0, ',', '.') ?></td>
                                        <td class="text-end">€<?= number_format($a['bank_value'], 0, ',', '.') ?></td>
                                        <td><?= $a['mortgaged'] ? '<span class="badge bg-danger">' . Yii::t('app', 'Mortgaged') . '</span>' : '<span class="badge bg-success">' . Yii::t('app', 'Free') . '</span>' ?></td>
                                    </tr>
                                <?php endforeach ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif ?>
        </div>

        <!-- ═══ CALCULATOR ════════════════════════════════════════ -->
        <div class="tab-pane fade" id="tab-calc">
            <div class="gm-card">
                <h5 class="text-white mb-3"><?= Yii::t('app', 'Amortization Calculator') ?></h5>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label text-muted-gm"><?= Yii::t('app', 'Principal (€)') ?></label>
                        <input type="number" class="form-control gm-input" id="calc-amount" value="500000" step="10000">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label text-muted-gm"><?= Yii::t('app', 'Annual rate (%)') ?></label>
                        <input type="number" class="form-control gm-input" id="calc-rate" value="9" step="0.1" min="0.1" max="40">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label text-muted-gm"><?= Yii::t('app', 'Term (weeks)') ?></label>
                        <input type="number" class="form-control gm-input" id="calc-weeks" value="52" step="1" min="4">
                    </div>
                </div>
                <button class="btn btn-secondary btn-sm" id="calc-btn"><?= Yii::t('app', 'Calculate') ?></button>
                <div id="calc-result" class="mt-3"></div>
            </div>
        </div>

    </div><!-- /tab-content -->
</div>

<?php
$assetData = json_encode(array_values($assets), JSON_UNESCAPED_UNICODE);
$planUrl   = \yii\helpers\Url::to(['/bank/plan']);
$bankI18n = \yii\helpers\Json::htmlEncode([
    'locale' => Yii::$app->language,
    'selectAsset' => Yii::t('app', 'Select an asset to see details.'),
    'market' => Yii::t('app', 'Market'),
    'bankValue' => Yii::t('app', 'Bank value'),
    'weeklyPayment' => Yii::t('app', 'Weekly payment'),
    'payment' => Yii::t('app', 'Payment'),
    'interest' => Yii::t('app', 'Interest'),
    'principal' => Yii::t('app', 'Principal'),
    'remaining' => Yii::t('app', 'Remaining'),
]);
$js = <<<JS
const bankI18n = {$bankI18n};
const bankLocale = bankI18n.locale || document.documentElement.lang || 'en';
// Asset selector
document.getElementById('asset-sel')?.addEventListener('change', function () {
    const val = this.value;
    const parts = val.split(':');
    const assets = $assetData;
    document.getElementById('hidden-asset-type').value = '';
    document.getElementById('hidden-asset-id').value   = '';
    document.getElementById('collateral-info').textContent = bankI18n.selectAsset;
    if (parts.length === 2) {
        const [type, id] = parts;
        const a = assets.find(x => x.type === type && String(x.id) === id);
        if (a) {
            document.getElementById('hidden-asset-type').value = a.type;
            document.getElementById('hidden-asset-id').value   = a.id;
            document.getElementById('collateral-info').innerHTML =
                '<b>' + a.label + '</b> — ' + bankI18n.market + ': €' + a.market_value.toLocaleString(bankLocale) +
                ' | ' + bankI18n.bankValue + ': €' + a.bank_value.toLocaleString(bankLocale);
        }
    }
});

// Amortization calculator
document.getElementById('calc-btn')?.addEventListener('click', function () {
    const amount = parseInt(document.getElementById('calc-amount').value);
    const rate   = parseFloat(document.getElementById('calc-rate').value) / 100;
    const weeks  = parseInt(document.getElementById('calc-weeks').value);
    if (!amount || !rate || !weeks) return;
    fetch('$planUrl?amount=' + amount + '&rate=' + rate + '&weeks=' + weeks)
        .then(r => r.json())
        .then(data => {
            if (data.error) { document.getElementById('calc-result').innerHTML = '<p class="text-danger">' + data.error + '</p>'; return; }
            let html = '<p class="text-gold">' + bankI18n.weeklyPayment + ': <b>€' + data.weekly_payment.toLocaleString(bankLocale) + '</b></p>';
            html += '<div class="table-responsive" style="max-height:320px;overflow-y:auto"><table class="table table-dark table-sm small"><thead><tr><th>#</th><th>' + bankI18n.payment + '</th><th>' + bankI18n.interest + '</th><th>' + bankI18n.principal + '</th><th>' + bankI18n.remaining + '</th></tr></thead><tbody>';
            for (const r of data.rows) {
                html += '<tr><td>' + r.n + '</td><td>€' + r.payment.toLocaleString(bankLocale) + '</td><td>€' + r.interest.toLocaleString(bankLocale) + '</td><td>€' + r.principal.toLocaleString(bankLocale) + '</td><td>€' + r.remaining.toLocaleString(bankLocale) + '</td></tr>';
            }
            html += '</tbody></table></div>';
            document.getElementById('calc-result').innerHTML = html;
        });
});

// Auto-open offers tab if redirected with #offers anchor
if (window.location.hash === '#offers') {
    const tab = document.getElementById('offersTab');
    if (tab) bootstrap.Tab.getOrCreateInstance(tab).show();
}
JS;
$this->registerJs($js);
?>
