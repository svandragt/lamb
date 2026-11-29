<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The hooks core fires are listed twice: in the src/hooks.php docblock, which is the
 * reference, and in docs/writing-modules.md, for module authors. These tests fail when
 * the two lists drift, and when the docblock names a hook core no longer mentions.
 */
class DocsHookListGuardTest extends TestCase
{
    /**
     * The docblock's "Hooks fired by core" entries, hook name => action|filter.
     *
     * @return array<string, string>
     */
    private function docblockHooks(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/hooks.php');
        preg_match('~^/\*\*.*?\*/~ms', $source, $docblock);
        [, $list] = explode('Hooks fired by core:', $docblock[0] ?? '', 2) + [1 => ''];
        preg_match_all('/^ \*  - ([a-z_., ]+?) \((action|filter)\b/m', $list, $entries, PREG_SET_ORDER);

        $hooks = [];
        foreach ($entries as [, $names, $kind]) {
            foreach (preg_split('/\s*,\s*/', $names) as $name) {
                $hooks[$name] = $kind;
            }
        }
        ksort($hooks);

        return $hooks;
    }

    public function testTheDocsListEveryHookTheDocblockLists(): void
    {
        $docs = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/writing-modules.md');
        preg_match_all('/^\| `([a-z_.]+)` \| (action|filter) \|/m', $docs, $rows, PREG_SET_ORDER);
        $listed = [];
        foreach ($rows as [, $name, $kind]) {
            $listed[$name] = $kind;
        }
        ksort($listed);

        $this->assertNotEmpty($this->docblockHooks(), 'the src/hooks.php docblock lists no hooks');
        $this->assertSame(
            $this->docblockHooks(),
            $listed,
            'docs/writing-modules.md "Hooks Lamb fires" must list the hooks in the src/hooks.php docblock, with the same kind'
        );
    }

    public function testCoreNamesEveryHookTheDocblockLists(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $core = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($src) + 1);
            if ($file->getExtension() === 'php' && $path !== 'hooks.php' && !str_starts_with($path, 'modules/')) {
                $core .= file_get_contents($file->getPathname());
            }
        }
        $core .= file_get_contents(dirname(__DIR__, 2) . '/bin/lamb');

        $this->assertNotEmpty($this->docblockHooks(), 'the src/hooks.php docblock lists no hooks');
        $unfired = array_values(array_filter(
            array_keys($this->docblockHooks()),
            static fn(string $hook): bool => !str_contains($core, "'$hook'")
        ));

        $this->assertSame([], $unfired, 'the src/hooks.php docblock lists hooks no core file fires');
    }
}
