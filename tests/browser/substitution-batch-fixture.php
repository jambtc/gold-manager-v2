<?php
declare(strict_types=1);

// CLI-only opt-in helper: temporary future-dated fixtures, never a real match or account change.
if (PHP_SAPI !== 'cli' || getenv('GM_E2E_ALLOW_BATCH_FIXTURES') !== '1'
    || !in_array(parse_url((string) getenv('GM_E2E_URL'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
new yii\console\Application(require dirname(__DIR__, 2) . '/config/console.php');

use app\components\SubstitutionSequence;
use app\models\{Competition, Fixture, Formation, FormationSlot, MatchCommand, MatchEvent, MatchState, Player, Team, User};

$action = $argv[1] ?? '';
if ($action === 'create') {
    $user = User::findOne(['username' => (string) getenv('GM_E2E_USERNAME')]);
    $home = $user ? Team::findOne(['user_id' => $user->id]) : null;
    if (!$home) { throw new RuntimeException('Local manager team required'); }
    $available = Player::find()->where(['team_id' => $home->id, 'is_youth' => 0, 'injury_weeks' => 0, 'suspended_matches' => 0])
        ->andWhere(['>=', 'condition', 30])->orderBy(['id' => SORT_ASC])->all();
    $allHome = Player::find()->where(['team_id' => $home->id, 'is_youth' => 0])->orderBy(['id' => SORT_ASC])->all();
    $reserveCount = min(5, count($available), count($allHome) - 11);
    if ($reserveCount < 3) { throw new RuntimeException('At least eleven senior players and three eligible reserves required'); }
    $reserves = array_slice($available, -$reserveCount);
    $reserveIds = array_map(static fn(Player $p): int => (int) $p->id, $reserves);
    $field = array_values(array_filter($allHome, static fn(Player $p): bool => !in_array((int) $p->id, $reserveIds, true)));
    $available = array_merge(array_slice($field, 0, 11), $reserves);
    $tx = Yii::$app->db->beginTransaction();
    try {
        $marker = '_sip282_e2e_' . bin2hex(random_bytes(8));
        $competition = new Competition(['name' => $marker, 'type' => Competition::TYPE_ADMIN_TEST,
            'season' => 1, 'country_code' => 'IT', 'tier' => Competition::TIER_C, 'group_number' => 1]);
        $competition->save(false);
        $away = new Team(['name' => $marker . '_away', 'is_cpu' => 1, 'country_code' => 'IT']); $away->save(false);
        $foreign = new Team(['name' => $marker . '_foreign', 'is_cpu' => 1, 'country_code' => 'IT']); $foreign->save(false);
        $awayPlayers = [];
        for ($i = 0; $i < 16; $i++) {
            $player = new Player(['name' => 'E2E reserve ' . $i, 'team_id' => $away->id, 'is_youth' => 0,
                'position' => $i === 0 ? 'GK' : ($i < 5 ? 'DF' : ($i < 9 ? 'MF' : 'FW')), 'age' => 25,
                'number' => $i + 1, 'condition' => 100, 'freshness' => 100, 'injury_weeks' => 0, 'suspended_matches' => 0]);
            $player->save(false); $awayPlayers[] = $player;
        }
        $forms = []; $zones = [64, 51, 52, 54, 55, 37, 39, 41, 43, 23, 25];
        foreach ([[$home, $available], [$away, $awayPlayers]] as [$team, $players]) {
            $form = new Formation(['team_id' => $team->id, 'name' => '4-4-2', 'is_active' => 0]); $form->save(false);
            foreach ($zones as $i => $zone) {
                (new FormationSlot(['formation_id' => $form->id, 'player_id' => $players[$i]->id, 'zone' => $zone]))->save(false);
            }
            $forms[] = (int) $form->id;
        }
        $fixture = new Fixture(['competition_id' => $competition->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
            'match_date' => time() + 10 * 365 * 86400, 'season' => 1, 'status' => Fixture::STATUS_PLAYING]); $fixture->save(false);
        (new MatchState(['fixture_id' => $fixture->id, 'phase' => 'first_half', 'current_minute' => 44,
            'clock_version' => 1, 'clock_period_end' => 45, 'added_minute' => 0, 'stoppage_seconds' => 0,
            'home_formation_id' => $forms[0], 'away_formation_id' => $forms[1], 'home_subs_used' => 0, 'away_subs_used' => 0]))->save(false);
        $other = new Fixture(['competition_id' => $competition->id, 'home_team_id' => $away->id, 'away_team_id' => $foreign->id,
            'match_date' => $fixture->match_date, 'season' => 1, 'status' => Fixture::STATUS_PLAYING]); $other->save(false);
        $tx->commit();
        echo json_encode(['id' => (int) $fixture->id, 'foreign' => (int) $other->id, 'competition' => (int) $competition->id,
            'forms' => $forms, 'teams' => [(int) $away->id, (int) $foreign->id], 'home' => (int) $home->id]);
    } catch (Throwable $error) { $tx->rollBack(); throw $error; }
    exit;
}
$meta = json_decode($argv[2] ?? '{}', true, 8, JSON_THROW_ON_ERROR);
$fixture = Fixture::findOne((int) ($meta['id'] ?? 0));
$competition = $fixture ? Competition::findOne($fixture->competition_id) : null;
if (!$fixture || !$competition || !str_starts_with((string) $competition->name, '_sip282_e2e_')) {
    throw new RuntimeException('Not a dedicated batch E2E fixture');
}
$state = MatchState::findOne(['fixture_id' => $fixture->id]);
if ($action === 'tick') {
    $events = SubstitutionSequence::tick($fixture, $state) ?? [];
    echo json_encode(array_map([app\components\FixtureLiveDataService::class, 'serializeEvent'], $events));
} elseif ($action === 'inspect') {
    echo json_encode(SubstitutionSequence::summary($fixture, $state, (int) $fixture->home_team_id) + [
        'commands' => (int) MatchCommand::find()->where(['fixture_id' => $fixture->id])->count(),
        'stoppage_seconds' => (int) $state->stoppage_seconds]);
} elseif ($action === 'finish') {
    $state->phase = 'finished'; $state->save(false); $fixture->status = Fixture::STATUS_FINISHED; $fixture->save(false);
    echo '{}';
} elseif ($action === 'cleanup') {
    $forms = [(int) $state->home_formation_id, (int) $state->away_formation_id];
    $teams = Team::find()->where(['like', 'name', (string) $competition->name . '_%', false])->all();
    foreach (Fixture::find()->where(['competition_id' => $competition->id])->all() as $row) { $row->delete(); }
    foreach ($forms as $id) { FormationSlot::deleteAll(['formation_id' => $id]); Formation::deleteAll(['id' => $id, 'is_active' => 0]); }
    foreach ($teams as $team) {
        if ($team->user_id !== null || !str_starts_with((string) $team->name, (string) $competition->name . '_')) { continue; }
        Player::deleteAll(['team_id' => $team->id]); $team->delete();
    }
    $competition->delete(); echo '{}';
} else { throw new RuntimeException('Unknown E2E action'); }
