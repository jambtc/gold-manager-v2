<?php

declare(strict_types=1);

if (
    PHP_SAPI !== 'cli' || getenv('GM_E2E_ALLOW_PRESET_FIXTURES') !== '1'
    || !in_array(parse_url((string) getenv('GM_E2E_URL'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)
) {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
new yii\console\Application(require dirname(__DIR__, 2) . '/config/console.php');
use app\components\{FormationAutoHelper, PitchZoneHelper};
use app\models\{Formation, FormationPreset, FormationSlot, ManMarking, Player, Team, User};

$user = User::findOne(['username' => (string) getenv('GM_E2E_USERNAME')]);
$team = $user ? Team::findOne(['user_id' => $user->id]) : null;
$formation = $team ? Formation::activeForTeam((int) $team->id) : null;
if (!$formation || (int) $formation->is_snapshot !== 0) {
    throw new RuntimeException('Local editable active formation required');
}
$db = Yii::$app->db;
$action = $argv[1] ?? '';
function state(Formation $formation): array
{
    $formation->refresh();
    return ['formation' => $formation->attributes, 'slots' => FormationSlot::find()->where(['formation_id' => $formation->id])->orderBy('zone')->asArray()->all(),
        'strength' => \app\components\FormationStrengthHelper::forFormationId((int) $formation->id)];
}
function snapshots(int $team): string
{
    $forms = Formation::find()->where(['team_id' => $team, 'is_snapshot' => 1])->orderBy('id')->asArray()->all();
    $slots = FormationSlot::find()->where(['formation_id' => array_column($forms, 'id')])->orderBy('id')->asArray()->all();
    return hash('sha256', json_encode([$forms, $slots], JSON_THROW_ON_ERROR));
}
if ($action === 'backup') {
    $token = bin2hex(random_bytes(16));
    $path = '/tmp/gm-preset-backup-' . $token . '.json';
    $roster = Player::find()->select('id')->where(['team_id' => $team->id])->column();
    $markings = ManMarking::find()->where(['or', ['team_id' => $team->id], ['marked_id' => $roster]])->orderBy('id')->asArray()->all();
    $backup = state($formation) + ['team' => (int) $team->id, 'presets' => FormationPreset::find()->where(['team_id' => $team->id])->asArray()->all(),
        'markings' => $markings, 'snapshot_hash' => snapshots((int) $team->id)];
    $handle = fopen($path, 'x');
    if (!$handle) {
        throw new RuntimeException('Backup unavailable');
    }
    chmod($path, 0600);
    fwrite($handle, json_encode($backup, JSON_THROW_ON_ERROR));
    fclose($handle);
    echo json_encode(['token' => $token, 'formation_id' => (int) $formation->id]), PHP_EOL;
    exit;
}
$meta = json_decode($argv[2] ?? '', true, 8, JSON_THROW_ON_ERROR);
if (!preg_match('/^[a-f0-9]{32}$/D', $meta['token'] ?? '')) {
    throw new RuntimeException('Invalid backup token');
}
$path = '/tmp/gm-preset-backup-' . $meta['token'] . '.json';
$backup = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
if ($backup['team'] !== (int) $team->id || (int) $backup['formation']['id'] !== (int) $formation->id) {
    throw new RuntimeException('Backup ownership mismatch');
}
if ($action === 'inspect') {
    echo json_encode(state($formation) + ['presets' => FormationPreset::find()->where(['team_id' => $team->id])->orderBy('slot_index')->asArray()->all(),
        'snapshots_unchanged' => snapshots((int) $team->id) === $backup['snapshot_hash']]), PHP_EOL;
} elseif ($action === 'prepare') {
    $variant = (int) ($argv[3] ?? 0);
    if ($variant < 1 || $variant > 3) {
        throw new RuntimeException('Invalid variant');
    }
    $module = ['4-4-2', '4-3-3', '3-5-2'][$variant - 1];
    $used = [];
    $rows = [];
    $roles = [];
    foreach (FormationAutoHelper::moduleLayout($module) as $slot) {
        $players = Player::find()->where(['team_id' => $team->id, 'position' => $slot['role'], 'is_youth' => 0])
            ->andWhere(['or', ['injury_weeks' => null], ['injury_weeks' => 0]])
            ->andWhere(['or', ['suspended_matches' => null], ['suspended_matches' => 0]])->orderBy('id')->all();
        if ($players) {
            $players = array_merge(array_slice($players, ($variant - 1) % count($players)), array_slice($players, 0, ($variant - 1) % count($players)));
        }
        $player = null;
        foreach ($players as $candidate) {
            if (!in_array((int) $candidate->id, $used, true)) {
                $player = $candidate;
                break;
            }
        }
        if (!$player) {
            throw new RuntimeException('Full available senior roster required');
        }
        $used[] = (int) $player->id;
        $roles[$slot['role']] = (int) $player->id;
        $rows[] = [(int) $formation->id, (int) $player->id, $slot['zone'] === 64 ? 64 : PitchZoneHelper::encodeStoredDisplayZone($slot['zone'])];
    }
    $tx = $db->beginTransaction();
    try {
        FormationSlot::deleteAll(['formation_id' => $formation->id]);
        $db->createCommand()->batchInsert('formation_slot', ['formation_id', 'player_id', 'zone'], $rows)->execute();
        Formation::updateAll(['name' => 'Auto ' . $module, 'custom_module_id' => null, 'captain_player_id' => $roles['MF'],
            'penalty_player_id' => $roles['FW'], 'freekick_player_id' => $roles['MF'], 'corner_player_id' => null], ['id' => $formation->id]);
        $tx->commit();
        echo json_encode(['prepared' => true]), PHP_EOL;
    } catch (Throwable $e) {
        $tx->rollBack();
        throw $e;
    }
} elseif ($action === 'invalidate') {
    $preset = FormationPreset::findOne(['team_id' => $team->id, 'slot_index' => 1]);
    if (!$preset || !str_starts_with((string) $preset->name, '_sip285_e2e_')) {
        throw new RuntimeException('Only test preset may be invalidated');
    }
    $data = $preset->data();
    $old = $data['slots'][0]['player_id'];
    $data['slots'][0]['player_id'] = 2147483647;
    foreach ($data['roles'] as $key => $id) {
        if ($id === $old) {
            $data['roles'][$key] = null;
        }
    }
    $preset->payload = json_encode($data, JSON_THROW_ON_ERROR);
    $preset->save();
    echo json_encode(['invalidated' => true]), PHP_EOL;
} elseif ($action === 'restore') {
    $tx = $db->beginTransaction();
    try {
        FormationSlot::deleteAll(['formation_id' => $formation->id]);
        $attrs = $backup['formation'];
        unset($attrs['id']);
        Formation::updateAll($attrs, ['id' => $formation->id]);
        foreach ($backup['slots'] as $slot) {
            $db->createCommand()->insert('formation_slot', $slot)->execute();
        }
        FormationPreset::deleteAll(['team_id' => $team->id]);
        foreach ($backup['presets'] as $row) {
            $db->createCommand()->insert('formation_preset', $row)->execute();
        }
        // Preset loading only prunes scheduled fixtures. Never restore or resurrect live markings.
        $scheduled = \app\models\Fixture::find()->select('id')->where(['status' => 0])->column();
        foreach ($backup['markings'] as $row) {
            if (in_array($row['fixture_id'], $scheduled) && !ManMarking::findOne($row['id'])) {
                $db->createCommand()->insert('man_marking', $row)->execute();
            }
        }
        $restored = state($formation);
        if ($restored['formation'] !== $backup['formation'] || $restored['slots'] !== $backup['slots']) {
            throw new RuntimeException('Restore mismatch');
        }
        $tx->commit();
        unlink($path);
        echo json_encode(['restored' => true, 'snapshots_unchanged' => snapshots((int) $team->id) === $backup['snapshot_hash']]), PHP_EOL;
    } catch (Throwable $e) {
        $tx->rollBack();
        throw $e;
    }
} else {
    throw new RuntimeException('Unknown action');
}
