<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\registry;
use function Lamb\Hooks\reset;
use function Lamb\Theme\part_path;

/**
 * Theme\part_path() looks in the active theme, then the base theme, then the
 * directories modules add through `theme.part_dirs`, so a module ships its own
 * templates and a theme can still override them.
 */
class ThemePartDirsTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $saved;

    private string $tmp;

    protected function setUp(): void
    {
        $this->saved = registry();
        reset('theme.part_dirs');
        $this->tmp = sys_get_temp_dir() . '/lamb-part-dirs-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/theme/parts', 0777, true);
        mkdir($this->tmp . '/module/parts', 0777, true);
    }

    protected function tearDown(): void
    {
        $registry = &registry();
        $registry = $this->saved;
        foreach (glob($this->tmp . '/*/parts/*.php') ?: [] as $file) {
            unlink($file);
        }
        foreach (['theme', 'module'] as $dir) {
            rmdir("$this->tmp/$dir/parts");
            rmdir("$this->tmp/$dir");
        }
        rmdir($this->tmp);
    }

    private function base(): string
    {
        return dirname(__DIR__, 2) . '/src/themes/base';
    }

    public function testActiveThemeWinsOverBase(): void
    {
        file_put_contents($this->tmp . '/theme/parts/home.php', 'theme');

        $this->assertSame($this->tmp . '/theme/parts/home.php', part_path('home', 'parts', $this->tmp . '/theme/'));
    }

    public function testFallsBackToBase(): void
    {
        $this->assertSame($this->base() . '/parts/home.php', part_path('home', 'parts', $this->tmp . '/theme/'));
    }

    public function testFallsBackToAModuleDirectory(): void
    {
        file_put_contents($this->tmp . '/module/parts/_extra.php', 'module');
        add_filter('theme.part_dirs', fn(array $dirs): array => [...$dirs, $this->tmp . '/module']);

        $this->assertSame($this->tmp . '/module/parts/_extra.php', part_path('_extra', 'parts', $this->tmp . '/theme/'));
    }

    public function testActiveThemeOverridesAModulePart(): void
    {
        file_put_contents($this->tmp . '/module/parts/_extra.php', 'module');
        file_put_contents($this->tmp . '/theme/parts/_extra.php', 'theme');
        add_filter('theme.part_dirs', fn(array $dirs): array => [...$dirs, $this->tmp . '/module']);

        $this->assertSame($this->tmp . '/theme/parts/_extra.php', part_path('_extra', 'parts', $this->tmp . '/theme/'));
    }

    public function testBaseWinsOverAModuleDirectory(): void
    {
        file_put_contents($this->tmp . '/module/parts/home.php', 'module');
        add_filter('theme.part_dirs', fn(array $dirs): array => [...$dirs, $this->tmp . '/module']);

        $this->assertSame($this->base() . '/parts/home.php', part_path('home', 'parts', $this->tmp . '/theme/'));
    }

    public function testUnknownPartIsNull(): void
    {
        $this->assertNull(part_path('_nope', 'parts', $this->tmp . '/theme/'));
    }

    public function testABrokenFilterCallbackIsSkipped(): void
    {
        file_put_contents($this->tmp . '/module/parts/_extra.php', 'module');
        add_filter('theme.part_dirs', static fn(array $dirs): string => 'not a list');
        add_filter('theme.part_dirs', fn(array $dirs): array => [...$dirs, $this->tmp . '/module']);

        $log = ini_set('error_log', '/dev/null');
        try {
            $path = part_path('_extra', 'parts', $this->tmp . '/theme/');
        } finally {
            ini_set('error_log', (string) $log);
        }

        $this->assertSame($this->tmp . '/module/parts/_extra.php', $path);
    }

    public function testNameAndDirectoryAreSanitised(): void
    {
        file_put_contents($this->tmp . '/module/parts/_extra.php', 'module');
        add_filter('theme.part_dirs', fn(array $dirs): array => [...$dirs, $this->tmp . '/module']);

        $this->assertNull(part_path('../parts/_extra', 'parts', $this->tmp . '/theme/'));
        // From the module's theme/ directory, '../module/parts' would reach the file unsanitised.
        add_filter('theme.part_dirs', fn(array $dirs): array => [...$dirs, $this->tmp . '/theme']);
        $this->assertNull(part_path('_extra', '../module/parts', $this->tmp . '/theme/'));
        $this->assertNull(part_path('_extra', '../parts', $this->tmp . '/theme/'));
    }
}
