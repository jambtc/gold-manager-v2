<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureViewHelper;

/**
 * #140: the report Highlights showed raw event types ("GK SAVE") and credited a save to the side
 * that shot. Labels now come from the list the replay uses; a save goes to the keeper's side.
 */
final class FixtureHighlightsLabelTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testKnownTypesGetTheTranslatedLabel(): void
    {
        \Yii::$app->language = 'it-IT';
        try {
            $this->assertSame('PARATA', FixtureViewHelper::eventLabel('gk_save'));
            $this->assertSame('OCCASIONE SFIORATA', FixtureViewHelper::eventLabel('near_miss'));
            $this->assertSame('RIGORE PARATO', FixtureViewHelper::eventLabel('penalty_shootout_saved'));
        } finally {
            \Yii::$app->language = 'en-US';
        }
    }

    public function testUnknownTypeKeepsAReadableFallback(): void
    {
        $this->assertSame('SOMETHING NEW', FixtureViewHelper::eventLabel('something_new'));
    }

    public function testEveryHighlightTypeHasALabel(): void
    {
        foreach (FixtureViewHelper::LIVE_SIGNIFICANT_TYPES as $type) {
            $this->assertArrayHasKey($type, FixtureViewHelper::eventLabels(), "missing label for $type");
        }
    }

    public function testASaveIsCreditedToTheKeepersSide(): void
    {
        $this->assertSame('home', FixtureViewHelper::creditedSide('gk_save', 'away'));
        $this->assertSame('away', FixtureViewHelper::creditedSide('gk_save', 'home'));
        $this->assertSame('away', FixtureViewHelper::creditedSide('penalty_shootout_saved', 'home'));
    }

    public function testOtherEventsKeepTheirSide(): void
    {
        $this->assertSame('home', FixtureViewHelper::creditedSide('goal', 'home'));
        $this->assertSame('away', FixtureViewHelper::creditedSide('near_miss', 'away'));
        // the reflex talent already carries the keeper's side
        $this->assertSame('home', FixtureViewHelper::creditedSide('talent_reflex_save', 'home'));
        $this->assertNull(FixtureViewHelper::creditedSide('goal', null));
        $this->assertNull(FixtureViewHelper::creditedSide('goal', ''));
    }

    public function testReportAndReplayShareTheLabels(): void
    {
        $report = $this->source('views/fixture/view.php');
        $this->assertStringContainsString('FixtureViewHelper::eventLabel((string) $event->type)', $report);
        $this->assertStringContainsString('FixtureViewHelper::creditedSide(', $report);
        $this->assertStringNotContainsString("str_replace('_', ' ', \$event->type)", $report);
        $this->assertStringContainsString("'eventLabels' => \\app\\components\\FixtureViewHelper::eventLabels()", $this->source('views/fixture/replay.php'));
    }
}
