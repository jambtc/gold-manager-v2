<?php

declare(strict_types=1);

namespace app\commands;

use app\components\LoanPaymentService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SIP-0154: Bank loan processing commands.
 */
class BankController extends Controller
{
    /**
     * Processes all due loan installments across all active loans.
     * Deducts from team budgets, records paid/missed, triggers defaults.
     *
     * Usage: ./yii bank/process-installments
     */
    public function actionProcessInstallments(): int
    {
        $this->stdout("🏦 Processing loan installments...\n");
        $stats = LoanPaymentService::processAll();
        $this->stdout(sprintf(
            "✅ Done — paid: %d | missed: %d | defaulted: %d\n",
            $stats['paid'],
            $stats['missed'],
            $stats['defaulted']
        ));
        return ExitCode::OK;
    }
}
