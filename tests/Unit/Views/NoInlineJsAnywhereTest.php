<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Project rule: no JS or CSS written inside the views, and no browser dialogs.
 * Code lives in web/bundles + AssetBundle; confirmations use data-gm-confirm or
 * window.gmConfirm; JSON data blocks (<script type="application/json">) are allowed.
 */
final class NoInlineJsAnywhereTest extends \Codeception\Test\Unit
{
    /** @return list<string> */
    private function files(string $dir, string $ext): array
    {
        $root = dirname(__DIR__, 3) . '/' . $dir;
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && $file->getExtension() === $ext) {
                $out[] = $file->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    public function testNoViewWritesJsOrCss(): void
    {
        $patterns = [
            'registerJs' => '/->registerJs\(/',
            'registerCss' => '/->registerCss\(/',
            'inline event handler' => '/<[a-z][^>]*\son(click|change|input|submit|mouseover|mouseout|load|keyup|keydown|focus|blur)\s*=/i',
            'style block' => '/<style[\s>]/i',
            'executable script' => '/<script(?![^>]*(\bsrc\s*=|\btype="application\/json"))[^>]*>/i',
            'browser confirm' => '/window\.confirm|\bdata-confirm\b|\'data-confirm\'/',
        ];
        $found = [];
        foreach ($this->files('views', 'php') as $path) {
            $src = (string) file_get_contents($path);
            foreach ($patterns as $label => $re) {
                if (preg_match($re, $src)) {
                    $found[] = str_replace(dirname(__DIR__, 3) . '/', '', $path) . ": $label";
                }
            }
        }
        $this->assertSame([], $found, "Inline JS/CSS left in views:\n" . implode("\n", $found));
    }

    public function testNoBundleUsesBrowserDialogs(): void
    {
        $found = [];
        foreach (array_merge($this->files('web/bundles', 'js'), $this->files('web/js', 'js')) as $path) {
            if (str_ends_with($path, '.min.js') || str_contains($path, '/vendor/')) {
                continue;
            }
            $src = (string) file_get_contents($path);
            if (preg_match('/(?<![.\w])(alert|confirm|prompt)\s*\(|window\.(alert|confirm|prompt)\s*\(/', $src)) {
                $found[] = str_replace(dirname(__DIR__, 3) . '/', '', $path);
            }
        }
        $this->assertSame([], $found, "Browser dialogs left in bundles:\n" . implode("\n", $found));
    }
}
