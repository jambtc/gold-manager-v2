<?php
declare(strict_types=1);

namespace app\components;

use app\models\{Competition, CompetitionHonour, CupTie, CupTournament, Fixture, StandingArchive, Team};
use Yii;
use yii\db\Query;

/** Read authoritative completed sources; never infer titles from current standings. */
final class CompetitionHonourService
{
    /** @return array<string,mixed>|null */
    public static function leagueTitle(Competition $competition, int $season): ?array
    {
        if ($competition->type !== Competition::TYPE_LEAGUE || $season < 1) { return null; }
        $archives = StandingArchive::find()->where(['competition_id' => $competition->id, 'season' => $season])->asArray()->all();
        $winners = array_values(array_filter($archives, static fn(array $row): bool => (int) $row['final_position'] === 1));
        if (count($winners) !== 1) { return null; }
        $winner = $winners[0];
        $fixtures = Fixture::find()->where(['competition_id' => $competition->id, 'season' => $season])->asArray()->all();
        $pairs = []; $teams = []; $stats = []; $points = 0; $gf = 0; $ga = 0; $played = 0;
        foreach ($fixtures as $fixture) {
            $home = (int) $fixture['home_team_id']; $away = (int) $fixture['away_team_id'];
            $key = $home . ':' . $away;
            if ((int) $fixture['status'] !== Fixture::STATUS_FINISHED || $fixture['home_score'] === null
                || $fixture['away_score'] === null || (int) $fixture['home_score'] < 0 || (int) $fixture['away_score'] < 0
                || $home === $away || isset($pairs[$key])) { return null; }
            $pairs[$key] = true; $teams[$home] = $teams[$away] = true;
            foreach ([[$home, $fixture['home_score'], $fixture['away_score']], [$away, $fixture['away_score'], $fixture['home_score']]] as [$id, $for, $against]) {
                $stats[$id] ??= ['points' => 0, 'played' => 0, 'goals_for' => 0, 'goals_against' => 0];
                $stats[$id]['played']++; $stats[$id]['goals_for'] += (int) $for; $stats[$id]['goals_against'] += (int) $against;
                $stats[$id]['points'] += $for > $against ? 3 : ($for === $against ? 1 : 0);
            }
            if (in_array((int) $winner['team_id'], [$home, $away], true)) {
                $ours = (int) ($home === (int) $winner['team_id'] ? $fixture['home_score'] : $fixture['away_score']);
                $theirs = (int) ($home === (int) $winner['team_id'] ? $fixture['away_score'] : $fixture['home_score']);
                $played++; $gf += $ours; $ga += $theirs; $points += $ours > $theirs ? 3 : ($ours === $theirs ? 1 : 0);
            }
        }
        $n = count($teams);
        if ($n < 2 || count($pairs) !== $n * ($n - 1) || $played !== 2 * ($n - 1)
            || (int) $winner['played'] !== $played || (int) $winner['points'] !== $points
            || (int) $winner['goals_for'] !== $gf || (int) $winner['goals_against'] !== $ga) { return null; }
        foreach (array_keys($teams) as $home) {
            foreach (array_keys($teams) as $away) {
                if ($home !== $away && !isset($pairs[$home . ':' . $away])) { return null; }
            }
        }
        $positions = [];
        foreach ($archives as $archive) {
            $id = (int) $archive['team_id']; $position = (int) $archive['final_position'];
            if (!isset($stats[$id]) || $position < 1 || $position > $n || isset($positions[$position])) { return null; }
            $positions[$position] = true;
            foreach (['points', 'played', 'goals_for', 'goals_against'] as $field) {
                if ((int) $archive[$field] !== $stats[$id][$field]) { return null; }
            }
        }
        $championKey = [$points, $gf - $ga, $gf];
        foreach ($stats as $row) {
            if ([$row['points'], $row['goals_for'] - $row['goals_against'], $row['goals_for']] > $championKey) { return null; }
        }
        $team = Team::findOne((int) $winner['team_id']);
        if (!$team) { return null; }
        return self::snapshot($competition, $team) + [
            'source_kind' => 'league', 'source_id' => (int) $competition->id, 'season' => $season,
            'series_key' => 'league:' . $competition->id, 'points' => $points,
            'completed_at' => (int) $winner['archived_at'],
        ];
    }

    /** @return array<string,mixed>|null */
    public static function cupTitle(CupTournament $cup): ?array
    {
        if ($cup->status !== CupTournament::STATUS_COMPLETED || !in_array($cup->scope, ['national', 'champions'], true)) { return null; }
        if (CupTie::find()->where(['cup_id' => $cup->id])->andWhere(['not in', 'status', [CupTie::STATUS_COMPLETED, CupTie::STATUS_BYE]])->exists()) { return null; }
        $finals = CupTie::find()->where(['cup_id' => $cup->id, 'round_no' => $cup->total_rounds])->all();
        if (count($finals) !== 1) { return null; }
        $tie = $finals[0]; $fixture = $tie->fixture;
        if ($tie->status !== CupTie::STATUS_COMPLETED || !$fixture || (int) $fixture->status !== Fixture::STATUS_FINISHED
            || $fixture->home_score === null || $fixture->away_score === null
            || (int) $fixture->competition_id !== (int) $cup->competition_id || (int) $fixture->season !== (int) $cup->season
            || (int) $tie->home_team_id !== (int) $fixture->home_team_id || (int) $tie->away_team_id !== (int) $fixture->away_team_id) { return null; }
        $home = (int) $fixture->home_score; $away = (int) $fixture->away_score;
        if ($home < 0 || $away < 0) { return null; }
        $result = $home . ' - ' . $away;
        if ($home === $away) {
            if ($fixture->home_penalties === null || $fixture->away_penalties === null
                || (int) $fixture->home_penalties < 0 || (int) $fixture->away_penalties < 0
                || (int) $fixture->home_penalties === (int) $fixture->away_penalties) { return null; }
            $home = (int) $fixture->home_penalties; $away = (int) $fixture->away_penalties;
            $result .= ' (' . $home . ' - ' . $away . ' pen.)';
        }
        $winnerId = $home > $away ? (int) $fixture->home_team_id : (int) $fixture->away_team_id;
        $runnerId = $home > $away ? (int) $fixture->away_team_id : (int) $fixture->home_team_id;
        $team = Team::findOne($winnerId); $competition = Competition::findOne((int) $cup->competition_id);
        if (!$team || !$competition || $competition->type !== Competition::TYPE_CUP
            || $winnerId !== (int) $tie->winner_team_id || $winnerId !== (int) $cup->winner_team_id
            || $runnerId !== (int) $cup->runner_up_team_id) { return null; }
        $row = self::snapshot($competition, $team);
        $row['country_code'] = $cup->country_code;
        $row['tier'] = $row['group_number'] = null;
        return $row + ['source_kind' => $cup->scope, 'source_id' => (int) $cup->id,
            'season' => (int) $cup->season, 'series_key' => $cup->scope . ':' . $cup->country_code,
            'fixture_id' => (int) $fixture->id, 'final_result' => $result, 'completed_at' => (int) $cup->updated_at];
    }

    /** @param array<string,mixed>|null $title */
    public static function record(?array $title, string $provenance = 'closure'): bool
    {
        if ($title === null) { return false; }
        // Ignore an existing title rather than updating historical names/colors on a retry.
        Yii::$app->db->createCommand()->upsert(CompetitionHonour::tableName(),
            $title + ['provenance' => $provenance, 'created_at' => time()], false)->execute();
        return true;
    }

    /** @return array{eligible:int,skipped:int,existing:int,skipped_sources:list<string>} */
    public static function backfill(bool $dryRun = true): array
    {
        $counts = ['eligible' => 0, 'skipped' => 0, 'existing' => 0, 'skipped_sources' => []];
        $sources = (new Query())->select(['competition_id', 'season'])->distinct()->from(StandingArchive::tableName())->all();
        foreach ($sources as $source) {
            $key = ['source_kind' => 'league', 'source_id' => $source['competition_id'], 'season' => $source['season']];
            if (CompetitionHonour::find()->where($key)->exists()) { $counts['existing']++; continue; }
            $competition = Competition::findOne((int) $source['competition_id']);
            $title = $competition ? self::leagueTitle($competition, (int) $source['season']) : null;
            $counts[$title ? 'eligible' : 'skipped']++;
            if (!$title) { $counts['skipped_sources'][] = 'league:' . $source['competition_id'] . '/season:' . $source['season']; }
            if (!$dryRun) { self::record($title, 'backfill'); }
        }
        foreach (CupTournament::find()->where(['status' => CupTournament::STATUS_COMPLETED])->each() as $cup) {
            if (CompetitionHonour::find()->where(['source_kind' => $cup->scope, 'source_id' => $cup->id, 'season' => $cup->season])->exists()) {
                $counts['existing']++; continue;
            }
            $title = self::cupTitle($cup); $counts[$title ? 'eligible' : 'skipped']++;
            if (!$title) { $counts['skipped_sources'][] = $cup->scope . ':' . $cup->id . '/season:' . $cup->season; }
            if (!$dryRun) { self::record($title, 'backfill'); }
        }
        return $counts;
    }

    /** @return array<string,mixed> */
    private static function snapshot(Competition $competition, Team $team): array
    {
        // No public manager display name exists; do not leak login/email or invent historical ownership.
        return ['competition_id' => (int) $competition->id, 'competition_name' => (string) $competition->name,
            'country_code' => (string) $competition->country_code, 'tier' => (int) $competition->tier,
            'group_number' => (int) $competition->group_number, 'winner_team_id' => (int) $team->id,
            'winner_identity' => (int) $team->id, 'winner_name' => (string) $team->name,
            'color_left' => Team::sanitizeHexColor($team->color_left, Team::DEFAULT_COLOR_LEFT),
            'color_right' => Team::sanitizeHexColor($team->color_right, Team::DEFAULT_COLOR_RIGHT)];
    }
}
