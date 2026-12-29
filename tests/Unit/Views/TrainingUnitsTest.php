<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use Codeception\Test\Unit;

/**
 * Issue #131: the training projections and the facility bonus print translated
 * per-day / per-week units, both on the server and after the sliders recompute.
 */
final class TrainingUnitsTest extends Unit
{
    private function source(string $path): string
    {
        $file = dirname(__DIR__, 3) . '/' . $path;
        $this->assertFileExists($file);

        return (string) file_get_contents($file);
    }

    public function testTrainingViewTranslatesUnitsAndPassesThemToTheBundle(): void
    {
        $view = $this->source('views/training/index.php');
        $this->assertStringNotContainsString(". '/d'", $view);
        $this->assertStringNotContainsString(". '/w'", $view);
        $this->assertStringContainsString("data-unit-day=\"<?= Html::encode(Yii::t('app', 'd')) ?>\"", $view);
        $this->assertStringContainsString("data-unit-week=\"<?= Html::encode(Yii::t('app', 'wk')) ?>\"", $view);
    }

    public function testTrainingBundleUsesTheUnitsFromTheView(): void
    {
        $js = $this->source('web/bundles/training/index.js');
        $this->assertStringNotContainsString("+ '/d'", $js);
        $this->assertStringNotContainsString("+ '/w'", $js);
        $this->assertStringContainsString('root.dataset.unitDay', $js);
        $this->assertStringContainsString('root.dataset.unitWeek', $js);
    }

    public function testFacilityBonusUsesTheTranslatedDayUnit(): void
    {
        $view = $this->source('views/club-infrastructure/_facilities.php');
        $this->assertStringNotContainsString('?>/g<', $view);
        $this->assertStringContainsString("/<?= Yii::t('app', 'd') ?>", $view);
    }

    public function testUnitsAreTranslatedInItalian(): void
    {
        $catalogue = require dirname(__DIR__, 3) . '/messages/it-IT/app.php';
        $this->assertSame('g', $catalogue['d']);
        $this->assertSame('sett.', $catalogue['wk']);
    }
}
