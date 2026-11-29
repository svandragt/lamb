<?php

namespace Tests\Unit;

use Lamb\LambDown;
use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;
use SimpleXMLElement;

use function Lamb\Import\asset_dir_for_date;
use function Lamb\Import\build_post_body;
use function Lamb\Import\default_media_downloader;
use function Lamb\Import\normalize_html;
use function Lamb\Import\parse_import_args;
use function Lamb\Import\parse_rss_string;
use function Lamb\Import\prepare_imported_html;
use function Lamb\Import\response_is_media;
use function Lamb\Import\run_import;
use function Lamb\Import\rewrite_media_links;
use function Lamb\Import\rewrite_media_links_in_dom;
use function Lamb\Import\dump_html_fragment;
use function Lamb\Import\load_html_fragment;
use function Lamb\Import\sanitize_html_in_dom;
use function Lamb\Post\on;
use function Lamb\Post\reset_subscribers;
use function Lamb\Response\image_ext_for_bytes;
use function Lamb\Response\persist_image_bytes;
use function Lamb\Theme\attribution;
use function Lamb\WordPress\convert_video_shortcodes_in_dom;
use function Lamb\WordPress\extract_items;
use function Lamb\WordPress\html_to_markdown;
use function Lamb\WordPress\import_item;
use function Lamb\WordPress\parse_wxr_file;
use function Lamb\WordPress\should_import;
use function Lamb\WordPress\skip_reason;
use function Lamb\WordPress\wordpress_uuid;

/**
 * Covers parsing, sanitisation, body assembly, image rewriting and
 * idempotent import. Outbound webmentions/WebSub pings are NOT triggered
 * because import_item() calls save() without `notify`, so no post.published
 * event fires.
 */
class WordPressImportTest extends TestCase
{
    private const SAMPLE_WXR = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"
    xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"
    xmlns:content="http://purl.org/rss/1.0/modules/content/"
    xmlns:wfw="http://wellformedweb.org/CommentAPI/"
    xmlns:dc="http://purl.org/dc/elements/1.1/"
    xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
    <wp:base_blog_url>https://oldsite.example/blog</wp:base_blog_url>
    <wp:base_site_url>https://oldsite.example</wp:base_site_url>
    <item>
        <title>Hello World</title>
        <link>https://oldsite.example/blog/hello-world/</link>
        <guid isPermaLink="false">https://oldsite.example/?p=42</guid>
        <pubDate>Mon, 03 Mar 2024 10:00:00 +0000</pubDate>
        <dc:creator><![CDATA[author]]></dc:creator>
        <content:encoded><![CDATA[<p>Hello <strong>world</strong>.</p><p><img src="https://oldsite.example/wp-content/uploads/2024/03/photo.jpg" alt="photo"/></p><script>alert(1)</script>]]></content:encoded>
        <wp:post_date>2024-03-03 11:00:00</wp:post_date>
        <wp:post_date_gmt>2024-03-03 10:00:00</wp:post_date_gmt>
        <wp:post_modified>2024-03-05 12:30:00</wp:post_modified>
        <wp:post_modified_gmt>2024-03-05 11:30:00</wp:post_modified_gmt>
        <wp:post_id>42</wp:post_id>
        <wp:post_name>hello-world</wp:post_name>
        <wp:status>publish</wp:status>
        <wp:post_type>post</wp:post_type>
        <category domain="category" nicename="news"><![CDATA[News]]></category>
        <category domain="post_tag" nicename="welcome"><![CDATA[Welcome]]></category>
    </item>
    <item>
        <title>About</title>
        <link>https://oldsite.example/about/</link>
        <guid isPermaLink="false">https://oldsite.example/?page_id=2</guid>
        <pubDate>Mon, 01 Jan 2024 09:00:00 +0000</pubDate>
        <content:encoded><![CDATA[<p>About page body.</p>]]></content:encoded>
        <wp:post_date>2024-01-01 09:00:00</wp:post_date>
        <wp:post_id>2</wp:post_id>
        <wp:post_name>about-us</wp:post_name>
        <wp:status>publish</wp:status>
        <wp:post_type>page</wp:post_type>
    </item>
    <item>
        <title>Draft</title>
        <guid isPermaLink="false">https://oldsite.example/?p=99</guid>
        <content:encoded><![CDATA[<p>Unfinished.</p>]]></content:encoded>
        <wp:post_date>2024-02-01 09:00:00</wp:post_date>
        <wp:post_id>99</wp:post_id>
        <wp:status>draft</wp:status>
        <wp:post_type>post</wp:post_type>
    </item>
    <item>
        <title>Cool product</title>
        <guid isPermaLink="false">https://oldsite.example/?product=7</guid>
        <content:encoded><![CDATA[<p>Custom post type body.</p>]]></content:encoded>
        <wp:post_date>2024-02-15 09:00:00</wp:post_date>
        <wp:post_id>7</wp:post_id>
        <wp:status>publish</wp:status>
        <wp:post_type>product</wp:post_type>
    </item>
</channel>
</rss>
XML;

    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();

        global $config;
        $config = $config ?? [];

        // The WXR `_gmt` fields are UTC; pin the test process to UTC so the
        // resulting local timestamps are deterministic regardless of host TZ.
        date_default_timezone_set('UTC');
    }

    /**
     * @group module-wordpress
     */
    public function testWordpressUuidIsStableForSameGuid(): void
    {
        $guid = 'https://oldsite.example/?p=42';
        $this->assertSame(md5('wordpress-' . $guid), wordpress_uuid($guid));
    }

    private function sanitizeFragment(string $html): string
    {
        $dom = load_html_fragment($html);
        sanitize_html_in_dom($dom);
        return dump_html_fragment($dom);
    }

    public function testSanitizeHtmlStripsScriptTags(): void
    {
        $html = '<p>ok</p><script>alert(1)</script>';
        $this->assertStringNotContainsString('<script', $this->sanitizeFragment($html));
        $this->assertStringNotContainsString('alert', $this->sanitizeFragment($html));
    }

    public function testSanitizeHtmlStripsScriptAndStyleInsideSvgAndMath(): void
    {
        $out = $this->sanitizeFragment(
            '<svg><script>alert(1)</script><style>a{b:c}</style></svg><math><script>alert(3)</script></math>'
        );
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('<style', $out);
        $this->assertStringNotContainsString('alert', $out);
    }

    public function testSanitizeHtmlRemovesTemplateContent(): void
    {
        $out = $this->sanitizeFragment(
            '<p>ok</p><template><img src=x onerror=alert(2)><script>s()</script></template>'
        );
        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('<template', $out);
        $this->assertStringContainsString('ok', $out);
    }

    public function testSanitizeHtmlStripsStyleTags(): void
    {
        $html = '<p>ok</p><style>body{color:red}</style>';
        $this->assertStringNotContainsString('<style', $this->sanitizeFragment($html));
        $this->assertStringNotContainsString('color:red', $this->sanitizeFragment($html));
    }

    public function testSanitizeHtmlStripsIframeTags(): void
    {
        $html = '<p>ok</p><iframe src="https://evil"></iframe>';
        $this->assertStringNotContainsString('<iframe', $this->sanitizeFragment($html));
    }

    public function testSanitizeHtmlStripsOnEventAttributes(): void
    {
        $html = '<a href="x" onclick="alert(1)" ONLOAD="x">link</a>';
        $clean = $this->sanitizeFragment($html);
        $this->assertStringNotContainsString('onclick', strtolower($clean));
        $this->assertStringNotContainsString('onload', strtolower($clean));
        $this->assertStringContainsString('href="x"', $clean);
    }

    /** The synthesised html/body wrapper must not leak into the output. */
    public function testSanitizeHtmlPreservesContentAcrossRoundTrip(): void
    {
        $clean = $this->sanitizeFragment('<p>Hello <em>world</em>.</p>');
        $this->assertStringNotContainsString('<meta', $clean);
        $this->assertStringContainsString('<p>', $clean);
        $this->assertStringContainsString('<em>world</em>', $clean);
    }

    public function testSanitizeHtmlPreservesUtf8(): void
    {
        $clean = $this->sanitizeFragment('<p>Cliché — naïve façade. 日本語</p>');
        $this->assertStringContainsString('Cliché', $clean);
        $this->assertStringContainsString('日本語', $clean);
    }

    public function testNormalizeHtmlKeepsLeadingNewlinesAcrossRepeatedPasses(): void
    {
        foreach (['pre', 'textarea', 'listing'] as $tag) {
            $html = "<$tag>\n\n\nx</$tag>";
            $once = normalize_html($html);
            $this->assertSame($html, $once, $tag);
            $this->assertSame($once, normalize_html(normalize_html($once)), $tag);
        }
    }

    public function testNormalizeHtmlLeavesTagWithoutLeadingNewlineUnchanged(): void
    {
        foreach (['pre', 'textarea', 'listing'] as $tag) {
            $this->assertSame("<$tag>x</$tag>", normalize_html("<$tag>x</$tag>"), $tag);
            // The parser drops one leading newline, so this one is not content.
            $this->assertSame("<div><$tag>x</$tag></div>", normalize_html("<div><$tag>\nx</$tag></div>"), $tag);
            $this->assertSame("<div><$tag>\n\nx</$tag></div>", normalize_html("<div><$tag>\n\nx</$tag></div>"), $tag);
        }
    }

    public function testHtmlToMarkdownKeepsBlankFirstLineOfPre(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $md = \Lamb\Import\html_to_markdown("<pre>\n\nfirst blank</pre>");
        $this->assertStringContainsString("```\n\nfirst blank", $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownConvertsBasicTags(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $md = html_to_markdown('<p>Hello <strong>world</strong>.</p>');
        $this->assertStringContainsString('**world**', $md);
        $this->assertStringContainsString('Hello', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownDecodesTextEntities(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown('<p><strong>Settings &gt; Music &gt; Library</strong></p>');

        $this->assertSame('**Settings > Music > Library**', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownUnwrapsWordpressBlockWrappers(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $html = '<div class="wp-block-buttons"><div class="wp-block-button">'
            . '<a href="https://example.test/source">View Source</a>'
            . '</div></div>';

        $md = html_to_markdown($html);

        $this->assertSame('[View Source](https://example.test/source)', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownUnwrapsWordpressImageBlockFigure(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $html = '<figure class="wp-block-image size-large">'
            . '<img src="https://example.test/image.jpg" alt="Example image">'
            . '</figure>';

        $md = html_to_markdown($html);

        $this->assertSame('![Example image](https://example.test/image.jpg)', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownKeepsFigureImageSeparateFromFollowingText(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $html = '<figure class="wp-block-image">'
            . '<img src="https://example.test/image.jpg" alt="Example image">'
            . '</figure>Following text.';

        $md = html_to_markdown($html);

        $this->assertSame("![Example image](https://example.test/image.jpg)\n\nFollowing text.", $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownUnwrapsFigureCaptionAndInlinePresentationTags(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $html = '<figure class="aligncenter size-large">'
            . '<img src="https://example.test/image.jpg" alt="Example image">'
            . '<figcaption><span class="has-inline-color">Example caption</span></figcaption>'
            . '</figure>';

        $md = html_to_markdown($html);

        $this->assertStringContainsString('![Example image](https://example.test/image.jpg)', $md);
        $this->assertStringContainsString('Example caption', $md);
        $this->assertStringNotContainsString('<figure', $md);
        $this->assertStringNotContainsString('<figcaption', $md);
        $this->assertStringNotContainsString('<span', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownConvertsSimpleTables(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $html = '<table><thead><tr><th>Project</th><th>Description</th></tr></thead>'
            . '<tbody><tr><td><a href="https://example.test">Tool</a></td><td>Does work.</td></tr></tbody></table>';

        $md = html_to_markdown($html);

        $this->assertStringContainsString('| Project | Description |', $md);
        $this->assertStringContainsString('| --- | --- |', $md);
        $this->assertStringContainsString('| [Tool](https://example.test) | Does work. |', $md);
        $this->assertStringNotContainsString('<table', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownConvertsVideoSrcToImageSyntax(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown('<p><video controls src="https://example.test/demo.mp4"></video></p>');

        $this->assertSame('![](https://example.test/demo.mp4)', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownPrefersMp4SourceAndDropsPoster(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown(
            '<video controls poster="https://example.test/p.jpg">'
            . '<source src="https://example.test/b.webm" type="video/webm">'
            . '<source src="https://example.test/b.mp4" type="video/mp4"></video>'
        );

        $this->assertSame('![](https://example.test/b.mp4)', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownUsesFirstSupportedSourceWhenThereIsNoMp4(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown(
            '<video><source src="https://example.test/a.ogv">'
            . '<source src="https://example.test/b.webm"><source src="https://example.test/c.mov"></video>'
        );

        $this->assertSame('![](https://example.test/b.webm)', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownAutolinksFirstSourceOfVideoWithoutSupportedClip(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown(
            '<video><source src="https://example.test/s.m3u8"><source src="https://example.test/t.ogv"></video>'
        );

        $this->assertSame('<https://example.test/s.m3u8>', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownDropsVideoWithoutAnyUrl(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown('<p>Hi</p><video controls>Your browser cannot play this.</video>');

        $this->assertSame('Hi', $md);
    }

    public function testNormalizeHtmlWrapsABlockLevelVideoButNotAnInlineOne(): void
    {
        $block = normalize_html('<p>Look</p><video src="https://example.test/a.mp4"></video>');
        $inParagraph = normalize_html('<p><video src="https://example.test/a.mp4"></video></p>');
        $inText = normalize_html('Look <video src="https://example.test/a.mp4"></video> here');

        $this->assertSame('<p>Look</p><p><img src="https://example.test/a.mp4" alt=""></p>', $block);
        $this->assertSame('<p><img src="https://example.test/a.mp4" alt=""></p>', $inParagraph);
        $this->assertSame('Look <img src="https://example.test/a.mp4" alt=""> here', $inText);
    }

    /**
     * @group module-wordpress
     */
    public function testHtmlToMarkdownKeepsAutolinkForVideoSrcWithUnsupportedExtension(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $md = html_to_markdown('<video src="https://example.test/demo.ogv"></video>');

        $this->assertSame('<https://example.test/demo.ogv>', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testImportedVideoRendersAsPlayer(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $prepared = prepare_imported_html(
            '<p>Look</p><video controls><source src="https://oldsite.example/clip.mp4"></video>',
            '2024-03-03 10:00:00',
            fn(): string => 'abc123.mp4'
        );
        $parser = new LambDown();
        $parser->setSafeMode(true);

        $html = $parser->text(html_to_markdown($prepared));

        $this->assertStringContainsString('<video src="/assets/2024/03/abc123.mp4" controls="controls"', $html);
        $this->assertStringNotContainsString('&lt;video', $html);
    }

    public function testWrappedVideoSourceIsDownloaded(): void
    {
        $urls = [];
        $out = prepare_imported_html(
            '<video><span><source src="https://old.example/clip.mp4"></span></video>',
            '2024-03-03 10:00:00',
            function (string $url) use (&$urls): string {
                $urls[] = $url;
                return 'abc123.mp4';
            }
        );

        $this->assertSame(['https://old.example/clip.mp4'], $urls);
        $this->assertStringNotContainsString('old.example', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testSourceInsideNestedAudioIsNotTheVideoClip(): void
    {
        $md = html_to_markdown(
            '<video><audio><source src="https://old.example/a.mp4"></audio>'
            . '<source src="https://old.example/b.webm"></video>'
        );

        $this->assertStringNotContainsString('a.mp4', $md);
        $this->assertStringContainsString('b.webm', $md);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodesBecomeLocalVideoElements(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'h' . count($downloaded) . '.mp4';
        };

        $html = '<p>Before</p>[video mp4="https://oldsite.example/wp-content/uploads/a.mp4"][/video]'
            . '<p>[video src="https://oldsite.example/b.mp4" loop="on"]</p>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', $downloader, convert_video_shortcodes_in_dom(...));

        $this->assertSame(
            ['https://oldsite.example/wp-content/uploads/a.mp4', 'https://oldsite.example/b.mp4'],
            $downloaded
        );
        $this->assertStringContainsString('<video src="/assets/2024/03/h1.mp4"></video>', $out);
        $this->assertStringContainsString('<video src="/assets/2024/03/h2.mp4"></video>', $out);
        $this->assertStringNotContainsString('[video', $out);
        $this->assertStringNotContainsString('[/video]', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeAcceptsWebmMovAndSingleQuotedValues(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'x.mp4';
        };

        $html = "[video webm='https://oldsite.example/a.webm'/] [video mov=https://oldsite.example/b.mov]";
        prepare_imported_html($html, '2024-03-03 10:00:00', $downloader, convert_video_shortcodes_in_dom(...));

        $this->assertSame(['https://oldsite.example/a.webm', 'https://oldsite.example/b.mov'], $downloaded);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeShownAsAnExampleStaysText(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'x.mp4';
        };

        $html = '<code>[video src="https://oldsite.example/a.mp4"]</code>'
            . '<pre>[video src="https://oldsite.example/b.mp4"]</pre>'
            . '<kbd>[video src="https://oldsite.example/c.mp4"]</kbd>'
            . '<samp>[video src="https://oldsite.example/d.mp4"]</samp>'
            . '<p><a href="https://oldsite.example/e">[video src="https://oldsite.example/e.mp4"]</a></p>'
            . '<pre><span>[video src="https://oldsite.example/f.mp4"]</span></pre>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', $downloader, convert_video_shortcodes_in_dom(...));

        $this->assertSame([], $downloaded);
        $this->assertStringNotContainsString('<video', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeConsumesFallbackTextUpToItsClosingTag(): void
    {
        $html = '<p>[video src="https://oldsite.example/a.mp4"]Your browser cannot play this.[/video] After</p>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', fn(): ?string => null, convert_video_shortcodes_in_dom(...));

        $this->assertSame('<p><video src="https://oldsite.example/a.mp4"></video> After</p>', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeClosingTagLeftInALaterNodeIsRemoved(): void
    {
        $html = '<p>[video src="https://oldsite.example/a.mp4"]</p><p>[/video]</p><p>Keep [/video] here</p>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', fn(): ?string => null, convert_video_shortcodes_in_dom(...));

        $this->assertStringNotContainsString('<p>[/video]</p>', $out);
        $this->assertStringContainsString('<p>Keep [/video] here</p>', $out);
        $this->assertSame(1, substr_count($out, '<video'));
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeClosingTagWithoutAConvertedShortcodeStaysText(): void
    {
        $html = '<p>[/video]</p><p>[video src="https://oldsite.example/a.ogv"]</p><p>[/video]</p>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', fn(): ?string => null, convert_video_shortcodes_in_dom(...));

        $this->assertSame($html, $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeSelfClosingDoesNotConsumeALaterClosingTag(): void
    {
        $html = '<p>[video src="https://oldsite.example/a.mp4"/] text [/video] more</p>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', fn(): ?string => null, convert_video_shortcodes_in_dom(...));

        $this->assertSame('<p><video src="https://oldsite.example/a.mp4"></video> text [/video] more</p>', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeWithFailedDownloadKeepsOriginalUrl(): void
    {
        $html = '[video src="https://oldsite.example/a.mp4"][/video]';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', fn(): ?string => null, convert_video_shortcodes_in_dom(...));

        $this->assertStringContainsString('<video src="https://oldsite.example/a.mp4"></video>', $out);
        $this->assertStringNotContainsString('assets/', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeWithoutSupportedUrlStaysText(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'x.mp4';
        };

        $html = '<p>[video src="https://oldsite.example/a.ogv"] [video] [video src="javascript:alert(1).mp4"]'
            . ' [video src="/relative/b.mp4"] [video poster="https://oldsite.example/p.mp4"]'
            . ' [[video src="https://oldsite.example/escaped.mp4"]] [videos src="https://oldsite.example/c.mp4"]</p>';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', $downloader, convert_video_shortcodes_in_dom(...));

        $this->assertSame([], $downloaded);
        $this->assertStringNotContainsString('<video', $out);
        $this->assertSame($html, $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeDoesNotSwallowAcrossShortcodes(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return null;
        };

        $html = '[video src="https://oldsite.example/a.ogv"] keep this [gallery ids="1"] and [video src="https://oldsite.example/b.mp4"]';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', $downloader, convert_video_shortcodes_in_dom(...));

        $this->assertSame(['https://oldsite.example/b.mp4'], $downloaded);
        $this->assertStringContainsString('[video src="https://oldsite.example/a.ogv"] keep this [gallery ids="1"] and <video', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testVideoShortcodeUrlIsEscapedInTheElement(): void
    {
        $html = '[video src=\'https://oldsite.example/a.mp4?x=&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;\']';
        $out = prepare_imported_html($html, '2024-03-03 10:00:00', fn(): ?string => null, convert_video_shortcodes_in_dom(...));

        // The quote is escaped, so the value cannot close the attribute and open a script element.
        // The serialiser escapes the quote as `&quot;`, and no bare quote follows `x=`.
        $this->assertStringContainsString('a.mp4?x=&quot;', $out);
        $this->assertStringNotContainsString('x="', $out);
        $dom = \Lamb\Import\load_html_fragment($out);
        $this->assertSame(0, $dom->getElementsByTagName('script')->length);
        $this->assertSame(1, $dom->getElementsByTagName('video')->length);
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemDownloadsAndRendersVideoShortcode(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => 'Clip',
            'guid' => 'https://oldsite.example/?p=77',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Before</p>[video mp4="https://oldsite.example/a.mp4"][/video]',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'post',
        ];

        $bean = import_item($item, fn(): string => 'abc123.mp4', false);

        $this->assertNotNull($bean);
        $this->assertStringContainsString('![](/assets/2024/03/abc123.mp4)', (string) $bean->body);
        $this->assertStringNotContainsString('[video', (string) $bean->body);
    }

    public function testBuildPostBodyEmitsFrontMatterAndHashtags(): void
    {
        $body = build_post_body('My Title', "Body text.", ['news', 'welcome']);
        $this->assertStringStartsWith("---\n", $body);
        $this->assertStringContainsString("title: 'My Title'", $body);
        $this->assertStringContainsString('Body text.', $body);
        $this->assertStringContainsString('#news', $body);
        $this->assertStringContainsString('#welcome', $body);
    }

    public function testBuildPostBodyHandlesEmptyTagsAndTitle(): void
    {
        $body = build_post_body('', 'Just content.', []);
        $this->assertStringNotContainsString('title:', $body);
        $this->assertStringNotContainsString('#', $body);
        $this->assertStringContainsString('Just content.', $body);
    }

    public function testBuildPostBodyEscapesYamlSpecialCharsInTitle(): void
    {
        $body = build_post_body("It's \"complicated\": yes", 'Hi', []);
        $this->assertStringContainsString('title:', $body);
        // Round-trip: parse_matter should recover the original title.
        $matter = \Lamb\Post\parse_matter($body);
        $this->assertSame("It's \"complicated\": yes", $matter['title']);
    }

    public function testAssetDirForDateUsesPostCreatedMonth(): void
    {
        $this->assertSame('2024/03', asset_dir_for_date('2024-03-15 12:00:00'));
        $this->assertSame('2019/12', asset_dir_for_date('2019-12-01 00:00:00'));
        // Both readers of these paths match on `\d{4}/\d{2}` exactly, so a year
        // that is not four digits has to fall back to the current month the way
        // an unparseable date already does. `0000-00-00` parses to year -1.
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}$#', asset_dir_for_date('0000-00-00'));
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}$#', asset_dir_for_date('-0001-11-30 00:00:00'));
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}$#', asset_dir_for_date('not a date'));
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}$#', asset_dir_for_date(''));
    }

    public function testParseWxrStringReturnsRssElement(): void
    {
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $this->assertInstanceOf(SimpleXMLElement::class, $rss);
        $this->assertSame('rss', $rss->getName());
    }

    /**
     * @group module-wordpress
     */
    public function testAuthenticLocalExportDryRunsWhenPresent(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }

        $paths = glob(dirname(__DIR__, 2) . '/tmp/*.WordPress.*.xml') ?: [];
        $path = $paths[0] ?? null;
        if ($path === null || !is_readable($path)) {
            $this->markTestSkipped('Local authentic WordPress export is not present.');
        }

        $rss = parse_wxr_file($path);
        $items = extract_items($rss);

        $importable = array_values(array_filter($items, should_import(...)));
        $this->assertCount(175, $items);
        $this->assertCount(124, $importable);
        $this->assertCount(51, array_filter($items, static fn(array $item): bool => !should_import($item)));

        foreach ($importable as $item) {
            $this->assertNotSame('', trim((string) $item['guid']));
            $this->assertNotSame('', trim((string) $item['created']));
            $bean = import_item($item, fn(): ?string => null, true);
            $this->assertNotNull($bean);
            $this->assertEmpty($bean->id);
            $this->assertNotSame('', trim((string) $bean->body));
        }

        $this->assertCount(0, R::findAll('post'));
    }

    /**
     * @group module-wordpress
     */
    public function testExtractItemsReturnsAllChannelItems(): void
    {
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $items = extract_items($rss);
        $this->assertCount(4, $items);
        $this->assertSame('Hello World', $items[0]['title']);
        $this->assertSame('post', $items[0]['post_type']);
        $this->assertSame('publish', $items[0]['status']);
        $this->assertSame(['news', 'welcome'], $items[0]['tags']);
        $this->assertSame('https://oldsite.example/?p=42', $items[0]['guid']);
        $this->assertSame('2024-03-03 10:00:00', $items[0]['created']);
    }

    /**
     * @group module-wordpress
     */
    public function testExtractItemsPrefersPostDateGmtOverLocalPostDate(): void
    {
        // The fixture has post_date=11:00:00 and post_date_gmt=10:00:00.
        // Running under UTC, the GMT value should win — the local field
        // is ambiguous (no offset emitted by WP) and would silently mis-stamp
        // when the WP site's timezone differs from the importer's.
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $items = extract_items($rss);
        $this->assertSame('2024-03-03 10:00:00', $items[0]['created']);
    }

    /**
     * @group module-wordpress
     */
    public function testExtractItemsUsesPostModifiedGmtForUpdated(): void
    {
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $items = extract_items($rss);
        $this->assertSame('2024-03-05 11:30:00', $items[0]['updated']);
    }

    /**
     * @group module-wordpress
     */
    public function testExtractItemsFallsBackUpdatedToCreatedWhenModifiedMissing(): void
    {
        // The About item has no post_modified*; updated should mirror created.
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $items = extract_items($rss);
        $this->assertSame($items[1]['created'], $items[1]['updated']);
    }

    /**
     * @group module-wordpress
     */
    public function testExtractItemsSkipsZeroSentinelDate(): void
    {
        // Posts saved as drafts in WP emit `0000-00-00 00:00:00` for the GMT
        // field; the importer must fall through to the local field or pubDate
        // rather than treating the sentinel as a real timestamp.
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
    <item>
        <title>Zero sentinel</title>
        <guid>https://x/?p=1</guid>
        <pubDate>Mon, 03 Mar 2024 10:00:00 +0000</pubDate>
        <content:encoded><![CDATA[<p>x</p>]]></content:encoded>
        <wp:post_date>2024-03-03 11:00:00</wp:post_date>
        <wp:post_date_gmt>0000-00-00 00:00:00</wp:post_date_gmt>
        <wp:post_id>1</wp:post_id>
        <wp:status>publish</wp:status>
        <wp:post_type>post</wp:post_type>
    </item>
</channel>
</rss>
XML;
        $items = extract_items(parse_rss_string($xml));
        // Falls through to the local field (treated as-is).
        $this->assertSame('2024-03-03 11:00:00', $items[0]['created']);
    }

    /**
     * @group module-wordpress
     */
    public function testExtractItemsReadsWordpressPostNameAsSlug(): void
    {
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $items = extract_items($rss);
        $this->assertSame('hello-world', $items[0]['slug']);
        $this->assertSame('about-us', $items[1]['slug']);
    }

    public function testBuildPostBodyEmitsSlugFrontMatterWhenProvided(): void
    {
        $body = build_post_body('My Title', 'Body.', [], 'custom-permalink');
        $this->assertStringContainsString('slug: custom-permalink', $body);
        $matter = \Lamb\Post\parse_matter($body);
        $this->assertSame('custom-permalink', $matter['slug']);
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemPreservesWordpressSlug(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        // The title would slugify to "about", but the WP permalink leaf is
        // "about-us". The imported post must keep the WP slug.
        $item = [
            'title' => 'About',
            'guid' => 'https://oldsite.example/?page_id=2',
            'created' => '2024-01-01 09:00:00',
            'updated' => '2024-01-01 09:00:00',
            'content' => '<p>About page body.</p>',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'page',
            'slug' => 'about-us',
        ];

        $bean = import_item($item, fn() => null, false);

        $this->assertNotNull($bean);
        $this->assertSame('about-us', (string) $bean->slug);
    }

    /**
     * @group module-wordpress
     */
    public function testShouldImportPublishedPostsAndPages(): void
    {
        $rss = parse_rss_string(self::SAMPLE_WXR);
        $items = extract_items($rss);
        $this->assertTrue(should_import($items[0])); // published post
        $this->assertTrue(should_import($items[1])); // published page
        $this->assertFalse(should_import($items[2])); // draft
        $this->assertFalse(should_import($items[3])); // custom post type
    }

    public function testRewriteImageLinksDownloadsImagesAndReplacesUrl(): void
    {
        $downloaded = [];
        $downloader = function (string $url, string $dest_dir) use (&$downloaded): ?string {
            $downloaded[] = $url;
            // Pretend we wrote a file; return the saved filename.
            return 'abc123.jpg';
        };

        $html = '<p><img src="https://oldsite.example/wp-content/uploads/2024/03/photo.jpg" alt="x"/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertCount(1, $downloaded);
        $this->assertStringContainsString('assets/2024/03/abc123.jpg', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteImageLinksDownloadsOffSiteImages(): void
    {
        // WordPress exports often reference images on a different host than
        // <wp:base_blog_url> (CDN, migrated domain, multisite uploads). The
        // importer must pull those in too — the downloader's content-type /
        // extension guards are what keep this safe, not a host allowlist.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc123.jpg';
        };

        $html = '<p><img src="https://other.example/img.jpg"/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://other.example/img.jpg'], $downloaded);
        $this->assertStringContainsString('assets/2024/03/abc123.jpg', $out);
        $this->assertStringNotContainsString('other.example', $out);
    }

    public function testRewriteImageLinksLeavesUrlWhenDownloadFails(): void
    {
        $downloader = fn(): ?string => null;

        $html = '<p><img src="https://oldsite.example/wp-content/uploads/2024/03/photo.jpg"/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertStringContainsString('oldsite.example/wp-content/uploads/2024/03/photo.jpg', $out);
    }

    public function testRewriteImageLinksSkipsDataAndRelativeSrc(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc123.jpg';
        };

        $html = '<p>'
            . '<img src="data:image/png;base64,iVBORw0KG"/>'
            . '<img src="/relative/path.jpg"/>'
            . '</p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame([], $downloaded);
        $this->assertStringContainsString('data:image/png', $out);
        $this->assertStringContainsString('/relative/path.jpg', $out);
    }

    public function testRewriteImageLinksPrefersDataFullUrlOverDownscaledSrc(): void
    {
        // WordPress gallery blocks put the full-resolution URL in data-full-url
        // and a downscaled variant (e.g. -473x1024.jpg) in src. The importer
        // must hand the *full* URL to the downloader so convert_to_webp's
        // 1600px resize starts from a higher-quality source.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc.jpg';
        };

        $html = '<p><img'
            . ' src="https://oldsite.example/photo-473x1024.jpg"'
            . ' data-full-url="https://oldsite.example/photo.jpg"'
            . ' data-id="346"'
            . '/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/photo.jpg'], $downloaded);
        $this->assertStringContainsString('assets/2024/03/abc.jpg', $out);
        $this->assertStringNotContainsString('data-full-url', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteImageLinksUsesDataSrcWhenSrcMissing(): void
    {
        // Lazy-loading plugins emit `<img data-src="…">` (often with a 1px
        // placeholder src, or no src at all). Without this fallback the
        // image would silently fail to import.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc.jpg';
        };

        $html = '<p><img data-src="https://oldsite.example/lazy.jpg" alt="x"/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/lazy.jpg'], $downloaded);
        $this->assertStringContainsString('assets/2024/03/abc.jpg', $out);
        $this->assertStringNotContainsString('data-src', $out);
    }

    public function testRewriteImageLinksPromotesProtocolRelativeUrls(): void
    {
        // Some WP installs (and many old multisite networks) emit `//host/...`
        // for images. parse_url() returns no scheme; treat these as https.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc.jpg';
        };

        $html = '<p><img src="//oldsite.example/img.jpg"/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/img.jpg'], $downloaded);
        $this->assertStringContainsString('assets/2024/03/abc.jpg', $out);
    }

    public function testRewriteImageLinksRewritesAnchorHrefsToImages(): void
    {
        // Thumbnail-linking-to-full-size is a common WP pattern. Leaving the
        // anchor href pointed at the source domain breaks "view full size"
        // once the original WP site is decommissioned.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'full.jpg';
        };

        $html = '<p><a href="https://oldsite.example/full.jpg">'
            . '<img src="https://oldsite.example/thumb.jpg" alt="t"/></a></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(
            ['https://oldsite.example/thumb.jpg', 'https://oldsite.example/full.jpg'],
            $downloaded
        );
        $this->assertStringContainsString('href="/assets/2024/03/full.jpg"', $out);
        $this->assertStringContainsString('src="/assets/2024/03/full.jpg"', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteImageLinksUsesRootRelativeUrls(): void
    {
        // The rewritten URL must be root-relative (leading slash) so it
        // resolves to /assets/... on every route. A bare "assets/..." is
        // resolved against the current path, so it 404s on nested routes
        // like /page/2, /search/x and /tag/x while working on / and /slug —
        // the import equivalent of the upload path's absolute ROOT_URL.
        $downloader = fn(): ?string => 'abc123.jpg';

        $html = '<p><a href="https://oldsite.example/full.jpg">'
            . '<img src="https://oldsite.example/thumb.jpg" alt="t"/></a></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertStringContainsString('src="/assets/2024/03/abc123.jpg"', $out);
        $this->assertStringContainsString('href="/assets/2024/03/abc123.jpg"', $out);
        $this->assertStringNotContainsString('src="assets/', $out);
        $this->assertStringNotContainsString('href="assets/', $out);
    }

    public function testRewriteImageLinksLeavesNonImageAnchorsAlone(): void
    {
        // Anchors that point at HTML pages or other non-image resources must
        // not be touched — otherwise we'd 404 every external link.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'x.jpg';
        };

        $html = '<p><a href="https://oldsite.example/article">read more</a></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame([], $downloaded);
        $this->assertStringContainsString('href="https://oldsite.example/article"', $out);
    }

    public function testRewriteImageLinksUnwrapsPictureToImgFallback(): void
    {
        // <picture> with WebP/AVIF sources + a JPEG <img> fallback. The
        // converter doesn't know <picture>, so unwrapping to the <img> is the
        // only way to keep the body free of raw HTML and still pull the image.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'pic.jpg';
        };

        $html = '<p><picture>'
            . '<source srcset="https://oldsite.example/img.webp" type="image/webp">'
            . '<source srcset="https://oldsite.example/img.avif" type="image/avif">'
            . '<img src="https://oldsite.example/img.jpg" alt="x">'
            . '</picture></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/img.jpg'], $downloaded);
        $this->assertStringContainsString('src="/assets/2024/03/pic.jpg"', $out);
        $this->assertStringNotContainsString('<picture', $out);
        $this->assertStringNotContainsString('<source', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteImageLinksSynthesisesImgFromSourceWhenFallbackMissing(): void
    {
        // Real-world <picture> always has an <img> fallback, but defensive:
        // if a stripped/odd snippet only carries <source srcset>, pick the
        // first srcset URL so the image still gets imported.
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'src.jpg';
        };

        $html = '<p><picture>'
            . '<source srcset="https://oldsite.example/big.jpg 1024w, https://oldsite.example/big-2x.jpg 2048w">'
            . '</picture></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/big.jpg'], $downloaded);
        $this->assertStringContainsString('src="/assets/2024/03/src.jpg"', $out);
        $this->assertStringNotContainsString('<picture', $out);
        $this->assertStringNotContainsString('<source', $out);
    }

    public function testRewriteImageLinksStripsSrcsetAndSizesOnSuccess(): void
    {
        // WordPress responsive markup keeps absolute multi-resolution URLs in
        // srcset. Once we have a single canonical local WebP, leaving srcset
        // in place would silently re-leak the old host back into the post.
        $downloader = fn(): ?string => 'abc123.jpg';

        $html = '<p><img src="https://oldsite.example/photo.jpg"'
            . ' srcset="https://oldsite.example/photo-300.jpg 300w, https://oldsite.example/photo-600.jpg 600w"'
            . ' sizes="(max-width: 600px) 100vw, 600px"/></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertStringContainsString('assets/2024/03/abc123.jpg', $out);
        $this->assertStringNotContainsString('srcset', $out);
        $this->assertStringNotContainsString('sizes', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteMediaLinksDownloadsVideoSrc(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc123.mp4';
        };

        $html = '<p><video controls src="https://oldsite.example/wp-content/uploads/2021/09/clip.mp4"></video></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/wp-content/uploads/2021/09/clip.mp4'], $downloaded);
        $this->assertStringContainsString('<video controls="" src="', $out);
        $this->assertStringContainsString('assets/2024/03/abc123.mp4', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    /**
     * @group module-wordpress
     */
    public function testImportedVideoAndPictureSourcesKeepNoClosingTagsOnAnyLibxml(): void
    {
        $html = '<video controls>'
            . '<source src="https://oldsite.example/clip.webm" type="video/webm">'
            . '<source src="https://oldsite.example/clip.mp4?ver=2" type="video/mp4">'
            . '<source src="https://oldsite.example/clip.mov" type="video/quicktime">'
            . '</video>'
            . '<p><picture>'
            . '<source srcset="https://oldsite.example/img.webp" type="image/webp">'
            . '<source srcset="https://oldsite.example/img.avif" type="image/avif">'
            . '<img src="https://oldsite.example/img.jpg" alt="Fallback">'
            . '</picture></p>';

        $downloaded = [];
        $prepared = prepare_imported_html($html, '2024-03-03 10:00:00', function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'h' . count($downloaded) . '.' . pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION);
        });
        $md = html_to_markdown($prepared);

        $this->assertStringNotContainsString('</source>', $prepared);
        $this->assertStringNotContainsString('</source>', $md);
        $this->assertSame(
            [
                'https://oldsite.example/img.jpg',
                'https://oldsite.example/clip.webm',
                'https://oldsite.example/clip.mp4?ver=2',
                'https://oldsite.example/clip.mov',
            ],
            $downloaded
        );
        $this->assertSame("![](/assets/2024/03/h3.mp4)\n\n![Fallback](/assets/2024/03/h1.jpg)", $md);
    }

    public function testRewriteMediaLinksLeavesASourceInsideNestedFallbackContentAlone(): void
    {
        $html = '<video controls><audio><source src="https://oldsite.example/clip.webm"></audio></video>';
        $downloaded = [];
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'h.webm';
        });

        $this->assertSame([], $downloaded);
        $this->assertStringContainsString('oldsite.example/clip.webm', $out);
    }

    public function testRewriteMediaLinksDownloadsVideoSourceChildren(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'h' . count($downloaded) . '.' . pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION);
        };

        $html = '<video controls>'
            . '<source src="https://oldsite.example/clip.webm" type="video/webm">'
            . '<source src="https://oldsite.example/clip.mp4?ver=2" type="video/mp4">'
            . '</video>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(
            ['https://oldsite.example/clip.webm', 'https://oldsite.example/clip.mp4?ver=2'],
            $downloaded
        );
        $this->assertStringContainsString('assets/2024/03/h1.webm', $out);
        $this->assertStringContainsString('assets/2024/03/h2.mp4', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteMediaLinksDownloadsLinkedVideo(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc123.mp4';
        };

        $html = '<p><a href="https://oldsite.example/wp-content/uploads/2021/09/card-physics-trimmed.mp4">Watch</a></p>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/wp-content/uploads/2021/09/card-physics-trimmed.mp4'], $downloaded);
        $this->assertStringContainsString('<a href="', $out);
        $this->assertStringContainsString('assets/2024/03/abc123.mp4', $out);
        $this->assertStringContainsString('>Watch</a>', $out);
        $this->assertStringNotContainsString('oldsite.example', $out);
    }

    public function testRewriteMediaLinksDoesNotDownloadVideoPoster(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'clip.mp4';
        };

        $html = '<video controls src="https://oldsite.example/clip.mp4"'
            . ' poster="https://oldsite.example/clip-poster.jpg"></video>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame(['https://oldsite.example/clip.mp4'], $downloaded);
        $this->assertStringContainsString('src="/assets/2024/03/clip.mp4"', $out);
    }

    public function testRewriteMediaLinksLeavesVideoUrlsWhenDownloadFails(): void
    {
        $downloader = fn(): ?string => null;

        $html = '<video src="https://oldsite.example/a.mp4"></video>'
            . '<video><source src="https://oldsite.example/b.webm"></video>'
            . '<a href="https://oldsite.example/c.mov">c</a>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertStringContainsString('src="https://oldsite.example/a.mp4"', $out);
        $this->assertStringContainsString('src="https://oldsite.example/b.webm"', $out);
        $this->assertStringContainsString('href="https://oldsite.example/c.mov"', $out);
        $this->assertStringNotContainsString('assets/', $out);
    }

    public function testRewriteMediaLinksSkipsUnsupportedVideoReferences(): void
    {
        $downloaded = [];
        $downloader = function (string $url) use (&$downloaded): ?string {
            $downloaded[] = $url;
            return 'abc123.mp4';
        };

        $html = '<video src="https://oldsite.example/a.ogv"></video>'
            . '<video><source src="https://oldsite.example/stream.m3u8"></video>'
            . '<video src="/relative/b.mp4"></video>'
            . '<a href="https://oldsite.example/page.html">page</a>';
        $out = rewrite_media_links($html, '2024-03-03 10:00:00', $downloader);

        $this->assertSame([], $downloaded);
        $this->assertStringNotContainsString('assets/', $out);
    }

    public function testResponseIsMediaAcceptsImageContentType(): void
    {
        $this->assertTrue(response_is_media([
            'HTTP/1.1 200 OK',
            'Content-Type: image/jpeg',
        ], 'image'));
        $this->assertTrue(response_is_media([
            'HTTP/1.1 200 OK',
            'content-type:image/webp; charset=binary',
        ], 'image'));
    }

    public function testResponseIsMediaRejectsHtmlAndMissingHeader(): void
    {
        // HTML error page returned with 200 — the URL extension said .jpg but
        // the server actually handed us HTML. This is exactly the case the
        // Content-Type sniff exists to catch.
        $this->assertFalse(response_is_media([
            'HTTP/1.1 200 OK',
            'Content-Type: text/html; charset=utf-8',
        ], 'image'));
        // No Content-Type at all → unknown payload, reject defensively.
        $this->assertFalse(response_is_media(['HTTP/1.1 200 OK'], 'image'));
    }

    public function testResponseIsMediaMatchesOnlyTheRequestedFamily(): void
    {
        $this->assertTrue(response_is_media(['HTTP/1.1 200 OK', 'Content-Type: video/mp4'], 'video'));
        $this->assertTrue(response_is_media(['HTTP/1.1 200 OK', 'content-type:video/webm; codecs=vp9'], 'video'));
        $this->assertFalse(response_is_media(['HTTP/1.1 200 OK', 'Content-Type: image/jpeg'], 'video'));
        $this->assertFalse(response_is_media(['HTTP/1.1 200 OK', 'Content-Type: video/mp4'], 'image'));
        $this->assertFalse(response_is_media(['HTTP/1.1 200 OK', 'Content-Type: text/html'], 'video'));
    }

    public function testResponseIsMediaAcceptsOctetStreamForVideoOnly(): void
    {
        // S3 and some CDNs serve mp4/webm as a generic binary type. The URL
        // extension has already been checked and persist_image_bytes() sniffs
        // the container, so the header need not say video/* — but an image
        // download must still be image/*.
        foreach (['application/octet-stream', 'binary/octet-stream'] as $type) {
            $this->assertTrue(response_is_media(['HTTP/1.1 200 OK', "Content-Type: $type"], 'video'), $type);
            $this->assertFalse(response_is_media(['HTTP/1.1 200 OK', "Content-Type: $type"], 'image'), $type);
        }
        $this->assertTrue(response_is_media(['HTTP/1.1 200 OK', 'content-type: Binary/Octet-Stream; x=y'], 'video'));
    }

    public function testPersistImageBytesStoresVideoUnchanged(): void
    {
        // Minimal ISO base media header: finfo sniffs it as video/mp4. Video is
        // never re-encoded, so the stored file must be byte-identical.
        $bytes = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\0", 64);
        $dir = sys_get_temp_dir() . '/lamb_wp_video_' . uniqid('', true);
        mkdir($dir, 0755, true);
        try {
            $filename = persist_image_bytes($bytes, 'mp4', $dir, 'seed');

            $this->assertSame('seed.mp4', $filename);
            $this->assertSame($bytes, file_get_contents("$dir/seed.mp4"));
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    public function testPersistImageBytesRejectsScriptedPayloadUnderVideoExtension(): void
    {
        $dir = sys_get_temp_dir() . '/lamb_wp_video_' . uniqid('', true);
        mkdir($dir, 0755, true);
        try {
            $this->assertNull(persist_image_bytes('<html><script>alert(1)</script></html>', 'mp4', $dir, 'seed'));
            $this->assertSame([], glob("$dir/*") ?: []);
        } finally {
            @rmdir($dir);
        }
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemCreatesPostWithWordpressUuid(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => 'Hello World',
            'guid' => 'https://oldsite.example/?p=42',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Hello <strong>world</strong>.</p>',
            'tags' => ['news'],
            'status' => 'publish',
            'post_type' => 'post',
        ];

        $bean = import_item($item, fn() => null, false);

        $this->assertNotNull($bean);
        $this->assertNotEmpty($bean->id);
        $expected = md5('wordpress-https://oldsite.example/?p=42');
        $this->assertSame($expected, $bean->import_uuid);
        // An imported post is the author's own content, not a feed item: it
        // must not carry feed identity, or it would render "Via wordpress"
        // and be permanently barred from webmentions and WebSub.
        $this->assertEmpty($bean->feed_name);
        $this->assertEmpty($bean->feeditem_uuid);
        $this->assertSame('', attribution($bean));
        $this->assertSame('2024-03-03 10:00:00', $bean->created);
        $this->assertStringContainsString('**world**', (string) $bean->body);
        $this->assertStringContainsString('#news', (string) $bean->body);
    }

    /**
     * Characterises the class-level claim above with an executable check:
     * import_item() calls save() without `notify`, so post.published must
     * never fire for imported content (imported posts must never trigger
     * outbound webmention/WebSub).
     *
     * @group module-wordpress
     */
    public function testImportItemDoesNotEmitPostPublished(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        reset_subscribers();
        $fired = [];
        on('post.published', function () use (&$fired): void {
            $fired[] = true;
        });

        $item = [
            'title' => 'Hello World',
            'guid' => 'https://oldsite.example/?p=43',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Hello <strong>world</strong>.</p>',
            'tags' => ['news'],
            'status' => 'publish',
            'post_type' => 'post',
        ];

        $bean = import_item($item, fn() => null, false);

        reset_subscribers();
        $this->assertNotNull($bean);
        $this->assertNotEmpty($bean->id);
        $this->assertSame([], $fired, 'Importing must never emit post.published');
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemDoesNotPinNumericSlugForWordpressStatusUrl(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => '',
            'guid' => 'https://oldsite.example/?p=59',
            'link' => 'https://oldsite.example/status/59/',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Status body.</p>',
            'tags' => ['status'],
            'status' => 'publish',
            'post_type' => 'post',
            'slug' => '59',
        ];

        $bean = import_item($item, fn() => null, false);

        $this->assertNotNull($bean);
        $this->assertSame('', (string) $bean->slug);
        $this->assertStringNotContainsString('slug:', (string) $bean->body);
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemStoresRedirectFromWordpressStatusUrlToLocalStatusUrl(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => '',
            'guid' => 'https://oldsite.example/?p=59',
            'link' => 'https://oldsite.example/status/59/',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Status body.</p>',
            'tags' => ['status'],
            'status' => 'publish',
            'post_type' => 'post',
            'slug' => '59',
        ];

        $bean = import_item($item, fn() => null, false);
        $redirect = R::findOne('redirect', ' from_slug = ? ', ['status/59']);

        $this->assertNotNull($bean);
        $this->assertNotNull($redirect);
        $this->assertSame('/status/' . $bean->id, (string) $redirect->to_url);
    }

    /**
     * A site using WordPress's default ("Plain") permalink structure exports
     * <link> as a bare query string (`?p=59`), which carries no path to
     * redirect from — but <wp:post_name> still records the numeric post-id
     * leak internally regardless of permalink structure. The slug must be
     * dropped exactly as it is when a pretty-permalink <link> is present,
     * even though there is no old path to capture as a redirect.
     *
     * @group module-wordpress
     */
    public function testImportItemDropsNumericSlugEvenWhenLinkHasNoUsablePath(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => '',
            'guid' => 'https://oldsite.example/?p=59',
            'link' => 'https://oldsite.example/?p=59',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Status body.</p>',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'post',
            'slug' => '59',
        ];

        $bean = import_item($item, fn() => null, false);

        $this->assertNotNull($bean);
        $this->assertSame('', (string) $bean->slug);
        $this->assertStringNotContainsString('slug:', (string) $bean->body);
        // No usable old path to redirect from — nothing should be stored.
        $this->assertNull(R::findOne('redirect', ' from_slug = ? ', ['?p=59']));
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemDropsNumericSlugAndRedirectsFromNonStatusPath(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => '',
            'guid' => 'https://oldsite.example/?p=26',
            'link' => 'https://oldsite.example/bugs/26/',
            'created' => '2024-03-03 10:00:00',
            'updated' => '2024-03-03 10:00:00',
            'content' => '<p>Bug body.</p>',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'post',
            'slug' => '26',
        ];

        $bean = import_item($item, fn() => null, false);
        $redirect = R::findOne('redirect', ' from_slug = ? ', ['bugs/26']);

        $this->assertNotNull($bean);
        $this->assertSame('', (string) $bean->slug);
        $this->assertNotNull($redirect);
        $this->assertSame('/status/' . $bean->id, (string) $redirect->to_url);
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemIsIdempotentByUuid(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => 'Once',
            'guid' => 'https://oldsite.example/?p=1',
            'created' => '2024-01-01 00:00:00',
            'updated' => '2024-01-01 00:00:00',
            'content' => '<p>Hi.</p>',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'post',
        ];

        $first = import_item($item, fn() => null, false);
        $second = import_item($item, fn() => null, false);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, R::findAll('post'));
    }

    /**
     * The item the replace tests import, edit locally and re-import.
     *
     * @return array<string, mixed>
     */
    private function replaceItem(): array
    {
        return [
            'title' => 'Once',
            'guid' => 'https://oldsite.example/?p=7',
            'created' => '2024-01-01 00:00:00',
            'updated' => '2024-01-01 00:00:00',
            'content' => '<p>From the export.</p>',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'post',
            'slug' => 'once',
        ];
    }

    /**
     * Runs the item through the CLI loop exactly as `bin/lamb import wordpress` does.
     *
     * @param array<string, mixed> $item
     */
    private function runWordPressImport(array $item, bool $replace): string
    {
        ob_start();
        run_import(
            [$item],
            skip_reason(...),
            static fn(array $i): string => wordpress_uuid((string) $i['guid']),
            import_item(...),
            false,
            static fn(string $uuid): ?\RedBeanPHP\OODBBean => R::findOne('post', ' import_uuid = ? ', [$uuid]),
            $replace,
        );

        return (string) ob_get_clean();
    }

    /**
     * @group module-wordpress
     */
    public function testRunImportWithReplaceRewritesTheImportedRowInPlace(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = $this->replaceItem();
        $first = import_item($item, fn() => null, false);
        $this->assertNotNull($first);
        $id = (int) $first->id;
        $uuid = (string) $first->import_uuid;

        // Local edit since the import: body rewritten and the post drafted.
        $first->body = "---\ntitle: Edited\n---\n\nLocal changes.\n";
        $first->draft = 1;
        R::store($first);

        $output = $this->runWordPressImport($item, true);

        $this->assertStringContainsString('replaced=1', $output);
        $this->assertCount(1, R::findAll('post'));
        $replaced = R::load('post', $id);
        $this->assertSame($id, (int) $replaced->id);
        $this->assertSame($uuid, (string) $replaced->import_uuid);
        $this->assertStringContainsString('From the export.', (string) $replaced->body);
        $this->assertStringNotContainsString('Local changes.', (string) $replaced->body);
        $this->assertSame(0, (int) $replaced->draft);
        $this->assertSame('2024-01-01 00:00:00', (string) $replaced->created);
    }

    /**
     * @group module-wordpress
     */
    public function testRunImportWithoutReplaceLeavesAnEditedRowAlone(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = $this->replaceItem();
        $first = import_item($item, fn() => null, false);
        $this->assertNotNull($first);
        $first->body = "---\ntitle: Edited\n---\n\nLocal changes.\n";
        $first->draft = 1;
        R::store($first);

        $output = $this->runWordPressImport($item, false);

        $this->assertStringContainsString('created=0 existed=1', $output);
        $this->assertStringNotContainsString('replaced=', $output);
        $this->assertCount(1, R::findAll('post'));
        $untouched = R::load('post', (int) $first->id);
        $this->assertStringContainsString('Local changes.', (string) $untouched->body);
        $this->assertSame(1, (int) $untouched->draft);
    }

    public function testParseImportArgsReadsTheFlags(): void
    {
        $this->assertSame(
            ['wxr.xml', true, true],
            parse_import_args(['wordpress', 'wxr.xml', '--dry-run', '--replace'])
        );
        $this->assertSame(['wxr.xml', false, false], parse_import_args(['x', 'wxr.xml']));
        $this->assertSame([null, false, false], parse_import_args(['x', '--help']));
    }

    /**
     * A mistyped flag must not degrade into a real import. `--dryrun` is one
     * keystroke from `--dry-run`, and silently ignoring it would run the
     * unrehearsed import the operator was explicitly trying to avoid.
     */
    public function testParseImportArgsRefusesAnUnknownFlag(): void
    {
        $this->assertSame([null, false, false], parse_import_args(['x', '--dryrun', 'wxr.xml']));
        $this->assertSame([null, false, false], parse_import_args(['x', 'wxr.xml', '-n']));
    }

    /**
     * @group module-wordpress
     */
    public function testImportItemDryRunDoesNotStore(): void
    {
        if (!class_exists(\League\HTMLToMarkdown\HtmlConverter::class)) {
            $this->markTestSkipped('league/html-to-markdown is not installed');
        }
        $item = [
            'title' => 'Dry',
            'guid' => 'https://oldsite.example/?p=5',
            'created' => '2024-01-01 00:00:00',
            'updated' => '2024-01-01 00:00:00',
            'content' => '<p>Hi.</p>',
            'tags' => [],
            'status' => 'publish',
            'post_type' => 'post',
        ];

        $bean = import_item($item, fn() => null, true);

        $this->assertNotNull($bean);
        $this->assertEmpty($bean->id);
        $this->assertCount(0, R::findAll('post'));
    }

    public function testPersistImageBytesWritesFallbackForNonConvertibleExtension(): void
    {
        // .gif is in the upload allowlist but should_convert_to_webp() rejects
        // it (animation frames would be flattened by GD), so persist_image_bytes
        // must fall back to writing the raw bytes under "$seed.gif".
        $dir = sys_get_temp_dir() . '/lamb_persist_' . uniqid('', true);
        mkdir($dir, 0777, true);
        try {
            $bytes = 'GIF89a' . str_repeat("\0", 32);
            $seed = 'deadbeef';
            $filename = persist_image_bytes($bytes, 'gif', $dir, $seed);

            $this->assertSame("$seed.gif", $filename);
            $this->assertFileExists("$dir/$filename");
            $this->assertSame($bytes, file_get_contents("$dir/$filename"));
            // The tempfile used internally lives under $dir (so the final
            // rename never crosses filesystems); after a successful write the
            // temp prefix should have been renamed away to "$seed.gif".
            $this->assertCount(
                0,
                glob("$dir/lamb_img_*") ?: [],
                'expected zero leftover temp files'
            );
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    public function testPersistImageBytesWritesAReadableAsset(): void
    {
        // tempnam() creates 0600 and rename() carries that mode to the
        // published file, leaving an asset the site serves that a separate
        // static-file user (or the author's own account) cannot read. Every
        // other upload path lands on the usual 0666 & ~umask.
        $dir = sys_get_temp_dir() . '/lamb_persist_' . uniqid('', true);
        mkdir($dir, 0777, true);
        try {
            $filename = persist_image_bytes('GIF89a' . str_repeat("\0", 32), 'gif', $dir, 'seed');

            $this->assertNotNull($filename);
            $this->assertSame(0666 & ~umask(), fileperms("$dir/$filename") & 0777);
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    public function testPersistImageBytesReturnsNullWhenDirMissing(): void
    {
        $filename = persist_image_bytes('xx', 'gif', '/does/not/exist', 'seed');
        $this->assertNull($filename);
    }

    public function testPersistImageBytesReturnsNullForEmptyBody(): void
    {
        $dir = sys_get_temp_dir() . '/lamb_persist_' . uniqid('', true);
        mkdir($dir, 0777, true);
        try {
            $this->assertNull(persist_image_bytes('', 'gif', $dir, 'seed'));
        } finally {
            rmdir($dir);
        }
    }

    public function testImageExtForBytesReflectsActualFormatNotName(): void
    {
        // Regression: a WordPress media file renamed at the source — real PNG
        // bytes served under a `.jpg` name (mime-type image/png in the WXR) —
        // must be recognised by its bytes. Deriving the extension from the URL
        // alone hands persist_image_bytes() a 'jpg' that its content gate
        // rejects against the PNG bytes, leaving the image remote.
        $png = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($png);
        $pngBytes = (string) ob_get_clean();

        $jpeg = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($jpeg);
        $jpegBytes = (string) ob_get_clean();

        $this->assertSame('png', image_ext_for_bytes($pngBytes));
        $this->assertSame('jpg', image_ext_for_bytes($jpegBytes));
        // A scripted payload must not be mapped to any image extension, so the
        // content gate still rejects it downstream.
        $this->assertNull(image_ext_for_bytes('<html><script>alert(1)</script></html>'));
    }

    public function testDefaultMediaDownloaderBlocksLoopbackDestination(): void
    {
        // Regression (SSRF): an image URL embedded in the WXR file being
        // imported is just as attacker-influenced as a webmention source —
        // a loopback/private/link-local destination must be rejected before
        // any request is made, not just fetched and stored.
        if (!defined('ROOT_DIR')) {
            define('ROOT_DIR', sys_get_temp_dir() . '/lamb_wp_import_' . uniqid('', true));
        }

        $this->assertNull(default_media_downloader('http://127.0.0.1/evil.jpg', '2024/03'));
        $this->assertNull(default_media_downloader('http://169.254.169.254/evil.png', '2024/03'));
        $this->assertNull(default_media_downloader('http://127.0.0.1/evil.mp4', '2024/03'));
        $this->assertNull(default_media_downloader('http://169.254.169.254/evil.webm', '2024/03'));
    }

    public function testDefaultMediaDownloaderLogsWhenAssetDirCannotBeCreated(): void
    {
        // A dest-dir mkdir failure (e.g. assets/YYYY owned by another user and
        // not group-writable) must not masquerade as a 404 or a bad image: it
        // returns null like any other failure, but a permissions problem is
        // invisible without a distinct signal. Force the failure deterministically
        // — parent path component is a file, so mkdir fails for any user, root
        // included — and assert the diagnostic reaches the log.
        if (!defined('ROOT_DIR')) {
            define('ROOT_DIR', sys_get_temp_dir() . '/lamb_wp_import_' . uniqid('', true));
        }
        $assets = ROOT_DIR . '/assets';
        if (!is_dir($assets)) {
            mkdir($assets, 0755, true);
        }
        // sub_path '9999/01' → parent ROOT_DIR/assets/9999; make that a FILE so
        // creating the month dir under it can never succeed.
        $blocker = "$assets/9999";
        file_put_contents($blocker, 'not a directory');

        $log = sys_get_temp_dir() . '/lamb_imglog_' . uniqid('', true);
        $prev = ini_set('error_log', $log);
        try {
            $result = default_media_downloader('https://example.com/photo.jpg', '9999/01');
            $this->assertNull($result);
            $this->assertStringContainsString(
                'asset directory',
                (string) @file_get_contents($log),
                'expected a dest-dir failure to be logged, not a silent null'
            );
        } finally {
            if ($prev !== false) {
                ini_set('error_log', $prev);
            }
            @unlink($blocker);
            @unlink($log);
        }
    }
}
