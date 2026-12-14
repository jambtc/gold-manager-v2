<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\CupTournament;
use Yii;

class CommentaryTemplateService
{
    private static ?bool $hasLanguageColumn = null;

    public static function harmonizeSuspenseDescription(string $suspense, string $description): string
    {
        if (stripos($suspense, 'colpo di testa') === false) {
            return $description;
        }

        return (string) preg_replace('/\bcalcia\b/ui', 'tira', $description);
    }

    /** Returns true when LLM commentary is globally enabled */
    public static function llmEnabled(): bool
    {
        return self::envBool('GM_LLM_ENABLED', true);
    }

    /**
     * @deprecated SIP-0230: generic live-event enrichment is disabled.
     * Use llmMatchAnalysisEnabled() for half-time/full-time analysis only.
     */
    public static function llmMatchEnrichEnabled(): bool
    {
        if (!self::llmEnabled()) {
            return false;
        }
        return self::envBool('GM_LLM_MATCH_ENRICH_ENABLED', true);
    }

    /** LLM enrichment for persistent half-time/full-time analysis rows only. */
    public static function llmMatchAnalysisEnabled(): bool
    {
        if (!self::llmEnabled()) {
            return false;
        }

        return self::envBool('GM_LLM_MATCH_ANALYSIS_ENABLED', true);
    }

    /** LLM long pre-match text */
    public static function llmPreMatchEnabled(): bool
    {
        if (!self::llmEnabled()) {
            return false;
        }
        return self::envBool('GM_LLM_PREMATCH_ENABLED', true);
    }

    public static function commentaryStreamEnabled(): bool
    {
        return self::envBool('GM_COMMENTARY_STREAM_ENABLED', true);
    }

    public static function suspenseEnabled(): bool
    {
        return self::envBool('GM_SUSPENSE_ENABLED', true);
    }

    public static function suspenseDelayMs(): int
    {
        $raw = trim((string) getenv('GM_SUSPENSE_DELAY_MS'));
        $value = ctype_digit($raw) ? (int) $raw : 2500;
        return max(300, min(10000, $value));
    }

    public static function templateStreamChunkMs(): int
    {
        $raw = trim((string) getenv('GM_TEMPLATE_STREAM_CHUNK_MS'));
        $value = ctype_digit($raw) ? (int) $raw : 120;
        return max(15, min(2000, $value));
    }

    public static function templateStreamMode(): string
    {
        $v = strtolower(trim((string) getenv('GM_TEMPLATE_STREAM_MODE')));
        return in_array($v, ['token', 'clause'], true) ? $v : 'token';
    }

    public static function competitionSubtype(?Competition $competition): string
    {
        if ($competition === null) {
            return '';
        }

        return match ((string) $competition->type) {
            Competition::TYPE_LEAGUE => 'league',
            Competition::TYPE_FRIENDLY => 'friendly',
            Competition::TYPE_YOUTH => 'youth',
            Competition::TYPE_PLAYOFF => 'playoff',
            Competition::TYPE_CUP => (string) $competition->country_code === CupTournament::COUNTRY_INTERNATIONAL
                ? 'champions'
                : 'national_cup',
            default => '',
        };
    }

    /**
     * Pick a weighted-random template for the given event type and context,
     * render placeholders, and return the final string.
     * Returns null if no template found.
     *
     * SIP-0079: $lang filters templates by language column (default 'it-IT').
     * Falls back to 'it-IT' templates if no $lang match found.
     */
    public static function pick(
        string $eventType,
        int    $minute = 0,
        array  $tokens = [],
        string $subtype = '',
        int    $fixtureId = 0,
        string $gameState = '',
        string $lang = 'it-IT'
    ): ?string {
        $baseParams = [
            ':et'   => $eventType,
            ':sub'  => $subtype, ':sub2' => $subtype,
            ':gs'   => $gameState, ':gs2' => $gameState,
            ':min1' => $minute,  ':min2' => $minute,
            ':max1' => $minute,  ':max2' => $minute,
        ];

        if (self::hasLanguageColumn()) {
            $rows = Yii::$app->db->createCommand(
                'SELECT id, text, weight, COALESCE(subtype, "") AS subtype, COALESCE(game_state, "") AS game_state
                 FROM {{%commentary_template}}
                 WHERE event_type = :et AND enabled = 1
                   AND language = :lang
                   AND (:sub = "" OR subtype IS NULL OR subtype = :sub2)
                   AND (:gs = "" OR game_state IS NULL OR game_state = :gs2)
                   AND (:min1 = 0 OR min_minute IS NULL OR min_minute <= :min2)
                   AND (:max1 = 0 OR max_minute IS NULL OR max_minute >= :max2)
                 ORDER BY weight DESC',
                array_merge($baseParams, [':lang' => $lang])
            )->queryAll();

            // Fallback to it-IT if no templates exist for requested language
            if (empty($rows) && $lang !== 'it-IT') {
                $rows = Yii::$app->db->createCommand(
                    'SELECT id, text, weight, COALESCE(subtype, "") AS subtype, COALESCE(game_state, "") AS game_state
                     FROM {{%commentary_template}}
                     WHERE event_type = :et AND enabled = 1
                       AND language = "it-IT"
                       AND (:sub = "" OR subtype IS NULL OR subtype = :sub2)
                       AND (:gs = "" OR game_state IS NULL OR game_state = :gs2)
                       AND (:min1 = 0 OR min_minute IS NULL OR min_minute <= :min2)
                       AND (:max1 = 0 OR max_minute IS NULL OR max_minute >= :max2)
                     ORDER BY weight DESC',
                    $baseParams
                )->queryAll();
            }
        } else {
            // Backward-compatibility guard for DBs missing migration m260529_210100.
            $rows = Yii::$app->db->createCommand(
                'SELECT id, text, weight, COALESCE(subtype, "") AS subtype, COALESCE(game_state, "") AS game_state
                 FROM {{%commentary_template}}
                 WHERE event_type = :et AND enabled = 1
                   AND (:sub = "" OR subtype IS NULL OR subtype = :sub2)
                   AND (:gs = "" OR game_state IS NULL OR game_state = :gs2)
                   AND (:min1 = 0 OR min_minute IS NULL OR min_minute <= :min2)
                   AND (:max1 = 0 OR max_minute IS NULL OR max_minute >= :max2)
                 ORDER BY weight DESC',
                $baseParams
            )->queryAll();
        }

        $rows = self::preferContextRows($rows, $subtype, $gameState);
        if (empty($rows)) return null;

        // Anti-repeat: exclude last 3 used IDs for this fixture (stored in Yii cache)
        $cacheKey = "commentary_used_{$fixtureId}_{$eventType}";
        $used = $fixtureId > 0 ? (Yii::$app->cache->get($cacheKey) ?: []) : [];
        $candidates = array_filter($rows, fn($r) => !in_array((int)$r['id'], $used, true));
        if (empty($candidates)) $candidates = $rows; // all used → reset

        // Weighted random
        $total = array_sum(array_column($candidates, 'weight'));
        $roll  = mt_rand(1, max(1, $total));
        $cumul = 0;
        $chosen = end($candidates);
        foreach ($candidates as $r) {
            $cumul += (int)$r['weight'];
            if ($roll <= $cumul) { $chosen = $r; break; }
        }

        // Track usage
        if ($fixtureId > 0) {
            $used[] = (int)$chosen['id'];
            if (count($used) > 5) array_shift($used);
            Yii::$app->cache->set($cacheKey, $used, 3600);
        }

        return self::render((string)$chosen['text'], $tokens);
    }

    /**
     * Keep exact context rows when available, otherwise fall back to generic rows.
     * An empty requested context must never select a template belonging to another context.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function preferContextRows(array $rows, string $subtype, string $gameState): array
    {
        $bestScore = -1;
        $best = [];
        foreach ($rows as $row) {
            $rowSubtype = trim((string) ($row['subtype'] ?? ''));
            $rowGameState = trim((string) ($row['game_state'] ?? ''));

            if (($subtype === '' && $rowSubtype !== '')
                || ($subtype !== '' && $rowSubtype !== '' && $rowSubtype !== $subtype)
                || ($gameState === '' && $rowGameState !== '')
                || ($gameState !== '' && $rowGameState !== '' && $rowGameState !== $gameState)) {
                continue;
            }

            $score = ($subtype !== '' && $rowSubtype === $subtype ? 2 : 0)
                + ($gameState !== '' && $rowGameState === $gameState ? 1 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [$row];
            } elseif ($score === $bestScore) {
                $best[] = $row;
            }
        }

        return $best;
    }

    /** Replace {placeholders} with token values */
    private static function render(string $template, array $tokens): string
    {
        $lang     = $tokens['_lang'] ?? 'it-IT';
        $defaults = $lang === 'en-US' ? [
            'player_attacker' => 'a player',
            'player_defender' => 'the defender',
            'player_gk'       => 'the goalkeeper',
            'player_assist'   => 'a teammate',
            'player_in'       => 'the substitute',
            'player_out'      => 'the outgoing player',
            'coach'           => 'the coach',
            'home_team'       => 'the home side',
            'away_team'       => 'the away side',
            'score_home'      => '0',
            'score_away'      => '0',
            'minute'          => '?',
            'spectators'      => 'many',
            'stadium'         => 'the stadium',
            'competition'     => 'the competition',
            'weather'         => 'stable weather',
            'field_condition' => 'a good pitch',
            'home_rank'       => 'not available',
            'away_rank'       => 'not available',
            'home_penalties'  => '0',
            'away_penalties'  => '0',
        ] : [
            'player_attacker' => 'un giocatore',
            'player_defender' => 'il difensore',
            'player_gk'       => 'il portiere',
            'player_assist'   => 'un compagno',
            'player_in'       => 'il nuovo entrato',
            'player_out'      => 'il giocatore uscente',
            'coach'           => "l'allenatore",
            'home_team'       => 'la squadra di casa',
            'away_team'       => 'la squadra ospite',
            'score_home'      => '0',
            'score_away'      => '0',
            'minute'          => '?',
            'spectators'      => 'numerosi',
            'stadium'         => 'lo stadio',
            'competition'     => 'la competizione',
            'weather'         => 'meteo stabile',
            'field_condition' => 'campo in buone condizioni',
            'home_rank'       => 'non disponibile',
            'away_rank'       => 'non disponibile',
            'home_penalties'  => '0',
            'away_penalties'  => '0',
        ];
        $merged = array_merge($defaults, $tokens);

        foreach ($merged as $k => $v) {
            $template = str_replace('{' . $k . '}', (string)$v, $template);
        }
        return $template;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $v = getenv($name);
        if ($v === false || $v === '') {
            return $default;
        }
        $v = strtolower(trim((string) $v));
        if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        return $default;
    }

    private static function hasLanguageColumn(): bool
    {
        if (self::$hasLanguageColumn !== null) {
            return self::$hasLanguageColumn;
        }
        try {
            $schema = Yii::$app->db->schema->getTableSchema('{{%commentary_template}}', true);
            self::$hasLanguageColumn = $schema !== null && isset($schema->columns['language']);
        } catch (\Throwable) {
            self::$hasLanguageColumn = false;
        }
        return self::$hasLanguageColumn;
    }
}
