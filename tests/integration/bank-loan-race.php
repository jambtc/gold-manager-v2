<?php

declare(strict_types=1);

use app\components\LoanPaymentService;
use app\models\Bank;
use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\BankLoanOffer;
use app\models\Team;

// DEP-08: LoanPaymentService::acceptOffer previously read offer status, active-loan
// count and collateral availability before opening its transaction, with no lock.
// Two real PHP processes racing the same offer, two offers on the same collateral,
// or a team one loan away from its cap could all double-apply. This spawns genuinely
// independent PHP processes (not two requests in one process) against the real local
// MariaDB to prove the fix serializes them instead of just not reproducing by luck.
if (
    PHP_SAPI !== 'cli'
    || getenv('GM_E2E_ALLOW_TEMP_BANK_LOAN') !== '1'
    || !in_array(parse_url((string) getenv('GM_E2E_URL'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)
) {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
$config = require dirname(__DIR__, 2) . '/config/console.php';
$config['bootstrap'] = [];
new yii\console\Application($config);
$db = Yii::$app->db;
$db->createCommand('SET SESSION innodb_lock_wait_timeout = 5')->execute();

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

if (($argv[1] ?? '') === 'worker') {
    $meta = json_decode($argv[2] ?? '', true, 4, JSON_THROW_ON_ERROR);
    $check(preg_match('/^bank-race-[a-f0-9]{24}$/D', $meta['marker'] ?? '') === 1, 'Test marker required.');
    $team = Team::findOne(['id' => $meta['team'], 'name' => $meta['marker'], 'is_active' => 0, 'user_id' => null]);
    $check($team !== null, 'Inactive disposable team required.');
    $offer = BankLoanOffer::findOne(['id' => $meta['offer'], 'team_id' => $team->id]);
    $check($offer !== null, 'Disposable offer required.');
    echo "ready\n";
    flush();
    $check(trim((string) fgets(STDIN)) === 'go', 'Start barrier required.');
    $result = LoanPaymentService::acceptOffer((int) $team->id, (int) $offer->id);
    echo json_encode(is_string($result) ? ['error' => $result] : ['loan_id' => (int) $result->id]), PHP_EOL;
    exit(0);
}

foreach (['same-offer', 'same-collateral', 'cap'] as $scenario) {
    $teamId = null;
    $marker = 'bank-race-' . bin2hex(random_bytes(12));
    $children = [];
    try {
        $now = time();
        $db->createCommand()->insert('{{%team}}', [
            'name' => $marker, 'budget' => 1000000, 'is_cpu' => 1, 'is_active' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $teamId = (int) $db->getLastInsertID();

        $bank = new Bank(['name' => $marker, 'type' => Bank::TYPE_LOCAL, 'base_rate' => 0.08, 'max_ltv' => 0.8,
            'max_term_weeks' => 104, 'max_loan_amount' => 5000000, 'is_active' => 0]);
        $check($bank->save(false), 'Create disposable bank.');

        $offerAttrs = function (string $assetId) use ($teamId, $bank): array {
            return ['team_id' => $teamId, 'bank_id' => (int) $bank->id, 'requested_amount' => 100000,
                'approved_amount' => 100000, 'nominal_annual_rate' => 0.09, 'effective_annual_rate' => 0.10,
                'term_weeks' => 52, 'weekly_payment' => 2500, 'collateral_asset_type' => 'stadium',
                'collateral_asset_id' => (int) $assetId, 'collateral_label' => 'Race test asset',
                'collateral_value' => 200000, 'ltv' => 0.5, 'status' => BankLoanOffer::STATUS_OFFERED,
                'expires_at' => time() + 3600];
        };

        if ($scenario === 'same-offer') {
            $offer = new BankLoanOffer($offerAttrs('1'));
            $check($offer->save(false), 'Create disposable offer.');
            $offerPair = [(int) $offer->id, (int) $offer->id];
        } elseif ($scenario === 'same-collateral') {
            $offerA = new BankLoanOffer($offerAttrs('2'));
            $check($offerA->save(false), 'Create disposable offer A.');
            $offerB = new BankLoanOffer($offerAttrs('2'));
            $check($offerB->save(false), 'Create disposable offer B.');
            $offerPair = [(int) $offerA->id, (int) $offerB->id];
        } else {
            // Scenario "cap": seed two already-active loans (MAX_ACTIVE_LOANS - 1),
            // each on its own distinct collateral so only the cap can block a third.
            foreach ([10, 11] as $assetId) {
                $existing = new BankLoan(['team_id' => $teamId, 'bank_id' => (int) $bank->id,
                    'principal' => 50000, 'remaining_principal' => 50000, 'nominal_annual_rate' => 0.09,
                    'effective_annual_rate' => 0.10, 'term_weeks' => 52, 'weekly_payment' => 1200,
                    'status' => BankLoan::STATUS_ACTIVE, 'accepted_at' => $now]);
                $check($existing->save(false), 'Seed existing active loan.');
                $collateral = new BankLoanCollateral(['loan_id' => (int) $existing->id, 'team_id' => $teamId,
                    'asset_type' => 'stadium', 'asset_id' => $assetId, 'asset_label' => 'Seed asset',
                    'asset_market_value' => 200000, 'collateral_value' => 100000, 'ltv' => 0.5,
                    'status' => BankLoanCollateral::STATUS_ACTIVE]);
                $check($collateral->save(false), 'Seed existing collateral.');
            }
            $offerA = new BankLoanOffer($offerAttrs('20'));
            $check($offerA->save(false), 'Create disposable offer A.');
            $offerB = new BankLoanOffer($offerAttrs('21'));
            $check($offerB->save(false), 'Create disposable offer B.');
            $offerPair = [(int) $offerA->id, (int) $offerB->id];
        }

        foreach ($offerPair as $offerId) {
            $process = proc_open([PHP_BINARY, __FILE__, 'worker', json_encode(['team' => $teamId, 'offer' => $offerId, 'marker' => $marker], JSON_THROW_ON_ERROR)], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $pipes);
            $check(is_resource($process), 'Start independent PHP worker.');
            foreach ($pipes as $pipe) {
                stream_set_timeout($pipe, 15);
            }
            $children[] = ['process' => $process, 'pipes' => $pipes];
        }
        foreach ($children as $child) {
            $check(trim((string) fgets($child['pipes'][1])) === 'ready', 'Both workers must be ready before either writes.');
        }
        foreach ($children as $child) {
            fwrite($child['pipes'][0], "go\n");
            fflush($child['pipes'][0]);
        }
        $outcomes = [];
        foreach ($children as $index => $child) {
            $line = (string) fgets($child['pipes'][1]);
            $result = json_decode($line, true);
            if (!is_array($result)) {
                throw new RuntimeException('Worker did not return a result: ' . trim($line . stream_get_contents($child['pipes'][2])));
            }
            $outcomes[] = $result;
            foreach ($child['pipes'] as $pipe) {
                fclose($pipe);
            }
            $children[$index]['pipes'] = [];
            $exit = proc_close($child['process']);
            $children[$index]['process'] = null;
            $check($exit === 0, 'Worker exited successfully.');
        }

        $accepted = array_values(array_filter($outcomes, static fn ($o) => isset($o['loan_id'])));
        $rejected = array_values(array_filter($outcomes, static fn ($o) => isset($o['error'])));
        $check(count($accepted) === 1 && count($rejected) === 1, "Exactly one winner for {$scenario}: " . json_encode($outcomes));

        $activeLoans = (int) BankLoan::find()->where(['team_id' => $teamId, 'status' => BankLoan::STATUS_ACTIVE])->count();
        $mortgagedCount = static function (int $assetId) use ($teamId): int {
            return (int) BankLoanCollateral::find()
                ->where(['team_id' => $teamId, 'asset_type' => 'stadium', 'asset_id' => $assetId, 'status' => BankLoanCollateral::STATUS_ACTIVE])
                ->count();
        };
        if ($scenario === 'same-offer') {
            $check($mortgagedCount(1) === 1, 'The shared asset must be mortgaged exactly once.');
            $check($activeLoans === 1, "Expected exactly one active loan, got {$activeLoans}.");
        } elseif ($scenario === 'same-collateral') {
            $check($mortgagedCount(2) === 1, 'The shared asset must be mortgaged exactly once.');
            $check($activeLoans === 1, "Expected exactly one active loan, got {$activeLoans}.");
        } else {
            // Cap scenario: the two pre-seeded loans/assets (10, 11) are untouched by
            // this race; of the two new candidate assets (20, 21) exactly one of the
            // two racing offers wins, so exactly one of the two becomes mortgaged.
            $check($mortgagedCount(10) === 1 && $mortgagedCount(11) === 1, 'Pre-seeded collateral must stay untouched.');
            $check($mortgagedCount(20) + $mortgagedCount(21) === 1, 'Exactly one of the two racing offers must win.');
            $check($activeLoans === BankLoan::MAX_ACTIVE_LOANS, "Cap scenario must land exactly at the cap, got {$activeLoans}.");
        }

        $team = Team::findOne($teamId);
        $disbursedCount = (int) \app\models\TeamTransaction::find()
            ->where(['team_id' => $teamId, 'category' => \app\models\TeamTransaction::CAT_LOAN_DISBURSEMENT])->count();
        $check($disbursedCount === 1, "Expected exactly one disbursement ledger entry for {$scenario}, got {$disbursedCount}.");
        $check((int) $team->budget === 1000000 + 100000, "Budget credited exactly once for {$scenario}, got {$team->budget}.");

        if ($scenario === 'same-offer') {
            $offer = BankLoanOffer::findOne($offerPair[0]);
            $check($offer->status === BankLoanOffer::STATUS_ACCEPTED, 'Shared offer ends accepted exactly once.');
        }

        echo "PASS concurrent {$scenario}: exactly one winner, wallet/ledger/collateral/cap reconcile\n";
    } finally {
        foreach ($children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process']);
            }
            foreach ($child['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($child['process'])) {
                proc_close($child['process']);
            }
        }
        if ($teamId !== null) {
            $loanIds = BankLoan::find()->select('id')->where(['team_id' => $teamId])->column();
            if ($loanIds !== []) {
                \app\models\BankLoanInstallment::deleteAll(['loan_id' => $loanIds]);
            }
            BankLoanCollateral::deleteAll(['team_id' => $teamId]);
            BankLoan::deleteAll(['team_id' => $teamId]);
            BankLoanOffer::deleteAll(['team_id' => $teamId]);
            Bank::deleteAll(['name' => $marker]);
            \app\models\TeamTransaction::deleteAll(['team_id' => $teamId]);
            Team::deleteAll(['id' => $teamId, 'name' => $marker, 'user_id' => null, 'is_active' => 0]);
            $check(Team::findOne($teamId) === null, 'Disposable team cleanup verified.');
        }
    }
}
echo "PASS cleanup: all disposable teams removed\n";
