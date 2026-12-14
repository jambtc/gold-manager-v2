<?php

declare(strict_types=1);

use app\components\SeasonHelper;
use app\models\ClubInfrastructure;
use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;

if (
    PHP_SAPI !== 'cli'
    || getenv('GM_E2E_ALLOW_TEMP_INFRASTRUCTURE') !== '1'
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
    $meta = json_decode($argv[2] ?? '', true, 8, JSON_THROW_ON_ERROR);
    $check(preg_match('/^infra-race-[a-f0-9]{24}$/D', $meta['marker'] ?? '') === 1, 'Test marker required.');
    $team = Team::findOne(['id' => $meta['team'], 'name' => $meta['marker'], 'is_active' => 0, 'user_id' => null]);
    $check($team !== null, 'Inactive disposable team required.');
    $workerTransaction = $db->beginTransaction();
    $class = $meta['kind'] === 'stadium' ? Stadium::class : ClubInfrastructure::class;
    $asset = $class::findOne(['id' => $meta['asset'], 'team_id' => $team->id]);
    $check($asset !== null, 'Disposable asset required.');
    $cachedTeam = $asset->team;
    $check($cachedTeam !== null, 'Preload the stale team snapshot.');
    echo "ready\n";
    flush();
    $check(trim((string) fgets(STDIN)) === 'go', 'Start barrier required.');
    try {
        $applied = match ($meta['operation'] ?? 'start') {
            'start' => $asset->startConstruction(),
            'repair' => $asset->repair($cachedTeam),
            'complete' => $asset->checkAndCompleteConstruction(),
            default => throw new RuntimeException('Unsupported lifecycle operation.'),
        };
        $workerTransaction->commit();
        echo json_encode(['applied' => $applied]), PHP_EOL;
    } catch (Throwable $exception) {
        $workerTransaction->rollBack();
        throw $exception;
    }
    exit(0);
}

foreach (['different', 'same', 'budget', 'cap', 'cross-group', 'repair-building', 'repair-stadium', 'repair-mixed', 'repair-budget', 'repair-and-start', 'complete-building', 'complete-stadium', 'complete-mixed'] as $scenario) {
    $teamId = null;
    $marker = 'infra-race-' . bin2hex(random_bytes(12));
    $children = [];
    try {
        $budget = $scenario === 'budget' ? 60000 : 1000000;
        $db->createCommand()->insert('{{%team}}', [
            'name' => $marker, 'budget' => $budget, 'is_cpu' => 1, 'is_active' => 0,
            'season_upgrades_season' => SeasonHelper::currentSeason(),
            'facility_upgrades' => $scenario === 'cap' ? 3 : 0,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $teamId = (int) $db->getLastInsertID();
        $assets = [];
        foreach (['medical_center', 'physio_room', 'parking'] as $type) {
            $asset = new ClubInfrastructure(['team_id' => $teamId, 'type' => $type, 'level' => 0]);
            $check($asset->save(false), 'Create disposable building.');
            $assets[$type] = ['kind' => 'building', 'asset' => (int) $asset->id];
        }
        $stadium = new Stadium(['team_id' => $teamId, 'name' => $marker, 'level' => 1, 'capacity' => 10000, 'upgrade_cost' => 100000]);
        $check($stadium->save(false), 'Create disposable stadium.');
        $pair = $scenario === 'cross-group'
            ? [['kind' => 'stadium', 'asset' => (int) $stadium->id], $assets['parking']]
            : [$assets['medical_center'], $assets[$scenario === 'same' ? 'medical_center' : 'physio_room']];
        $repair = str_starts_with($scenario, 'repair-');
        $complete = str_starts_with($scenario, 'complete-');
        if ($repair || $complete) {
            $medicalId = $assets['medical_center']['asset'];
            $stadiumCommand = ['kind' => 'stadium', 'asset' => (int) $stadium->id];
            ClubInfrastructure::updateAll(['level' => 1, 'failure_active' => 1, 'condition' => 20], ['id' => $medicalId]);
            Stadium::updateAll(['failure_active' => 1, 'condition' => 20], ['id' => $stadium->id]);
            $pair = match ($scenario) {
                'repair-building', 'complete-building' => [$assets['medical_center'], $assets['medical_center']],
                'repair-stadium', 'complete-stadium' => [$stadiumCommand, $stadiumCommand],
                default => [$assets['medical_center'], $stadiumCommand],
            };
            foreach (array_keys($pair) as $index) {
                $pair[$index]['operation'] = $repair ? 'repair' : 'complete';
            }
            if ($scenario === 'repair-budget') {
                $budget = max(ClubInfrastructure::findOne($medicalId)->repairCost(), $stadium->repairCost());
                Team::updateAll(['budget' => $budget], ['id' => $teamId]);
            }
            if ($scenario === 'repair-and-start') {
                $pair[1]['operation'] = 'start';
            }
            if ($complete) {
                ClubInfrastructure::updateAll(['build_started_at' => time() - 100, 'build_ends_at' => time() - 1], ['id' => $medicalId]);
                Stadium::updateAll(['construction_started_at' => time() - 100, 'construction_ends_at' => time() - 1,
                    'construction_capacity_delta' => 5000, 'construction_level_delta' => 1,
                    'construction_next_upgrade_cost' => 140000], ['id' => $stadium->id]);
            }
        }
        foreach ($pair as $asset) {
            $process = proc_open([PHP_BINARY, __FILE__, 'worker', json_encode($asset + ['team' => $teamId, 'marker' => $marker], JSON_THROW_ON_ERROR)], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $pipes);
            $check(is_resource($process), 'Start independent PHP worker.');
            foreach ($pipes as $pipe) {
                stream_set_timeout($pipe, 15);
            }
            $children[] = ['process' => $process, 'pipes' => $pipes];
        }
        foreach ($children as $child) {
            $check(trim((string) fgets($child['pipes'][1])) === 'ready', 'Both snapshots must load before writes.');
        }
        foreach ($children as $child) {
            fwrite($child['pipes'][0], "go\n");
            fflush($child['pipes'][0]);
        }
        $applied = 0;
        $outcomes = [];
        foreach ($children as $index => $child) {
            $line = (string) fgets($child['pipes'][1]);
            $result = json_decode($line, true);
            if (!is_array($result) || !array_key_exists('applied', $result)) {
                throw new RuntimeException('Worker did not return a result: ' . trim($line . stream_get_contents($child['pipes'][2])));
            }
            $applied += (int) $result['applied'];
            $outcomes[] = (bool) $result['applied'];
            foreach ($child['pipes'] as $pipe) {
                fclose($pipe);
            }
            $children[$index]['pipes'] = [];
            $exit = proc_close($child['process']);
            $children[$index]['process'] = null;
            $check($exit === 0, 'Worker exited successfully.');
        }
        $team = Team::findOne($teamId);
        $ledger = (int) TeamTransaction::find()->where(['team_id' => $teamId])->sum('amount');
        $movements = (int) TeamTransaction::find()->where(['team_id' => $teamId])->count();
        $expected = in_array($scenario, ['different', 'cross-group', 'repair-mixed', 'repair-and-start', 'complete-mixed'], true) ? 2 : 1;
        $check($applied === $expected && $movements === ($complete ? 0 : $expected), 'Exactly the allowed operations and movements must persist.');
        $check((int) $team->budget === $budget + $ledger && (int) $team->budget >= 0, 'Wallet reconciles with ledger.');
        $check((int) $team->facility_upgrades === (($repair || $complete || $scenario === 'cross-group') ? 0 : ($scenario === 'cap' ? 4 : $expected)), 'Facility counter reconciles.');
        $check((int) $team->stadium_upgrades === (in_array($scenario, ['cross-group', 'repair-and-start'], true) ? 1 : 0), 'Stadium counter reconciles.');
        $check((int) $team->stadium_amenity_upgrades === ($scenario === 'cross-group' ? 1 : 0), 'Amenity counter reconciles.');
        $builds = (int) ClubInfrastructure::find()->where(['team_id' => $teamId])->andWhere(['not', ['build_ends_at' => null]])->count();
        $builds += (int) Stadium::find()->where(['team_id' => $teamId])->andWhere(['not', ['construction_ends_at' => null]])->count();
        if ($complete) {
            $unique = [];
            foreach ($pair as $command) {
                $key = $command['kind'] . ':' . $command['asset'];
                if (isset($unique[$key])) {
                    continue;
                }
                $unique[$key] = true;
                $class = $command['kind'] === 'stadium' ? Stadium::class : ClubInfrastructure::class;
                $saved = $class::findOne($command['asset']);
                $check((int) $saved->level === 2 && !$saved->isConstructionComplete(), 'Each completed asset applies its delta once.');
                if ($saved instanceof Stadium) {
                    $check((int) $saved->capacity === 15000 && (int) $saved->upgrade_cost === 140000, 'Stadium completion applies saved capacity and cost once.');
                }
            }
        } elseif ($repair) {
            foreach ($pair as $index => $command) {
                if ($outcomes[$index] && $command['operation'] === 'repair') {
                    $class = $command['kind'] === 'stadium' ? Stadium::class : ClubInfrastructure::class;
                    $check((int) $class::findOne($command['asset'])->failure_active === 0, 'Successful repair clears the failure.');
                }
            }
            $check($builds === ($scenario === 'repair-and-start' ? 1 : 0), 'Repairs do not create construction.');
        } else {
            $check($builds === $expected, 'Construction count reconciles.');
        }
        echo "PASS concurrent {$scenario}: wallet, ledger, counters and asset state reconcile\n";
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
            Team::deleteAll(['id' => $teamId, 'name' => $marker, 'user_id' => null, 'is_active' => 0]);
            $check(Team::findOne($teamId) === null, 'Disposable team cleanup verified.');
        }
    }
}
echo "PASS cleanup: all disposable teams removed\n";
