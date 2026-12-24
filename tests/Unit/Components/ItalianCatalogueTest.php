<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

/**
 * The Italian catalogue must translate every key it lists (an empty value shows
 * the English source to Italian players) and keep the same placeholders.
 */
final class ItalianCatalogueTest extends \Codeception\Test\Unit
{
    /** @return array<string,string> */
    private function catalogue(): array
    {
        return require dirname(__DIR__, 3) . '/messages/it-IT/app.php';
    }

    public function testNoEmptyTranslations(): void
    {
        $empty = array_keys(array_filter($this->catalogue(), static fn ($v): bool => $v === ''));
        $this->assertSame([], $empty, "Empty Italian translations:\n" . implode("\n", $empty));
    }

    public function testPlaceholdersMatchTheSource(): void
    {
        $names = static function (string $s): array {
            preg_match_all('/\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*[,}]/', $s, $m);
            $out = array_values(array_unique($m[1]));
            sort($out);
            return $out;
        };
        $bad = [];
        foreach ($this->catalogue() as $key => $value) {
            if ($names((string) $key) !== $names($value)) {
                $bad[] = (string) $key;
            }
        }
        $this->assertSame([], $bad, "Placeholders differ from the source:\n" . implode("\n", $bad));
    }

    public function testTrophyCountIsPluralised(): void
    {
        $msg = '{n, plural, one{# trophy} other{# trophies}}';
        $it = $this->catalogue()[$msg] ?? '';
        $this->assertSame('1 trofeo', \Yii::$app->i18n->format($it, ['n' => 1], 'it-IT'));
        $this->assertSame('3 trofei', \Yii::$app->i18n->format($it, ['n' => 3], 'it-IT'));
    }
}
