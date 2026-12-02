<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference;
use Omnichannel\Addons\ContentProjects\Filament\Pages\GlobalMonthlyGeneratorPage;
use PhpToken;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Regression: startBatch() referenced ArticleGenerationModePreference by its short name
 * without a `use` import, so PHP resolved it inside the page namespace and every
 * "Generate tháng" click returned HTTP 500 (Class ... not found).
 *
 * The unit tests for this page only exercise blade strings and the preference service
 * directly, so they never executed that line. This test resolves every short class name
 * the page uses statically (`Name::`, `new Name`) exactly as PHP would, and asserts the
 * class exists.
 */
final class GlobalMonthlyGeneratorClassResolutionTest extends TestCase
{
    public function test_start_batch_reads_shared_generation_mode_via_imported_class(): void
    {
        [, $imports] = $this->parse($this->pageSource());

        self::assertSame(
            ArticleGenerationModePreference::class,
            $imports['ArticleGenerationModePreference'] ?? null,
            'GlobalMonthlyGeneratorPage must import ArticleGenerationModePreference.',
        );

        $body = $this->methodBody('startBatch');
        self::assertStringContainsString('ArticleGenerationModePreference::modeForUserId(', $body);
    }

    public function test_every_short_class_reference_in_page_resolves_to_existing_class(): void
    {
        [$namespace, $imports, $shortNames] = $this->parse($this->pageSource());

        self::assertNotSame([], $shortNames);

        $unresolved = [];
        foreach ($shortNames as $name => $line) {
            $fqcn = $this->resolve($name, $namespace, $imports);
            if (! class_exists($fqcn) && ! interface_exists($fqcn) && ! enum_exists($fqcn) && ! trait_exists($fqcn)) {
                $unresolved[] = sprintf('%s (line %d) -> %s', $name, $line, $fqcn);
            }
        }

        self::assertSame([], $unresolved, "Unresolvable class references:\n".implode("\n", $unresolved));
    }

    private function pageSource(): string
    {
        $file = (string) (new ReflectionClass(GlobalMonthlyGeneratorPage::class))->getFileName();
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }

    private function methodBody(string $method): string
    {
        $ref = (new ReflectionClass(GlobalMonthlyGeneratorPage::class))->getMethod($method);
        $lines = file((string) $ref->getFileName());

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: array<string, int>}
     */
    private function parse(string $source): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));

        $namespace = '';
        $imports = [];
        $shortNames = [];
        $braceDepth = 0;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];

            if ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;
            } elseif ($t->text === '}') {
                $braceDepth--;
            }

            if ($t->is(T_NAMESPACE) && isset($tokens[$i + 1])) {
                $namespace = $tokens[$i + 1]->text;

                continue;
            }

            // Top-level `use Foo\Bar [as Baz];` imports (not closure `use (...)` or trait `use`).
            if ($t->is(T_USE) && $braceDepth === 0 && isset($tokens[$i + 1]) && $tokens[$i + 1]->is(T_NAME_QUALIFIED)) {
                $fqcn = ltrim($tokens[$i + 1]->text, '\\');
                $alias = substr($fqcn, (int) strrpos('\\'.$fqcn, '\\'));
                if (isset($tokens[$i + 2]) && $tokens[$i + 2]->is(T_AS) && isset($tokens[$i + 3])) {
                    $alias = $tokens[$i + 3]->text;
                }
                $imports[$alias] = $fqcn;

                continue;
            }

            if (! $t->is([T_STRING, T_NAME_QUALIFIED])) {
                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            $prev = $tokens[$i - 1] ?? null;
            $isStaticCall = $next !== null && $next->is(T_DOUBLE_COLON);
            $isNew = $prev !== null && $prev->is(T_NEW);

            if (! $isStaticCall && ! $isNew) {
                continue;
            }

            if (in_array(strtolower($t->text), ['self', 'static', 'parent'], true)) {
                continue;
            }

            $shortNames[$t->text] ??= $t->line;
        }

        return [$namespace, $imports, $shortNames];
    }

    /**
     * @param  array<string, string>  $imports
     */
    private function resolve(string $name, string $namespace, array $imports): string
    {
        $first = explode('\\', $name, 2);
        if (isset($imports[$first[0]])) {
            return $imports[$first[0]].(isset($first[1]) ? '\\'.$first[1] : '');
        }

        return ltrim($namespace.'\\'.$name, '\\');
    }
}
