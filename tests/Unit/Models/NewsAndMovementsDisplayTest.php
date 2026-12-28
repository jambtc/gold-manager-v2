<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\NewsItem;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use Yii;

/** Issue #83: news categories, icons and movement amounts as the manager reads them. */
final class NewsAndMovementsDisplayTest extends Unit
{
    protected function _after(): void
    {
        Yii::$app->language = 'it-IT';
    }

    public function testCategoryLabelsAreTranslated(): void
    {
        Yii::$app->language = 'it-IT';

        $this->assertSame('Trasferimenti', NewsItem::categoryLabel('transfer'));
        $this->assertSame('Disciplina', NewsItem::categoryLabel('discipline'));
        $this->assertSame('Amichevoli', NewsItem::categoryLabel('friendly'));
        $this->assertSame('Messaggi', NewsItem::categoryLabel('message'));
        $this->assertSame('Unknown', NewsItem::categoryLabel('unknown'));
        $this->assertSame('bi-tag', NewsItem::categoryIcon('unknown'));
    }

    public function testOnlyRealEmojiIsShownAsIcon(): void
    {
        foreach (['arrow-down', 'FIN', 'I', 'REP', '', '  '] as $text) {
            $item = new NewsItem(['icon' => $text, 'category' => 'system']);
            $this->assertNull($item->displayEmoji(), "'$text' must fall back to the category icon");
        }
        foreach (['📊', '⚽', '⏰'] as $emoji) {
            $this->assertSame($emoji, (new NewsItem(['icon' => $emoji]))->displayEmoji());
        }
    }

    public function testAmountSignComesBeforeTheEuro(): void
    {
        $this->assertSame('−€20.064', TeamTransaction::formatAmount(-20064));
        $this->assertSame('+€1.200', TeamTransaction::formatAmount(1200));
        $this->assertSame('+€0', TeamTransaction::formatAmount(0));
    }
}
