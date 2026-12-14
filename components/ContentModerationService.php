<?php

declare(strict_types=1);

namespace app\components;

use app\models\ModerationEvent;
use Yii;

/**
 * SIP-0207 — User-generated content moderation, Phase 1 (no LLM).
 *
 * Central, authoritative, server-side gate for the free-text fields shown to other
 * players: team name, stadium name and chat messages. Two levels:
 *
 *   Level 1 — length/format per field (min/max, allowed charset, no blank/multi-space names).
 *   Level 2 — normalized blocklist (IT+EN) that defeats accents, leetspeak and separator
 *             camouflage ("f.u.c.k", "sh1t", "c—o—n—n—a").
 *
 * check() is pure and side-effect free (unit-testable). reportBlock() raises the admin
 * alert (Level 4) via the existing AdminActivityLog feed, which doubles as the review queue.
 * The Level 3 LLM "moderatore" and the dedicated queue with bulk actions are later phases.
 */
final class ContentModerationService
{
    public const FIELD_TEAM_NAME    = 'team_name';
    public const FIELD_STADIUM_NAME = 'stadium_name';
    public const FIELD_CHAT         = 'chat';

    /** Per-field [min, max] length. */
    public const LIMITS = [
        self::FIELD_TEAM_NAME    => [3, 30],
        self::FIELD_STADIUM_NAME => [3, 40],
        self::FIELD_CHAT         => [1, 2000],
    ];

    /** Allowed charset for persisted names (chat is free-form). */
    private const NAME_PATTERN = '/^[\p{L}\p{N}\s.\'\-&]+$/u';

    /**
     * Curated blocklist of normalized roots (already lowercased, accent-free, no separators).
     * Extensible — kept intentionally to strong terms to avoid the Scunthorpe problem.
     * IT + EN.
     */
    public const BLOCKLIST = [
        // EN
        'fuck', 'shit', 'bitch', 'cunt', 'asshole', 'bastard', 'dickhead', 'motherfucker',
        'nigger', 'faggot', 'retard', 'whore', 'slut', 'rape', 'nazi',
        // IT
        'merda', 'stronzo', 'stronza', 'puttana', 'troia', 'vaffanculo', 'coglione',
        'figadipoc', 'figliodiputtana', 'negro', 'frocio', 'ricchione', 'mongoloide',
        'checcaz', 'porcodio', 'diocane', 'mannaggialamadonna',
    ];

    /**
     * Verdict for a proposed value. Pure, no side effects.
     *
     * @return array{ok:bool, reason?:string, category?:string, matched?:string, message?:string}
     */
    public static function check(string $text, string $field, string $lang = 'it'): array
    {
        $text = trim($text);
        [$min, $max] = self::LIMITS[$field] ?? [1, 255];

        $len = mb_strlen($text);
        if ($len < $min) {
            return self::fail('too_short', 'length', null,
                Yii::t('app', 'Too short (min {min} characters).', ['min' => $min], $lang));
        }
        if ($len > $max) {
            return self::fail('too_long', 'length', null,
                Yii::t('app', 'Too long (max {max} characters).', ['max' => $max], $lang));
        }

        if ($field !== self::FIELD_CHAT) {
            if (!preg_match(self::NAME_PATTERN, $text)) {
                return self::fail('bad_format', 'format', null,
                    Yii::t('app', 'Contains characters that are not allowed.', [], $lang));
            }
            if (preg_match('/\s{2,}/u', $text)) {
                return self::fail('bad_format', 'format', null,
                    Yii::t('app', 'Remove the extra spaces.', [], $lang));
            }
        }

        $matched = self::findBlockedTerm($text);
        if ($matched !== null) {
            return self::fail('blocklist', 'offensive', $matched,
                Yii::t('app', 'Contains language that is not allowed.', [], $lang));
        }

        return ['ok' => true];
    }

    /**
     * Full pipeline: Level 1 + 2 (check) and then Level 3 (LLM moderatore) when enabled for
     * the field. Persists/alerts on any block or flag. This is what the integration points
     * call. With the LLM gate disabled (default) it behaves exactly like check() + reportBlock.
     *
     * @return array{ok:bool, reason?:string, category?:string, matched?:string,
     *               message?:string, flagged?:bool}
     */
    public static function moderate(
        string $text,
        string $field,
        string $lang,
        ?int $userId,
        ?int $teamId,
        ?ModeratorClientInterface $client = null
    ): array {
        $verdict = self::check($text, $field, $lang);
        if (!$verdict['ok']) {
            self::reportBlock($verdict, $field, $text, $userId, $teamId);

            return $verdict;
        }

        // Level 3 runs only after L1+L2 pass and only where enabled (cost control).
        if (!ModeratorClient::isEnabled() || !ModeratorClient::enabledForField($field)) {
            return $verdict;
        }

        $client ??= new ModeratorClient();

        try {
            $llm = $client->moderate($text, $field, $lang);
        } catch (\Throwable $e) {
            Yii::warning('moderator LLM failed: ' . $e->getMessage(), 'moderation');

            return self::applyLlmFallback($field, $text, $userId, $teamId, $lang);
        }

        $decision = self::mapLlmDecision($llm);
        $category = (string) ($llm['category'] ?? '');

        if ($decision === 'block') {
            $v = self::fail('llm', $category !== '' ? $category : 'offensive', null,
                Yii::t('app', 'Contains language that is not allowed.', [], $lang));
            self::reportBlock($v, $field, $text, $userId, $teamId);

            return $v;
        }

        if ($decision === 'review') {
            $flag = self::fail('llm_review', $category !== '' ? $category : 'review', null,
                Yii::t('app', 'Your content is being reviewed by a moderator.', [], $lang));
            self::reportBlock($flag, $field, $text, $userId, $teamId);

            // Public chat is held; a persisted name is allowed through but flagged for review.
            if ($field === self::FIELD_CHAT) {
                return $flag;
            }

            return ['ok' => true, 'flagged' => true];
        }

        return $verdict; // allowed by the LLM too
    }

    /** @param array{status:string,category:string,confidence:float} $llm */
    private static function mapLlmDecision(array $llm): string
    {
        $status = strtolower((string) ($llm['status'] ?? 'allowed'));
        $conf   = (float) ($llm['confidence'] ?? 0.0);

        if ($status === 'blocked' && $conf >= ModeratorClient::blockThreshold()) {
            return 'block';
        }
        if (($status === 'blocked' || $status === 'review') && $conf >= ModeratorClient::reviewThreshold()) {
            return 'review';
        }

        return 'allow';
    }

    private static function applyLlmFallback(string $field, string $text, ?int $userId, ?int $teamId, string $lang): array
    {
        $flag = self::fail('llm_unavailable', 'unknown', null,
            Yii::t('app', 'Content moderation is temporarily unavailable. Please try again shortly.', [], $lang));
        self::reportBlock($flag, $field, $text, $userId, $teamId);

        // Policy: hold public chat; allow persisted names through but flagged for review.
        if (ModeratorClient::fallbackHolds($field)) {
            return $flag;
        }

        return ['ok' => true, 'flagged' => true];
    }

    /**
     * @return string|null the offending blocklist root, or null if clean.
     */
    public static function findBlockedTerm(string $text): ?string
    {
        $norm = self::normalizeLoose($text);

        foreach (self::BLOCKLIST as $term) {
            if ($term === '') {
                continue;
            }
            // Boundary-anchored so a term embedded in a legit longer word (Scunthorpe,
            // grape, class) does NOT match, while separators/leet BETWEEN the letters
            // ("f.u.c.k", "s h i t") still do — \s* is allowed between each character.
            $chars = preg_split('//u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $middle = implode('\s*', array_map(static fn(string $c): string => preg_quote($c, '/'), $chars));
            if (preg_match('/(?<![a-z0-9])' . $middle . '(?![a-z0-9])/', $norm) === 1) {
                return $term;
            }
        }

        return null;
    }

    /**
     * Lowercase, strip accents, fold leetspeak, turn punctuation into spaces, collapse 3+
     * character repeats ("shiiit" → "shit") and squeeze whitespace. Spaces are kept so the
     * boundary-anchored term regex can still allow separators between letters.
     */
    public static function normalizeLoose(string $text): string
    {
        $s = mb_strtolower($text, 'UTF-8');
        $s = self::stripAccents($s);
        $s = strtr($s, [
            '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's',
            '7' => 't', '8' => 'b', '@' => 'a', '$' => 's', '!' => 'i',
        ]);
        $s = preg_replace('/[^a-z0-9\s]+/', ' ', $s) ?? $s;
        $s = preg_replace('/(.)\1{2,}/', '$1', $s) ?? $s;
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;

        return trim($s);
    }

    /**
     * Level 4: raise an admin alert for a blocked attempt. Reuses the AdminActivityLog feed
     * as the review queue. Safe to call even if the verdict was allowed (no-op then).
     *
     * @param array{ok:bool, reason?:string, category?:string, matched?:string} $verdict
     */
    public static function reportBlock(
        array $verdict,
        string $field,
        string $attempted,
        ?int $userId,
        ?int $teamId
    ): void {
        if (($verdict['ok'] ?? false) === true) {
            return;
        }

        $reason   = (string) ($verdict['reason'] ?? 'blocked');
        $category = (string) ($verdict['category'] ?? '');
        $matched  = isset($verdict['matched']) ? (string) $verdict['matched'] : null;

        // Phase 1b: a repeated identical attempt (still pending) bumps the counter instead of
        // creating a new row — and suppresses the duplicate admin alert.
        if (!self::persistEvent($field, $reason, $category, $matched, $attempted, $userId, $teamId)) {
            return;
        }

        AdminActivityService::record(
            'moderation',
            $reason,
            'Content blocked on {field}',
            ['field' => $field],
            [
                'severity'      => 'warning',
                'source'        => 'moderation',
                'actor_user_id' => $userId,
                'team_id'       => $teamId,
                'details'       => sprintf(
                    'field=%s reason=%s category=%s term=%s attempted="%s"',
                    $field,
                    $reason,
                    $category,
                    (string) $matched,
                    mb_substr($attempted, 0, 200)
                ),
                'metadata'      => [
                    'field'    => $field,
                    'reason'   => $reason,
                    'category' => $category,
                    'matched'  => $matched,
                ],
            ]
        );
    }

    /**
     * Persist a blocked attempt to the dedup queue.
     *
     * @return bool true if a NEW event was created (or the queue is unavailable → still
     *              alert); false if an existing pending event was deduped (suppress alert).
     */
    private static function persistEvent(
        string $field,
        string $reason,
        string $category,
        ?string $matched,
        string $attempted,
        ?int $userId,
        ?int $teamId
    ): bool {
        try {
            if (Yii::$app->db->schema->getTableSchema(ModerationEvent::tableName(), true) === null) {
                return true; // no queue table (env without the migration) → still alert
            }

            $dedupKey = substr(sha1(implode('|', [
                (int) $userId, $field, $reason, (string) $matched, self::normalizeLoose($attempted),
            ])), 0, 40);

            $existing = ModerationEvent::find()
                ->where(['dedup_key' => $dedupKey, 'status' => ModerationEvent::STATUS_PENDING])
                ->one();
            if ($existing !== null) {
                $existing->occurrences = (int) $existing->occurrences + 1;
                $existing->save(false, ['occurrences', 'updated_at']);

                return false;
            }

            $event = new ModerationEvent();
            $event->user_id         = $userId;
            $event->team_id         = $teamId;
            $event->field           = mb_substr($field, 0, 20);
            $event->reason          = mb_substr($reason, 0, 20);
            $event->category        = mb_substr($category, 0, 20);
            $event->matched_term    = $matched !== null ? mb_substr($matched, 0, 64) : null;
            $event->attempted_value = mb_substr($attempted, 0, 255);
            $event->dedup_key       = $dedupKey;
            $event->occurrences     = 1;
            $event->status          = ModerationEvent::STATUS_PENDING;
            $event->save(false);

            return true;
        } catch (\Throwable $e) {
            Yii::warning('moderation persist failed: ' . $e->getMessage(), 'moderation');

            return true; // fail-open: the admin alert still fires
        }
    }

    /**
     * @return array{ok:bool, reason:string, category:string, matched:?string, message:string}
     */
    private static function fail(string $reason, string $category, ?string $matched, string $message): array
    {
        return [
            'ok'       => false,
            'reason'   => $reason,
            'category' => $category,
            'matched'  => $matched,
            'message'  => $message,
        ];
    }

    private static function stripAccents(string $s): string
    {
        $map = [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss',
        ];

        return strtr($s, $map);
    }
}
