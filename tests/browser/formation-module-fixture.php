<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('GM_E2E_ALLOW_MODULE_FIXTURES') !== '1'
    || !in_array(parse_url((string) getenv('GM_E2E_URL'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) { exit(1); }
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
new yii\console\Application(require dirname(__DIR__, 2) . '/config/console.php');
use app\models\{Formation, FormationModule, FormationSlot, Player, Team, User};
use app\components\{FormationAutoHelper, PitchZoneHelper};
$action = $argv[1] ?? '';
$user = User::findOne(['username' => (string) getenv('GM_E2E_USERNAME')]);
$team = $user ? Team::findOne(['user_id' => $user->id]) : null;
if (!$team) { throw new RuntimeException('Local manager required'); }
if ($action === 'create') {
    $marker = '_sip284_e2e_' . bin2hex(random_bytes(8));
    $tx = Yii::$app->db->beginTransaction();
    try {
        $form = new Formation(['name' => $marker, 'team_id' => $team->id, 'is_active' => 0,
            'tactic' => 'offensive', 'marking' => 'man', 'offside_trap' => 0, 'effort_level' => 75]); $form->save(false);
        $used = []; $template = FormationAutoHelper::moduleLayout('4-4-2'); $template[1]['zone'] = 57;
        foreach ($template as $slot) {
            $player = Player::find()->where(['team_id' => $team->id, 'position' => $slot['role'], 'is_youth' => 0])
                ->andWhere(['not in', 'id', $used])->orderBy('id')->one();
            if (!$player) { throw new RuntimeException('Test needs a full senior 4-4-2 squad'); }
            $used[] = (int) $player->id;
            (new FormationSlot(['formation_id' => $form->id, 'player_id' => $player->id,
                'zone' => $slot['zone'] === 64 ? 64 : PitchZoneHelper::encodeStoredDisplayZone($slot['zone'])]))->save(false);
        }
        $foreign = new Team(['name' => $marker, 'is_cpu' => 1]); $foreign->save(false);
        $foreignModule = new FormationModule(['name' => $marker, 'team_id' => $foreign->id, 'version' => 1,
            'layout' => FormationModule::layoutFromFormation($form)]); $foreignModule->save();
        $tx->commit(); echo json_encode(['id' => (int) $form->id, 'foreign_team' => (int) $foreign->id,
            'foreign_module' => (int) $foreignModule->id, 'marker' => $marker]), PHP_EOL;
    } catch (Throwable $e) { $tx->rollBack(); throw $e; }
} else {
    $meta = json_decode($argv[2] ?? '', true, 16, JSON_THROW_ON_ERROR);
    if (!preg_match('/^_sip284_e2e_[a-f0-9]{16}$/D', $meta['marker'] ?? '')) { throw new RuntimeException('Invalid test marker'); }
    $form = Formation::findOne(['id' => $meta['id'], 'team_id' => $team->id, 'is_active' => 0]);
    if (!$form) { throw new RuntimeException('Inactive test formation required'); }
    if ($action === 'inspect') {
        $zones = array_map(static fn($s): int => PitchZoneHelper::toLegacyDisplayZone((int) $s->zone), $form->slots); sort($zones);
        $modules = FormationModule::find()->where(['team_id' => $team->id])->andWhere(['like', 'name', $meta['marker']])->asArray()->all();
        echo json_encode(['formation' => $form->attributes, 'zones' => $zones, 'modules' => $modules]), PHP_EOL;
    } elseif ($action === 'cleanup') {
        foreach (FormationModule::find()->where(['team_id' => $team->id])->andWhere(['like', 'name', $meta['marker']])->all() as $module) {
            if (str_starts_with($module->name, $meta['marker'])) { $module->delete(); }
        }
        $form->delete();
        $foreign = Team::findOne(['id' => $meta['foreign_team'], 'name' => $meta['marker'], 'is_cpu' => 1]);
        if ($foreign) { $foreign->delete(); }
        echo json_encode(['cleaned' => true]), PHP_EOL;
    } else { throw new RuntimeException('Unknown action'); }
}
