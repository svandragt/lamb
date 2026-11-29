<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Hooks\apply_filters;
use function Lamb\Hooks\do_action;
use function Lamb\Hooks\registry;
use function Lamb\Hooks\reset;
use function Lamb\Theme\admin_toolbar_html;

/**
 * Webmention's discovery links and toolbar link, as Webmention\register_hooks()
 * wires them.
 *
 * @group module-webmention
 */
class WebmentionHooksTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $saved;

    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        $this->saved = registry();
        foreach (['http.link_headers', 'theme.head', 'theme.after_content', 'admin.toolbar_links'] as $hook) {
            reset($hook);
        }
        \Lamb\Webmention\register_hooks();
    }

    protected function tearDown(): void
    {
        $registry = &registry();
        $registry = $this->saved;
    }

    public function testAddsTheLinkHeader(): void
    {
        $this->assertSame(
            ['<a>; rel="x"', '<' . ROOT_URL . '/webmention>; rel="webmention"'],
            apply_filters('http.link_headers', ['<a>; rel="x"'])
        );
    }

    public function testPrintsTheHeadLink(): void
    {
        ob_start();
        do_action('theme.head');

        $this->assertSame('<link rel="webmention" href="' . ROOT_URL . '/webmention">' . "\n", ob_get_clean());
    }

    public function testTheToolbarShowsMentionsOnlyWhenThereAreAny(): void
    {
        $this->assertStringNotContainsString('/mentions', admin_toolbar_html());

        $post = R::dispense('post');
        $post->body = 'A post';
        $post->deleted = null;
        $id = R::store($post);
        $mention = R::dispense('webmention');
        $mention->post_id = $id;
        $mention->verified_at = '2026-01-01 00:00:00';
        R::store($mention);

        $html = admin_toolbar_html();
        $this->assertStringContainsString('<a href="/mentions">Mentions (1)</a>', $html);
        $this->assertLessThan(strpos($html, '/trash'), strpos($html, '/mentions'), 'before Trash, as before');
    }
}
