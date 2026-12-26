<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Issue #72: the 9 submenu close buttons in the top navigation had no accessible
 * name (icon-only, no aria-label, no type="button"), so a screen reader announced
 * them as a bare "button" with no indication of what they do.
 */
final class HeaderSubmenuCloseButtonTest extends \Codeception\Test\Unit
{
    private function source(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/views/layouts/_header.php');
    }

    public function testCloseButtonFragmentHasAnAccessibleNameAndType(): void
    {
        $src = $this->source();
        $this->assertStringContainsString(
            "return '<button type=\"button\" class=\"close-pill\" data-close aria-label=\"' . Html::encode(Yii::t('app', 'Close menu')) . '\"><i class=\"bi bi-x\" aria-hidden=\"true\"></i></button>';",
            $src
        );
    }

    public function testAllNineSubmenusUseTheSharedCloseButtonFragment(): void
    {
        $src = $this->source();
        $this->assertSame(9, substr_count($src, '<?= $closeSubmenuButton() ?>'));
        $this->assertStringNotContainsString('<button class="close-pill" data-close><i class="bi bi-x"></i></button>', $src);
    }
}
