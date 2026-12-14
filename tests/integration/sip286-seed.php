<?php

declare(strict_types=1);

use app\models\{Competition, Fixture, Formation, FormationSlot, MatchState, Player, Stadium, Team};

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
$name = (string) getenv('DB_NAME_TEST');
if (PHP_SAPI !== 'cli' || !preg_match('/^gold_manager_sip286_e2e_[0-9]+$/D', $name)) {
    throw new RuntimeException('Dedicated local SIP 286 database required');
}
new yii\console\Application([
    'id' => 'sip286-e2e', 'basePath' => dirname(__DIR__, 2),
    'components' => ['db' => require dirname(__DIR__, 2) . '/config/test_db.php',
        'cache' => ['class' => yii\caching\ArrayCache::class]],
]);
$db = Yii::$app->db;
if (
    $db->createCommand('SELECT DATABASE()')->queryScalar() !== $name
    || $db->createCommand('SELECT COUNT(*) FROM fixture')->queryScalar() != 0
) {
    throw new RuntimeException('Expected empty isolated database');
}
require dirname(__DIR__, 2) . '/migrations/m261110_120000_add_match_tick_timeline.php';
require dirname(__DIR__, 2) . '/migrations/m261111_120000_add_pending_tick_effects.php';
ob_start();
try {
    $schema = $db->schema->getTableSchema('match_state', true);
    if ($schema === null) {
        throw new RuntimeException('Match state schema missing');
    }
    if (!isset($schema->columns['tick_sequence'], $schema->columns['next_tick_at'])) {
        if (isset($schema->columns['tick_sequence']) || isset($schema->columns['next_tick_at'])) {
            throw new RuntimeException('Incomplete timeline schema');
        }
        (new m261110_120000_add_match_tick_timeline(['db' => $db, 'compact' => true]))->safeUp();
    }
    if (!isset($schema->columns['pending_tick_effects'])) {
        (new m261111_120000_add_pending_tick_effects(['db' => $db, 'compact' => true]))->safeUp();
    }
} finally {
    ob_end_clean();
}
$db->schema->refresh();
$shootout = getenv('GM_SIP286_E2E_STAGE') === 'shootout';
$competition = new Competition(['name' => 'SIP286 isolated league', 'type' => $shootout ? 'friendly' : 'league', 'season' => 1,
    'tier' => 'C', 'group_number' => 1, 'country_code' => 'IT']);
$competition->save(false);
$teams = [];
foreach (['home', 'away'] as $side) {
    $team = new Team(['name' => 'SIP286 ' . $side, 'is_cpu' => 1, 'country_code' => 'IT', 'budget' => 1000000]);
    $team->save(false);
    (new Stadium(['team_id' => $team->id, 'name' => 'SIP286 stadium', 'capacity' => 1000,
        'ticket_price' => 10, 'condition' => 100]))->save(false);
    $teams[$side] = $team;
}
$fixture = new Fixture(['id' => 1900000001, 'competition_id' => $competition->id, 'home_team_id' => $teams['home']->id,
    'away_team_id' => $teams['away']->id, 'match_date' => time() - 900, 'status' => Fixture::STATUS_PLAYING,
    'home_score' => $shootout ? 1 : 2, 'away_score' => 1, 'language' => 'en-US',
    'play_to_penalties' => $shootout ? 1 : 0]);
$fixture->save(false);
$forms = [];
foreach ($teams as $side => $team) {
    $form = new Formation(['team_id' => $team->id, 'name' => '4-4-2', 'is_active' => 0]);
    $form->save(false);
    foreach (['GK', 'DF', 'DF', 'DF', 'DF', 'MF', 'MF', 'MF', 'MF', 'FW', 'FW'] as $i => $role) {
        $player = new Player(['team_id' => $team->id, 'name' => 'SIP286 ' . $side . ' ' . $i,
            'position' => $role, 'age' => 25, 'form' => 100, 'freshness' => 100, 'condition' => 100,
            'morale' => 70, 'general_skill' => 60, 'skill_po' => 60, 'skill_df' => 60, 'skill_cn' => 60,
            'skill_pa' => 60, 'skill_rg' => 60, 'skill_cr' => 60, 'skill_tc' => 60, 'skill_tr' => 60,
            'skill_cp' => 60, 'is_youth' => 0, 'injury_weeks' => 0, 'suspended_matches' => 0]);
        $player->save(false);
        (new FormationSlot(['formation_id' => $form->id, 'player_id' => $player->id,
            'zone' => [64, 51, 52, 54, 55, 37, 38, 40, 41, 23, 25][$i]]))->save(false);
    }
    $forms[$side] = $form;
}
(new MatchState(['fixture_id' => $fixture->id, 'phase' => $shootout ? 'SHOOTOUT_WAIT' : 'SECOND_HALF',
    'current_minute' => $shootout ? 120 : 90,
    'clock_version' => 1, 'clock_period_end' => $shootout ? 120 : 90,
    'home_score' => $shootout ? 1 : 2, 'away_score' => 1,
    'home_formation_id' => $forms['home']->id, 'away_formation_id' => $forms['away']->id,
    'home_freshness_spent' => 1500, 'away_freshness_spent' => 1200,
    'tick_sequence' => 9, 'next_tick_at' => time()]))->save(false);
echo json_encode(['fixture_id' => (int) $fixture->id], JSON_THROW_ON_ERROR) . PHP_EOL;
