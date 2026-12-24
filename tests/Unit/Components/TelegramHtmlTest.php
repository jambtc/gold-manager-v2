<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\TelegramService;

/**
 * Telegram's HTML parse mode refuses the whole message on a <br> tag, so no
 * notification text may carry one and the sender turns any leftover into a newline.
 */
final class TelegramHtmlTest extends \Codeception\Test\Unit
{
    public function testBrVariantsBecomeNewlines(): void
    {
        $this->assertSame(
            "<b>A</b>!\nB\nC\nD",
            TelegramService::normalizeHtml('<b>A</b>!<br>B<br/>C<BR />D')
        );
    }

    public function testOtherMarkupIsUntouched(): void
    {
        $text = "<b>Bold</b> <i>it</i> &lt;br&gt; <a href=\"https://x.test\">l</a>\nok";
        $this->assertSame($text, TelegramService::normalizeHtml($text));
    }

    public function testSponsorAuctionTextsHaveNoBr(): void
    {
        $root = dirname(__DIR__, 3);
        $this->assertStringNotContainsStringIgnoringCase('<br', (string) file_get_contents($root . '/commands/EconomyController.php'));
        foreach (['it-IT', 'en-US'] as $lang) {
            $catalog = require $root . '/messages/' . $lang . '/app.php';
            foreach ($catalog as $source => $translation) {
                if (str_contains((string) $source, 'sponsor auction')) {
                    $this->assertStringNotContainsStringIgnoringCase('<br', $source . $translation, $lang);
                }
            }
        }
    }

    public function testItalianSponsorWinTextIsTwoLines(): void
    {
        $previous = \Yii::$app->language;
        \Yii::$app->language = 'it-IT';
        try {
            $text = \Yii::t('app', 'You won the sponsor auction for <b>{name}</b>!', ['name' => 'Acme'])
                . "\n" . \Yii::t('app', 'Income: €{amount}/season', ['amount' => '1.000']);
        } finally {
            \Yii::$app->language = $previous;
        }
        $this->assertSame("Hai vinto l'asta sponsor per <b>Acme</b>!\nEntrata: €1.000/stagione", $text);
    }
}
