<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Theme\asset_version;
use function Lamb\Theme\attach_image_control;
use function Lamb\Theme\minify_css;
use function Lamb\Theme\redirect_to;
use function Lamb\Theme\rewrite_css_urls;
use function Lamb\Theme\script_groups;
use function Lamb\Theme\styles_markup;
use function Lamb\Theme\the_scripts;
use function Lamb\Theme\the_styles;

class ThemeAssetsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('THEME_URL')) {
            define('THEME_URL', 'themes/base/');
        }

        global $template;
        $template = 'home';

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    // -------------------------------------------------------------------------
    // the_styles
    // -------------------------------------------------------------------------

    public function testTheStylesOutputsLinkStylesheetTag(): void
    {
        ob_start();
        the_styles();
        $output = ob_get_clean();

        $this->assertStringContainsString('<link rel="stylesheet"', $output);
    }

    public function testTheStylesOutputsStylesCssHref(): void
    {
        ob_start();
        the_styles();
        $output = ob_get_clean();

        $this->assertStringContainsString('styles.css', $output);
    }

    public function testTheStylesAppendsCacheBusterToHref(): void
    {
        ob_start();
        the_styles();
        $output = ob_get_clean();

        // href="...styles.css?ver=<md5hash>"
        $this->assertMatchesRegularExpression('/styles\.css\?ver=[a-f0-9]{32}/', $output);
    }

    public function testTheStylesOutputsIdAttribute(): void
    {
        ob_start();
        the_styles();
        $output = ob_get_clean();

        $this->assertStringContainsString(' id="', $output);
    }

    // -------------------------------------------------------------------------
    // minify_css
    // -------------------------------------------------------------------------

    public function testMinifyCssRemovesComments(): void
    {
        $css = "/* a comment */\nbody { color: red; }";
        $this->assertStringNotContainsString('comment', minify_css($css));
    }

    public function testMinifyCssCollapsesWhitespaceAndStructuralSpacing(): void
    {
        $css = "body {\n    color:   red;\n    margin: 0;\n}";
        $this->assertSame('body{color:red;margin:0}', minify_css($css));
    }

    public function testMinifyCssDropsFinalSemicolonInBlock(): void
    {
        $this->assertSame('a{color:red}', minify_css('a { color: red; }'));
    }

    /**
     * Whitespace inside a quoted string is content, not formatting. Collapsing
     * it around `{}:;,>` across the whole stylesheet reached into string
     * literals: `content: "Note: hello"` lost its space, and an attribute
     * selector like `[data-label="a > b"]` became `[data-label="a>b"]`, which
     * no longer matches the element — the rule silently stopped applying.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function literalPreservingProvider(): array
    {
        return [
            'colon in content'      => ['.a::before { content: "Note: hello"; }', '.a::before{content:"Note: hello"}'],
            'comma in content'      => ['.a::before { content: "one, two"; }',    '.a::before{content:"one, two"}'],
            'semicolon in content'  => ['.a::before { content: "a; b"; }',        '.a::before{content:"a; b"}'],
            'child combinator'      => ['[data-label="a > b"] { color: red; }',   '[data-label="a > b"]{color:red}'],
            'comma in selector'     => ['[data-label="a, b"] { color: red; }',    '[data-label="a, b"]{color:red}'],
            'single-quoted string'  => [".a::before { content: 'x: y'; }",        ".a::before{content:'x: y'}"],
        ];
    }

    /**
     * @dataProvider literalPreservingProvider
     */
    public function testMinifyCssLeavesStringLiteralsAlone(string $css, string $expected): void
    {
        $this->assertSame($expected, minify_css($css));
    }

    public function testMinifyCssStillCollapsesSyntaxAroundLiterals(): void
    {
        // The syntax between literals must still be minified — protecting the
        // literals must not turn the whole declaration into a no-op.
        $this->assertSame(
            'body{font-family:"Segoe UI","Noto Sans",sans-serif}',
            minify_css('body { font-family: "Segoe UI" , "Noto Sans" , sans-serif; }')
        );
    }

    public function testMinifyCssProtectsAnUnquotedUrlToken(): void
    {
        // An unquoted data: URI can contain spaces and `>`; collapsing them
        // corrupts the payload.
        $css = '.a { background: url(data:image/svg+xml;utf8,<svg a=\'1\' > </svg>); }';

        $this->assertStringContainsString("<svg a='1' > </svg>", minify_css($css));
    }

    public function testMinifyCssPreservesCommentLikeTextInsideAStringLiteral(): void
    {
        // Comment-stripping ran over the raw input before literals were split
        // out, so a `/* ... */`-shaped substring inside a quoted string was
        // deleted as if it were a real comment, silently corrupting content.
        $out = minify_css('.a::before { content: "/* not a comment */"; }');

        $this->assertStringContainsString('/* not a comment */', $out);
    }

    public function testMinifyCssPreservesCommentLikeTextInsideAUrlToken(): void
    {
        // Same bug, via an unquoted url() token: a path segment that looks
        // like a comment must not be deleted from the URL.
        $out = minify_css('.a { background: url(http://example.com/foo/*note*/bar.png); }');

        $this->assertStringContainsString('http://example.com/foo/*note*/bar.png', $out);
    }

    public function testMinifyCssKeepsAnEscapedQuoteInsideALiteral(): void
    {
        // A `\"` does not end the string, so the split must not treat it as a
        // delimiter — otherwise the rest of the stylesheet is misclassified.
        $out = minify_css('.a::before { content: "a\\" b: c"; }');

        $this->assertStringContainsString('b: c', $out);
    }

    public function testMinifyCssReturnsUsableCssWhenGivenAnUnterminatedString(): void
    {
        // Malformed input must not silently disable minification altogether.
        $out = minify_css('.a { content: "unterminated ; }');

        $this->assertStringContainsString('.a{', $out);
    }

    // -------------------------------------------------------------------------
    // rewrite_css_urls
    // -------------------------------------------------------------------------

    public function testRewriteCssUrlsMakesRelativeUrlsAbsolute(): void
    {
        $css = "@font-face { src: url('fonts/a.woff2') format('woff2'); }";
        $out = rewrite_css_urls($css, 'http://localhost/themes/x/styles/');
        $this->assertStringContainsString("url('http://localhost/themes/x/styles/fonts/a.woff2')", $out);
    }

    public function testRewriteCssUrlsLeavesAbsoluteUrlsUntouched(): void
    {
        $css = "a { background: url(https://cdn.example/bg.png); }";
        $out = rewrite_css_urls($css, 'http://localhost/themes/x/styles/');
        $this->assertStringContainsString('url(https://cdn.example/bg.png)', $out);
        $this->assertStringNotContainsString('localhost', $out);
    }

    public function testRewriteCssUrlsLeavesRootRelativeAndDataUrlsUntouched(): void
    {
        $css = "a{background:url(/img/x.png)} b{background:url(data:image/png;base64,AAAA)}";
        $out = rewrite_css_urls($css, 'http://localhost/themes/x/styles/');
        $this->assertStringContainsString('url(/img/x.png)', $out);
        $this->assertStringContainsString('url(data:image/png;base64,AAAA)', $out);
    }

    // -------------------------------------------------------------------------
    // styles_markup — inline small CSS, fall back to <link> otherwise
    // -------------------------------------------------------------------------

    public function testStylesMarkupInlinesSmallCssAsStyleTag(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lamb_css_');
        file_put_contents($tmp, "body { color: red; }");
        try {
            $out = styles_markup($tmp, 'http://localhost/themes/x/styles/styles.css', 'http://localhost/themes/x/styles/');
            $this->assertStringContainsString('<style', $out);
            $this->assertStringContainsString('body{color:red}', $out);
            $this->assertStringNotContainsString('<link', $out);
        } finally {
            unlink($tmp);
        }
    }

    public function testStylesMarkupRewritesRelativeFontUrlsWhenInlining(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lamb_css_');
        file_put_contents($tmp, "@font-face{src:url('fonts/a.woff2') format('woff2')}");
        try {
            $out = styles_markup($tmp, 'http://localhost/themes/x/styles/styles.css', 'http://localhost/themes/x/styles/');
            $this->assertStringContainsString("url('http://localhost/themes/x/styles/fonts/a.woff2')", $out);
        } finally {
            unlink($tmp);
        }
    }

    public function testStylesMarkupFallsBackToLinkWhenOverSizeLimit(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lamb_css_');
        file_put_contents($tmp, str_repeat('a{color:red}', 100));
        try {
            // Tiny limit forces the external-stylesheet fallback.
            $out = styles_markup($tmp, 'http://localhost/themes/x/styles/styles.css', 'http://localhost/themes/x/styles/', 50);
            $this->assertStringContainsString('<link rel="stylesheet"', $out);
            $this->assertMatchesRegularExpression('/styles\.css\?ver=[a-f0-9]{32}/', $out);
        } finally {
            unlink($tmp);
        }
    }

    public function testStylesMarkupFallsBackToLinkWhenFileMissing(): void
    {
        $out = styles_markup('/no/such/file.css', 'http://localhost/themes/x/styles/styles.css', 'http://localhost/themes/x/styles/');
        $this->assertStringContainsString('<link rel="stylesheet"', $out);
    }

    // -------------------------------------------------------------------------
    // attach_image_control
    // -------------------------------------------------------------------------

    public function testAttachImageControlRendersFileInputWithAcceptAndMultiple(): void
    {
        $out = attach_image_control('attach-entry');

        $this->assertStringContainsString('type="file"', $out);
        $this->assertStringContainsString('multiple', $out);
        $this->assertStringContainsString('accept=', $out);
    }

    public function testAttachImageControlLabelForMatchesInputId(): void
    {
        $out = attach_image_control('attach-entry');

        $this->assertMatchesRegularExpression('/<label for="attach-entry"[^>]*>/', $out);
        $this->assertMatchesRegularExpression('/<input[^>]*id="attach-entry"/', $out);
    }

    public function testAttachImageControlInputHasNoNameAttribute(): void
    {
        // Nothing must attach this input's value to the surrounding form's own
        // submission — uploads go through /upload via JS, not a form post.
        $out = attach_image_control('attach-entry');

        preg_match('/<input[^>]*type="file"[^>]*>/', $out, $m);
        $this->assertNotEmpty($m, 'file input not found in output');
        $this->assertStringNotContainsString('name=', $m[0]);
    }

    public function testAttachImageControlEscapesId(): void
    {
        $out = attach_image_control('attach"entry');

        $this->assertStringNotContainsString('attach"entry', $out);
    }

    // -------------------------------------------------------------------------
    // the_scripts
    // -------------------------------------------------------------------------

    /**
     * Builds a scripts tree under a fresh temp directory, runs script_groups()
     * on it, and removes the tree even when script_groups() throws.
     *
     * @param list<string> $files Relative paths of files to create.
     * @param list<string> $dirs  Relative paths of extra empty directories.
     * @return array<string, list<string>>
     */
    private function scriptGroupsFor(string $root_name, array $files, array $dirs = []): array
    {
        $dir = sys_get_temp_dir() . '/' . $root_name . '-' . uniqid();
        mkdir($dir, 0777, true);
        foreach ($dirs as $sub) {
            mkdir("$dir/$sub", 0777, true);
        }
        foreach ($files as $file) {
            if (!is_dir(dirname("$dir/$file"))) {
                mkdir(dirname("$dir/$file"), 0777, true);
            }
            touch("$dir/$file");
        }

        try {
            return script_groups($dir);
        } finally {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        }
    }

    public function testScriptGroupsKeysTopLevelFilesAsEmptyAndFoldersByName(): void
    {
        $groups = $this->scriptGroupsFor(
            'lamb-scripts',
            ['b.js', 'a.js', 'notes.txt', 'logged_in/z.js', 'logged_in/a.js'],
            ['empty']
        );

        $this->assertSame(['' => ['a.js', 'b.js'], 'logged_in' => ['a.js', 'z.js']], $groups);
    }

    public function testScriptGroupsFindsScriptsWhenThePathHasGlobCharacters(): void
    {
        $groups = $this->scriptGroupsFor('lamb-scripts[1]', ['a.js', 'logged_in/z.js']);

        $this->assertSame(['' => ['a.js'], 'logged_in' => ['z.js']], $groups);
    }

    public function testScriptGroupsReturnsEmptyArrayForMissingDirectory(): void
    {
        $this->assertSame([], script_groups('/nonexistent/lamb-scripts'));
    }

    public function testTheScriptsLoadsShorthandBeforeTheScriptsThatUseIt(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        preg_match_all('/src="[^"]*\/([^\/"?]+\.js)/', $output, $m);
        $this->assertSame('shorthand.js', $m[1][0] ?? null, 'Every other script calls onLoaded() from shorthand.js');
    }

    public function testTheScriptsOutputsShorthandJs(): void
    {
        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringContainsString('shorthand.js', $output);
    }

    public function testTheScriptsOutputsImageModalJsForAllVisitors(): void
    {
        unset($_SESSION[SESSION_LOGIN]);

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringContainsString('image-modal.js', $output);
    }

    public function testTheScriptsImageModalJsUrlPointsToExistingFile(): void
    {
        ob_start();
        the_scripts();
        $output = ob_get_clean();

        preg_match('/src="([^"]*image-modal\.js[^"]*)"/', $output, $m);
        $this->assertNotEmpty($m, 'image-modal.js src attribute not found in output');

        $url_path = parse_url($m[1], PHP_URL_PATH);
        $project_src = dirname(__DIR__, 2) . '/src/';
        $file = $project_src . ltrim($url_path, '/');
        $this->assertFileExists($file, "Script file not found at $file — URL '$url_path' does not resolve to a real file");
    }

    public function testTheScriptsOutputsScriptDeferTag(): void
    {
        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringContainsString('<script', $output);
        $this->assertStringContainsString('defer', $output);
    }

    public function testTheScriptsDoesNotIncludeAdminScriptsWhenNotLoggedIn(): void
    {
        unset($_SESSION[SESSION_LOGIN]);

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringNotContainsString('growing-input.js', $output);
        $this->assertStringNotContainsString('link-edit-buttons.js', $output);
        $this->assertStringNotContainsString('upload-image.js', $output);
    }

    public function testTheScriptsIncludesAllAdminScriptsWhenLoggedIn(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringContainsString('growing-input.js', $output);
        $this->assertStringNotContainsString('confirm-delete.js', $output);
        $this->assertStringContainsString('link-edit-buttons.js', $output);
        $this->assertStringContainsString('upload-image.js', $output);
        $this->assertStringContainsString('paste-link.js', $output);
    }

    public function testTheScriptsDoesNotIncludePasteLinkJsWhenNotLoggedIn(): void
    {
        unset($_SESSION[SESSION_LOGIN]);

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringNotContainsString('paste-link.js', $output);
    }

    public function testTheScriptsPasteLinkJsUrlPointsToExistingFile(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        preg_match('/src="([^"]*paste-link\.js[^"]*)"/', $output, $m);
        $this->assertNotEmpty($m, 'paste-link.js src attribute not found in output');

        $url_path = parse_url($m[1], PHP_URL_PATH);
        $project_src = dirname(__DIR__, 2) . '/src/';
        $file = $project_src . ltrim($url_path, '/');
        $this->assertFileExists($file, "Script file not found at $file — URL '$url_path' does not resolve to a real file");
    }

    public function testTheScriptsIncludesSearchHighlightJsWhenTemplateIsSearch(): void
    {
        global $template;
        $template = 'search';

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringContainsString('search-highlight.js', $output);
    }

    public function testTheScriptsDoesNotIncludeSearchHighlightJsOnHomePage(): void
    {
        global $template;
        $template = 'home';

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        $this->assertStringNotContainsString('search-highlight.js', $output);
    }

    public function testTheScriptsSearchHighlightJsUrlPointsToExistingFile(): void
    {
        // The asset_loader uses the array key as both a condition and a subdirectory path.
        // search-highlight.js must live at src/scripts/search/search-highlight.js so that
        // the emitted URL scripts/search/search-highlight.js resolves to a real file.
        global $template;
        $template = 'search';

        ob_start();
        the_scripts();
        $output = ob_get_clean();

        preg_match('/src="([^"]*search-highlight\.js[^"]*)"/', $output, $m);
        $this->assertNotEmpty($m, 'search-highlight.js src attribute not found in output');

        // Strip ROOT_URL prefix and query string to get the relative URL path,
        // then map it to the real filesystem under src/ using the project root.
        $url_path = parse_url($m[1], PHP_URL_PATH);
        $project_src = dirname(__DIR__, 2) . '/src/';
        $file = $project_src . ltrim($url_path, '/');
        $this->assertFileExists($file, "Script file not found at $file — URL '$url_path' does not resolve to a real file");
    }

    // -------------------------------------------------------------------------
    // asset_version (cache-buster)
    // -------------------------------------------------------------------------

    public function testAssetVersionHashesFileContentsNotUrl(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lamb_asset_');
        file_put_contents($tmp, 'body { color: red; }');
        try {
            $href = 'http://localhost/themes/base/styles/styles.css';
            $this->assertSame(md5_file($tmp), asset_version($tmp, $href));
            $this->assertSame(md5('body { color: red; }'), asset_version($tmp, $href));
        } finally {
            unlink($tmp);
        }
    }

    public function testAssetVersionChangesWhenContentChanges(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lamb_asset_');
        try {
            $href = 'http://localhost/scripts/shorthand.js';
            file_put_contents($tmp, 'v1');
            $v1 = asset_version($tmp, $href);
            file_put_contents($tmp, 'v2');
            $v2 = asset_version($tmp, $href);
            $this->assertNotSame($v1, $v2, 'cache-buster must change when file content changes');
        } finally {
            unlink($tmp);
        }
    }

    public function testAssetVersionFallsBackToUrlHashWhenFileMissing(): void
    {
        $href = 'http://localhost/themes/base/styles/missing.css';
        $this->assertSame(md5($href), asset_version('/no/such/file.css', $href));
    }

    // -------------------------------------------------------------------------
    // redirect_to
    // -------------------------------------------------------------------------

    public function testRedirectToReturnsString(): void
    {
        $result = redirect_to();
        $this->assertIsString($result);
    }

    public function testRedirectToReturnsEmptyStringWhenQueryParamAbsent(): void
    {
        // filter_input(INPUT_GET, ...) returns null in CLI context; cast gives ''
        $result = redirect_to();
        $this->assertSame('', $result);
    }
}
