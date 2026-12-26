<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Highlight\highlight_code_blocks;
use function Lamb\parse_bean;

/**
 * The highlight module (src/modules/highlight/): Phiki on the `render.code_block`
 * filter. Core's side of that filter is in CodeBlockFilterTest.
 *
 * @group module-highlight
 */
class HighlightTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        (require dirname(__DIR__, 2) . '/src/modules/highlight/module.php')();
    }

    protected function tearDown(): void
    {
        \Lamb\Hooks\reset('render.code_block');
    }

    public function testHighlightsFencedPhpBlock(): void
    {
        $html = '<pre><code class="language-php">&lt;?php echo 1;</code></pre>';

        $result = highlight_code_blocks($html);

        $this->assertStringContainsString('phiki', $result);
        $this->assertStringContainsString('<span', $result);
    }

    public function testCiplangFencesHighlightTheSameCode(): void
    {
        $code = "test 'O''Brien #1' # example\n\tassert 2 > 1";
        $blocks = [];
        foreach (['cip', 'ciplang'] as $language) {
            $bean = R::dispense('post');
            $bean->body = "```$language\n$code\n```";
            parse_bean($bean);
            $blocks[] = $bean->transformed;
        }

        $this->assertSame($blocks[0], $blocks[1]);
        $this->assertSame($code, rtrim(html_entity_decode(strip_tags($blocks[0]))));
        $colours = [];
        foreach (['test', "'O''Brien #1'", '# example', '2', '>'] as $token) {
            $this->assertSame(1, preg_match(
                '/<span [^>]*style="color: (#[a-f0-9]+)[^"]+"[^>]*>' . preg_quote($token, '/') . '\n?<\/span>/',
                html_entity_decode($blocks[0]),
                $match
            ));
            $colours[$token] = $match[1];
        }
        $this->assertNotSame($colours["'O''Brien #1'"], $colours['# example']);
    }

    public function testOnlyCiplangPreservesTabsInMixedFences(): void
    {
        $bean = R::dispense('post');
        $bean->body = "```unknown\n\tplain\n```\n\n~~~cip\n\tassert true\n~~~";
        parse_bean($bean);

        $text = strip_tags($bean->transformed);
        $this->assertStringContainsString('    plain', $text);
        $this->assertStringContainsString("\tassert true", $text);
    }

    public function testCiplangTabsInQuotesAndAfterIndentedCode(): void
    {
        $bean = R::dispense('post');
        $bean->body = "Example\n\n    ```\n\n```cip\n\tassert true\n```\n\n> ```ciplang\n> \tassert false\n> ```";
        parse_bean($bean);

        $text = strip_tags($bean->transformed);
        $this->assertStringContainsString("\tassert true", $text);
        $this->assertStringContainsString("\tassert false", $text);
    }

    public function testListAndQuoteBoundariesKeepTabsInTheirOwnBlock(): void
    {
        $bean = R::dispense('post');
        $bean->body = "- item\n\n    ```cip\n    \tassert true\n    ```\n\n"
            . "> ```ciplang\n> \tassert false\n\noutside\n\n\tindented";
        parse_bean($bean);

        $this->assertStringContainsString("\tassert true", strip_tags($bean->transformed));
        $this->assertStringContainsString('<pre><code>indented</code></pre>', $bean->transformed);
    }

    public function testTabsInFenceMarkersRemainMarkdownWhitespace(): void
    {
        $bean = R::dispense('post');
        $bean->body = "```\tcip\n\tassert true\n```\n\n```ciplang\n\tassert false\n\t```\n\noutside";
        parse_bean($bean);

        $text = strip_tags($bean->transformed);
        $this->assertStringContainsString("\tassert true", $text);
        $this->assertStringContainsString("\tassert false", $text);
        $this->assertStringContainsString('<p>outside</p>', $bean->transformed);
    }

    public function testCiplangIndentationSurvivesMarkdownLineEndings(): void
    {
        foreach (["\r", "\r\n", "\n"] as $newline) {
            $bean = R::dispense('post');
            $bean->body = implode($newline, ['```cip', "test 'tabs'", "\tassert true", '```']);
            parse_bean($bean);

            $this->assertSame("test 'tabs'\n\tassert true", rtrim(html_entity_decode(strip_tags($bean->transformed))));
        }
    }

    public function testEntitiesAreNotDoubleEscaped(): void
    {
        $html = '<pre><code class="language-php">&lt;?php echo 1 &amp;&amp; 2;</code></pre>';

        $result = highlight_code_blocks($html);

        $this->assertStringContainsString('&lt;', $result);
        $this->assertStringNotContainsString('&amp;lt;', $result);
        $this->assertStringNotContainsString('&amp;amp;', $result);
    }

    public function testUnknownLanguageIsLeftUnchanged(): void
    {
        $html = '<pre><code class="language-nosuchlang">made up</code></pre>';

        $this->assertSame($html, highlight_code_blocks($html));
    }

    public function testCodeBlockWithoutLanguageIsLeftUnchanged(): void
    {
        $html = '<pre><code>plain block</code></pre>';

        $this->assertSame($html, highlight_code_blocks($html));
    }

    public function testHtmlWithoutCodeBlocksIsLeftUnchanged(): void
    {
        $html = '<p>Hello #world</p>';

        $this->assertSame($html, highlight_code_blocks($html));
    }

    public function testHighlightFallsBackToInputOnPcreFailure(): void
    {
        $html = '<pre><code class="language-php">' . str_repeat('a', 100000) . '</code></pre>';

        $old = ini_set('pcre.backtrack_limit', '100');
        try {
            $result = highlight_code_blocks($html);
        } finally {
            ini_set('pcre.backtrack_limit', $old);
        }

        $this->assertSame($html, $result);
    }

    public function testParseBeanHighlightsFencedCode(): void
    {
        $bean = R::dispense('post');
        $bean->body = "Some intro\n\n```php\necho 1;\n```";

        parse_bean($bean);

        $this->assertStringContainsString('phiki', $bean->transformed);
    }

    public function testParseBeanDoesNotCorruptInlineStyleColours(): void
    {
        $bean = R::dispense('post');
        $bean->body = "```php\necho 1;\n```";

        parse_bean($bean);

        // Phiki emits style="color: #rrggbb" attributes; parse_tags must not
        // turn those hex colours into /tag/ links.
        $this->assertMatchesRegularExpression('/style="color: #[0-9a-fA-F]{6}/', $bean->transformed);
        $this->assertDoesNotMatchRegularExpression('/style="[^"]*<a /', $bean->transformed);
    }
}
