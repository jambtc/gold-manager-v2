<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\User;
use Yii;

/**
 * SIP-0080: Unified notification pipeline.
 *
 * Single entry point for all user-facing events:
 *  1. Always writes to news_item (in-app badge / news page / SSE).
 *  2. Enqueues a notification_delivery row for async Telegram dispatch.
 *     The actual HTTP call happens in NotificationController::actionDispatch().
 *
 * Controllers and services must use notify() instead of calling
 * NewsService::create() + TelegramService::sendToUser() inline.
 */
final class NotificationService
{
    /**
     * Create an in-app news item and (optionally) enqueue a Telegram delivery.
     *
     * @param string|null $telegramText  Pass null to skip Telegram entirely.
     *                                   Pass a string to enqueue delivery (only
     *                                   sent if the user has Telegram configured).
     */
    public static function notify(
        int    $userId,
        string $category,
        string $icon,
        string $title,
        string $body = '',
        string $linkUrl = '',
        int    $priority = 0,
        ?string $telegramText = null,
        ?string $telegramCategory = null
    ): int {
        // 1. In-app news_item (always)
        $newsItemId = NewsService::create($userId, $category, $icon, $title, $body, $linkUrl, $priority);

        // 2. Enqueue Telegram delivery if caller requested it
        if ($telegramText !== null) {
            self::enqueueDelivery($userId, $newsItemId, $telegramText, $telegramCategory ?? $category);
        }

        return $newsItemId;
    }

    /**
     * Enqueue a Telegram delivery row (skips if user has no Telegram configured).
     * Can be called directly when a news_item already exists (e.g. from Go worker).
     */
    public static function enqueueDelivery(int $userId, ?int $newsItemId, string $telegramText, string $category = ''): void
    {
        $user = User::findOne(['id' => $userId, 'telegram_enabled' => 1]);
        if (!$user || empty($user->telegram_chat_id) || empty($user->telegram_bot_token)) {
            return;
        }

        if ($category !== '' && !$user->isTelegramCategoryEnabled($category)) {
            return;
        }

        $now = time();
        Yii::$app->db->createCommand()->insert('{{%notification_delivery}}', [
            'user_id'       => $userId,
            'news_item_id'  => $newsItemId,
            'channel'       => 'telegram',
            'status'        => 'pending',
            'telegram_text' => $telegramText,
            'attempts'      => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ])->execute();
    }

    /**
     * Telegram messages are sent with parse_mode=HTML: team and player names are chosen by
     * users, so they are escaped before they reach the HTML message.
     */
    public static function tgEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Yii::t for a Telegram HTML message, with every string parameter escaped. */
    private static function tg(string $message, array $params = []): string
    {
        foreach ($params as $key => $value) {
            if (is_string($value)) {
                $params[$key] = self::tgEscape($value);
            }
        }
        return Yii::t('app', $message, $params);
    }

    // ── Convenience wrappers for common events ──────────────────────────────

    public static function matchResult(int $userId, string $icon, string $vsLine, string $type, string $linkUrl, string $scope = 'league'): void
    {
        $telegramText = UserLanguage::run($userId, static fn (): string => "{$icon} "
            . self::tg('<b>Full time:</b> {line}', ['line' => $vsLine])
            . "\n" . self::tgEscape($type));
        self::notify($userId, NewsItem::CAT_MATCH, $icon, $vsLine, $type, $linkUrl,
            $icon === '⚽' ? 1 : 0,
            $telegramText,
            User::telegramMatchCategory($scope, 'results')
        );
    }

    public static function preMatch(int $userId, string $homeTeam, string $awayTeam, int $fixtureId, string $linkUrl, string $scope = 'league'): void
    {
        UserLanguage::run($userId, static fn () => self::sendPreMatch($userId, $homeTeam, $awayTeam, $linkUrl, $scope));
    }

    private static function sendPreMatch(int $userId, string $homeTeam, string $awayTeam, string $linkUrl, string $scope): void
    {
        $scopeTag = match ($scope) {
            'youth'    => '[' . Yii::t('app', 'Youth') . '] ',
            'friendly' => '[' . Yii::t('app', 'Friendly') . '] ',
            default    => '',
        };
        $title = $scopeTag . Yii::t('app', '{home} vs {away} — kick-off in 15 min', [
            'home' => $homeTeam, 'away' => $awayTeam,
        ]);
        $tgScopeTag = match ($scope) {
            'youth'    => ' <i>[' . Yii::t('app', 'Youth') . ']</i>',
            'friendly' => ' <i>[' . Yii::t('app', 'Friendly') . ']</i>',
            default    => '',
        };
        self::notify($userId, NewsItem::CAT_MATCH, '⏰', $title, '', $linkUrl, 1,
            self::tg('⏰ <b>Kick-off in 15 minutes!</b>') . "{$tgScopeTag}\n" . self::tgEscape($homeTeam) . ' vs ' . self::tgEscape($awayTeam),
            User::telegramMatchCategory($scope, 'start')
        );
    }

    public static function goal(int $userId, string $scoringTeam, string $opposingTeam, int $minute, int $scoringScore, int $opposingScore, bool $ownTeamScored, string $scope = 'league'): void
    {
        UserLanguage::run($userId, static fn () => self::sendGoal($userId, $scoringTeam, $minute, $scoringScore, $opposingScore, $ownTeamScored, $scope));
    }

    private static function sendGoal(int $userId, string $scoringTeam, int $minute, int $scoringScore, int $opposingScore, bool $ownTeamScored, string $scope): void
    {
        if ($ownTeamScored) {
            $params = [
                'team' => $scoringTeam, 'min' => $minute,
                's1' => $scoringScore, 's2' => $opposingScore,
            ];
            self::notify($userId, NewsItem::CAT_MATCH, '⚽',
                Yii::t('app', 'GOAL! {team} scores at minute {min}! {s1}–{s2}', $params), '', '', 1,
                self::tg('⚽ <b>GOAL!</b> {team} at minute {min}! {s1}–{s2}', $params),
                User::telegramMatchCategory($scope, 'goals')
            );
        } else {
            $params = [
                'team' => $scoringTeam, 'min' => $minute,
                's1' => $opposingScore, 's2' => $scoringScore,
            ];
            self::notify($userId, NewsItem::CAT_MATCH, '😰',
                Yii::t('app', 'Goal conceded: {team} scores at minute {min}! {s1}–{s2}', $params), '', '', 0,
                self::tg('😰 <b>Goal conceded</b> by {team} at minute {min}! {s1}–{s2}', $params),
                User::telegramMatchCategory($scope, 'goals')
            );
        }
    }

    public static function halfTime(int $userId, string $homeTeam, string $awayTeam, int $homeScore, int $awayScore, string $scope = 'league'): void
    {
        $params = [
            'home' => $homeTeam, 'hs' => $homeScore,
            'as' => $awayScore,  'away' => $awayTeam,
        ];
        [$title, $telegramText] = UserLanguage::run($userId, static fn (): array => [
            Yii::t('app', 'Half time: {home} {hs}–{as} {away}', $params),
            self::tg('🔔 <b>Half time:</b> {home} {hs}–{as} {away}', $params),
        ]);
        self::notify($userId, NewsItem::CAT_MATCH, '🔔', $title, '', '', 0,
            $telegramText,
            User::telegramMatchCategory($scope, 'results')
        );
    }

    public static function injury(int $userId, string $playerName, string $type, int $weeks, string $scope = 'league'): void
    {
        UserLanguage::run($userId, static function () use ($userId, $playerName, $type, $weeks, $scope): void {
            $params = ['player' => $playerName, 'type' => $type, 'weeks' => $weeks];
            self::notify($userId, NewsItem::CAT_INJURY, '🏥',
                Yii::t('app', '{player} injured: {type}', $params),
                Yii::t('app', 'Out for {weeks} week(s)', $params), '', 1,
                self::tg('🏥 <b>{player}</b> injured ({type}) — out for {weeks} week(s)', $params),
                User::telegramMatchCategory($scope, 'injuries')
            );
        });
    }

    public static function discipline(int $userId, string $playerName, string $reason, int $matches, string $scope = 'league'): void
    {
        UserLanguage::run($userId, static function () use ($userId, $playerName, $reason, $matches, $scope): void {
            $params = ['player' => $playerName, 'reason' => $reason, 'matches' => $matches];
            self::notify($userId, NewsItem::CAT_DISCIPLINE, '🟥',
                Yii::t('app', '{player} suspended ({reason})', $params),
                Yii::t('app', 'Misses {matches} match(es)', $params), '', 1,
                self::tg('🟥 <b>{player}</b> suspended ({reason}) — misses {matches} match(es)', $params),
                User::telegramMatchCategory($scope, 'suspensions')
            );
        });
    }

    public static function transferOffer(int $userId, string $playerName, string $teamName, int $amount): void
    {
        $fmt = FormatHelper::int($amount);
        UserLanguage::run($userId, static function () use ($userId, $playerName, $teamName, $fmt): void {
            $params = ['name' => $playerName, 'team' => $teamName, 'amount' => $fmt];
            self::notify($userId, NewsItem::CAT_TRANSFER, '💰',
                Yii::t('app', 'Offer for {name}: €{amount}', $params),
                Yii::t('app', 'From {team}', $params), '', 1,
                self::tg('💰 <b>Offer received</b> for {name} from {team}: €{amount}', $params)
            );
        });
    }

    public static function transferCompleted(int $userId, string $playerName, string $direction, int $amount, string $linkUrl = ''): void
    {
        $fmt = FormatHelper::int($amount);
        $icon = $direction === 'sold' ? '💸' : '🤝';
        UserLanguage::run($userId, static function () use ($userId, $playerName, $direction, $fmt, $icon, $linkUrl): void {
            $params = ['name' => $playerName, 'amount' => $fmt];
            if ($direction === 'sold') {
                $title = Yii::t('app', 'Sold: {name} — €{amount}', $params);
                $telegramText = self::tg('💸 <b>Sold</b> {name} for €{amount}', $params);
            } else {
                $title = Yii::t('app', 'Bought: {name} — €{amount}', $params);
                $telegramText = self::tg('🤝 <b>Bought</b> {name} for €{amount}', $params);
            }
            self::notify($userId, NewsItem::CAT_TRANSFER, $icon,
                $title,
                '', $linkUrl, 1,
                $telegramText
            );
        });
    }

    public static function friendlyChallenge(int $userId, string $challengerName, string $linkUrl = ''): void
    {
        UserLanguage::run($userId, static function () use ($userId, $challengerName, $linkUrl): void {
            $params = ['name' => $challengerName];
            self::notify($userId, NewsItem::CAT_FRIENDLY, '📩',
                Yii::t('app', 'Friendly challenge from {name}', $params),
                '', $linkUrl, 1,
                self::tg('📩 <b>Friendly challenge</b> received from {name}', $params)
            );
        });
    }
}
