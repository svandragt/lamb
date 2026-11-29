<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Theme\part;

/**
 * The base theme's home part fires `theme.after_home_post` right after the
 * post slugged `home`, so a module can add to the homepage (a list of recent
 * releases under a profile) without the core themes naming it.
 */
class HomePostHookTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        \Lamb\Hooks\reset('theme.after_home_post');

        global $config;
        $config = ['site_title' => 'Test Blog', 'menu_items' => [], 'feeds' => []];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        \Lamb\Hooks\reset('theme.after_home_post');
    }

    private function renderHome(bool $with_home_post): string
    {
        global $data, $template;
        $template = 'home';
        $data = ['posts' => [], 'title' => '', 'pagination' => null];
        if ($with_home_post) {
            $home = R::dispense('post');
            $home->slug = 'home';
            $home->transformed = '<p>About me</p>';
            $home->created = '2026-01-01 12:00:00';
            $home->updated = '2026-01-01 12:00:00';
            R::store($home);
            $data['home_post'] = $home;
        }
        ob_start();
        part('home');

        return (string) ob_get_clean();
    }

    public function testHookOutputFollowsTheHomePost(): void
    {
        \Lamb\Hooks\add_action('theme.after_home_post', static function (): void {
            echo '<aside id="from-module">Latest</aside>';
        });

        $html = $this->renderHome(true);

        $about = strpos($html, 'About me');
        $module = strpos($html, 'id="from-module"');
        $this->assertNotFalse($about);
        $this->assertNotFalse($module);
        $this->assertGreaterThan($about, $module);
    }

    public function testHookDoesNotFireWithoutAHomePost(): void
    {
        $fired = false;
        \Lamb\Hooks\add_action('theme.after_home_post', static function () use (&$fired): void {
            $fired = true;
        });

        $this->renderHome(false);

        $this->assertFalse($fired);
    }

    public function testThrowingCallbackLeavesNoPartialMarkup(): void
    {
        \Lamb\Hooks\add_action('theme.after_home_post', static function (): void {
            echo '<aside id="half';
            throw new \RuntimeException('broken module');
        });

        $html = $this->renderHome(true);

        $this->assertStringContainsString('About me', $html);
        $this->assertStringNotContainsString('id="half', $html);
    }
}
