<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Hooks\add_action;
use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\apply_filters;
use function Lamb\Hooks\do_action;
use function Lamb\Hooks\has;
use function Lamb\Hooks\load_modules;
use function Lamb\Hooks\reset;
use function Lamb\Route\register_app_routes;
use function Lamb\Route\register_route;

class HooksTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedModules;

    /** @var array<string, true> */
    private array $savedRenders;

    protected function setUp(): void
    {
        reset();
        $this->savedModules = \Lamb\Hooks\module_registry();
        $this->savedRenders = \Lamb\Hooks\render_module_registry();
    }

    protected function tearDown(): void
    {
        reset();
        $modules = &\Lamb\Hooks\module_registry();
        $modules = $this->savedModules;
        $renders = &\Lamb\Hooks\render_module_registry();
        $renders = $this->savedRenders;
    }

    public function testActionsRunByPriorityThenRegistrationOrder(): void
    {
        $calls = [];
        add_action('t', function (string $x) use (&$calls): void {
            $calls[] = "b$x";
        });
        add_action('t', function (string $x) use (&$calls): void {
            $calls[] = "a$x";
        }, 5);
        add_action('t', function (string $x) use (&$calls): void {
            $calls[] = "c$x";
        });

        do_action('t', '!');

        $this->assertSame(['a!', 'b!', 'c!'], $calls);
    }

    public function testFiltersThreadTheValueWithContext(): void
    {
        add_filter('f', fn(int $v, int $by): int => $v * $by);
        add_filter('f', fn(int $v): int => $v + 1);

        $this->assertSame(7, apply_filters('f', 3, 2));
        $this->assertSame('x', apply_filters('unhooked', 'x'));
    }

    public function testDoActionSafelyLogsAThrowingCallbackAndRunsTheRest(): void
    {
        $ran = false;
        add_action('s', function (): void {
            throw new \Error('broken module');
        });
        add_action('s', function () use (&$ran): void {
            $ran = true;
        });

        $logFile = (string) tempnam(sys_get_temp_dir(), 'lamb-log-');
        $log = ini_set('error_log', $logFile);
        try {
            $failures = \Lamb\Hooks\do_action_safely('s');
            $logged = (string) file_get_contents($logFile);
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
            unlink($logFile);
        }

        $this->assertSame(1, $failures);
        $this->assertTrue($ran);
        $this->assertStringContainsString('s callback failed: Error: broken module', $logged);
    }

    public function testApplyFiltersSafelySkipsOnlyTheBrokenCallbacks(): void
    {
        add_filter('links', fn(array $l): array => [...$l, 'a']);
        add_filter('links', fn() => throw new \RuntimeException('boom'));
        add_filter('links', fn() => null);
        add_filter('links', fn(array $l): array => [...$l, 'b']);

        $log = ini_set('error_log', '/dev/null');
        try {
            $links = \Lamb\Hooks\apply_filters_safely('links', ['core'], \Lamb\Hooks\is_string_list(...));
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame(['core', 'a', 'b'], $links);
    }

    public function testAThrowingRouteCallbackDoesNotBreakRouting(): void
    {
        global $routes;
        add_action('routes.register', function (): void {
            throw new \RuntimeException('broken module');
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            register_app_routes('home');
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame('Lamb\\Response\\redirect_login', $routes['login'][0]);
    }

    public function testRenderSafelyDiscardsTheOutputOfACallbackThatThrows(): void
    {
        add_action('r', function (): void {
            echo '<article><ul><li>half';
            throw new \RuntimeException('broken');
        });
        add_action('r', function (): void {
            echo '<p>whole</p>';
        });

        $log = ini_set('error_log', '/dev/null');
        ob_start();
        try {
            \Lamb\Hooks\render_safely('r');
        } finally {
            $html = (string) ob_get_clean();
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame('<p>whole</p>', $html);
    }

    public function testRenderSafelyUnwindsBuffersACallbackLeftOpen(): void
    {
        add_action('n', function (): void {
            ob_start();
            echo 'nested and broken';
            throw new \RuntimeException('broken');
        });
        add_action('n', function (): void {
            ob_start();
            echo '<p>nested and fine</p>';
        });

        $level = ob_get_level();
        $log = ini_set('error_log', '/dev/null');
        ob_start();
        try {
            \Lamb\Hooks\render_safely('n');
        } finally {
            $html = (string) ob_get_clean();
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame('<p>nested and fine</p>', $html);
        $this->assertSame($level, ob_get_level());
    }

    public function testResetClearsOneHookOrAll(): void
    {
        add_action('a', fn() => null);
        add_action('b', fn() => null);

        reset('a');
        $this->assertFalse(has('a'));
        $this->assertTrue(has('b'));

        reset();
        $this->assertFalse(has('b'));
    }

    public function testLoadModulesRunsEachModuleRegistrar(): void
    {
        $dir = sys_get_temp_dir() . '/lamb-modules-' . bin2hex(random_bytes(4));
        mkdir("$dir/beta", 0777, true);
        mkdir("$dir/alpha", 0777, true);
        mkdir("$dir/broken", 0777, true);
        file_put_contents("$dir/beta/module.php", '<?php $file = "clobbered"; return fn() => \Lamb\Hooks\add_action("m", fn() => null);');
        file_put_contents("$dir/alpha/module.php", '<?php return fn() => \Lamb\Hooks\add_filter("render.test", fn($v) => $v);');
        mkdir("$dir/throws", 0777, true);
        file_put_contents("$dir/broken/module.php", '<?php return 1;');
        file_put_contents("$dir/throws/module.php", '<?php return function () { \Lamb\Hooks\add_action("leftover", fn() => null); throw new \RuntimeException("boom"); };');

        $log = ini_set('error_log', '/dev/null');
        try {
            $loaded = load_modules($dir);
            $again = load_modules($dir);
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
            array_map('unlink', glob("$dir/*/module.php") ?: []);
            array_map('rmdir', glob("$dir/*") ?: []);
            rmdir($dir);
        }

        $this->assertSame(['alpha', 'beta'], $loaded);
        $this->assertSame([], $again, 'A module loads at most once per process');
        $this->assertContains('alpha', \Lamb\Hooks\render_modules(), 'alpha registers a render.* hook');
        $this->assertNotContains('beta', \Lamb\Hooks\render_modules());
        $this->assertTrue(has('m'));
        $this->assertFalse(has('leftover'), 'A failed module\'s hooks are rolled back');
    }

    public function testAModuleCannotReplaceACoreRoute(): void
    {
        global $routes;
        add_action('routes.register', function (): void {
            register_route('login', 'Tests\\Unit\\hijack');
            register_route('hello', 'Tests\\Unit\\hello');
            \Lamb\Route\register_private_route('tag', 'Lamb\\Response\\respond_tag');
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            register_app_routes('home');
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame('Lamb\\Response\\redirect_login', $routes['login'][0]);
        $this->assertSame('Tests\\Unit\\hello', $routes['hello'][0]);
        $this->assertFalse(\Lamb\Route\is_private_route('tag'), 'A module cannot make a core route private');
    }
}
