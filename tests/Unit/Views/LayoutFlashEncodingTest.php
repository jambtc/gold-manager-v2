<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use Codeception\Test\Unit;

final class LayoutFlashEncodingTest extends Unit
{
    public function testSweetAlertTextIsJsonEncodedOnlyOnce(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/views/layouts/main.php');

        $this->assertStringContainsString("'text' => (string) \$text", $source);
        $this->assertStringNotContainsString("'text' => Html::encode((string) \$text)", $source);
        $this->assertStringContainsString('Json::htmlEncode($flashes)', $source);
    }
}
