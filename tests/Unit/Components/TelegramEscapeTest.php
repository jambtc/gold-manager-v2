<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\NotificationService;
use Codeception\Test\Unit;

/**
 * Team, player, staff and sponsor names are chosen by users and end up
 * interpolated into Telegram messages sent with parse_mode=HTML (branch
 * fix/telegram-escape-names). NotificationService::tgEscape() is the single
 * shared primitive every fixed call site routes a name through before
 * building its own raw Telegram string; this is its public contract.
 */
final class TelegramEscapeTest extends Unit
{
    /** @return array<string,array{string,string}> input, expected */
    public static function dangerousNames(): array
    {
        return [
            'bold tag is neutralized' => ['<b>evil</b>', '&lt;b&gt;evil&lt;/b&gt;'],
            'script tag is neutralized' => ['<script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;'],
            'ampersand is escaped' => ['Fish & Chips FC', 'Fish &amp; Chips FC'],
            'double quote is left alone (ENT_NOQUOTES)' => ['Team "Ultras"', 'Team "Ultras"'],
            "single quote is left alone (ENT_NOQUOTES)" => ["Sons o' Guns", "Sons o' Guns"],
            'plain name is unchanged' => ['Diamante FC', 'Diamante FC'],
            'accented name is unchanged' => ['Città di Pisa', 'Città di Pisa'],
        ];
    }

    /** @dataProvider dangerousNames */
    public function testEscapesHtmlMetacharactersOnly(string $input, string $expected): void
    {
        $this->assertSame($expected, NotificationService::tgEscape($input));
    }

    public function testResultNeverContainsARawAngleBracket(): void
    {
        $escaped = NotificationService::tgEscape('<i>Not actually italic</i> & "quoted"');
        $this->assertStringNotContainsString('<', $escaped);
        $this->assertStringNotContainsString('>', $escaped);
    }

    public function testEscapingIsIdempotentOnAlreadySafeText(): void
    {
        $safe = 'Real Managers United';
        $this->assertSame($safe, NotificationService::tgEscape(NotificationService::tgEscape($safe)));
    }
}
