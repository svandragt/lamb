<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Hooks\registry;
use function Lamb\Hooks\render_safely;
use function Lamb\Hooks\reset;
use function Lamb\Theme\part;
use function Lamb\Theme\part_path;

/**
 * The webmention module renders received mentions from its own templates
 * (src/modules/webmention/theme/parts/), through the `theme.after_content` hook
 * every bundled layout fires, and the core themes carry none of it.
 *
 * The part decides for itself whether to render anything (author only, status
 * pages only, and only when the post has mentions — see docs/webmentions.md).
 * A layout that never fires the hook hides them from the author entirely,
 * which is what the default theme did: mentions were received, verified and
 * stored, and then shown nowhere.
 */
class ThemeWebmentionsPartTest extends TestCase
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
        foreach (['theme.after_content', 'theme.part_dirs'] as $hook) {
            reset($hook);
        }
    }

    protected function tearDown(): void
    {
        $registry = &registry();
        $registry = $this->saved;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function layoutProvider(): array
    {
        return [
            'base' => ['base'],
            '2026' => ['2026'],
        ];
    }

    /**
     * @dataProvider layoutProvider
     */
    public function testLayoutFiresTheAfterContentHook(string $theme): void
    {
        $layout = file_get_contents(dirname(__DIR__, 2) . "/src/themes/$theme/html.php");

        $this->assertIsString($layout);
        $this->assertMatchesRegularExpression('/render_safely\(\s*[\'"]theme\.after_content[\'"]\s*\)/', $layout);
    }

    /**
     * @group module-webmention
     */
    public function testWebmentionRendersThePartFromTheHook(): void
    {
        \Lamb\Webmention\register_hooks();

        $this->assertSame(['Lamb\\Webmention\\print_received_mentions'], \Lamb\Hooks\callbacks('theme.after_content'));
    }

    /**
     * Deleting src/modules/webmention/ must leave the core themes working, so
     * no file under src/themes/ may name Webmention: not a part, not a helper
     * call, not a class in the markup.
     */
    public function testCoreThemesCarryNoWebmentionCode(): void
    {
        $root = dirname(__DIR__, 2) . '/src/themes';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $offenders = [];
        foreach ($files as $file) {
            if (!in_array($file->getExtension(), ['php', 'css', 'js'], true)) {
                continue;
            }
            if (stripos((string) file_get_contents($file->getPathname()), 'mention') !== false) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        $this->assertSame([], $offenders);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function modulePartProvider(): array
    {
        return [
            'received mentions' => ['_webmentions'],
            'mentions page'     => ['mentions'],
        ];
    }

    /**
     * @dataProvider modulePartProvider
     * @group module-webmention
     */
    public function testTheModuleProvidesItsParts(string $part): void
    {
        $this->assertNull(part_path($part, 'parts', THEME_DIR), 'without the module no theme provides it');

        \Lamb\Webmention\register_hooks();

        $this->assertSame(
            dirname(__DIR__, 2) . "/src/modules/webmention/theme/parts/$part.php",
            part_path($part, 'parts', THEME_DIR)
        );
    }

    public function testWithoutTheModuleTheHookPrintsNothing(): void
    {
        $this->seedStatusPage();

        ob_start();
        render_safely('theme.after_content');

        $this->assertSame('', ob_get_clean());
    }

    /**
     * @group module-webmention
     */
    public function testRendersTheReceivedMentionsForTheAuthor(): void
    {
        \Lamb\Webmention\register_hooks();
        $this->seedStatusPage();

        ob_start();
        render_safely('theme.after_content');
        $html = (string) ob_get_clean();

        $this->assertStringStartsWith("<article class=\"webmentions\">\n    <h6>Webmentions</h6>\n    <ul>\n", $html);
        $this->assertStringContainsString('<span class="webmention-author">Ada &amp; Co</span>', $html);
        $this->assertStringContainsString('<a href="https://source.example/a?x=1&amp;y=2" rel="nofollow ugc">', $html);
        $this->assertStringContainsString('A &lt;reply&gt;', $html);
        $this->assertStringContainsString('<time datetime="2026-01-02 10:00:00">', $html);
        $this->assertStringEndsWith("</ul>\n</article>\n", $html);
    }

    /**
     * @group module-webmention
     */
    public function testRendersNothingForAVisitor(): void
    {
        \Lamb\Webmention\register_hooks();
        $this->seedStatusPage();
        unset($_SESSION[SESSION_LOGIN]);

        ob_start();
        render_safely('theme.after_content');

        $this->assertSame('', ob_get_clean());
    }

    /**
     * @group module-webmention
     */
    public function testRendersTheMentionsPage(): void
    {
        global $config, $data;
        \Lamb\Webmention\register_hooks();
        $post_id = $this->seedStatusPage();
        $config = ['site_title' => 'Site'];
        $data = \Lamb\Webmention\respond_mentions();

        ob_start();
        part('mentions');
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<ul class="mentions">', $html);
        $this->assertStringContainsString('<span class="webmention-author">Ada &amp; Co</span>', $html);
        $this->assertStringContainsString('<a href="https://source.example/a?x=1&amp;y=2" rel="nofollow ugc">', $html);
        $this->assertStringContainsString('<small><a href="/status/' . $post_id . '">On this post</a></small>', $html);
    }

    /**
     * A status page for one post with one verified mention, viewed logged in.
     *
     * @return int The post id.
     */
    private function seedStatusPage(): int
    {
        global $data, $template;
        \Lamb\Bootstrap\ensure_schema();

        $post = R::dispense('post');
        $post->body = 'A post';
        $post->slug = '';
        $post->created = '2026-01-01 09:00:00';
        $post->draft = 0;
        $post_id = (int) R::store($post);

        $row = R::dispense('webmention');
        $row->source = 'https://source.example/a?x=1&y=2';
        $row->target = ROOT_URL . '/status/' . $post_id;
        $row->post_id = $post_id;
        $row->type = 'mention';
        $row->author = 'Ada & Co';
        $row->content = 'A <reply>';
        $row->status = 'verified';
        $row->created = '2026-01-02 10:00:00';
        $row->verified_at = '2026-01-02 10:00:00';
        R::store($row);

        $template = 'status';
        $data = ['posts' => [R::load('post', $post_id)]];
        $_SESSION[SESSION_LOGIN] = true;

        return $post_id;
    }
}
