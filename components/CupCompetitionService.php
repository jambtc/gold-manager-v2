<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CupParticipant;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\FriendlyChallenge;
use app\models\ManagerTrophy;
use app\models\NewsItem;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;
use yii\db\Expression;

/** SIP-0214 source of truth for national and Champions knockout cups. */
final class CupCompetitionService
{
    private const DEFAULT_NATIONAL_DOW = 1;
    private const DEFAULT_CHAMPIONS_DOW = 4;

    /** @return array{national_created:int,champions_created:int,processed:int,completed:int} */
    public static function progressAll(): array
    {
        $nationalCreated = self::ensureNationalCups();
        $championsCreated = self::ensureChampionsCups();
        $processed = 0;
        $completed = 0;

        $cups = CupTournament::find()
            ->where(['status' => CupTournament::STATUS_IN_PROGRESS])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($cups as $cup) {
            $result = self::processTournament($cup);
            $processed += $result['ties'];
            $completed += $result['completed'] ? 1 : 0;
        }

        return [
            'national_created' => $nationalCreated,
            'champions_created' => $championsCreated,
            'processed' => $processed,
            'completed' => $completed,
        ];
    }

    public static function championsQuota(int $serieALeagues): int
    {
        return $serieALeagues >= 2 ? 1 : 0;
    }

    public static function championsRunnerUpSlots(int $serieALeagues): int
    {
        if ($serieALeagues < 2) {
            return 0;
        }

        return self::bracketSize($serieALeagues) - $serieALeagues;
    }

    /**
     * @param array<int,array{team_id:int,source_competition_id:int,qualification_rank:int,tier:int,points:int,gd:int,goals_for:int}> $rows
     * @return array<int,array{team_id:int,source_competition_id:int,qualification_rank:int,tier:int,points:int,gd:int,goals_for:int}>
     */
    public static function bestChampionsRunnerUps(array $rows, int $slots): array
    {
        usort($rows, static fn(array $a, array $b): int =>
            [-$a['points'], -$a['gd'], -$a['goals_for'], $a['team_id']]
            <=> [-$b['points'], -$b['gd'], -$b['goals_for'], $b['team_id']]
        );

        return array_slice($rows, 0, max(0, $slots));
    }

    /**
     * Serie A enters in round two; Serie B/C play the preliminary round.
     * Returns null for non-standard pyramids, which keep the generic bracket fallback.
     *
     * @param array<int,array<string,int|string>> $participants
     * @return array{preliminary:int[],direct:int[]}|null
     */
    public static function nationalOpeningPlan(array $participants): ?array
    {
        $direct = [];
        $preliminary = [];
        foreach ($participants as $row) {
            if (!isset($row['team_id'], $row['tier'])) {
                return null;
            }
            if ((int) $row['tier'] === Competition::TIER_A) {
                $direct[] = (int) $row['team_id'];
            } else {
                $preliminary[] = (int) $row['team_id'];
            }
        }

        $roundOf = count($direct) * 2;
        if ($direct === [] || count($preliminary) !== $roundOf || self::bracketSize($roundOf) !== $roundOf) {
            return null;
        }

        return ['preliminary' => $preliminary, 'direct' => $direct];
    }

    public static function bracketSize(int $participantCount): int
    {
        $size = 1;
        while ($size < max(2, $participantCount)) {
            $size *= 2;
        }
        return $size;
    }

    public static function totalRounds(int $participantCount): int
    {
        return (int) round(log(self::bracketSize($participantCount), 2));
    }

    public static function prizeFor(string $scope, bool $winner): int
    {
        return self::prize($scope, $winner);
    }

    /** @return array{ties:int,completed:bool} */
    public static function processTournament(CupTournament $cup): array
    {
        $lockName = 'gm_cup_progress_' . (int) $cup->id;
        $acquired = (int) Yii::$app->db->createCommand('SELECT GET_LOCK(:lock, 0)', [':lock' => $lockName])->queryScalar();
        if ($acquired !== 1) {
            return ['ties' => 0, 'completed' => false];
        }

        try {
            $fresh = CupTournament::findOne((int) $cup->id);
            return $fresh ? self::processTournamentLocked($fresh) : ['ties' => 0, 'completed' => false];
        } finally {
            Yii::$app->db->createCommand('SELECT RELEASE_LOCK(:lock)', [':lock' => $lockName])->queryScalar();
        }
    }

    /** @return array{ties:int,completed:bool} */
    private static function processTournamentLocked(CupTournament $cup): array
    {
        if ($cup->status !== CupTournament::STATUS_IN_PROGRESS) {
            return ['ties' => 0, 'completed' => false];
        }

        $ties = CupTie::find()
            ->with('fixture')
            ->where(['cup_id' => (int) $cup->id, 'round_no' => (int) $cup->current_round])
            ->orderBy(['tie_order' => SORT_ASC])
            ->all();
        if ($ties === []) {
            return ['ties' => 0, 'completed' => false];
        }

        // Self-heal: un tie SCHEDULED con uno slot vuoto (es. un partecipante rimosso dopo il
        // sorteggio del tabellone, come una squadra spostata in un altro paese) non ha avversario
        // né fixture e non si potrà mai giocare: la squadra presente passa (bye). Senza questo, il
        // round non si chiuderebbe mai e la coppa resterebbe bloccata.
        foreach ($ties as $tie) {
            if ($tie->status !== CupTie::STATUS_SCHEDULED) {
                continue;
            }
            $homeId = $tie->home_team_id !== null ? (int) $tie->home_team_id : null;
            $awayId = $tie->away_team_id !== null ? (int) $tie->away_team_id : null;
            if ($homeId !== null && $awayId !== null) {
                continue; // tie regolare
            }
            $present = $homeId ?? $awayId;
            if ($present === null) {
                continue; // slot doppiamente vuoto: non risolvibile qui, lasciato invariato
            }
            $tie->winner_team_id = $present;
            $tie->status = CupTie::STATUS_BYE;
            $tie->save(false, ['winner_team_id', 'status', 'updated_at']);
        }

        $processed = 0;
        foreach ($ties as $tie) {
            if ($tie->status !== CupTie::STATUS_SCHEDULED || !$tie->fixture) {
                continue;
            }
            if ((int) $tie->fixture->status !== Fixture::STATUS_FINISHED) {
                continue;
            }

            $winnerId = self::winnerForFixture($tie->fixture);
            if ($winnerId === null) {
                continue;
            }
            $tie->winner_team_id = $winnerId;
            $tie->status = CupTie::STATUS_COMPLETED;
            $tie->save(false, ['winner_team_id', 'status', 'updated_at']);

            $loserId = $winnerId === (int) $tie->home_team_id
                ? (int) $tie->away_team_id
                : (int) $tie->home_team_id;
            CupParticipant::updateAll(
                ['eliminated_round' => (int) $tie->round_no],
                ['cup_id' => (int) $cup->id, 'team_id' => $loserId]
            );
            $processed++;
        }

        $unfinished = (int) CupTie::find()
            ->where(['cup_id' => (int) $cup->id, 'round_no' => (int) $cup->current_round])
            ->andWhere(['not in', 'status', [CupTie::STATUS_COMPLETED, CupTie::STATUS_BYE]])
            ->count();
        if ($unfinished > 0) {
            return ['ties' => $processed, 'completed' => false];
        }

        $finishedTies = CupTie::find()
            ->where(['cup_id' => (int) $cup->id, 'round_no' => (int) $cup->current_round])
            ->orderBy(['tie_order' => SORT_ASC])
            ->all();
        $winnerIds = array_values(array_filter(array_map(
            static fn(CupTie $tie): int => (int) $tie->winner_team_id,
            $finishedTies
        )));
        $waitingIds = self::waitingParticipantIds($cup, $finishedTies);
        if ($waitingIds !== []) {
            $winnerIds = array_merge($waitingIds, $winnerIds);
        }

        if (count($winnerIds) === 1) {
            $final = $finishedTies[0];
            $runnerUpId = (int) $final->home_team_id === $winnerIds[0]
                ? (int) $final->away_team_id
                : (int) $final->home_team_id;
            self::completeTournament($cup, $winnerIds[0], $runnerUpId);
            return ['ties' => $processed, 'completed' => true];
        }

        $nextRound = (int) $cup->current_round + 1;
        $alreadyCreated = CupTie::find()->where(['cup_id' => (int) $cup->id, 'round_no' => $nextRound])->exists();
        if (!$alreadyCreated) {
            // SIP-0295: never schedule earlier than the previous round finishing, but if the
            // backward-anchored slot for this round falls later than that, wait for it instead
            // of racing ahead of the final's target date.
            $from = self::lastRoundDate($finishedTies) + 86400;
            $targetFinal = self::finalTargetDateFor($cup);
            if ($targetFinal !== null) {
                $idealDate = $targetFinal - ((int) $cup->total_rounds - $nextRound) * 7 * 86400;
                $from = max($from, $idealDate);
            }
            $date = self::findRoundDate($cup->scope, $winnerIds, $from, (int) $cup->competition_id);
            self::createRound($cup, $winnerIds, $nextRound, $date, false);
        }
        $cup->current_round = $nextRound;
        $cup->save(false, ['current_round', 'updated_at']);

        return ['ties' => $processed, 'completed' => false];
    }

    public static function hasPendingNationalCup(string $countryCode, int $season): bool
    {
        return CupTournament::find()->where([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => strtoupper($countryCode),
            'season' => $season,
            'status' => CupTournament::STATUS_IN_PROGRESS,
        ])->exists();
    }

    public static function hasPendingChampionsCup(int $season): bool
    {
        return CupTournament::find()->where([
            'scope' => CupTournament::SCOPE_CHAMPIONS,
            'country_code' => CupTournament::COUNTRY_INTERNATIONAL,
            'season' => $season,
            'status' => CupTournament::STATUS_IN_PROGRESS,
        ])->exists();
    }

    public static function rolloverBlockReason(Competition $competition): ?string
    {
        if ($competition->type !== Competition::TYPE_LEAGUE) {
            return null;
        }
        if (self::hasPendingNationalCup((string) $competition->country_code, (int) $competition->season)) {
            return 'national_cup_in_progress';
        }
        if ((int) $competition->tier !== Competition::TIER_A) {
            return null;
        }

        return self::hasPendingChampionsCup((int) $competition->season)
            ? 'champions_cup_in_progress'
            : null;
    }

    private static function ensureNationalCups(): int
    {
        $countries = Competition::find()
            ->select('country_code')
            ->where(['type' => Competition::TYPE_LEAGUE])
            ->distinct()
            ->column();

        $created = 0;
        foreach ($countries as $countryRaw) {
            $country = strtoupper((string) $countryRaw);
            $leagues = Competition::find()
                ->where(['type' => Competition::TYPE_LEAGUE, 'country_code' => $country])
                ->orderBy(['tier' => SORT_ASC, 'group_number' => SORT_ASC, 'id' => SORT_ASC])
                ->all();
            if (!self::leaguesReadyForCupCreation($leagues)) {
                continue;
            }
            $season = (int) $leagues[0]->season;
            if (CupTournament::findOne(['scope' => CupTournament::SCOPE_NATIONAL, 'country_code' => $country, 'season' => $season])) {
                continue;
            }
            $participants = self::nationalParticipants($country, $season);
            if (count($participants) < 2) {
                continue;
            }
            // SIP-0295: the final must land right after the league's last matchday, not "as
            // soon as possible" — so the cup only opens once it's time to start round 1 for
            // the backward-anchored final to land on target.
            $targetFinal = self::nationalFinalTargetDate($country, $season);
            if ($targetFinal === null || !self::timeToOpenRound1($targetFinal, self::totalRounds(count($participants)))) {
                continue;
            }
            if (self::createTournament(CupTournament::SCOPE_NATIONAL, $country, $season, $participants, $targetFinal)) {
                $created++;
            }
        }
        return $created;
    }

    private static function ensureChampionsCups(): int
    {
        $leagues = Competition::find()
            ->where(['type' => Competition::TYPE_LEAGUE, 'tier' => Competition::TIER_A])
            ->orderBy(['country_code' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        if (!self::leaguesReadyForCupCreation($leagues)) {
            return 0;
        }

        $season = (int) $leagues[0]->season;
        if ($season <= 1 || CupTournament::findOne([
            'scope' => CupTournament::SCOPE_CHAMPIONS,
            'country_code' => CupTournament::COUNTRY_INTERNATIONAL,
            'season' => $season,
        ])) {
            return 0;
        }

        if (self::championsQuota(count($leagues)) === 0) {
            return 0;
        }
        $participants = self::championsParticipants(
            $leagues,
            self::championsRunnerUpSlots(count($leagues)),
            $season - 1
        );
        if (count($participants) < 2) {
            return 0;
        }
        // SIP-0295: Champions can start with the season, but its final must land after BOTH
        // the (cross-country) league season end and every country's national cup final.
        $targetFinal = self::championsFinalTargetDate($leagues, $season);
        if ($targetFinal === null || !self::timeToOpenRound1($targetFinal, self::totalRounds(count($participants)))) {
            return 0;
        }
        return self::createTournament(CupTournament::SCOPE_CHAMPIONS, CupTournament::COUNTRY_INTERNATIONAL, $season, $participants, $targetFinal)
            ? 1
            : 0;
    }

    /**
     * Issue #81: when the cup of $season is expected to open (round 1), with the same rule
     * ensure*Cups() applies (SIP-0295: final anchored right after the league season, counted
     * backward one week per round). Null when it cannot be known yet (league calendar missing,
     * too few participants) or the cup already exists.
     */
    public static function expectedOpenDate(string $scope, string $countryCode, int $season): ?int
    {
        if (CupTournament::findOne(['scope' => $scope, 'country_code' => $countryCode, 'season' => $season])) {
            return null;
        }

        if ($scope === CupTournament::SCOPE_CHAMPIONS) {
            $leagues = Competition::find()
                ->where(['type' => Competition::TYPE_LEAGUE, 'tier' => Competition::TIER_A, 'season' => $season])
                ->orderBy(['country_code' => SORT_ASC, 'id' => SORT_ASC])
                ->all();
            if ($season <= 1 || $leagues === [] || self::championsQuota(count($leagues)) === 0) {
                return null;
            }
            $participants = count(self::championsParticipants($leagues, self::championsRunnerUpSlots(count($leagues)), $season - 1));
            $targetFinal = self::championsFinalTargetDate($leagues, $season);
        } else {
            $participants = count(self::nationalParticipants(strtoupper($countryCode), $season));
            $targetFinal = self::nationalFinalTargetDate(strtoupper($countryCode), $season);
        }

        if ($targetFinal === null || $participants < 2) {
            return null;
        }

        return $targetFinal - self::totalRounds($participants) * 7 * 86400;
    }

    /** @param Competition[] $leagues */
    private static function leagueSeasonEndDate(array $leagues): ?int
    {
        if ($leagues === []) {
            return null;
        }
        $ids = array_map(static fn(Competition $competition): int => (int) $competition->id, $leagues);
        $max = Fixture::find()->where(['competition_id' => $ids])->max('match_date');
        return $max !== null ? (int) $max : null;
    }

    private static function nationalFinalTargetDate(string $country, int $season): ?int
    {
        $leagues = Competition::find()
            ->where(['type' => Competition::TYPE_LEAGUE, 'country_code' => $country, 'season' => $season])
            ->all();
        $leagueEnd = self::leagueSeasonEndDate($leagues);
        if ($leagueEnd === null) {
            return null;
        }
        return self::findRoundDate(CupTournament::SCOPE_NATIONAL, [], $leagueEnd + 86400);
    }

    /** @param Competition[] $tierALeagues */
    private static function championsFinalTargetDate(array $tierALeagues, int $season): ?int
    {
        $leagueEnd = self::leagueSeasonEndDate($tierALeagues);
        if ($leagueEnd === null) {
            return null;
        }
        $notBefore = $leagueEnd;
        $countries = array_unique(array_map(
            static fn(Competition $competition): string => strtoupper((string) $competition->country_code),
            $tierALeagues
        ));
        foreach ($countries as $country) {
            $nationalTarget = self::nationalFinalTargetDate($country, $season);
            if ($nationalTarget !== null) {
                $notBefore = max($notBefore, $nationalTarget);
            }
        }
        return self::findRoundDate(CupTournament::SCOPE_CHAMPIONS, [], $notBefore + 86400);
    }

    /** True once round 1 must start for a weekly backward count from $targetFinal to land on time. */
    private static function timeToOpenRound1(int $targetFinal, int $totalRounds): bool
    {
        return time() >= $targetFinal - $totalRounds * 7 * 86400;
    }

    /**
     * SIP-0295: recomputed on every call instead of persisted, from columns the cup already
     * has (scope/country_code/season) — avoids a schema change, and as a side effect applies
     * the new anchoring to cups that were already in progress before this change shipped.
     */
    private static function finalTargetDateFor(CupTournament $cup): ?int
    {
        if ($cup->scope === CupTournament::SCOPE_CHAMPIONS) {
            $leagues = Competition::find()
                ->where(['type' => Competition::TYPE_LEAGUE, 'tier' => Competition::TIER_A])
                ->all();
            return self::championsFinalTargetDate($leagues, (int) $cup->season);
        }
        return self::nationalFinalTargetDate((string) $cup->country_code, (int) $cup->season);
    }

    /** @return array<int,array<string,int|string>> */
    private static function nationalParticipants(string $country, int $season): array
    {
        $competitions = Competition::find()
            ->where(['type' => Competition::TYPE_LEAGUE, 'country_code' => $country, 'season' => $season])
            ->orderBy(['tier' => SORT_ASC, 'group_number' => SORT_ASC])
            ->all();
        $rows = [];
        foreach ($competitions as $competition) {
            foreach (self::rankedRows($competition) as $rank => $standing) {
                $rows[] = [
                    'team_id' => (int) $standing['team_id'],
                    'source_competition_id' => (int) $competition->id,
                    'qualification_rank' => $rank + 1,
                    'tier' => (int) $competition->tier,
                    'points' => (int) $standing['points'],
                    'gd' => (int) $standing['gd'],
                    'goals_for' => (int) $standing['goals_for'],
                ];
            }
        }
        usort($rows, static fn(array $a, array $b): int =>
            [$a['tier'], $a['qualification_rank'], -$a['points'], -$a['gd'], -$a['goals_for'], $a['team_id']]
            <=> [$b['tier'], $b['qualification_rank'], -$b['points'], -$b['gd'], -$b['goals_for'], $b['team_id']]
        );
        return self::uniqueTeams($rows);
    }

    /** @param Competition[] $leagues @return array<int,array<string,int|string>> */
    private static function championsParticipants(array $leagues, int $runnerUpSlots, int $qualificationSeason): array
    {
        $winners = [];
        $runnerUps = [];
        foreach ($leagues as $competition) {
            $archived = Yii::$app->db->createCommand(
                'SELECT team_id, final_position, points, goals_for,
                        (goals_for - goals_against) AS gd
                 FROM {{%standing_archive}}
                 WHERE competition_id = :competition
                   AND season = :season
                   AND final_position <= 2
                 ORDER BY final_position ASC, team_id ASC',
                [
                    ':competition' => (int) $competition->id,
                    ':season' => $qualificationSeason,
                ]
            )->queryAll();
            if ($archived === []) {
                return [];
            }
            foreach ($archived as $standing) {
                $row = [
                    'team_id' => (int) $standing['team_id'],
                    'source_competition_id' => (int) $competition->id,
                    'qualification_rank' => (int) $standing['final_position'],
                    'tier' => Competition::TIER_A,
                    'points' => (int) $standing['points'],
                    'gd' => (int) $standing['gd'],
                    'goals_for' => (int) $standing['goals_for'],
                ];
                if ((int) $standing['final_position'] === 1) {
                    $winners[] = $row;
                } elseif ((int) $standing['final_position'] === 2) {
                    $runnerUps[] = $row;
                }
            }
        }
        if (count($winners) !== count($leagues) || count($runnerUps) < $runnerUpSlots) {
            return [];
        }
        usort($winners, static fn(array $a, array $b): int =>
            [-$a['points'], -$a['gd'], -$a['goals_for'], $a['team_id']]
            <=> [-$b['points'], -$b['gd'], -$b['goals_for'], $b['team_id']]
        );
        return self::uniqueTeams(array_merge(
            $winners,
            self::bestChampionsRunnerUps($runnerUps, $runnerUpSlots)
        ));
    }

    /** @return array<int,array<string,int>> */
    private static function rankedRows(Competition $competition): array
    {
        return Yii::$app->db->createCommand(
            'SELECT team_id, points, goals_for, (goals_for - goals_against) AS gd
             FROM {{%standing}}
             WHERE competition_id = :competition
             ORDER BY points DESC, (goals_for - goals_against) DESC, goals_for DESC, team_id ASC',
            [':competition' => (int) $competition->id]
        )->queryAll();
    }

    /** @param array<int,array<string,int|string>> $rows @return array<int,array<string,int|string>> */
    private static function uniqueTeams(array $rows): array
    {
        $seen = [];
        return array_values(array_filter($rows, static function (array $row) use (&$seen): bool {
            $id = (int) $row['team_id'];
            if (isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
            return true;
        }));
    }

    /** @param Competition[] $leagues */
    private static function leaguesReadyForCupCreation(array $leagues): bool
    {
        if ($leagues === []) {
            return false;
        }

        $season = (int) $leagues[0]->season;
        foreach ($leagues as $league) {
            if ((int) $league->season !== $season) {
                return false;
            }
            if (!Fixture::find()->where([
                'competition_id' => (int) $league->id,
                'status' => Fixture::STATUS_SCHEDULED,
            ])->exists()) {
                return false;
            }
            if (!Yii::$app->db->createCommand(
                'SELECT 1 FROM {{%standing}} WHERE competition_id = :competition LIMIT 1',
                [':competition' => (int) $league->id]
            )->queryScalar()) {
                return false;
            }
        }
        return true;
    }

    /**
     * SIP-0295: $targetFinalDate anchors every round of this cup backward from the final,
     * instead of advancing "as soon as possible" from the creation tick.
     *
     * @param array<int,array<string,int|string>> $participants
     */
    private static function createTournament(string $scope, string $country, int $season, array $participants, ?int $targetFinalDate = null): bool
    {
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            $competition = new Competition();
            $competition->name = $scope === CupTournament::SCOPE_NATIONAL
                ? "National Cup {$country} S{$season}"
                : "Champions Cup S{$season}";
            $competition->season = $season;
            $competition->type = Competition::TYPE_CUP;
            $competition->tier = Competition::TIER_A;
            $competition->group_number = 0;
            $competition->country_code = $country;
            if (!$competition->save(false)) {
                throw new \RuntimeException('Unable to create cup competition.');
            }

            $cup = new CupTournament();
            $cup->competition_id = (int) $competition->id;
            $cup->scope = $scope;
            $cup->country_code = $country;
            $cup->season = $season;
            $cup->status = CupTournament::STATUS_IN_PROGRESS;
            $cup->current_round = 1;
            $cup->total_rounds = self::totalRounds(count($participants));
            $cup->save(false);

            $teamIds = [];
            foreach ($participants as $index => $row) {
                $participant = new CupParticipant();
                $participant->cup_id = (int) $cup->id;
                $participant->team_id = (int) $row['team_id'];
                $participant->source_competition_id = (int) $row['source_competition_id'];
                $participant->qualification_rank = (int) $row['qualification_rank'];
                $participant->seed = $index + 1;
                $participant->created_at = time();
                $participant->save(false);
                $teamIds[] = (int) $row['team_id'];
            }

            $openingTeamIds = $teamIds;
            $padBracket = true;
            if ($scope === CupTournament::SCOPE_NATIONAL) {
                $openingPlan = self::nationalOpeningPlan($participants);
                if ($openingPlan !== null) {
                    $openingTeamIds = $openingPlan['preliminary'];
                    $padBracket = false;
                }
            }

            // SIP-0295: round 1 opens as close as possible to "now" (the gate that got us
            // here already waited until it was time), but never earlier than the backward
            // slot for round 1 if the final target implies starting later than today.
            $from = time();
            if ($targetFinalDate !== null) {
                $from = max($from, $targetFinalDate - (int) $cup->total_rounds * 7 * 86400);
            }
            $date = self::findRoundDate($scope, $openingTeamIds, $from, (int) $competition->id);
            self::createRound($cup, $openingTeamIds, 1, $date, $padBracket);
            $tx->commit();

            self::notifyParticipants($cup, $teamIds);
            return true;
        } catch (\Throwable $e) {
            $tx->rollBack();
            Yii::error('Cup creation failed: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    /** @param int[] $orderedTeamIds */
    /**
     * SIP-0258: sorteggio casa/trasferta per un tie, deterministico e riproducibile.
     * Dipende dalla coppia (indipendente dall'ordine), dalla coppa e dal turno: ~50/50, vario tra i
     * tie e idempotente. Se true, casa e trasferta vanno scambiate rispetto all'assegnazione
     * posizionale di default.
     */
    public static function drawHomeSwap(int $cupId, int $roundNo, int $teamA, int $teamB): bool
    {
        $lo = min($teamA, $teamB);
        $hi = max($teamA, $teamB);
        return (crc32("{$cupId}-{$roundNo}-{$lo}-{$hi}") & 1) === 1;
    }

    private static function createRound(CupTournament $cup, array $orderedTeamIds, int $roundNo, int $date, bool $padBracket): void
    {
        self::rescheduleFriendlyConflicts($orderedTeamIds, $date);
        $slots = array_values($orderedTeamIds);
        if ($padBracket) {
            $slots = array_pad($slots, self::bracketSize(count($slots)), null);
        }
        $pairCount = (int) (count($slots) / 2);
        for ($i = 0; $i < $pairCount; $i++) {
            $homeId = $slots[$i] !== null ? (int) $slots[$i] : null;
            $awayId = $slots[count($slots) - 1 - $i] !== null ? (int) $slots[count($slots) - 1 - $i] : null;

            // SIP-0258: sorteggio casa/trasferta per i tie reali (non bye). L'accoppiamento
            // posizionale lasciava sempre in trasferta chi restava nella seconda metà del tabellone
            // (nessun botteghino). Il sorteggio è deterministico sulla coppia + coppa + turno.
            if ($homeId !== null && $awayId !== null
                && self::drawHomeSwap((int) $cup->id, $roundNo, $homeId, $awayId)) {
                [$homeId, $awayId] = [$awayId, $homeId];
            }

            $tie = new CupTie();
            $tie->cup_id = (int) $cup->id;
            $tie->round_no = $roundNo;
            $tie->tie_order = $i + 1;
            $tie->home_team_id = $homeId;
            $tie->away_team_id = $awayId;

            if ($homeId === null || $awayId === null) {
                $tie->winner_team_id = $homeId ?? $awayId;
                $tie->status = CupTie::STATUS_BYE;
                $tie->save(false);
                continue;
            }

            $fixture = new Fixture();
            $fixture->competition_id = (int) $cup->competition_id;
            $fixture->home_team_id = $homeId;
            $fixture->away_team_id = $awayId;
            $fixture->match_date = $date;
            $fixture->status = Fixture::STATUS_SCHEDULED;
            $fixture->language = Fixture::langFromHomeTeam($homeId);
            $fixture->save(false);

            $tie->fixture_id = (int) $fixture->id;
            $tie->status = CupTie::STATUS_SCHEDULED;
            $tie->save(false);
        }
    }

    /** @param CupTie[] $roundTies @return int[] */
    private static function waitingParticipantIds(CupTournament $cup, array $roundTies): array
    {
        $roundTeamIds = [];
        foreach ($roundTies as $tie) {
            if ($tie->home_team_id !== null) {
                $roundTeamIds[] = (int) $tie->home_team_id;
            }
            if ($tie->away_team_id !== null) {
                $roundTeamIds[] = (int) $tie->away_team_id;
            }
        }

        return array_map('intval', CupParticipant::find()
            ->select('team_id')
            ->where(['cup_id' => (int) $cup->id, 'eliminated_round' => null])
            ->andWhere(['not in', 'team_id', array_values(array_unique($roundTeamIds))])
            ->orderBy(['seed' => SORT_ASC])
            ->column());
    }

    /** @param int[] $teamIds */
    private static function rescheduleFriendlyConflicts(array $teamIds, int $cupDate): void
    {
        [$start, $end] = FixtureScheduleHelper::italianDayBounds($cupDate);
        $friendlies = Fixture::find()
            ->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->with(['homeTeam', 'awayTeam'])
            ->where(['c.type' => Competition::TYPE_FRIENDLY, 'f.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['between', 'f.match_date', $start, $end])
            ->andWhere(['or', ['f.home_team_id' => $teamIds], ['f.away_team_id' => $teamIds]])
            ->orderBy(['f.id' => SORT_ASC])
            ->all();

        foreach ($friendlies as $fixture) {
            $newDate = FriendlyChallengeService::nextFriendlySlot(
                $cupDate + 86400,
                (int) $fixture->home_team_id,
                (int) $fixture->away_team_id
            );
            $fixture->match_date = $newDate;
            $fixture->save(false, ['match_date', 'updated_at']);
            FriendlyChallenge::updateAll(['proposed_at' => $newDate], ['fixture_id' => (int) $fixture->id]);

            foreach ([$fixture->homeTeam, $fixture->awayTeam] as $team) {
                if (!$team->user_id) {
                    continue;
                }
                UserLanguage::run((int) $team->user_id, static fn (): int => NotificationService::notify(
                    (int) $team->user_id,
                    NewsItem::CAT_MATCH,
                    'C',
                    Yii::t('app', 'Friendly match rescheduled'),
                    Yii::t('app', 'A cup fixture takes priority. Your friendly match has moved to {date}.', [
                        'date' => Yii::$app->formatter->asDatetime($newDate, 'php:d/m/Y H:i'),
                    ]),
                    '/friendly/index',
                    1,
                    null
                ));
            }
        }
    }

    /** @param int[] $teamIds */
    private static function findRoundDate(string $scope, array $teamIds, int $from, ?int $excludeCompetitionId = null): int
    {
        $dow = self::configuredDow($scope);
        $candidate = FixtureScheduleHelper::nextItalianWeekdayAtHour($from, $dow, 15, 6 * 3600);
        for ($attempt = 0; $attempt < 35; $attempt++) {
            [$start, $end] = FixtureScheduleHelper::italianDayBounds($candidate);
            $conflict = Fixture::find()
                ->alias('f')
                ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
                ->where(['between', 'f.match_date', $start, $end])
                ->andWhere(['!=', 'f.status', Fixture::STATUS_FINISHED])
                ->andWhere(['not in', 'c.type', [Competition::TYPE_FRIENDLY, Competition::TYPE_YOUTH, Competition::TYPE_ADMIN_TEST]])
                ->andWhere(['or', ['f.home_team_id' => $teamIds], ['f.away_team_id' => $teamIds]])
                ->andFilterWhere(['!=', 'f.competition_id', $excludeCompetitionId])
                ->exists();
            if (!$conflict) {
                return $candidate;
            }
            $candidate = FixtureScheduleHelper::addItalianDaysAtHour($candidate, 1, 15);
        }
        throw new \RuntimeException('No conflict-free cup date found within 35 days.');
    }

    private static function configuredDow(string $scope): int
    {
        $key = $scope === CupTournament::SCOPE_CHAMPIONS ? 'GM_CHAMPIONS_CUP_DOW' : 'GM_NATIONAL_CUP_DOW';
        $fallback = $scope === CupTournament::SCOPE_CHAMPIONS ? self::DEFAULT_CHAMPIONS_DOW : self::DEFAULT_NATIONAL_DOW;
        $value = (int) (getenv($key) ?: $fallback);
        return max(1, min(7, $value));
    }

    /** @param CupTie[] $ties */
    private static function lastRoundDate(array $ties): int
    {
        $last = time();
        foreach ($ties as $tie) {
            if ($tie->fixture) {
                $last = max($last, (int) $tie->fixture->match_date);
            }
        }
        return $last;
    }

    private static function winnerForFixture(Fixture $fixture): ?int
    {
        if ($fixture->home_score === null || $fixture->away_score === null) {
            return null;
        }
        if ((int) $fixture->home_score !== (int) $fixture->away_score) {
            return (int) $fixture->home_score > (int) $fixture->away_score
                ? (int) $fixture->home_team_id
                : (int) $fixture->away_team_id;
        }

        if ($fixture->home_penalties === null || $fixture->away_penalties === null || (int) $fixture->home_penalties === (int) $fixture->away_penalties) {
            [$homePenalties, $awayPenalties] = self::deterministicShootout((int) $fixture->id);
            $fixture->home_penalties = $homePenalties;
            $fixture->away_penalties = $awayPenalties;
            $fixture->save(false, ['home_penalties', 'away_penalties']);
        }
        return (int) $fixture->home_penalties > (int) $fixture->away_penalties
            ? (int) $fixture->home_team_id
            : (int) $fixture->away_team_id;
    }

    /** Safety net for old/aborted cup fixtures; normal live games resolve penalties in-engine. */
    private static function deterministicShootout(int $fixtureId): array
    {
        $home = 3 + ($fixtureId % 3);
        $away = 3 + ((int) floor($fixtureId / 3) % 3);
        if ($home === $away) {
            ($fixtureId % 2 === 0) ? $home++ : $away++;
        }
        return [$home, $away];
    }

    private static function completeTournament(CupTournament $cup, int $winnerId, int $runnerUpId): void
    {
        $winnerPrize = self::prize($cup->scope, true);
        $runnerPrize = self::prize($cup->scope, false);
        $awards = [];
        $tx = Yii::$app->db->beginTransaction();
        try {
            $locked = Yii::$app->db->createCommand(
                'SELECT status, prize_paid FROM {{%cup_tournament}} WHERE id = :id FOR UPDATE',
                [':id' => (int) $cup->id]
            )->queryOne();
            if (!$locked || $locked['status'] !== CupTournament::STATUS_IN_PROGRESS || (int) $locked['prize_paid'] !== 0) {
                $tx->rollBack();
                return;
            }

            foreach ([[$winnerId, $winnerPrize, true], [$runnerUpId, $runnerPrize, false]] as [$teamId, $amount, $winner]) {
                $team = Team::findOne((int) $teamId);
                if (!$team) {
                    continue;
                }
                Team::updateAll(['budget' => new Expression('budget + ' . (int) $amount)], ['id' => (int) $teamId]);
                TeamTransaction::log(
                    (int) $teamId,
                    TeamTransaction::CAT_CUP_PRIZE,
                    (int) $amount,
                    Yii::t('app', '{cup} prize, season {season}', ['cup' => $cup->competition->name, 'season' => $cup->season])
                );
                if ($team->user_id) {
                    $awards[] = [$team, $winner];
                }
            }

            CupTournament::updateAll([
                'status' => CupTournament::STATUS_COMPLETED,
                'winner_team_id' => $winnerId,
                'runner_up_team_id' => $runnerUpId,
                'prize_paid' => 1,
                'updated_at' => time(),
            ], ['id' => (int) $cup->id]);
            $cup->refresh();
            CompetitionHonourService::record(CompetitionHonourService::cupTitle($cup));
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        foreach ($awards as [$team, $winner]) {
            $type = $cup->scope === CupTournament::SCOPE_CHAMPIONS
                ? ($winner ? ManagerTrophy::TYPE_CHAMPIONS_CUP : ManagerTrophy::TYPE_CHAMPIONS_CUP_RUNNER)
                : ($winner ? ManagerTrophy::TYPE_NATIONAL_CUP : ManagerTrophy::TYPE_NATIONAL_CUP_RUNNER);
            UserLanguage::run((int) $team->user_id, static fn (): bool => TrophyService::award(
                (int) $team->user_id,
                $type,
                (int) $cup->season,
                (int) $team->id,
                (int) $cup->competition_id,
                Yii::t('app', $winner ? '{team} won {cup}.' : '{team} reached the final of {cup}.', [
                    'team' => $team->name,
                    'cup' => $cup->competition->name,
                ])
            ));
        }
    }

    private static function prize(string $scope, bool $winner): int
    {
        $key = $scope === CupTournament::SCOPE_CHAMPIONS
            ? ($winner ? 'GM_CHAMPIONS_CUP_WINNER_PRIZE' : 'GM_CHAMPIONS_CUP_RUNNER_PRIZE')
            : ($winner ? 'GM_NATIONAL_CUP_WINNER_PRIZE' : 'GM_NATIONAL_CUP_RUNNER_PRIZE');
        $fallback = $scope === CupTournament::SCOPE_CHAMPIONS
            ? ($winner ? 3_000_000 : 1_000_000)
            : ($winner ? 1_500_000 : 500_000);
        return max(0, (int) (getenv($key) ?: $fallback));
    }

    /** @param int[] $teamIds */
    private static function notifyParticipants(CupTournament $cup, array $teamIds): void
    {
        $teams = Team::find()->where(['id' => $teamIds])->andWhere(['not', ['user_id' => null]])->all();
        foreach ($teams as $team) {
            UserLanguage::run((int) $team->user_id, static fn (): int => NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_MATCH,
                'C',
                Yii::t('app', 'Cup draw completed'),
                Yii::t('app', '{team} will play in {cup}. Open the bracket for fixtures and dates.', [
                    'team' => $team->name,
                    'cup' => $cup->competition->name,
                ]),
                $cup->scope === CupTournament::SCOPE_CHAMPIONS ? '/cup/champions' : '/cup/national',
                1,
                null
            ));
        }
    }
}
