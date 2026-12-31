<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchEvent;
use app\models\Player;
use app\models\Standing;
use app\models\Team;
use yii\db\Expression;
use yii\helpers\Html;

final class FixtureViewHelper
{
    public const PREMATCH_LIVE_WINDOW_SECONDS = 900;

    public const LIVE_SIGNIFICANT_TYPES = [
        'pre_match',
        'goal',
        'gk_save',
        'near_miss',
        'substitution',
        'tactic_change',
        'half_time',
        'full_time',
        'kickoff',
        'second_half_start',
        'extra_time_interval',
        'extra_time_start',
        'extra_time_half_time',
        'extra_time_second_half_start',
        'penalty_shootout_wait',
        'penalty_shootout_start',
        'penalty_shootout_taker',
        'penalty_shootout_goal',
        'penalty_shootout_saved',
        'penalty_shootout_miss',
        'penalty_shootout',
    ];

    /**
     * #140: keeper events whose team_side is the side that SHOT (the engine stores the attacker);
     * the save belongs to the other side's keeper. talent_reflex_save already carries the keeper's side.
     */
    public const SAVE_EVENTS_WITH_SHOOTER_SIDE = ['gk_save', 'penalty_shootout_saved'];

    private function __construct()
    {
    }

    /**
     * Translated, display-ready labels of match event types, shared by the replay and the report
     * Highlights (#140: the report printed the raw type, e.g. "GK SAVE").
     *
     * @return array<string,string>
     */
    public static function eventLabels(): array
    {
        return [
            'pre_match' => \Yii::t('app', 'PRE-MATCH'),
            'goal' => \Yii::t('app', 'GOAL'),
            'gk_save' => \Yii::t('app', 'SAVE'),
            'near_miss' => \Yii::t('app', 'NEAR MISS'),
            'substitution' => \Yii::t('app', 'SUBSTITUTION'),
            'tactic_change' => \Yii::t('app', 'TACTIC CHANGE'),
            'half_time' => \Yii::t('app', 'HALF TIME'),
            'half_time_analysis' => \Yii::t('app', 'HALF-TIME ANALYSIS'),
            'full_time' => \Yii::t('app', 'FULL TIME'),
            'full_time_analysis' => \Yii::t('app', 'FINAL ANALYSIS'),
            'kickoff' => \Yii::t('app', 'KICK-OFF'),
            'goal_restart' => \Yii::t('app', 'PLAY RESTARTS'),
            'second_half_start' => \Yii::t('app', 'SECOND HALF'),
            'extra_time_interval' => \Yii::t('app', 'EXTRA TIME PREPARATION'),
            'extra_time_start' => \Yii::t('app', 'EXTRA TIME'),
            'extra_time_half_time' => \Yii::t('app', 'EXTRA-TIME INTERVAL'),
            'extra_time_second_half_start' => \Yii::t('app', 'SECOND EXTRA-TIME PERIOD'),
            'penalty_shootout_wait' => \Yii::t('app', 'PENALTY SHOOTOUT PREPARATION'),
            'penalty_shootout_start' => \Yii::t('app', 'PENALTY SHOOTOUT'),
            'penalty_shootout_taker' => \Yii::t('app', 'PENALTY TAKER'),
            'penalty_shootout_goal' => \Yii::t('app', 'PENALTY SCORED'),
            'penalty_shootout_saved' => \Yii::t('app', 'PENALTY SAVED'),
            'penalty_shootout_miss' => \Yii::t('app', 'PENALTY MISSED'),
            'penalty_shootout' => \Yii::t('app', 'PENALTY SHOOTOUT'),
            'yellow_card' => \Yii::t('app', 'YELLOW CARD'),
            'red_card' => \Yii::t('app', 'RED CARD'),
            'midfield_duel' => \Yii::t('app', 'MIDFIELD DUEL'),
            'attack_attempt' => \Yii::t('app', 'ATTACK'),
            'corner' => \Yii::t('app', 'CORNER'),
            'freekick' => \Yii::t('app', 'FREE KICK'),
            'penalty_awarded' => \Yii::t('app', 'PENALTY'),
            'penalty_miss' => \Yii::t('app', 'PENALTY MISSED'),
            'setpiece_setup' => \Yii::t('app', 'SETUP'),
            'offside' => \Yii::t('app', 'OFFSIDE'),
            'offside_trap_success' => \Yii::t('app', 'OFFSIDE TRAP'),
            'offside_trap_fail' => \Yii::t('app', 'OFFSIDE TRAP BEATEN'),
            'talent_dribbling_success' => \Yii::t('app', 'DRIBBLING TALENT'),
            'talent_marking_stop' => \Yii::t('app', 'MARKING TALENT'),
            'talent_speed_break' => \Yii::t('app', 'SPEED TALENT'),
            'talent_heading_open_play' => \Yii::t('app', 'HEADING TALENT'),
            'talent_heading_goal' => \Yii::t('app', 'HEADING TALENT'),
            'talent_vision' => \Yii::t('app', 'VISION TALENT'),
            'talent_creativity' => \Yii::t('app', 'CREATIVITY TALENT'),
            'talent_finishing' => \Yii::t('app', 'FINISHING TALENT'),
            'talent_reflex_save' => \Yii::t('app', 'REFLEX TALENT'),
            'talent_composure' => \Yii::t('app', 'COMPOSURE TALENT'),
            'talent_set_piece' => \Yii::t('app', 'SET-PIECE TALENT'),
        ];
    }

    /** Label of one event type; an unknown type keeps the old readable fallback. */
    public static function eventLabel(string $type): string
    {
        return self::eventLabels()[$type] ?? strtoupper(str_replace('_', ' ', $type));
    }

    /** #140: the side an event is credited to in the report (a save goes to the keeper's side). */
    public static function creditedSide(string $type, ?string $teamSide): ?string
    {
        if ($teamSide !== 'home' && $teamSide !== 'away') {
            return null;
        }
        if (in_array($type, self::SAVE_EVENTS_WITH_SHOOTER_SIDE, true)) {
            return $teamSide === 'home' ? 'away' : 'home';
        }
        return $teamSide;
    }

    public static function renderEventHighlightDetail(MatchEvent $event, string $fallbackName = ''): string
    {
        $detail = $event->getDetailArray();
        $firstName = static function (array $keys) use ($detail, $fallbackName): string {
            foreach ($keys as $key) {
                $value = trim((string) ($detail[$key] ?? ''));
                if ($value !== '') {
                    return $value;
                }
            }
            return $fallbackName;
        };
        $parts = [];

        switch ((string) $event->type) {
            case 'goal':
                $scorer = $firstName(['scorer_name', 'player_attacker', 'taker_name']);
                if ($scorer !== '') {
                    $parts[] = \Yii::t('app', 'Scorer: {name}', ['name' => $scorer]);
                }
                $assist = trim((string) ($detail['assister_name'] ?? $detail['player_assist'] ?? ''));
                if ($assist !== '') {
                    $parts[] = \Yii::t('app', 'Assist: {name}', ['name' => $assist]);
                }
                if (isset($detail['home_score'], $detail['away_score'])) {
                    $parts[] = \Yii::t('app', 'Result') . ': '
                        . (int) $detail['home_score'] . '–' . (int) $detail['away_score'];
                }
                break;
            case 'gk_save':
                $keeper = $firstName(['gk_name', 'player_gk']);
                if ($keeper !== '') {
                    $parts[] = \Yii::t('app', 'Goalkeeper: {name}', ['name' => $keeper]);
                }
                $shooter = trim((string) ($detail['shooter_name'] ?? $detail['player_attacker'] ?? $detail['taker_name'] ?? ''));
                if ($shooter !== '') {
                    $parts[] = \Yii::t('app', 'Shot: {name}', ['name' => $shooter]);
                }
                break;
            case 'near_miss':
            case 'penalty_miss':
                $shooter = $firstName(['shooter_name', 'player_attacker', 'taker_name']);
                if ($shooter !== '') {
                    $parts[] = \Yii::t('app', 'Shot: {name}', ['name' => $shooter]);
                }
                break;
            case 'corner':
            case 'freekick':
            case 'penalty_awarded':
            case 'setpiece_setup':
                $taker = $firstName(['taker_name', 'player_attacker', 'player_name']);
                if ($taker !== '') {
                    $parts[] = \Yii::t('app', 'Set piece: {name}', ['name' => $taker]);
                }
                break;
            case 'substitution':
                $incoming = trim((string) ($detail['in_name'] ?? ''));
                $outgoing = trim((string) ($detail['out_name'] ?? ''));
                if ($incoming !== '') {
                    $parts[] = \Yii::t('app', 'Enter') . ': ' . $incoming;
                }
                if ($outgoing !== '') {
                    $parts[] = \Yii::t('app', 'leaves') . ': ' . $outgoing;
                }
                break;
            case 'yellow_card':
            case 'red_card':
            case 'injury':
                $player = $firstName(['player_name', 'player_attacker']);
                if ($player !== '') {
                    $parts[] = \Yii::t('app', 'Player: {name}', ['name' => $player]);
                }
                break;
            case 'kickoff':
            case 'second_half_start':
                $team = trim((string) ($detail['kickoff_team'] ?? ''));
                if ($team !== '') {
                    $parts[] = \Yii::t('app', 'Kick-off: {team}', ['team' => $team]);
                }
                break;
            case 'half_time':
                if (isset($detail['home'], $detail['away'])) {
                    $parts[] = \Yii::t('app', 'Half time') . ': '
                        . (int) $detail['home'] . '–' . (int) $detail['away'];
                }
                break;
            case 'full_time':
                if (isset($detail['home'], $detail['away'])) {
                    $parts[] = \Yii::t('app', 'Final') . ': '
                        . (int) $detail['home'] . '–' . (int) $detail['away'];
                }
                break;
            default:
                $player = $firstName(['talent_player_name', 'player_name', 'player_attacker']);
                if ($player !== '') {
                    $parts[] = \Yii::t('app', 'Player: {name}', ['name' => $player]);
                }
        }

        if ($parts === [] && !empty($detail['description'])) {
            $parts[] = (string) $detail['description'];
        }

        return Html::encode(implode(' · ', $parts));
    }

    public static function ensureUiColors(Fixture $fixture): void
    {
        if ($fixture->homeTeam) {
            $fixture->homeTeam->ensureUiColors();
        }
        if ($fixture->awayTeam) {
            $fixture->awayTeam->ensureUiColors();
        }
    }

    /**
     * The two sides of a fixture in the REAL order — home first, away second — with a flag on
     * whichever is the viewer's team.
     *
     * The dashboard used to draw the viewer's own team on the left every time, so an away
     * match showed the scoreboard mirrored against reality. The home/away order is a property
     * of the fixture, not of who is looking: this is the one place that decides it, reused by
     * every card that draws a "home VS away" block.
     *
     * @return array{home:?Team,away:?Team,homeIsMine:bool,awayIsMine:bool,iAmHome:bool}
     */
    public static function orderedSides(Fixture $fixture, int $myTeamId): array
    {
        $iAmHome = (int) $fixture->home_team_id === $myTeamId;

        return [
            'home'       => $fixture->homeTeam,
            'away'       => $fixture->awayTeam,
            'homeIsMine' => $iAmHome,
            'awayIsMine' => (int) $fixture->away_team_id === $myTeamId,
            'iAmHome'    => $iAmHome,
        ];
    }

    public static function shouldOpenLive(Fixture $fixture, ?int $now = null): bool
    {
        if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
            return false;
        }

        if ((int) $fixture->status === Fixture::STATUS_PLAYING) {
            return true;
        }

        $now ??= time();
        $secondsToKickoff = (int) $fixture->match_date - $now;

        return $secondsToKickoff <= self::PREMATCH_LIVE_WINDOW_SECONDS;
    }

    /**
     * @return array{0:string,id:int}
     */
    public static function primaryMatchRoute(Fixture $fixture, ?int $now = null): array
    {
        return [
            self::shouldOpenLive($fixture, $now) ? '/fixture/live' : '/fixture/view',
            'id' => (int) $fixture->id,
        ];
    }

    public static function competitionLabel(Fixture $fixture): string
    {
        $competition = $fixture->competition;

        return match ((string) $competition->type) {
            Competition::TYPE_FRIENDLY => \Yii::t('app', 'Friendly'),
            Competition::TYPE_CUP => (string) $competition->country_code === CupTournament::COUNTRY_INTERNATIONAL
                ? \Yii::t('app', 'Champions Cup')
                : \Yii::t('app', 'National Cup'),
            Competition::TYPE_LEAGUE => \Yii::t('app', 'League') . ' · ' . $competition->getLabel(),
            Competition::TYPE_PLAYOFF => \Yii::t('app', 'Playoff'),
            default => $competition->name,
        };
    }

    public static function ensurePreMatchEvent(Fixture $fixture): void
    {
        if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
            return;
        }

        $preExists = MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'type' => 'pre_match'])
            ->exists();
        if ($preExists) {
            return;
        }

        try {
            $lang = in_array((string) $fixture->language, ['it-IT', 'en-US'], true)
                ? (string) $fixture->language
                : 'it-IT';
            // SIP-0315: the stored weather code (assigned now if still missing), narrated
            // in the fixture language like the Go pre-match.
            $weatherCode = MatchWeather::ensureFor($fixture) ?? MatchWeather::NEUTRAL;
            [$weather, $field] = UserLanguage::runIn($lang, static fn (): array => [
                mb_strtolower((string) MatchWeather::label($weatherCode)),
                (string) MatchWeather::pitchLabel($weatherCode),
            ]);
            // SIP-0289 DEP-10: operative capacity (built minus active seat damage).
            $cap = $fixture->homeTeam->stadium?->operativeCapacity() ?? 20000;
            $spectators = mt_rand((int) ($cap * 0.55), $cap);
            $home = (string) $fixture->homeTeam->name;
            $away = (string) $fixture->awayTeam->name;
            $subtype = CommentaryTemplateService::competitionSubtype($fixture->competition);
            $description = CommentaryTemplateService::pick(
                'pre_match',
                0,
                [
                    '_lang' => $lang,
                    'home_team' => $home,
                    'away_team' => $away,
                    'stadium' => (string) ($fixture->homeTeam->stadium->name ?? ($lang === 'en-US' ? 'Municipal Stadium' : 'Stadio Comunale')),
                    'competition' => (string) $fixture->competition->name,
                    'spectators' => number_format($spectators, 0, ',', '.'),
                    'weather' => $weather,
                    'field_condition' => $field,
                ],
                $subtype,
                (int) $fixture->id,
                'general',
                $lang
            );
            if ($description === null) {
                $description = $lang === 'en-US'
                    ? "{$home} and {$away} are ready to take the field. {$spectators} supporters at the stadium. Weather: {$weather}."
                    : "{$home} e {$away} pronti a scendere in campo. {$spectators} spettatori allo stadio. Meteo: {$weather}.";
            }

            $pre = new MatchEvent();
            $pre->fixture_id = $fixture->id;
            $pre->minute = 0;
            $pre->type = 'pre_match';
            $pre->team_side = 'home';
            $pre->detail = json_encode([
                'description' => $description,
                'weather' => $weather,
                'field_condition' => $field,
                'spectators' => $spectators,
                'stage' => 'general',
            ], JSON_UNESCAPED_UNICODE);
            $pre->save(false);
        } catch (\Throwable) {
            // Race condition: another request created pre_match meanwhile.
        }
    }

    /**
     * @return MatchEvent[]
     */
    public static function loadLiveSeedEvents(int $fixtureId): array
    {
        return MatchEvent::find()
            ->where(['fixture_id' => $fixtureId])
            ->andWhere(['type' => self::LIVE_SIGNIFICANT_TYPES])
            ->orderBy(['id' => SORT_DESC])
            ->all();
    }

    public static function computeStrength(Team $team): array
    {
        $players = $team->players;
        usort($players, static fn($a, $b) => $b->getNaturalOverall() <=> $a->getNaturalOverall());
        $best = array_slice($players, 0, 11);
        $dept = ['GK' => [], 'DF' => [], 'MF' => [], 'WG' => [], 'FW' => []];
        foreach ($best as $player) {
            $ovr = (int) $player->getNaturalOverall();
            if ($player->position === 'WG') {
                $dept['WG'][] = $ovr;
                $dept['MF'][] = $ovr;
                $dept['FW'][] = $ovr;
            } elseif (isset($dept[$player->position])) {
                $dept[$player->position][] = $ovr;
            }
        }
        $avg = static fn(array $scores) => count($scores) ? (int) round(array_sum($scores) / count($scores)) : 0;

        return [
            'po' => $avg($dept['GK']),
            'def' => $avg($dept['DF']),
            'mid' => $avg($dept['MF']),
            'att' => $avg($dept['FW']),
            'ovr' => count($best) ? (int) round(array_sum(array_map(static fn($p) => (int) $p->getNaturalOverall(), $best)) / count($best)) : 0,
        ];
    }

    public static function renderShieldSvg(
        string $leftColor,
        string $rightColor,
        string $letter,
        int $width = 36,
        int $height = 40,
        string $prefix = 'shield',
        ?string $matchSide = null
    ): string {
        static $id = 0;
        $id++;
        $clipLeft = $prefix . 'L' . $id;
        $clipRight = $prefix . 'R' . $id;
        $safeLetter = Html::encode($letter);
        $matchAttribute = in_array($matchSide, ['home', 'away'], true) ? ' data-match-crest="' . $matchSide . '"' : '';

        return '<svg' . $matchAttribute . ' width="' . $width . '" height="' . $height . '" viewBox="0 0 36 40" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
            . '<defs>'
            . '<clipPath id="' . $clipLeft . '"><rect x="0" y="0" width="18" height="40"/></clipPath>'
            . '<clipPath id="' . $clipRight . '"><rect x="18" y="0" width="18" height="40"/></clipPath>'
            . '</defs>'
            . '<path data-crest-panel="left" d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="' . $leftColor . '" clip-path="url(#' . $clipLeft . ')" opacity=".95"/>'
            . '<path data-crest-panel="right" d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="' . $rightColor . '" clip-path="url(#' . $clipRight . ')" opacity=".95"/>'
            . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="none" stroke="rgba(255,255,255,.18)" stroke-width="1.2"/>'
            . '<path d="M18 5 L31 10 L31 22 Q31 32 18 37 Q5 32 5 22 L5 10 Z" fill="rgba(255,255,255,.08)"/>'
            . '<text x="18" y="24" text-anchor="middle" dominant-baseline="middle" fill="#fff" font-weight="900" font-size="13" font-family="system-ui">' . $safeLetter . '</text>'
            . '</svg>';
    }

    /**
     * Resolve the current Serie A leader and their last finished fixture.
     * Used to feed the homepage "featured match" card and the guest replay page.
     *
     * @return array{competition: ?Competition, team: ?Team, fixture: ?Fixture}
     */
    public static function getSerieALeaderLastFinishedFixture(): array
    {
        $result = ['competition' => null, 'team' => null, 'fixture' => null];

        $competition = Competition::find()
            ->where(['type' => 'league', 'tier' => Competition::TIER_A])
            ->orderBy(['season' => SORT_DESC, 'id' => SORT_DESC])
            ->one();
        if (!$competition) {
            return $result;
        }
        $result['competition'] = $competition;

        $leaderStanding = Standing::find()
            ->where(['competition_id' => $competition->id])
            ->orderBy(new Expression('points DESC, (goals_for - goals_against) DESC, goals_for DESC'))
            ->one();
        if (!$leaderStanding) {
            return $result;
        }
        /** @var Team|null $leaderTeam the relation is missing if the team row was removed */
        $leaderTeam = $leaderStanding->team;
        if ($leaderTeam === null) {
            return $result;
        }
        $result['team'] = $leaderTeam;

        $result['fixture'] = Fixture::find()
            ->where(['competition_id' => $competition->id])
            ->andWhere(['or',
                ['home_team_id' => $leaderStanding->team_id],
                ['away_team_id' => $leaderStanding->team_id],
            ])
            ->andWhere(['status' => Fixture::STATUS_FINISHED])
            ->orderBy(['match_date' => SORT_DESC])
            ->one();

        return $result;
    }

    /**
     * The starters a finished fixture's saved lineup no longer holds, each with a free display zone
     * of the formation's module. Old snapshots lost players after the match (#138: 4 of 11 left in
     * some replays), while player_stat still records who played: whoever played and did not come
     * on as a substitute started. Display only: nothing is written back.
     *
     * @param int[] $presentIds kickoff player ids already placed
     * @param int[] $occupiedZones display zones already taken
     * @return list<array{zone: int, player: Player}>
     */
    public static function missingKickoffStarters(int $fixtureId, int $teamId, string $side, ?Formation $formation, array $presentIds, array $occupiedZones): array
    {
        $need = 11 - count($presentIds);
        if ($need <= 0) {
            return [];
        }
        $cameOn = array_map('intval', array_keys(self::kickoffSubstitutionMap($fixtureId, $side)));
        $playedIds = array_map('intval', (new \yii\db\Query())
            ->select('player_id')
            ->from('{{%player_stat}}')
            ->where(['fixture_id' => $fixtureId, 'team_id' => $teamId])
            ->andWhere(['>', 'minutes_played', 0])
            ->orderBy(['minutes_played' => SORT_DESC, 'player_id' => SORT_ASC])
            ->column());
        $missingIds = array_values(array_diff($playedIds, $cameOn, array_map('intval', $presentIds)));
        if ($missingIds === []) {
            return [];
        }
        $players = Player::find()->where(['id' => $missingIds])->indexBy('id')->all();

        $free = [];
        foreach (FormationAutoHelper::moduleLayout(self::kickoffModule($formation, $teamId)) as $slot) {
            if (!in_array((int) $slot['zone'], array_map('intval', $occupiedZones), true)) {
                $free[] = ['zone' => (int) $slot['zone'], 'role' => $slot['role'] === 'WG' ? 'FW' : (string) $slot['role']];
            }
        }

        $out = [];
        foreach ($missingIds as $id) {
            $player = $players[$id] ?? null;
            if (!$player || (int) $player->is_youth === 1 || $free === [] || count($out) >= $need) {
                continue;
            }
            $position = (string) $player->position;
            $pick = null;
            foreach ($free as $i => $slot) {
                if ($slot['role'] === $position) { $pick = $i; break; }
            }
            if ($pick === null) {
                // no slot of his role left: any outfield slot (a keeper only goes in goal)
                foreach ($free as $i => $slot) {
                    if ($position !== 'GK' && $slot['role'] !== 'GK') { $pick = $i; break; }
                }
            }
            if ($pick === null) {
                continue;
            }
            $out[] = ['zone' => $free[$pick]['zone'], 'player' => $player];
            array_splice($free, $pick, 1);
        }
        return $out;
    }

    private static function kickoffModule(?Formation $formation, int $teamId): string
    {
        if ($formation && (int) ($formation->custom_module_id ?? 0) > 0) {
            try {
                return FormationAutoHelper::resolveModule('custom:' . (int) $formation->custom_module_id, $teamId)['key'];
            } catch (\Throwable) {
                // a deleted custom module: fall back to the name below
            }
        }
        if ($formation && preg_match('/(\d-\d-\d(?:-\d)?)/', (string) $formation->name, $m)) {
            return FormationAutoHelper::normalizeModule($m[1]);
        }
        return FormationAutoHelper::normalizeModule('4-4-2');
    }

    /**
     * Map each CURRENT on-pitch player id to the player who started the match in that same slot,
     * for a finished fixture. formation_slot is mutated in place when a substitution is processed
     * (worker-go/engine/match.go's processMatchCommands), so it holds no history — this walks
     * match_event's substitution trail backwards (out<-in, following multi-substitution chains) to
     * reconstruct the kickoff XI for replay, which must show who STARTED, not who ended the match.
     *
     * @return array<int, int> currentPlayerId => kickoffPlayerId
     */
    public static function kickoffSubstitutionMap(int $fixtureId, string $side): array
    {
        $inToOut = [];
        $subs = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId, 'team_side' => $side, 'type' => 'substitution'])
            ->all();
        foreach ($subs as $sub) {
            $detail = $sub->detail ? (json_decode((string) $sub->detail, true) ?? []) : [];
            if (!empty($detail['in']) && !empty($detail['out'])) {
                $inToOut[(int) $detail['in']] = (int) $detail['out'];
            }
        }
        $result = [];
        foreach (array_keys($inToOut) as $currentId) {
            $id = $currentId;
            $seen = [];
            while (isset($inToOut[$id]) && !isset($seen[$id])) {
                $seen[$id] = true;
                $id = $inToOut[$id];
            }
            $result[$currentId] = $id;
        }
        return $result;
    }

    /**
     * Load the on-pitch lineup for a team, keyed by display zone.
     * Shared by the authenticated and guest replay pages.
     *
     * @param int|null $kickoffFixtureId when given (a FINISHED fixture), slots are resolved back
     *   to who started the match — see kickoffSubstitutionMap. Omit for a live/in-progress match,
     *   where the current lineup IS the correct thing to show.
     * @return array<int, array{player_id: int, name: string, number: int, position: string, ovr: int, condition: int, age: int, form: int}>
     */
    public static function loadFormationSlots(int $teamId, ?int $snapshotFormationId, ?int $kickoffFixtureId = null, ?string $kickoffSide = null): array
    {
        $formation = $snapshotFormationId
            ? Formation::findOne($snapshotFormationId)
            : Formation::activeForTeam((int) $teamId);

        if (!$formation) {
            return [];
        }

        $slots = FormationSlot::find()
            ->with('player')
            ->where(['formation_id' => $formation->id])
            ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
            ->all();

        $kickoffMap = ($kickoffFixtureId && $kickoffSide)
            ? self::kickoffSubstitutionMap($kickoffFixtureId, $kickoffSide)
            : [];

        $result = [];
        foreach ($slots as $slot) {
            if (!$slot->player || (int) $slot->player->is_youth === 1) {
                continue;
            }
            $player = $slot->player;
            if (isset($kickoffMap[(int) $player->id])) {
                $kickoffPlayer = Player::findOne($kickoffMap[(int) $player->id]);
                if ($kickoffPlayer) {
                    $player = $kickoffPlayer;
                }
            }
            $displayZone = PitchZoneHelper::toLegacyDisplayZone((int)$slot->zone);
            $result[$displayZone] = [
                'player_id' => (int) $player->id,
                'name'      => $player->name,
                'number'    => (int)$player->number,
                'position'  => (string)$player->position,
                'ovr'       => $player->getNaturalOverall(),
                'condition' => (int)$player->condition,
                'age'       => (int)$player->age,
                'form'      => (int)$player->form,
            ];
        }
        if ($kickoffFixtureId && $kickoffSide) {
            $presentIds = array_column($result, 'player_id');
            foreach (self::missingKickoffStarters($kickoffFixtureId, $teamId, $kickoffSide, $formation, $presentIds, array_keys($result)) as $row) {
                $player = $row['player'];
                $result[$row['zone']] = [
                    'player_id' => (int) $player->id,
                    'name'      => $player->name,
                    'number'    => (int) $player->number,
                    'position'  => (string) $player->position,
                    'ovr'       => $player->getNaturalOverall(),
                    'condition' => (int) $player->condition,
                    'age'       => (int) $player->age,
                    'form'      => (int) $player->form,
                ];
            }
        }
        return $result;
    }

    public static function renderStrengthBar(string $label, int $value): string
    {
        $color = $value >= 65 ? 'var(--accent-green)' : ($value >= 50 ? 'var(--gold)' : 'var(--text-secondary)');
        $safeLabel = Html::encode($label);
        $shownValue = $value > 0 ? (string) $value : '—';

        return '<div style="display:flex;align-items:center;gap:.3rem;white-space:nowrap">'
            . '<span style="font-size:.58rem;color:var(--text-secondary);min-width:22px">' . $safeLabel . '</span>'
            . '<div style="background:rgba(255,255,255,.1);border-radius:2px;height:3px;flex:1;min-width:20px">'
            . '<div style="height:100%;width:' . max(0, min(100, $value)) . '%;background:' . $color . ';border-radius:2px"></div></div>'
            . '<span style="font-size:.6rem;font-weight:700;color:' . $color . ';min-width:18px;text-align:right">' . $shownValue . '</span>'
            . '</div>';
    }
}
