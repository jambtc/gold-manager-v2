<?php

declare(strict_types=1);

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Loan market page only (views/transfer/loans.php): auction countdowns and bid modal.
 */
final class TransferLoansAsset extends AssetBundle
{
    public $basePath = '@app/web';
    public $baseUrl = '@web';
    public $js = ['bundles/transfer/loans.js'];
    public $depends = [TransferMarketAsset::class];
}
