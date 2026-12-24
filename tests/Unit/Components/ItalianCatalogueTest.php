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

    /**
     * Code directories scanned for Yii::t('app', ...) calls.
     */
    private const SCANNED_DIRS = ['controllers', 'models', 'components', 'commands', 'views', 'widgets', 'helpers', 'jobs', 'mail'];

    /**
     * Static keys allowed to stay out of the Italian catalogue, each with its reason.
     *
     * @var array<string,string>
     */
    private const MISSING_KEY_EXCEPTIONS = [];

    /** @return array<string,string> typed so an empty list today does not make the check dead code */
    private static function missingKeyExceptions(): array
    {
        return self::MISSING_KEY_EXCEPTIONS;
    }

    /**
     * Every literal key passed to Yii::t('app', ...) must have an Italian entry, otherwise
     * Italian players see the English source. Keys built at runtime (variables, method calls,
     * interpolated strings) cannot be checked here and are skipped; a ternary between two
     * literals counts as two literal keys.
     */
    public function testEveryStaticKeyInTheCodeIsTranslated(): void
    {
        $catalogue = $this->catalogue();
        $root = dirname(__DIR__, 3);
        $missing = [];
        foreach (self::SCANNED_DIRS as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                foreach ($this->staticAppKeys((string) file_get_contents($file->getPathname())) as [$key, $line]) {
                    if (!array_key_exists($key, $catalogue) && !array_key_exists($key, self::missingKeyExceptions())) {
                        $missing[$key] ??= $relative . ':' . $line;
                    }
                }
            }
        }
        ksort($missing);
        $report = array_map(static fn (string $k, string $at): string => $at . '  ' . $k, array_keys($missing), $missing);
        $this->assertSame([], $report, "Keys missing from messages/it-IT/app.php:\n" . implode("\n", $report));
    }

    public function testScannerFindsLiteralKeysAndSkipsDynamicOnes(): void
    {
        $code = <<<'PHP'
            <?php
            Yii::t('app', 'Plain');
            \Yii::t('app', "Double quoted", ['x' => 1]);
            Yii::t('app', 'Joined ' . 'parts');
            Yii::t('app', $ok ? 'Yes branch' : 'No branch');
            Yii::t('app', $label);
            Yii::t('app', "Hello {$name}");
            Yii::t('app', ucfirst($code));
            Yii::t('other', 'Other category');
            PHP;
        $keys = array_column($this->staticAppKeys($code), 0);
        $this->assertSame(['Plain', 'Double quoted', 'Joined parts', 'Yes branch', 'No branch'], $keys);
    }

    public function testNoDuplicateKeys(): void
    {
        // A repeated key silently overrides the earlier entry, so it must not happen.
        $tokens = $this->significantTokens((string) file_get_contents(dirname(__DIR__, 3) . '/messages/it-IT/app.php'));
        $seen = [];
        $duplicates = [];
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && is_array($next) && $next[0] === T_DOUBLE_ARROW) {
                $key = $this->literal($token[1]);
                if (isset($seen[$key])) {
                    $duplicates[] = 'line ' . $token[2] . ' (first at ' . $seen[$key] . '): ' . $key;
                }
                $seen[$key] ??= $token[2];
            }
        }
        $this->assertSame([], $duplicates, "Duplicate Italian keys:\n" . implode("\n", $duplicates));
    }

    /**
     * Literal keys of the Yii::t('app', ...) calls in a PHP source, with their line.
     *
     * @return list<array{0:string,1:int}>
     */
    private function staticAppKeys(string $code): array
    {
        $tokens = $this->significantTokens($code);
        $keys = [];
        $count = count($tokens);
        for ($i = 2; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== 't' || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $class = $tokens[$i - 2];
            if (!is_array($tokens[$i - 1]) || $tokens[$i - 1][0] !== T_DOUBLE_COLON
                || !is_array($class) || !preg_match('/(^|\\\\)Yii$/', $class[1])) {
                continue;
            }
            $args = $this->callArguments($tokens, $i + 1);
            if ($this->constantString($args[0] ?? []) !== 'app') {
                continue;
            }
            foreach ($this->literalBranches($args[1] ?? []) as $key) {
                $keys[] = [$key, (int) $t[2]];
            }
        }
        return $keys;
    }

    /** @return list<mixed> */
    private function significantTokens(string $code): array
    {
        return array_values(array_filter(
            token_get_all($code),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    }

    /**
     * Top-level arguments of the call whose opening parenthesis is at $open.
     *
     * @param list<mixed> $tokens
     * @return list<list<mixed>>
     */
    private function callArguments(array $tokens, int $open): array
    {
        $args = [];
        $current = [];
        $depth = 0;
        $count = count($tokens);
        for ($k = $open; $k < $count; $k++) {
            $x = $tokens[$k];
            $opens = in_array($x, ['(', '[', '{'], true)
                || (is_array($x) && in_array($x[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
            if ($opens) {
                if (++$depth === 1) {
                    continue;
                }
            } elseif (in_array($x, [')', ']', '}'], true)) {
                if (--$depth === 0) {
                    $args[] = $current;
                    break;
                }
            } elseif ($x === ',' && $depth === 1) {
                $args[] = $current;
                $current = [];
                continue;
            }
            $current[] = $x;
        }
        return $args;
    }

    /**
     * Keys an argument can produce: one literal (possibly joined with '.'), or the two literal
     * branches of `cond ? 'a' : 'b'`. Anything else is dynamic and yields nothing.
     *
     * @param list<mixed> $arg
     * @return list<string>
     */
    private function literalBranches(array $arg): array
    {
        $single = $this->constantString($arg);
        if ($single !== null) {
            return [$single];
        }
        $question = array_search('?', $arg, true);
        $colon = $question === false ? false : array_search(':', array_slice($arg, $question + 1), true);
        if ($question === false || $colon === false) {
            return [];
        }
        $yes = $this->constantString(array_slice($arg, $question + 1, $colon));
        $no = $this->constantString(array_slice($arg, $question + 2 + $colon));
        return $yes !== null && $no !== null ? [$yes, $no] : [];
    }

    /** @param list<mixed> $tokens */
    private function constantString(array $tokens): ?string
    {
        $parts = [];
        $expectString = true;
        foreach ($tokens as $x) {
            if ($expectString && is_array($x) && $x[0] === T_CONSTANT_ENCAPSED_STRING) {
                $parts[] = $this->literal($x[1]);
                $expectString = false;
            } elseif (!$expectString && $x === '.') {
                $expectString = true;
            } else {
                return null;
            }
        }
        return $parts !== [] && !$expectString ? implode('', $parts) : null;
    }

    /** Value of a single- or double-quoted PHP literal without interpolation. */
    private function literal(string $token): string
    {
        $body = substr($token, 1, -1);
        if ($token[0] === "'") {
            return strtr($body, ["\\'" => "'", '\\\\' => '\\']);
        }
        return stripcslashes(str_replace('\\$', '$', $body));
    }

    public function testTrophyCountIsPluralised(): void
    {
        $msg = '{n, plural, one{# trophy} other{# trophies}}';
        $it = $this->catalogue()[$msg] ?? '';
        $this->assertSame('1 trofeo', \Yii::$app->i18n->format($it, ['n' => 1], 'it-IT'));
        $this->assertSame('3 trofei', \Yii::$app->i18n->format($it, ['n' => 3], 'it-IT'));
    }
}
