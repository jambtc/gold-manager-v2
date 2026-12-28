<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Player $player */
/** @var app\models\Contract|null $contract */
/** @var int $season */
/** @var bool $isMyPlayer */
/** @var int $loanMarketValue */
/** @var app\models\Transfer|null $activeTransfer */
/** @var array{market:int, min:int, reason:string, cap:?int, suggested:int} $terms */

use app\assets\PlayerViewAsset;
use app\components\UiIconHelper;
use yii\helpers\Html;
use yii\helpers\Url;

PlayerViewAsset::register($this);

$this->title = Yii::t('app', 'Contract');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Squad'), 'url' => ['/team/view']];
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Contracts'), 'url' => ['/contract/index']];
$this->params['breadcrumbs'][] = Html::encode($player->name);

// Issue #78: same terms the renewal/offer enforces, computed by the controller.
$salaryInput = \app\models\Contract::salaryInput($terms);
$isCapped = $terms['reason'] === 'raise_cap';
$capNote = Yii::t('app', 'Raise capped: at most {factor}× the current salary per renewal.', ['factor' => \app\models\Contract::maxRaiseFactorLabel()]);
$durationLabel = static fn (int $s): string => Yii::t('app', '{n, plural, =1{# season} other{# seasons}}', ['n' => $s]);
$renewId = 'frmRenewPlayer' . $player->id;
$offerId = 'frmOfferPlayer' . $player->id;
$terminateId = 'frmTerminatePlayer' . $player->id;
$terminationFee = $contract ? $contract->currentTerminationFee($season) : 0;
?>

<div class="py-2">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <?= UiIconHelper::renderPositionBadge((string) $player->position, true, 12, 'font-size:.72rem;padding:.25rem .5rem') ?>
            <h1 class="h3 fw-black mb-0"><?= Html::encode($player->name) ?></h1>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-outline-secondary btn-sm" href="<?= Html::encode(Url::to(['/contract/index'])) ?>">
                <i class="bi bi-arrow-left me-1"></i><?= Yii::t('app', 'Contracts') ?>
            </a>
            <a class="btn btn-outline-secondary btn-sm" href="<?= Html::encode(Url::to(['/player/view', 'id' => $player->id, 'back' => Url::current()])) ?>">
                <i class="bi bi-person me-1"></i><?= Yii::t('app', 'Player') ?>
            </a>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-info-circle text-gold me-2"></i><?= Yii::t('app', 'Contract') ?></h3>
                <ul class="attribute-list mb-0">
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Team') ?></span> <span class="fw-bold"><?= Html::encode($team->name) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Player') ?></span> <span class="fw-bold"><?= Html::encode($player->name) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Salary') ?></span> <span class="fw-bold">€<?= number_format((int) round(($contract->salary ?? 0) / 12), 0, ',', '.') ?>/<?= Yii::t('app', 'mo') ?></span> <span class="text-muted-gm" style="font-size:.75em">(€<?= number_format($contract->salary ?? 0, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?>)</span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Seasons') ?></span> <span class="fw-bold"><?= $contract ? max(0, $contract->season_end - $season) : 0 ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Expiry') ?></span> <span class="fw-bold"><?= $contract ? Yii::t('app', 'S') . $contract->season_end : Yii::t('app', 'None') ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Termination fee') ?></span> <span class="fw-bold text-warning">€<?= number_format($terminationFee, 0, ',', '.') ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Value') ?></span> <span class="fw-bold text-gold">€<?= number_format($terms['market'], 0, ',', '.') ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Minimum accepted') ?></span> <span class="fw-bold">€<?= number_format($terms['min'], 0, ',', '.') ?></span></li>
                </ul>
                <?php if ($isCapped): ?>
                    <p class="contract-cap-note mb-0"><i class="bi bi-info-circle me-1" aria-hidden="true"></i><?= Html::encode($capNote) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card h-100">
                <?php if ($contract): ?>
                    <h3 class="h5 mb-3 text-white"><i class="bi bi-arrow-repeat text-gold me-2"></i><?= Yii::t('app', 'Renew contract') ?></h3>
                    <?= Html::beginForm(['/contract/renew'], 'post', ['id' => $renewId]) ?>
                        <input type="hidden" name="player_id" value="<?= (int) $player->id ?>">
                        <div class="contract-form-fields mb-3">
                            <div>
                                <label class="text-muted-gm small d-block mb-1" for="<?= $renewId ?>-seasons"><?= Yii::t('app', 'Duration') ?></label>
                                <select name="seasons" id="<?= $renewId ?>-seasons" class="form-select form-select-sm bg-dark text-white border-secondary">
                                    <?php foreach ([1, 2, 3, 4, 5] as $s): ?>
                                        <option value="<?= $s ?>" <?= $s === 2 ? 'selected' : '' ?>><?= Html::encode($durationLabel($s)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="text-muted-gm small d-block mb-1" for="<?= $renewId ?>-salary"><?= Yii::t('app', 'Salary (€/season)') ?></label>
                                <input type="number" name="new_salary" id="<?= $renewId ?>-salary"
                                       value="<?= $salaryInput['value'] ?>" min="<?= $salaryInput['min'] ?>" step="<?= $salaryInput['step'] ?>"
                                       class="form-control form-control-sm bg-dark text-white border-secondary">
                            </div>
                        </div>
                        <button type="submit" formnovalidate class="btn btn-gold w-100"
                                data-gm-confirm="<?= Html::encode(Yii::t('app', 'Renew contract for') . ' ' . $player->name . '?') ?>">
                            <i class="bi bi-check2-circle me-1"></i><?= Yii::t('app', 'Renew contract') ?>
                        </button>
                    <?= Html::endForm() ?>
                    <?= Html::beginForm(['/contract/terminate', 'player_id' => $player->id], 'post', ['id' => $terminateId, 'class' => 'mt-2']) ?>
                        <button type="submit" class="btn btn-danger w-100"
                                data-gm-confirm="<?= Html::encode(Yii::t('app', 'Terminate contract for {name}? Termination fee: €{amount}.', [
                                    'name' => $player->name,
                                    'amount' => number_format($terminationFee, 0, ',', '.'),
                                ])) ?>">
                            <i class="bi bi-x-circle me-1"></i><?= Yii::t('app', 'Terminate contract') ?> · €<?= number_format($terminationFee, 0, ',', '.') ?>
                        </button>
                    <?= Html::endForm() ?>
                    <?php if ($isMyPlayer): ?>
                        <?php
                        $listedType   = $activeTransfer->transfer_type ?? null;
                        $isSaleListed = $listedType === \app\models\Transfer::TYPE_SALE;
                        $isLoanListed = $listedType === \app\models\Transfer::TYPE_LOAN;
                        $anyListed    = $activeTransfer !== null;
                        ?>
                        <?php if ($anyListed): ?>
                            <div class="alert alert-warning py-2 px-3 mt-2 mb-0" style="font-size:.78rem;background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.3);color:#fbbf24;border-radius:.5rem">
                                <i class="bi bi-clock me-1"></i>
                                <?php if ($isSaleListed): ?>
                                    <?= Yii::t('app', 'Player listed for sale on the market.') ?>
                                <?php elseif ($isLoanListed): ?>
                                    <?= Yii::t('app', 'Player listed for loan on the market.') ?>
                                <?php else: ?>
                                    <?= Yii::t('app', 'Player already on the market.') ?>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <button type="button" class="btn btn-danger w-100 mt-2 js-player-sell<?= $anyListed ? ' disabled' : '' ?>"
                            <?= $anyListed ? 'disabled' : '' ?>
                            data-player-id="<?= (int) $player->id ?>"
                            data-player-name="<?= Html::encode($player->name) ?>"
                            data-market-value="<?= $loanMarketValue ?>">
                            <i class="bi bi-tag me-1"></i><?= Yii::t('app', 'Sell') ?>
                        </button>
                        <button type="button" class="btn btn-warning w-100 mt-2 js-player-loan<?= $anyListed ? ' disabled' : '' ?>"
                            <?= $anyListed ? 'disabled' : '' ?>
                            data-player-id="<?= (int) $player->id ?>"
                            data-player-name="<?= Html::encode($player->name) ?>"
                            data-market-value="<?= $loanMarketValue ?>">
                            <i class="bi bi-arrow-left-right me-1"></i><?= Yii::t('app', 'Loan') ?>
                        </button>
                    <?php endif; ?>
                <?php elseif ($isMyPlayer): ?>
                    <h3 class="h5 mb-3 text-white"><i class="bi bi-file-earmark-plus text-gold me-2"></i><?= Yii::t('app', 'Offer contract') ?></h3>
                    <?= Html::beginForm(['/contract/offer'], 'post', ['id' => $offerId]) ?>
                        <input type="hidden" name="player_id" value="<?= (int) $player->id ?>">
                        <div class="contract-form-fields mb-3">
                            <div>
                                <label class="text-muted-gm small d-block mb-1" for="<?= $offerId ?>-seasons"><?= Yii::t('app', 'Duration') ?></label>
                                <select name="seasons" id="<?= $offerId ?>-seasons" class="form-select form-select-sm bg-dark text-white border-secondary">
                                    <?php foreach ([1, 2, 3, 4, 5] as $s): ?>
                                        <option value="<?= $s ?>" <?= $s === 2 ? 'selected' : '' ?>><?= Html::encode($durationLabel($s)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="text-muted-gm small d-block mb-1" for="<?= $offerId ?>-salary"><?= Yii::t('app', 'Salary (€/season)') ?></label>
                                <input type="number" name="new_salary" id="<?= $offerId ?>-salary"
                                       value="<?= $salaryInput['value'] ?>" min="<?= $salaryInput['min'] ?>" step="<?= $salaryInput['step'] ?>"
                                       class="form-control form-control-sm bg-dark text-white border-secondary">
                            </div>
                        </div>
                        <button type="submit" formnovalidate class="btn btn-gold w-100"
                                data-gm-confirm="<?= Html::encode(Yii::t('app', 'Offer contract') . ' ' . $player->name . '?') ?>">
                            <i class="bi bi-send me-1"></i><?= Yii::t('app', 'Offer contract') ?>
                        </button>
                    <?= Html::endForm() ?>
                <?php else: ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No active contract found.') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($isMyPlayer && $contract): ?>
    <div class="modal fade" id="sellModal" tabindex="-1" aria-labelledby="sellModalLabel" aria-hidden="true"
        data-estimated-value-label="<?= Html::encode(Yii::t('app', 'estimated value')) ?>">
        <div class="modal-dialog modal-sm">
            <div class="modal-content" style="background:#1a2235;border:1px solid var(--border)">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title text-white mb-0" id="sellModalLabel"><?= Yii::t('app', 'List for sale') ?></h5>
                        <div class="text-muted-gm" style="font-size:.72rem" id="sellModalName"></div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" data-gm-dismiss-modal="sellModal"></button>
                </div>
                <form id="sellModalForm" method="post" action="<?= \yii\helpers\Url::to(['/transfer/list-player']) ?>">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->csrfToken ?>">
                    <input type="hidden" name="id" id="sellModalPlayerId" value="">
                    <div class="modal-body pt-3">
                        <div class="mb-3">
                            <label class="text-muted-gm small d-block mb-1" for="sellModalFee"><?= Yii::t('app', 'Asking price (€)') ?></label>
                            <input type="number" name="asking_fee" id="sellModalFee"
                                min="0" step="1000" value="0"
                                class="form-control bg-dark text-white border-secondary">
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" data-gm-dismiss-modal="sellModal"><?= Yii::t('app', 'Cancel') ?></button>
                        <button type="button" class="btn btn-gold btn-sm" id="sellModalConfirm"><?= Yii::t('app', 'Confirm') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="loanModal" tabindex="-1" aria-labelledby="loanModalLabel" aria-hidden="true"
        data-fee-percent="<?= (int)(getenv('GM_LOAN_FEE_PERCENT') ?: 25) ?>"
        data-estimated-value-label="<?= Html::encode(Yii::t('app', 'estimated value')) ?>"
        data-suggested-loan-fee-label="<?= Html::encode(Yii::t('app', 'Suggested loan fee')) ?>">
        <div class="modal-dialog modal-sm">
            <div class="modal-content" style="background:#1a2235;border:1px solid var(--border)">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title text-white mb-0" id="loanModalLabel"><?= Yii::t('app', 'List for loan') ?></h5>
                        <div class="text-muted-gm" style="font-size:.72rem" id="loanModalName"></div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" data-gm-dismiss-modal="loanModal"></button>
                </div>
                <form id="loanModalForm" method="post" action="<?= \yii\helpers\Url::to(['/transfer/list-player']) ?>">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->csrfToken ?>">
                    <input type="hidden" name="id" id="loanModalPlayerId" value="">
                    <input type="hidden" name="transfer_type" value="loan">
                    <div class="modal-body pt-3">
                        <div class="mb-3">
                            <label class="text-muted-gm small d-block mb-1" for="loanModalFee"><?= Yii::t('app', 'Asking price (€)') ?></label>
                            <input type="number" name="asking_fee" id="loanModalFee"
                                min="0" step="1000" value="0"
                                class="form-control bg-dark text-white border-secondary">
                            <div id="loanModalHint" style="font-size:.7rem;color:var(--text-secondary);margin-top:.25rem"></div>
                        </div>
                        <div class="mb-3">
                            <label class="text-muted-gm small d-block mb-1"><?= Yii::t('app', 'Loan duration') ?></label>
                            <select name="loan_seasons" id="loanModalSeasons" class="form-select bg-dark text-white border-secondary">
                                <option value="1"><?= Yii::t('app', '1 season') ?></option>
                                <option value="2"><?= Yii::t('app', '2 seasons') ?></option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" data-gm-dismiss-modal="loanModal"><?= Yii::t('app', 'Cancel') ?></button>
                        <button type="button" class="btn btn-gold btn-sm" id="loanModalConfirm"><?= Yii::t('app', 'Confirm') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>
