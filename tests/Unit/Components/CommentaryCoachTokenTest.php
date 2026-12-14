<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CommentaryTemplateService;
use Yii;

/**
 * SIP-0240 — the {coach} token: renders the coach name when provided, and falls back to a
 * language-aware default ("l'allenatore" / "the coach") when absent.
 */
final class CommentaryCoachTokenTest extends \Codeception\Test\Unit
{
    private const EVENT = 'sip0240_probe';

    protected function _before(): void
    {
        $this->cleanup();
        Yii::$app->db->createCommand()->insert('{{%commentary_template}}', [
            'event_type' => self::EVENT,
            'weight'     => 100,
            'text'       => '{coach} cambia tutto',
            'enabled'    => 1,
            'language'   => 'it-IT',
            'created_at' => time(),
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCoachNameIsRendered(): void
    {
        $out = CommentaryTemplateService::pick(self::EVENT, 10, ['coach' => 'Mister Rossi', '_lang' => 'it-IT'], '', 0, '', 'it-IT');
        $this->assertSame('Mister Rossi cambia tutto', $out);
    }

    public function testCoachDefaultWhenAbsent(): void
    {
        $out = CommentaryTemplateService::pick(self::EVENT, 10, ['_lang' => 'it-IT'], '', 0, '', 'it-IT');
        $this->assertSame("l'allenatore cambia tutto", $out);
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%commentary_template}}', ['event_type' => self::EVENT])->execute();
    }
}
