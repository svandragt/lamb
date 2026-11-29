<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Highlight\extract_code_blocks;
use function Lamb\parse_bean;

/**
 * Core's side of the `render.code_block` filter, with no module on it: these
 * run in the without-highlight CI job too. HighlightTest covers the module.
 */
class CodeBlockFilterTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        \Lamb\Hooks\reset('render.code_block');
    }

    protected function tearDown(): void
    {
        \Lamb\Hooks\reset('render.code_block');
    }

    public function testAFilterThatThrowsOrReturnsANonStringKeepsTheBlock(): void
    {
        $block = '<pre><code class="language-php">echo 1;</code></pre>';

        // Both cases log; keep that out of the real error log.
        $log = ini_set('error_log', '/dev/null');
        try {
            \Lamb\Hooks\add_filter('render.code_block', fn() => null);
            $this->assertSame($block, \Lamb\filter_code_block($block));

            \Lamb\Hooks\reset('render.code_block');
            \Lamb\Hooks\add_filter('render.code_block', fn() => throw new \RuntimeException('boom'));
            $this->assertSame($block, \Lamb\filter_code_block($block));
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }
    }

    public function testWithoutTheModuleCodeBlocksStayPlain(): void
    {
        $bean = R::dispense('post');
        $bean->body = "```php\necho 1;\n```";

        parse_bean($bean);
        $html = (string) $bean->transformed;

        $this->assertStringNotContainsString('phiki', $html);
        $this->assertStringContainsString('<pre><code class="language-php">', $html);
    }

    public function testExtractFallsBackToInputOnPcreFailure(): void
    {
        $html = '<pre><code class="language-php">' . str_repeat('a', 100000) . '</code></pre>';

        $old = ini_set('pcre.backtrack_limit', '100');
        try {
            [$out, $blocks] = extract_code_blocks($html);
        } finally {
            ini_set('pcre.backtrack_limit', $old);
        }

        $this->assertSame($html, $out);
        $this->assertSame([], $blocks);
    }

    public function testParseBeanStillLinkifiesTagsOutsideCodeBlocks(): void
    {
        $bean = R::dispense('post');
        $bean->body = "Hello #world\n\n```shell\nls\n```";

        parse_bean($bean);

        $this->assertStringContainsString('<a href="/tag/world" rel="tag">#world</a>', $bean->transformed);
    }

    public function testParseBeanDoesNotLinkifyInsideCodeBlocks(): void
    {
        $bean = R::dispense('post');
        $bean->body = "```shell\n#comment\n```";

        parse_bean($bean);

        $this->assertStringNotContainsString('tag/comment', $bean->transformed);
    }

    public function testParseBeanWithoutCodeIsUnaffected(): void
    {
        $bean = R::dispense('post');
        $bean->body = "Just a plain post with #tag";

        parse_bean($bean);

        $this->assertStringNotContainsString('phiki', $bean->transformed);
        $this->assertStringContainsString('<a href="/tag/tag" rel="tag">#tag</a>', $bean->transformed);
    }
}
