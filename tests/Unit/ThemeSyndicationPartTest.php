<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

/**
 * Every bundled theme has to render a post's syndication targets.
 *
 * docs/micropub.md promises that a post carrying `syndicated-to` shows
 * "Also on: …" links with the `u-syndication` microformat — the markup Bridgy
 * and other IndieWeb consumers read. Only the base theme did, so on a default
 * install (theme = 2026) the recorded targets were never shown at all.
 *
 * The micropub module renders the links; without it the themes still render
 * the post, without them.
 */
class ThemeSyndicationPartTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $hooks;

    protected function setUp(): void
    {
        $this->hooks = \hooks_snapshot();
        \Lamb\Hooks\reset('theme.after_entry_content');
        if (function_exists('Lamb\Micropub\the_syndication_links')) {
            \Lamb\Hooks\add_action('theme.after_entry_content', 'Lamb\Micropub\the_syndication_links');
        }

        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
        $_SESSION = [];
    }

    private function renderItem(string $theme): string
    {
        $bean = R::dispense('post');
        $bean->title = 'Syndicated';
        $bean->transformed = '<p>body</p>';
        $bean->created = '2024-01-01 12:00:00';
        $bean->deleted = false;
        $bean->syndicated_to = 'https://bsky.app/profile/me';
        R::store($bean);

        global $data, $template, $config;
        $config = ['menu_items' => [], 'syndicate_to' => ['https://bsky.app/profile/me' => 'Bluesky']];
        $data = ['posts' => [$bean]];
        $template = 'status';

        ob_start();
        include dirname(__DIR__, 2) . "/src/themes/$theme/parts/_items.php";
        return (string) ob_get_clean();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function themeProvider(): array
    {
        return [
            'base' => ['base'],
            '2026' => ['2026'],
        ];
    }

    /**
     * @dataProvider themeProvider
     * @group module-micropub
     */
    public function testThemeRendersSyndicationLinks(string $theme): void
    {
        $html = $this->renderItem($theme);

        $this->assertStringContainsString(
            '</div>' . "\n" . '            <small>Also on: <a class="u-syndication" href="https://bsky.app/profile/me" rel="syndication">Bluesky</a></small>',
            $html
        );
    }

    /**
     * @dataProvider themeProvider
     */
    public function testThemeRendersThePostWithoutLinksWhenTheMicropubModuleIsGone(string $theme): void
    {
        \Lamb\Hooks\reset('theme.after_entry_content');

        $html = $this->renderItem($theme);

        $this->assertStringContainsString('<p>body</p>', $html);
        $this->assertStringNotContainsString('Also on:', $html);
        $this->assertStringNotContainsString('u-syndication', $html);
    }
}
