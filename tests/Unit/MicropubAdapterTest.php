<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\OODBBean;
use RedBeanPHP\R;
use Lamb\Micropub\LambMicropubAdapter;
use Tests\Support\StubMicropubAdapter;

use function Lamb\Micropub\has_micropub_scope;
use function Lamb\Post\on;
use function Lamb\Post\reset_subscribers;

/**
 * @group module-micropub
 */
class MicropubAdapterTest extends TestCase
{
    private string|false $previous_debug_env = false;

    protected function setUp(): void
    {
        $this->previous_debug_env = getenv('LAMB_MICROPUB_DEBUG');
        putenv('LAMB_MICROPUB_DEBUG');
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        // Posts a sibling test left behind would match the LIKE lookups below, and
        // a post table it left with a narrow column (deleted_at INTEGER) makes the
        // first soft delete rebuild the table, which nulls webmentionoutbox.post_id.
        R::nuke();

        global $config;
        $config = $config ?? [];
        // Config\load() always provides site_title in production; respond_home()
        // reads it unguarded, so seed it here rather than relying on a sibling
        // test having populated the global $config first.
        $config['site_title'] = $config['site_title'] ?? 'Test Blog';
        // Token verification compares the token's `me` against the configured
        // canonical URL, never the request host, so a Micropub install must set
        // site_url. Seed it to match ROOT_URL for the happy-path tests.
        $config['site_url'] = 'http://localhost';

        if (!defined('ROOT_DIR')) {
            define('ROOT_DIR', sys_get_temp_dir() . '/lamb_test');
        }

        // Route any diagnostic logging to an isolated temp file (see mp_log_path()).
        $path = tempnam(sys_get_temp_dir(), 'lamb_mplog_');
        if ($path !== false) {
            // tempnam creates the file; start each test from a clean slate.
            @unlink($path);
            $GLOBALS['lamb_mp_log_path'] = $path;
        }
    }

    protected function tearDown(): void
    {
        \Lamb\Post\reset_subscribers();
        global $config;
        unset($config['micropub_debug'], $config['site_url']);
        putenv($this->previous_debug_env === false ? 'LAMB_MICROPUB_DEBUG' : 'LAMB_MICROPUB_DEBUG=' . $this->previous_debug_env);
        if (isset($GLOBALS['lamb_mp_log_path'])) {
            @unlink($GLOBALS['lamb_mp_log_path']);
            unset($GLOBALS['lamb_mp_log_path']);
        }
    }

    // --- handleRequest ---

    public function testConfigQueryRequiresAccessToken(): void
    {
        // W3C Micropub §3.7 requires a token on the query endpoint; q=config must
        // not be a special-cased exception, or it discloses the media-endpoint URL
        // and every configured syndicate-to target to anyone (#534).
        $adapter = new StubMicropubAdapter();

        $request = new \Nyholm\Psr7\ServerRequest(
            'GET',
            ROOT_URL . '/micropub?q=config'
        );
        $request = $request->withQueryParams(['q' => 'config']);

        $response = $adapter->handleRequest($request);
        $this->assertSame(401, $response->getStatusCode());
    }

    public function testConfigQueryRespondsWithAnyValidToken(): void
    {
        // Same rule as q=source/q=syndicate-to: any verified token may read
        // q=config, regardless of its scope.
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL . '/',
            'scope' => 'create',
        ];

        $request = new \Nyholm\Psr7\ServerRequest(
            'GET',
            ROOT_URL . '/micropub?q=config',
            ['Authorization' => 'Bearer valid-jwt']
        );
        $request = $request->withQueryParams(['q' => 'config']);

        $response = $adapter->handleRequest($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('media-endpoint', $body);
        $this->assertArrayHasKey('syndicate-to', $body);
    }

    // --- diagnostic logging (LAMB_MICROPUB_DEBUG) ---

    public function testMpLogWritesWhenDebugEnabled(): void
    {
        putenv('LAMB_MICROPUB_DEBUG=1');

        \Lamb\Micropub\mp_log('unit_test_event', ['foo' => 'bar']);

        $path = $GLOBALS['lamb_mp_log_path'];
        $this->assertFileExists($path);
        $contents = (string) file_get_contents($path);
        $this->assertStringContainsString('unit_test_event', $contents);
        $this->assertStringContainsString('bar', $contents);
    }

    /**
     * @dataProvider debugEnvProvider
     */
    public function testMicropubDebugEnvVarTurnsLoggingOnOrOff(string $env, bool $expected): void
    {
        putenv("LAMB_MICROPUB_DEBUG=$env");

        $this->assertSame($expected, \Lamb\Micropub\mp_debug_enabled());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public function debugEnvProvider(): array
    {
        return [
            'on' => ['1', true],
            'yes' => ['yes', true],
            'false' => ['false', false],
            'empty' => ['', false],
        ];
    }

    public function testMicropubDebugIgnoresTheRemovedConfigKey(): void
    {
        global $config;
        $config['micropub_debug'] = true;

        $this->assertFalse(\Lamb\Micropub\mp_debug_enabled());
    }

    public function testMpLogWritesNothingWhenDebugDisabled(): void
    {
        \Lamb\Micropub\mp_log('should_not_appear', []);

        $path = $GLOBALS['lamb_mp_log_path'];
        $this->assertFalse(
            is_file($path) && str_contains((string) file_get_contents($path), 'should_not_appear'),
            'mp_log must write nothing when LAMB_MICROPUB_DEBUG is unset'
        );
    }

    public function testMpLogKeepsTheEntryWhenAValueIsNotValidUtf8(): void
    {
        putenv('LAMB_MICROPUB_DEBUG=1');

        // Without JSON_INVALID_UTF8_SUBSTITUTE, json_encode() returns false for
        // the whole document over one malformed byte and `?: ''` wrote a blank
        // line — so the entry explaining a failure was the one that vanished.
        \Lamb\Micropub\mp_log('response', ['status' => 400, 'body' => "oops \xC3\x28 truncated"]);

        $contents = (string) @file_get_contents($GLOBALS['lamb_mp_log_path']);
        $lines = array_values(array_filter(explode(PHP_EOL, $contents), fn ($l) => $l !== ''));

        $this->assertCount(1, $lines, 'the entry must still be written');
        $decoded = json_decode($lines[0], true);
        $this->assertIsArray($decoded, 'the line must be valid JSON');
        $this->assertSame(400, $decoded['status']);
        $this->assertStringContainsString('truncated', $decoded['body']);
    }

    public function testMpLogStillWritesTheEntriesAroundABadOne(): void
    {
        putenv('LAMB_MICROPUB_DEBUG=1');

        \Lamb\Micropub\mp_log('first', ['body' => "bad \xC3\x28"]);
        \Lamb\Micropub\mp_log('second', ['body' => 'clean']);

        $contents = (string) @file_get_contents($GLOBALS['lamb_mp_log_path']);
        $lines = array_values(array_filter(explode(PHP_EOL, $contents), fn ($l) => $l !== ''));

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('first', $lines[0]);
        $this->assertStringContainsString('second', $lines[1]);
    }

    public function testMpLogSubstitutesRatherThanDroppingTheBadByte(): void
    {
        putenv('LAMB_MICROPUB_DEBUG=1');

        \Lamb\Micropub\mp_log('response', ['body' => "a\xC3\x28b"]);

        $contents = (string) @file_get_contents($GLOBALS['lamb_mp_log_path']);
        $decoded = json_decode(trim($contents), true);

        // U+FFFD in place of the malformed byte, with the surrounding text intact.
        $this->assertSame("a\u{FFFD}(b", $decoded['body']);
    }

    public function testVerifyTokenLogsMeMismatchReasonWithoutLeakingToken(): void
    {
        putenv('LAMB_MICROPUB_DEBUG=1');

        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => 'https://other.example.com/',
            'scope' => 'create',
        ];
        $adapter->verifyAccessTokenCallback('secret-token-value');

        $contents = (string) file_get_contents($GLOBALS['lamb_mp_log_path']);
        $this->assertStringContainsString('me_mismatch', $contents);
        $this->assertStringContainsString('https://other.example.com/', $contents);
        $this->assertStringContainsString(ROOT_URL, $contents);
        $this->assertStringNotContainsString('secret-token-value', $contents);
    }

    public function testVerifyTokenLogsOkReasonWithScope(): void
    {
        putenv('LAMB_MICROPUB_DEBUG=1');

        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL . '/',
            'scope' => 'create update',
        ];
        $adapter->verifyAccessTokenCallback('valid-jwt');

        $contents = (string) file_get_contents($GLOBALS['lamb_mp_log_path']);
        $this->assertStringContainsString('"reason":"ok"', $contents);
        $this->assertStringContainsString('create', $contents);
    }

    // --- verifyAccessTokenCallback ---

    public function testVerifyTokenReturnsFalseWhenIntrospectionFails(): void
    {
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = null;
        $result = $adapter->verifyAccessTokenCallback('any-token');
        $this->assertFalse($result);
    }

    public function testVerifyTokenReturnsFalseWhenMeDoesNotMatchSite(): void
    {
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => 'https://other.example.com/',
            'scope' => 'create',
        ];
        $result = $adapter->verifyAccessTokenCallback('some-token');
        $this->assertFalse($result);
    }

    public function testVerifyTokenReturnsUserDataForValidToken(): void
    {
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL . '/',
            'scope' => 'create update',
        ];
        $result = $adapter->verifyAccessTokenCallback('valid-jwt');
        $this->assertIsArray($result);
        $this->assertArrayHasKey('me', $result);
        $this->assertArrayHasKey('scope', $result);
    }

    public function testVerifyTokenScopeIsParsedFromSpaceSeparatedString(): void
    {
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL . '/',
            'scope' => 'create update delete',
        ];
        $result = $adapter->verifyAccessTokenCallback('valid-jwt');
        $this->assertIsArray($result['scope']);
        $this->assertContains('create', $result['scope']);
        $this->assertContains('update', $result['scope']);
    }

    public function testVerifyTokenRejectsAMeThatIsNotAString(): void
    {
        // A token endpoint is remote input: `me` can be a JSON array or number,
        // and rtrim() on one is a TypeError (a 500), not a refused token.
        $adapter = new StubMicropubAdapter();

        foreach ([[ROOT_URL], ['url' => ROOT_URL], 5, true] as $me) {
            $adapter->stubResponse = ['me' => $me, 'scope' => 'create'];
            $this->assertFalse($adapter->verifyAccessTokenCallback('valid-jwt'), var_export($me, true));
        }
    }

    public function testVerifyTokenScopeIsExactlyWhatTheTokenCarries(): void
    {
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = ['me' => ROOT_URL . '/', 'scope' => 'create'];
        $this->assertSame(['create'], $adapter->verifyAccessTokenCallback('valid-jwt')['scope']);

        $adapter->stubResponse = ['me' => ROOT_URL . '/'];
        $this->assertSame([], $adapter->verifyAccessTokenCallback('valid-jwt')['scope']);
    }

    public function testVerifyTokenRejectsIdentityMatchingOnlyTheRequestHost(): void
    {
        // The request host is attacker-chosen (a spoofed Host header reaches PHP
        // through any catch-all vhost), so a token whose `me` matches it must still
        // be refused when it does not match the configured canonical URL.
        global $config;
        $config['site_url'] = 'https://real-site.example';

        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL . '/',
            'scope' => 'create',
        ];

        $this->assertFalse($adapter->verifyAccessTokenCallback('token-for-request-host'));
    }

    public function testVerifyTokenFailsClosedWhenNoSiteUrlIsConfigured(): void
    {
        global $config;
        unset($config['site_url']);

        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL . '/',
            'scope' => 'create',
        ];

        $this->assertFalse($adapter->verifyAccessTokenCallback('any-token'));
    }

    public function testVerifyTokenHandlesMissingTrailingSlash(): void
    {
        $adapter = new StubMicropubAdapter();
        $adapter->stubResponse = [
            'me'    => ROOT_URL,  // no trailing slash
            'scope' => 'create',
        ];
        $result = $adapter->verifyAccessTokenCallback('valid-jwt');
        $this->assertIsArray($result);
    }

    // --- createCallback ---

    public function testCreateCallbackReturnsUrlForPlainContent(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['Hello from micropub'],
            ],
        ];
        $result = $adapter->createCallback($data);
        $this->assertIsString($result);
        $this->assertStringStartsWith('http', $result);
    }

    public function testCreateCallbackCreatesPostInDatabase(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['A new micropub post'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body = ? ', ['A new micropub post']);
        $this->assertNotNull($post);
        $this->assertSame('A new micropub post', $post->body);
    }

    public function testCreateCallbackRefusesInvalidFrontMatterWith400(): void
    {
        $before = R::count('post');
        $adapter = new LambMicropubAdapter();
        $result = $adapter->createCallback([
            'type' => ['h-entry'],
            'properties' => ['content' => ["---\ndraft: true\ntitle: a: b\n---\nHello"]],
        ]);

        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(400, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('invalid_request', $body['error']);
        $this->assertStringStartsWith('Front matter is not valid YAML: ', $body['error_description']);
        $this->assertSame($before, R::count('post'));
    }

    public function testCreateCallbackRefusingInvalidFrontMatterStoresNoUploadedPhoto(): void
    {
        $uploadDir = \Lamb\Response\get_upload_dir();
        $filesBefore = glob($uploadDir . '/*');

        $bytes = self::gifBytes();
        $tmpFile = tempnam(sys_get_temp_dir(), 'micropub_test_');
        file_put_contents($tmpFile, $bytes);
        $upload = new \Nyholm\Psr7\UploadedFile($tmpFile, strlen($bytes), UPLOAD_ERR_OK, 'refused.gif', 'image/gif');

        $result = (new LambMicropubAdapter())->createCallback([
            'type' => ['h-entry'],
            'properties' => ['content' => ["---\ndraft: true\ntitle: a: b\n---\nHello"]],
        ], ['photo' => $upload]);

        $this->assertSame(400, $result->getStatusCode());
        $this->assertSame($filesBefore, glob($uploadDir . '/*'));
    }

    public function testCreateCallbackWithNameSetsTitleFrontMatter(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'name' => ['My Post Title'],
                'content' => ['Post body here.'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' title = ? ', ['My Post Title']);
        $this->assertNotNull($post);
        $this->assertSame('My Post Title', $post->title);
    }

    public function testCreateCallbackWithNameCreatesSlug(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'name' => ['Sluggable Title'],
                'content' => ['Some content.'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' title = ? ', ['Sluggable Title']);
        $this->assertNotNull($post);
        $this->assertNotEmpty($post->slug);
        $this->assertSame('sluggable-title', $post->slug);
    }

    public function testCreateCallbackPlainContentHasNoSlug(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['Just a status update'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body = ? ', ['Just a status update']);
        $this->assertNotNull($post);
        $this->assertEmpty($post->slug);
    }

    public function testCreateCallbackWithArrayContent(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' => '<p>Rich content</p>', 'value' => 'Rich content']],
            ],
        ];
        $result = $adapter->createCallback($data);
        $this->assertIsString($result);
        $post = R::findOne('post', ' body = ? ', ['Rich content']);
        $this->assertNotNull($post);
    }

    public function testCreateCallbackCategoriesAppendedAsHashtags(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'  => ['A post with categories'],
                'category' => ['test1', 'test2'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%#test1%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('#test1', $post->body);
        $this->assertStringContainsString('#test2', $post->body);
    }

    public function testCreateCallbackSanitizesMultiWordCategory(): void
    {
        // A category with a space ("day trip") appended verbatim as `#day trip`
        // split into the hashtag `#day` plus stray, unlinked body text — and
        // get_tags() could only ever recover "day", silently dropping "trip"
        // from every source query. sanitize_tag_name() must run here too, not
        // just in add_body_tags()'s update path.
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'  => ['A post about a day trip'],
                'category' => ['day trip'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%#day-trip%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('#day trip', $post->body);
    }

    public function testCreateCallbackHtmlContentIsRenderedNotEscaped(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' => '<p>This has <b>bold</b> text.</p>']],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%bold%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('<b>bold</b>', $post->transformed);
        $this->assertStringNotContainsString('&lt;b&gt;', $post->transformed);
    }

    public function testCreateCallbackHtmlScriptTagIsStripped(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' => '<p>Sanitise script</p><script>alert(1)</script>']],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%Sanitise script%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('<script>', $post->transformed);
        $this->assertStringContainsString('<p>Sanitise script</p>', $post->transformed);
    }

    public function testCreateCallbackHtmlStyleTagIsStripped(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' => '<p>Sanitise style</p><style>body{display:none}</style>']],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%Sanitise style%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('<style>', $post->transformed);
    }

    public function testCreateCallbackHtmlIframeIsStripped(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' => '<p>Sanitise iframe</p><iframe src="https://evil.example.com"></iframe>']],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%Sanitise iframe%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('<iframe', $post->transformed);
    }

    public function testCreateCallbackHtmlEventHandlerAttributesAreStripped(): void
    {
        // strip_tags() drops disallowed *tags* and keeps every attribute of the
        // ones it allows, so an `on*` handler on an allowed element survived
        // into `transformed` — which every theme echoes raw and both feeds
        // syndicate verbatim. Reachable by a token holding only `create` scope.
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' =>
                    '<p>Handlers</p><img src="/assets/2026/01/a.webp" onerror="alert(1)">'
                    . '<p onmouseover="alert(2)">hover</p><b OnClick="alert(3)">mixed case</b>',
                ]],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Handlers%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('onerror', $post->transformed);
        $this->assertStringNotContainsString('onmouseover', $post->transformed);
        $this->assertStringNotContainsString('OnClick', $post->transformed);
        $this->assertStringNotContainsString('onclick', $post->transformed);
        // The elements and their allowed attributes survive.
        $this->assertStringContainsString('src="/assets/2026/01/a.webp"', $post->transformed);
        $this->assertStringContainsString('<b>mixed case</b>', $post->transformed);
    }

    public function testCreateCallbackHtmlStyleAttributeIsStripped(): void
    {
        // `style` alone is enough to cover the viewport with an element that
        // links somewhere else, so the attribute allowlist drops it too.
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' => '<p style="position:fixed;inset:0">Overlay</p>']],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Overlay%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('style=', $post->transformed);
        $this->assertStringContainsString('<p>Overlay</p>', $post->transformed);
    }

    public function testCreateCallbackHtmlLinkSchemeIsFilteredLikeMarkdown(): void
    {
        // The HTML path never goes through Parsedown, so nothing applied the
        // scheme allowlist safe mode gives the Markdown path. It now defers to
        // Parsedown's own filter, so both paths neutralise the same way.
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['html' =>
                    '<p>Schemes</p><a href="javascript:alert(1)">bad</a>'
                    . '<a href="https://example.test/ok">good</a>'
                    . '<a href="mailto:a@b.test">mail</a>',
                ]],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Schemes%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('href="javascript:', $post->transformed);
        $this->assertStringContainsString('javascript%3Aalert', $post->transformed);
        // Everything Parsedown's safe mode allows in a Markdown link is kept here too.
        $this->assertStringContainsString('href="https://example.test/ok"', $post->transformed);
        $this->assertStringContainsString('href="mailto:a@b.test"', $post->transformed);
    }

    public function testCreateCallbackPlainTextContentIsStillMarkdownProcessed(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['Plain **text** content'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body = ? ', ['Plain **text** content']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('<strong>text</strong>', $post->transformed);
    }

    public function testCreateCallbackPhotoUrlAppendsMarkdownImage(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['A post with a photo'],
                'photo'   => ['https://example.com/sunset.jpg'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%sunset.jpg%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('![](https://example.com/sunset.jpg)', $post->body);
    }

    public function testCreateCallbackPhotoObjectWithAltUsesAltText(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['A post with an alt photo'],
                'photo'   => [['value' => 'https://example.com/sunset.jpg', 'alt' => 'Photo of a sunset']],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%alt photo%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('![Photo of a sunset](https://example.com/sunset.jpg)', $post->body);
    }

    public function testCreateCallbackMultiplePhotosAppendMultipleImages(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['Two photos'],
                'photo'   => ['https://example.com/a.jpg', 'https://example.com/b.jpg'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%a.jpg%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('![](https://example.com/a.jpg)', $post->body);
        $this->assertStringContainsString('![](https://example.com/b.jpg)', $post->body);
    }

    public function testCreateCallbackNoCategoriesLeavesBodyUnchanged(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['No categories here'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body = ? ', ['No categories here']);
        $this->assertNotNull($post);
    }

    // --- sourceQueryCallback ---

    public function testSourceQueryReturnsFalseForUnknownUrl(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/999999');
        $this->assertFalse($result);
    }

    public function testSourceQueryReturnsContentForStatusPost(): void
    {
        $bean = $this->storedPost('Source query content', '');

        $result = $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('properties', $result);
        $this->assertStringContainsString('Source query content', $result['properties']['content'][0]);
    }

    public function testSourceQueryReturnsContentForSluggedPost(): void
    {
        $bean = $this->storedPost('Slugged source content', 'source-test-slug');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/source-test-slug');
        $this->assertIsArray($result);
        $this->assertStringContainsString('Slugged source content', $result['properties']['content'][0]);
    }

    public function testSourceQueryPreservesBodyContainingHorizontalRules(): void
    {
        // A body whose content carries its own `---` (e.g. horizontal rules)
        // must be returned whole — not truncated to the slice after the last
        // `---` (issue: explode-based front-matter split dropped content).
        $bean = $this->storedPost("First section\n\n---\n\nSecond section\n\n---\n\nThird section", '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertStringContainsString('First section', $result['properties']['content'][0]);
        $this->assertStringContainsString('Second section', $result['properties']['content'][0]);
        $this->assertStringContainsString('Third section', $result['properties']['content'][0]);
    }

    public function testSourceQueryContentExcludesAppendedCategoryHashtags(): void
    {
        $bean = $this->storedPost('Source content #micropub #test', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertSame('Source content', $result['properties']['content'][0]);
        $this->assertContains('micropub', $result['properties']['category']);
        $this->assertContains('test', $result['properties']['category']);
    }

    public function testSourceQueryReturnsCategoriesFromHashtags(): void
    {
        $bean = $this->storedPost('Tagged post #micropub #test', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertIsArray($result);
        $this->assertContains('micropub', $result['properties']['category']);
        $this->assertContains('test', $result['properties']['category']);
    }

    public function testSourceQueryFiltersToRequestedProperties(): void
    {
        $bean = $this->storedPost('Filtered content #tag1', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id, ['content']);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('content', $result['properties']);
        $this->assertArrayNotHasKey('category', $result['properties']);
    }

    // --- sourceQueryCallback visibility (regression: content disclosure) ---
    // A source query has no scope of its own, unlike create/update/delete —
    // without a visibility check, ANY valid token could read the full
    // content of any draft/scheduled/trashed post, not merely learn it
    // exists (sequential /status/<id> ids make this trivial to enumerate).

    /**
     * Dispense, populate and store a post bean, folding the dispense/set/store
     * block copied across dozens of tests into one call (#820).
     *
     * @param string $body Post body.
     * @param string $slug Post slug (defaults to none, i.e. a status post).
     * @param array<string, mixed> $overrides Extra bean fields (e.g. `title`,
     *     `deleted`, `draft`, `created`) that override the defaults below.
     * @return OODBBean The stored bean.
     * @throws \RedBeanPHP\RedException
     */
    private function storedPost(string $body, string $slug = '', array $overrides = []): OODBBean
    {
        $bean = R::dispense('post');
        $bean->body = $body;
        $bean->slug = $slug;
        $bean->created = $overrides['created'] ?? date('Y-m-d H:i:s');
        $bean->updated = $overrides['updated'] ?? date('Y-m-d H:i:s');
        foreach ($overrides as $field => $value) {
            if ($field === 'created' || $field === 'updated') {
                continue;
            }
            $bean->$field = $value;
        }
        R::store($bean);
        return $bean;
    }

    private function makeHiddenPost(array $fields): OODBBean
    {
        return $this->storedPost($fields['body'] ?? 'Hidden content', '', [
            'created' => $fields['created'] ?? date('Y-m-d H:i:s'),
            'draft'   => $fields['draft'] ?? 0,
            'deleted' => $fields['deleted'] ?? 0,
        ]);
    }

    public function testSourceQueryReturnsFalseForDraftWithoutUpdateScope(): void
    {
        $bean = $this->makeHiddenPost(['draft' => 1]);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['create']];

        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertFalse($result, 'a create-only token must not read a draft\'s content via source query');
    }

    public function testSourceQueryReturnsContentForDraftWithUpdateScope(): void
    {
        $bean = $this->makeHiddenPost(['draft' => 1, 'body' => 'Draft-only content']);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['update']];

        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertIsArray($result);
        $this->assertStringContainsString('Draft-only content', $result['properties']['content'][0]);
    }

    public function testSourceQueryReturnsFalseForScheduledWithoutUpdateScope(): void
    {
        $bean = $this->makeHiddenPost(['created' => date('Y-m-d H:i:s', strtotime('+1 day'))]);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['create']];

        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertFalse($result);
    }

    public function testSourceQueryReturnsFalseForTrashedWithoutUpdateScope(): void
    {
        $bean = $this->makeHiddenPost(['deleted' => 1]);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['create']];

        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertFalse($result);
    }

    public function testSourceQueryReturnsContentForTrashedWithUpdateScope(): void
    {
        // update scope may still see a trashed post's source (e.g. to decide
        // whether to restore it via the separately delete-scoped undelete).
        $bean = $this->makeHiddenPost(['deleted' => 1, 'body' => 'Trashed content']);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['update']];

        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertIsArray($result);
        $this->assertStringContainsString('Trashed content', $result['properties']['content'][0]);
    }

    public function testSourceQueryReturnsContentForPublishedPostRegardlessOfScope(): void
    {
        // A published post's content is already public — any valid token
        // may read it, matching pre-fix behaviour for the common case.
        $bean = $this->makeHiddenPost(['body' => 'Published content']);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => []];

        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertIsArray($result);
        $this->assertStringContainsString('Published content', $result['properties']['content'][0]);
    }

    public function testCreateCallbackPublishedSetsCreatedDate(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'   => ['A dated post'],
                'published' => ['2017-05-31T12:03:36-07:00'],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body = ? ', ['A dated post']);
        $this->assertNotNull($post);
        $this->assertStringStartsWith('2017-05-31', $post->created);
    }

    public function testCreateCallbackNestedPropertyStoredInBody(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['Lunch meeting'],
                'checkin' => [[
                    'type'       => ['h-card'],
                    'properties' => ['name' => ['Los Gorditos']],
                ]],
            ],
        ];
        $adapter->createCallback($data);
        $post = R::findOne('post', ' body LIKE ? ', ['%Lunch meeting%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('Los Gorditos', $post->body);
    }

    public function testCreateCallbackWithUploadedPhotoAppendsMarkdownImage(): void
    {
        $adapter = new LambMicropubAdapter();

        // A real GIF: uploads whose bytes don't match their extension are
        // rejected, and GIF is stored as-is rather than re-encoded to WebP, so
        // the stored name keeps the extension this test asserts on.
        $bytes = self::gifBytes();
        $tmpFile = tempnam(sys_get_temp_dir(), 'micropub_test_');
        file_put_contents($tmpFile, $bytes);

        $uploadedFile = new \Nyholm\Psr7\UploadedFile(
            $tmpFile,
            strlen($bytes),
            UPLOAD_ERR_OK,
            'test-photo.gif',
            'image/gif'
        );

        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['A post with an uploaded photo'],
            ],
        ];

        $result = $adapter->createCallback($data, ['photo' => $uploadedFile]);

        $this->assertIsString($result);
        $post = R::findOne('post', ' body LIKE ? ', ['%A post with an uploaded photo%']);
        $this->assertNotNull($post);
        $this->assertMatchesRegularExpression('/!\[.*\]\(.+\.gif\)/', $post->body);
    }

    /**
     * A minimal valid 1x1 GIF, so upload fixtures carry bytes that really are
     * the image type their filename claims.
     */
    private static function gifBytes(): string
    {
        return (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    }

    public function testUploadedPhotosWithSameClientFilenameDoNotCollide(): void
    {
        // Regression: the on-disk filename was sha1(client filename) with no
        // salt, so two uploads sharing a client filename in the same month
        // silently overwrote each other.
        $adapter = new LambMicropubAdapter();

        $makeUpload = function (): \Nyholm\Psr7\UploadedFile {
            $bytes = self::gifBytes();
            $tmpFile = tempnam(sys_get_temp_dir(), 'micropub_test_');
            file_put_contents($tmpFile, $bytes);
            return new \Nyholm\Psr7\UploadedFile(
                $tmpFile,
                strlen($bytes),
                UPLOAD_ERR_OK,
                'photo.gif',
                'image/gif'
            );
        };

        $first = $adapter->createCallback(
            ['type' => ['h-entry'], 'properties' => ['content' => ['First post']]],
            ['photo' => $makeUpload()]
        );
        $second = $adapter->createCallback(
            ['type' => ['h-entry'], 'properties' => ['content' => ['Second post']]],
            ['photo' => $makeUpload()]
        );

        preg_match('/!\[.*\]\((.+\.gif)\)/', R::findOne('post', ' body LIKE ? ', ['%First post%'])->body, $m1);
        preg_match('/!\[.*\]\((.+\.gif)\)/', R::findOne('post', ' body LIKE ? ', ['%Second post%'])->body, $m2);

        $this->assertNotEmpty($m1[1] ?? null);
        $this->assertNotEmpty($m2[1] ?? null);
        $this->assertNotSame($m1[1], $m2[1], 'uploads with the same client filename must not collide on disk');
    }

    public function testCreateCallbackWithDraftPostStatusSavesAsDraft(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'     => ['A draft post'],
                'post-status' => ['draft'],
            ],
        ];
        $adapter->createCallback($data, []);
        $post = R::findOne('post', ' body = ? ', ['A draft post']);
        $this->assertNotNull($post);
        $this->assertNotEmpty($post->uuid);
        $this->assertSame(1, (int) $post->draft);
    }

    public function testCreateCallbackWithDraftPostStatusDoesNotSerializeAsJsonBlock(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'     => ['A draft without json block'],
                'post-status' => ['draft'],
            ],
        ];
        $adapter->createCallback($data, []);
        $post = R::findOne('post', ' body = ? ', ['A draft without json block']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('post-status', $post->body);
    }

    public function testCreateCallbackWithDraftPostStatusReturnsAPreviewUrl(): void
    {
        // The client GETs the Location URL to show the new post, and an anonymous
        // GET of a draft is a 404 without the preview token (#285).
        $location = (new LambMicropubAdapter())->createCallback([
            'type' => ['h-entry'],
            'properties' => ['content' => ['A draft to preview'], 'post-status' => ['draft']],
        ]);

        $post = R::findOne('post', ' body = ? ', ['A draft to preview']);
        $this->assertNotNull($post);
        $this->assertNotEmpty($post->preview_token);
        $this->assertStringEndsWith('?preview=' . $post->preview_token, $location);
    }

    public function testCreateCallbackWithPublishedPostStatusSavesAsPublished(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'     => ['A published post'],
                'post-status' => ['published'],
            ],
        ];
        $adapter->createCallback($data, []);
        $post = R::findOne('post', ' body = ? ', ['A published post']);
        $this->assertNotNull($post);
        $this->assertEmpty($post->draft);
    }

    public function testCreateCallbackWithScheduledPostStatusIsNotMarkedDraft(): void
    {
        $adapter = new LambMicropubAdapter();
        $future = date('Y-m-d\TH:i:sP', strtotime('+1 day'));
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'     => ['A scheduled micropub post'],
                'post-status' => ['scheduled'],
                'published'   => [$future],
            ],
        ];
        $adapter->createCallback($data, []);
        $post = R::findOne('post', ' body = ? ', ['A scheduled micropub post']);
        $this->assertNotNull($post);
        $this->assertEmpty($post->draft, 'Scheduled posts must not be marked as drafts');
        $this->assertGreaterThan(date('Y-m-d H:i:s'), $post->created, 'Scheduled post keeps its future publish date');
    }

    public function testCreateCallbackWithFuturePublishedDateHidesFromHome(): void
    {
        $adapter = new LambMicropubAdapter();
        $future = date('Y-m-d\TH:i:sP', strtotime('+1 day'));
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content'   => ['A future dated micropub post'],
                'published' => [$future],
            ],
        ];
        $adapter->createCallback($data, []);

        $result = \Lamb\Response\respond_home();
        $bodies = array_map(static fn($p) => $p->body, $result['posts']);
        $this->assertNotContains('A future dated micropub post', $bodies, 'Future-dated micropub posts must not appear on the homepage');
    }

    public function testCreateCallbackWithNonStringNameDropsTitleInsteadOf500(): void
    {
        // Regression for #533: a nested array `name` (a legitimate mf2 shape) used
        // to TypeError inside assembleFrontMatter(). matter_string() (#f40d5c5)
        // now reports it as absent, so the post still saves, just without a title.
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'name' => [['a' => 'b']],
                'content' => ['Post body here.'],
            ],
        ];
        $result = $adapter->createCallback($data);
        $this->assertIsString($result);
        $post = R::findOne('post', ' body = ? ', ['Post body here.']);
        $this->assertNotNull($post);
        $this->assertEmpty($post->title);
    }

    public function testCreateCallbackWithNonStringPublishedIgnoresDateInsteadOf500(): void
    {
        // Regression for #533: a non-string `published` used to TypeError inside
        // strtotime(). normalize_datetime() (#f40d5c5) now returns null for it, so
        // the post still saves with its default created date instead of crashing.
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'published' => [['a' => 'b']],
                'content' => ['Post body here.'],
            ],
        ];
        $result = $adapter->createCallback($data);
        $this->assertIsString($result);
    }

    public function testCreateCallbackReturnsInvalidRequestForMissingContent(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [],
        ];
        $result = $adapter->createCallback($data);
        $this->assertSame('invalid_request', $result);
    }

    public function testCreateCallbackReturnsInsufficientScopeWhenTokenLacksCreateScope(): void
    {
        $adapter = new LambMicropubAdapter();
        $adapter->user = [
            'me'    => ROOT_URL . '/',
            'scope' => ['read'],
        ];
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => ['Testing a request with an unauthorized access token.'],
            ],
        ];
        $result = $adapter->createCallback($data, []);
        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        // RFC 6750 §3.1 and the W3C Micropub spec both map insufficient_scope to 403
        // (a valid token lacking the required scope), not 401.
        $this->assertSame(403, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('insufficient_scope', $body['error']);
        // The 403 still carries a Bearer challenge naming the error and the scope
        // required for the action (RFC 6750 §3).
        $this->assertSame(
            'Bearer error="insufficient_scope", scope="create"',
            $result->getHeaderLine('WWW-Authenticate')
        );
    }

    // --- updateCallback ---

    public function testUpdateCallbackReturnsFalseForUnknownUrl(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(ROOT_URL . '/status/999999', ['replace' => ['content' => ['new']]]);
        $this->assertSame('invalid_request', $result);
    }

    public function testUpdateCallbackRefusesInvalidFrontMatterWith400AndKeepsThePost(): void
    {
        $post = $this->storedPost('Plain body', 'fm-invalid-update');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            'http://localhost/fm-invalid-update',
            ['replace' => ['content' => ["---\ndraft: true\ntitle: a: b\n---\nHello"]]]
        );

        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(400, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('invalid_request', $body['error']);
        $this->assertStringStartsWith('Front matter is not valid YAML: ', $body['error_description']);
        $this->assertSame('Plain body', R::load('post', $post->id)->body);
    }

    public function testUpdateCallbackAdvancesTheContentTimestamp(): void
    {
        // Unique slug so this test's row can't collide with the other
        // updateCallback tests (this suite does not reset the DB between tests).
        $post = $this->storedPost("---\ntitle: Timestamp Bump\n---\n\nbody", 'ts-bump-post');

        // Seed the monotonic mark in the past: a Micropub update is a content
        // change, so it must move the 304 validator forward, or the edit is
        // invisible to a date-only cache (#669).
        \Lamb\set_option(\Lamb\get_option('content_modified_ts', 0), strtotime('2000-01-01 00:00:00'));

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback('http://localhost/ts-bump-post', ['replace' => ['content' => ['updated body']]]);

        $this->assertGreaterThan(
            strtotime('2000-01-01 00:00:00'),
            \Lamb\Response\latest_content_timestamp()
        );
    }

    public function testUpdateCallbackReturnsInvalidRequestForTrashedPost(): void
    {
        // Regression: a soft-deleted post is meant to stay immutable until
        // restored via the (delete-scoped) undeleteCallback() — an
        // update-scoped token must not be able to silently rewrite trashed
        // content while it stays hidden, and the response must be
        // indistinguishable from "no such post".
        $bean = $this->storedPost('Trashed content must not change', '', ['deleted' => 1]);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['update']];

        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['Attempted overwrite']]]
        );

        $this->assertSame('invalid_request', $result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('Trashed content must not change', $updated->body);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function nonArrayUpdateValueProvider(): array
    {
        return [
            'replace' => ['Original content', ['replace' => ['content' => 'Updated content']]],
            'add'     => ['Original content', ['add' => ['category' => 'not-an-array']]],
            'delete'  => ['Original content #tag', ['delete' => ['category' => 'not-an-array']]],
        ];
    }

    /**
     * @dataProvider nonArrayUpdateValueProvider
     * @param array<string, mixed> $update
     * @return void
     * @throws \RedBeanPHP\RedException
     */
    public function testUpdateCallbackReturnsInvalidRequestForNonArrayValues(string $body, array $update): void
    {
        $bean = $this->storedPost($body, '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(ROOT_URL . '/status/' . $bean->id, $update);

        $this->assertSame('invalid_request', $result);
        $updated = R::load('post', $bean->id);
        $this->assertSame($body, $updated->body);
    }

    public function testUpdateCallbackReplaceContentUpdatesBody(): void
    {
        $bean = $this->storedPost('Original content', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['Updated content']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('Updated content', $updated->body);
    }

    public function testUpdateCallbackReplaceContentPreservesTitle(): void
    {
        $bean = $this->storedPost("---\ntitle: My Title\n---\nOriginal content", 'my-title', ['title' => 'My Title']);

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['New body text']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('My Title', $updated->title);
        $this->assertStringContainsString('New body text', $updated->body);
    }

    public function testUpdateCallbackReplaceContentAcceptsAnHtmlObject(): void
    {
        // A content value is legitimately `{"html": …}` — the shape
        // createCallback() has always unwrapped, and the one a client that
        // created the post with rich content sends back. Cast with (string),
        // the object became the literal "Array" and overwrote the whole post.
        $bean = $this->storedPost('Original content', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => [['html' => '<p>New <b>rich</b> body</p>']]]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringNotContainsString('Array', $updated->body);
        $this->assertStringContainsString('New rich body', $updated->body);
    }

    public function testUpdateCallbackReplaceContentAcceptsAValueObject(): void
    {
        $bean = $this->storedPost('Original content', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => [['value' => 'Plain from an object']]]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringNotContainsString('Array', $updated->body);
        $this->assertStringContainsString('Plain from an object', $updated->body);
    }

    public function testUpdateCallbackRefusesContentWithNoText(): void
    {
        // An object carrying neither `html` nor `value` has no content to
        // store; reporting success for it reads to the client as "saved".
        $bean = $this->storedPost('Original content', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => [['alt' => 'no text here']]]]
        );

        $this->assertSame('invalid_request', $result);
        // Nothing is stored when an operation is refused.
        $this->assertSame('Original content', R::load('post', $bean->id)->body);
    }

    public function testUpdateCallbackReplaceContentWithAnEmptyListClearsTheContent(): void
    {
        // An empty value list is Micropub's "replace with nothing".
        $bean = $this->storedPost('Original content', '');

        $result = (new LambMicropubAdapter())->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => []]]
        );

        $this->assertTrue($result);
        $this->assertSame('', R::load('post', $bean->id)->body);
    }

    public function testUpdateCallbackReplaceContentPreservesHashtags(): void
    {
        $bean = $this->storedPost('Original content #foo #bar', '');

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['Replaced content']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertStringContainsString('Replaced content', $updated->body);
        $this->assertStringContainsString('#foo', $updated->body);
        $this->assertStringContainsString('#bar', $updated->body);
    }

    public function testUpdateCallbackAddCategoryAppendsHashtag(): void
    {
        $bean = $this->storedPost('A categorised post #test1', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['category' => ['test2']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringContainsString('#test1', $updated->body);
        $this->assertStringContainsString('#test2', $updated->body);
    }

    public function testUpdateCallbackAddCategoryToAPostWithNoCategoryAppendsHashtag(): void
    {
        // micropub.rocks test 402: add a value to a property the post does not have yet.
        $bean = $this->storedPost('This test adds a category property to a post that previously had no category.', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['category' => ['test1']]]
        );

        $this->assertTrue($result);
        $this->assertSame(
            'This test adds a category property to a post that previously had no category. #test1',
            R::load('post', $bean->id)->body
        );
    }

    public function testUpdateCallbackAddCategoryDoesNotDuplicate(): void
    {
        $bean = $this->storedPost('A post #test1', '');

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['category' => ['test1']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame(1, substr_count($updated->body, '#test1'));
    }

    public function testUpdateCallbackDeleteCategoryValueRemovesHashtag(): void
    {
        $bean = $this->storedPost('A post #test1 #test2', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['category' => ['test2']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringContainsString('#test1', $updated->body);
        $this->assertStringNotContainsString('#test2', $updated->body);
    }

    public function testUpdateCallbackDeleteCategoryValueLeavesOtherCategoriesIntact(): void
    {
        $bean = $this->storedPost('Content #alpha #beta #gamma', '');

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['category' => ['beta']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertStringContainsString('#alpha', $updated->body);
        $this->assertStringNotContainsString('#beta', $updated->body);
        $this->assertStringContainsString('#gamma', $updated->body);
    }

    public function testUpdateCallbackDeletePropertyRemovesAllCategoryHashtags(): void
    {
        $bean = $this->storedPost('A post with tags #test1 #test2', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['category']]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringNotContainsString('#test1', $updated->body);
        $this->assertStringNotContainsString('#test2', $updated->body);
    }

    public function testUpdateCallbackDeletePropertyPreservesContent(): void
    {
        $bean = $this->storedPost('Keep this content #test1 #test2', '');

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['category']]
        );

        $updated = R::load('post', $bean->id);
        $this->assertStringContainsString('Keep this content', $updated->body);
    }

    // --- deleteCallback ---

    public function testDeleteCallbackReturnsTrueForExistingPost(): void
    {
        $bean = $this->storedPost('Post to delete', '');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->deleteCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertTrue($result);
    }

    public function testDeleteCallbackSetsDeletedFlag(): void
    {
        $bean = $this->storedPost('Post to soft-delete', '');

        $adapter = new LambMicropubAdapter();
        $adapter->deleteCallback(ROOT_URL . '/status/' . $bean->id);

        $updated = R::load('post', $bean->id);
        $this->assertSame(1, (int) $updated->deleted);
    }

    /**
     * @group module-webmention
     */
    public function testDeleteCallbackEnqueuesWebmentionResend(): void
    {
        \register_webmention_write_hooks();
        // The Micropub delete path shares soft_delete_post(), so deleting a post
        // that previously sent webmentions re-queues them for re-send (#331).
        $bean = R::dispense('post');
        $bean->body = 'Has a sent webmention';
        $bean->slug = '';
        $bean->created = date('Y-m-d H:i:s');
        $bean->updated = date('Y-m-d H:i:s');
        $postId = (int) R::store($bean);

        $row = R::dispense('webmentionoutbox');
        $row->post_id = $postId;
        $row->source = ROOT_URL . '/status/' . $postId;
        $row->target = 'https://other.example/a';
        $row->status = 'sent';
        $row->created = date('Y-m-d H:i:s');
        $rowId = (int) R::store($row);

        $adapter = new LambMicropubAdapter();
        $adapter->deleteCallback(ROOT_URL . '/status/' . $postId);

        $updated = R::load('webmentionoutbox', $rowId);
        $this->assertSame('pending', $updated->status);
        $this->assertEquals(1, $updated->resend);
    }

    public function testDeleteCallbackReturnsInvalidRequestForUnknownUrl(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->deleteCallback(ROOT_URL . '/status/999999');
        $this->assertSame('invalid_request', $result);
    }

    public function testDeleteCallbackReturnsInsufficientScopeWhenTokenLacksDeleteScope(): void
    {
        // Regression: deleteCallback() previously had no scope check at all,
        // so any valid token — regardless of granted scope — could delete
        // arbitrary posts.
        $bean = $this->storedPost('Should survive an unscoped delete attempt', '');

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['create']];

        $result = $adapter->deleteCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(403, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('insufficient_scope', $body['error']);

        $updated = R::load('post', $bean->id);
        $this->assertEmpty($updated->deleted, 'the post must not have been deleted');
    }

    // --- undeleteCallback ---

    public function testUndeleteCallbackClearsDeletedFlag(): void
    {
        $bean = $this->storedPost('Post to restore', '', ['deleted' => 1]);

        $adapter = new LambMicropubAdapter();
        $result = $adapter->undeleteCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertEmpty($updated->deleted);
    }

    public function testUndeleteCallbackReturnsInvalidRequestForUnknownUrl(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->undeleteCallback(ROOT_URL . '/status/999999');
        $this->assertSame('invalid_request', $result);
    }

    public function testUndeleteCallbackReturnsInsufficientScopeWhenTokenLacksDeleteScope(): void
    {
        $bean = $this->storedPost('Should stay deleted against an unscoped undelete attempt', '', ['deleted' => 1]);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['create']];

        $result = $adapter->undeleteCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(403, $result->getStatusCode());

        $updated = R::load('post', $bean->id);
        $this->assertEquals(1, $updated->deleted, 'the post must still be deleted');
    }

    // --- scope gating across the callbacks ---

    /**
     * Stores a post and returns an adapter whose token carries only 'read' —
     * a real scope, but never the one a scope-gated callback asks for.
     *
     * @return array{0: LambMicropubAdapter, 1: string} The adapter and the post URL.
     */
    private function readOnlyTokenFor(string $body, bool $deleted = false): array
    {
        $bean = $this->storedPost($body, '', ['deleted' => $deleted ? 1 : null]);

        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['read']];

        return [$adapter, ROOT_URL . '/status/' . $bean->id];
    }

    private function assertChallengeNamesScope(mixed $result, string $scope): void
    {
        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(403, $result->getStatusCode());
        $this->assertStringContainsString(
            'scope="' . $scope . '"',
            $result->getHeaderLine('www-authenticate')
        );
    }

    public function testDeleteChallengeNamesTheDeleteScope(): void
    {
        [$adapter, $url] = $this->readOnlyTokenFor('Not deletable by a read token');
        $this->assertChallengeNamesScope($adapter->deleteCallback($url), 'delete');
    }

    public function testUndeleteChallengeNamesTheDeleteScope(): void
    {
        [$adapter, $url] = $this->readOnlyTokenFor('Not restorable by a read token', deleted: true);
        $this->assertChallengeNamesScope($adapter->undeleteCallback($url), 'delete');
    }

    public function testUpdateChallengeNamesTheUpdateScope(): void
    {
        [$adapter, $url] = $this->readOnlyTokenFor('Not editable by a read token');
        $result = $adapter->updateCallback($url, ['replace' => ['content' => ['nope']]]);
        $this->assertChallengeNamesScope($result, 'update');
    }

    public function testScopeGatedCallbackAllowsAnUnauthenticatedCall(): void
    {
        // No token at all (the logged-in web paths): the scope gate must not
        // fire, otherwise every non-Micropub caller would 403.
        $bean = $this->storedPost('Deletable without a token', '');

        $adapter = new LambMicropubAdapter();
        $this->assertTrue($adapter->deleteCallback(ROOT_URL . '/status/' . $bean->id));
    }

    // --- beanToMf2Properties (via sourceQueryCallback) ---

    public function testSourceQueryReturnsNamePropertyForTitledPost(): void
    {
        $bean = $this->storedPost("---\ntitle: My Title\n---\nSome content", 'my-title', ['title' => 'My Title']);

        $adapter = new LambMicropubAdapter();
        $result  = $adapter->sourceQueryCallback(ROOT_URL . '/my-title');
        $this->assertIsArray($result);
        $this->assertArrayHasKey('name', $result['properties']);
        $this->assertSame('My Title', $result['properties']['name'][0]);
    }

    public function testSourceQueryNamePropertyAbsentForUntitledPost(): void
    {
        $bean = $this->storedPost('No front matter here', '');

        $adapter = new LambMicropubAdapter();
        $result  = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('name', $result['properties']);
    }

    // --- extractContent (via createCallback) ---

    public function testCreateCallbackArrayContentWithValueKeyUsesValue(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type' => ['h-entry'],
            'properties' => [
                'content' => [['value' => 'Plain value content']],
            ],
        ];
        $result = $adapter->createCallback($data);
        $this->assertIsString($result);
        $post = R::findOne('post', ' body = ? ', ['Plain value content']);
        $this->assertNotNull($post);
        // No HTML in transformed — plain markdown path was used.
        $this->assertStringNotContainsString('&lt;', $post->transformed);
    }

    // --- findPostByUrl (root/empty path) ---

    public function testSourceQueryReturnsFalseForRootUrl(): void
    {
        $adapter = new LambMicropubAdapter();
        $result  = $adapter->sourceQueryCallback(ROOT_URL . '/');
        $this->assertFalse($result);
    }

    public function testConfigurationQueryCallbackReturnsSyndicateTo(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->configurationQueryCallback([]);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('syndicate-to', $result);
    }

    public function testConfigurationQueryCallbackReturnsMediaEndpoint(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->configurationQueryCallback([]);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('media-endpoint', $result);
        $this->assertStringContainsString('/micropub-media', $result['media-endpoint']);
    }

    public function testConfigurationQueryCallbackReturnsQParameter(): void
    {
        $adapter = new LambMicropubAdapter();
        $result = $adapter->configurationQueryCallback([]);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('q', $result);
        $this->assertContains('config', $result['q']);
        $this->assertContains('source', $result['q']);
        $this->assertContains('syndicate-to', $result['q']);
    }

    public function testUpdateCallbackReturnsInsufficientScopeWhenTokenLacksUpdateScope(): void
    {
        $bean = $this->storedPost('Some content', '');

        $adapter = new LambMicropubAdapter();
        $adapter->user = [
            'me'    => ROOT_URL . '/',
            'scope' => ['create'],
        ];
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['New content']]]
        );

        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(403, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('insufficient_scope', $body['error']);
        $this->assertSame(
            'Bearer error="insufficient_scope", scope="update"',
            $result->getHeaderLine('WWW-Authenticate')
        );
    }

    public function testUpdateCallbackReturnsInsufficientScopeForNonexistentUrlWhenTokenLacksScope(): void
    {
        // Regression: updateCallback() previously checked post existence before
        // scope, unlike deleteCallback()/undeleteCallback() — so an
        // insufficiently-scoped token got 'invalid_request' for a URL naming no
        // post, but 'insufficient_scope' (403) for one naming a real post. Since
        // ids are sequential, that let any token use the response's shape as an
        // existence oracle for hidden (draft/scheduled) posts.
        $adapter = new LambMicropubAdapter();
        $adapter->user = [
            'me'    => ROOT_URL . '/',
            'scope' => ['create'],
        ];
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/999999',
            ['replace' => ['content' => ['New content']]]
        );

        $this->assertInstanceOf(\Psr\Http\Message\ResponseInterface::class, $result);
        $this->assertSame(403, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('insufficient_scope', $body['error']);
    }

    // --- bearer_challenge (RFC 6750 §3 WWW-Authenticate value) ---

    public function testBearerChallengeWithNoArgumentsOmitsErrorCode(): void
    {
        // RFC 6750 §3.1: a request lacking any credentials SHOULD NOT carry an error code.
        $this->assertSame('Bearer', \Lamb\Micropub\bearer_challenge());
    }

    public function testBearerChallengeWithErrorAndDescription(): void
    {
        $this->assertSame(
            'Bearer error="invalid_token", error_description="The access token is invalid or expired."',
            \Lamb\Micropub\bearer_challenge('invalid_token', null, 'The access token is invalid or expired.')
        );
    }

    public function testBearerChallengeWithErrorAndScope(): void
    {
        $this->assertSame(
            'Bearer error="insufficient_scope", scope="create"',
            \Lamb\Micropub\bearer_challenge('insufficient_scope', 'create')
        );
    }

    // --- syndication config and create ---

    public function testConfigurationQueryCallbackReturnsSyndicateToTargetsFromConfig(): void
    {
        global $config;
        $config['syndicate_to'] = ['https://bsky.app/profile/me' => 'Bluesky'];

        $adapter = new LambMicropubAdapter();
        $result = $adapter->configurationQueryCallback([]);

        $this->assertCount(1, $result['syndicate-to']);
        $this->assertSame('https://bsky.app/profile/me', $result['syndicate-to'][0]['uid']);
        $this->assertSame('Bluesky', $result['syndicate-to'][0]['name']);

        unset($config['syndicate_to']);
    }

    public function testConfigurationQueryCallbackReturnsEmptySyndicateToWhenNoConfig(): void
    {
        global $config;
        unset($config['syndicate_to']);

        $adapter = new LambMicropubAdapter();
        $result = $adapter->configurationQueryCallback([]);

        $this->assertSame([], $result['syndicate-to']);
    }

    public function testCreateCallbackSetsSyndicatedToWhenMpSyndicateToProvided(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type'       => ['h-entry'],
            'properties' => [
                'content'        => ['Post with syndication target'],
                'mp-syndicate-to' => ['https://bsky.app/profile/me'],
            ],
        ];
        $adapter->createCallback($data);

        $post = R::findOne('post', ' body LIKE ? ', ['%syndicated-to%']);
        $this->assertNotNull($post, 'Expected a post with syndicated-to in the body');
        $this->assertSame('https://bsky.app/profile/me', $post->syndicated_to);
    }

    public function testCreateCallbackMpSyndicateToNotStoredInJsonBlock(): void
    {
        $adapter = new LambMicropubAdapter();
        $data = [
            'type'       => ['h-entry'],
            'properties' => [
                'content'        => ['Post without json block please'],
                'mp-syndicate-to' => ['https://bsky.app/profile/me'],
            ],
        ];
        $adapter->createCallback($data);

        $post = R::findOne('post', ' body LIKE ? ', ['%Post without json block please%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('```json', $post->body);
    }

    public function testUpdateCallbackPreservesSyndicatedTo(): void
    {
        $adapter = new LambMicropubAdapter();
        $adapter->user = ['me' => ROOT_URL . '/', 'scope' => ['create', 'update']];

        $createData = [
            'type'       => ['h-entry'],
            'properties' => [
                'content'         => ['Original content'],
                'mp-syndicate-to' => ['https://bsky.app/profile/me'],
            ],
        ];
        $location = $adapter->createCallback($createData);
        $this->assertIsString($location);

        $adapter->updateCallback($location, [
            'replace' => ['content' => ['Updated content']],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%syndicated-to%']);
        $this->assertNotNull($post, 'syndicated-to must survive a content update');
        $this->assertSame('https://bsky.app/profile/me', $post->syndicated_to);
    }

    // --- in-reply-to (create / source / update) ---

    /**
     * Store a reply post and return its bean.
     */
    private function storeReply(string $body): OODBBean
    {
        $bean = R::dispense('post');
        $bean->body = $body;
        $bean->slug = '';
        $bean->created = date('Y-m-d H:i:s');
        $bean->updated = date('Y-m-d H:i:s');
        \Lamb\parse_bean($bean);
        R::store($bean);

        return $bean;
    }

    public function testCreateCallbackAcceptsInReplyToHCiteObject(): void
    {
        // Micropub allows in-reply-to to be a nested h-cite rather than a bare
        // URL; the target has to come out of its `url` property, not be dropped.
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type'       => ['h-entry'],
            'properties' => [
                'content'     => ['Replying to an h-cite'],
                'in-reply-to' => [[
                    'type'       => ['h-cite'],
                    'properties' => [
                        'url'  => ['https://other.example/their-post'],
                        'name' => ['Their post'],
                    ],
                ]],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Replying to an h-cite%']);
        $this->assertNotNull($post);
        $this->assertSame('https://other.example/their-post', $post->in_reply_to);
    }

    public function testCreateCallbackDoesNotDumpInReplyToAsExtraProperties(): void
    {
        // in-reply-to is consumed into front matter, so it must not also land in
        // the body as a JSON code block of "unrecognised" properties.
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type'       => ['h-entry'],
            'properties' => [
                'content'     => ['No json block please'],
                'in-reply-to' => ['https://other.example/their-post'],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%No json block please%']);
        $this->assertNotNull($post);
        $this->assertStringNotContainsString('```json', $post->body);
        $this->assertSame('https://other.example/their-post', $post->in_reply_to);
    }

    public function testSourceQueryReturnsInReplyTo(): void
    {
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nSource reply content");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertSame(['https://other.example/post'], $result['properties']['in-reply-to']);
    }

    public function testSourceQueryOmitsInReplyToForNormalPost(): void
    {
        $bean = $this->storeReply('An ordinary post');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertArrayNotHasKey('in-reply-to', $result['properties']);
    }

    public function testSourceQueryReturnsMultipleInReplyToTargets(): void
    {
        // #583: a YAML list front-matter value keeps every target in the
        // column (space-separated); the source query reports every one, not
        // just the first.
        $bean = $this->storeReply(
            "---\nin-reply-to:\n  - https://first.example/post\n  - https://second.example/post\n---\nHi"
        );

        $adapter = new LambMicropubAdapter();
        $result = $adapter->sourceQueryCallback(ROOT_URL . '/status/' . $bean->id);

        $this->assertSame(
            ['https://first.example/post', 'https://second.example/post'],
            $result['properties']['in-reply-to']
        );
    }

    public function testCreateCallbackAcceptsMultipleInReplyToTargets(): void
    {
        // #583: mf2 u-in-reply-to may repeat, so a client sending an array of
        // targets must have all of them stored, not just the first.
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type'       => ['h-entry'],
            'properties' => [
                'content'     => ['Replying to two posts'],
                'in-reply-to' => ['https://first.example/post', 'https://second.example/post'],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Replying to two posts%']);
        $this->assertNotNull($post);
        $this->assertSame(
            'https://first.example/post https://second.example/post',
            $post->in_reply_to
        );
    }

    public function testUpdateReplaceInReplyToSetsTarget(): void
    {
        $bean = $this->storeReply('Turning this into a reply');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['in-reply-to' => ['https://other.example/post']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
        $this->assertStringContainsString('Turning this into a reply', $updated->body);
    }

    public function testUpdateReplaceInReplyToAcceptsHCiteObject(): void
    {
        $bean = $this->storeReply('Reply target as h-cite');

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['in-reply-to' => [[
                'type'       => ['h-cite'],
                'properties' => ['url' => ['https://other.example/post']],
            ]]]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
    }

    public function testUpdateReplaceInReplyToPreservesUnrelatedFrontMatter(): void
    {
        $bean = $this->storeReply("---\ntitle: Kept Title\nslug: kept-slug\n---\nBody stays");

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/kept-slug',
            ['replace' => ['in-reply-to' => ['https://other.example/post']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
        $this->assertSame('Kept Title', $updated->title);
        $this->assertSame('kept-slug', $updated->slug);
        $this->assertStringContainsString('Body stays', $updated->body);
    }

    public function testUpdateReplaceInReplyToRejectsValueCarryingNoUrl(): void
    {
        // An h-cite with no url is not a reply target; accepting it would either
        // clear the existing one or report a change that never happened.
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nHi");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['in-reply-to' => [[
                'type'       => ['h-cite'],
                'properties' => ['name' => ['No url here']],
            ]]]]
        );

        $this->assertSame('invalid_request', $result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
    }

    public function testUpdateReplaceInReplyToSetsMultipleTargets(): void
    {
        // #583: replace accepts every value the client sends, not just the first.
        $bean = $this->storeReply('Turning this into a multi-target reply');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['in-reply-to' => ['https://first.example/post', 'https://second.example/post']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame(
            'https://first.example/post https://second.example/post',
            $updated->in_reply_to
        );
    }

    public function testUpdateReplaceInReplyToWithEmptyValueClearsTarget(): void
    {
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nNo longer a reply");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['in-reply-to' => []]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('', (string) $updated->in_reply_to);
    }

    public function testUpdateDeletePropertyRemovesInReplyTo(): void
    {
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nPlain post now");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['in-reply-to']]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('', (string) $updated->in_reply_to);
        $this->assertStringContainsString('Plain post now', $updated->body);
    }

    public function testUpdateDeleteInReplyToValueRemovesMatchingTarget(): void
    {
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nHi");

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['in-reply-to' => ['https://other.example/post']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('', (string) $updated->in_reply_to);
    }

    public function testUpdateDeleteInReplyToValueLeavesDifferentTargetIntact(): void
    {
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nHi");

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['in-reply-to' => ['https://unrelated.example/post']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
    }

    public function testUpdateDeleteInReplyToValueRemovesOneOfSeveralTargets(): void
    {
        // #583: deleting one of several targets leaves the rest in place,
        // rather than clearing the whole property.
        $bean = $this->storeReply(
            "---\nin-reply-to:\n  - https://first.example/post\n  - https://second.example/post\n---\nHi"
        );

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['in-reply-to' => ['https://first.example/post']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('https://second.example/post', $updated->in_reply_to);
    }

    public function testUpdateAddInReplyToSetsTargetWhenAbsent(): void
    {
        $bean = $this->storeReply('Not yet a reply');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['in-reply-to' => ['https://other.example/post']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
    }

    public function testUpdateAddSecondInReplyToAppendsTarget(): void
    {
        // #583: a post may record several reply targets, so `add`ing a second
        // one now appends rather than being refused as it was pre-#583 (#582).
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nHi");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['in-reply-to' => ['https://second.example/post']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame(
            'https://other.example/post https://second.example/post',
            $updated->in_reply_to
        );
    }

    public function testUpdateAddAppendsEveryTargetInOneAddNotJustTheFirst(): void
    {
        // A single add carrying several in-reply-to values must store all of
        // them — not silently keep only the first (review of #583).
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nHi");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['in-reply-to' => ['https://a.example/post', 'https://b.example/post']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame(
            'https://other.example/post https://a.example/post https://b.example/post',
            $updated->in_reply_to
        );
    }

    public function testUpdateAddDuplicateInReplyToTargetIsANoOp(): void
    {
        $bean = $this->storeReply("---\nin-reply-to: https://other.example/post\n---\nHi");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['in-reply-to' => ['https://other.example/post']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('https://other.example/post', $updated->in_reply_to);
    }

    public function testUpdateAddInReplyToRejectsValueCarryingNoUrl(): void
    {
        // Mirrors the replace path: an h-cite with no url is not a reply target,
        // and returning 200 for an add that stored nothing tells the client its
        // edit was saved.
        $bean = $this->storeReply('Not yet a reply');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['in-reply-to' => [[
                'type'       => ['h-cite'],
                'properties' => ['name' => ['No url here']],
            ]]]]
        );

        $this->assertSame('invalid_request', $result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('', (string) $updated->in_reply_to);
    }

    public function testUpdateAddInReplyToWithEmptyValueListIsANoOp(): void
    {
        // An empty value list asks for nothing to be added, which is not the same
        // as asking for something impossible: it must not be an error.
        $bean = $this->storeReply('Not yet a reply');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['in-reply-to' => []]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('', (string) $updated->in_reply_to);
    }

    // --- update: front matter the adapter does not own ---

    public function testUpdateReplaceContentPreservesUnrelatedFrontMatter(): void
    {
        // Regression: a content-only edit rebuilt the front matter from the three
        // keys this adapter knows, so a hand-written `draft:` was dropped and the
        // post published itself, and an unpinned `slug:` moved the URL.
        $bean = $this->storeReply("---\nslug: keep-me\ndraft: true\nsummary: A summary\n---\nOriginal");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['Rewritten']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringContainsString('Rewritten', $updated->body);
        $this->assertStringContainsString('slug: keep-me', $updated->body);
        $this->assertStringContainsString('draft: true', $updated->body);
        $this->assertStringContainsString('summary: A summary', $updated->body);
        $this->assertSame(1, (int) $updated->draft);
        $this->assertSame('keep-me', $updated->slug);
    }

    // --- update: name / syndication / unsupported properties ---

    public function testUpdateReplaceNameSetsTitle(): void
    {
        $bean = $this->storeReply("---\ntitle: Old Title\n---\nBody text");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['name' => ['New Title']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('New Title', $updated->title);
        $this->assertStringContainsString('Body text', $updated->body);
    }

    public function testUpdateReplaceNameKeepsThePostUrl(): void
    {
        // The slug is derived from the title, so renaming would move the very URL
        // the client used to address the post unless the old slug is pinned first.
        $bean = $this->storeReply("---\ntitle: Old Title\n---\nBody text");
        $this->assertSame('old-title', $bean->slug);

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['name' => ['New Title']]]
        );

        $updated = R::load('post', $bean->id);
        $this->assertSame('old-title', $updated->slug);
    }

    public function testUpdateDeleteNameRemovesTitleWithoutMovingTheUrl(): void
    {
        $bean = $this->storeReply("---\ntitle: Old Title\n---\nBody text");
        $this->assertSame('old-title', $bean->slug);

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['name']]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('', (string) $updated->title);
        $this->assertStringContainsString('Body text', $updated->body);
        // Dropping the title drops what the slug was derived from, so the slug
        // has to have been pinned before it went.
        $this->assertSame('old-title', $updated->slug);
    }

    public function testUpdateReplaceSyndicationSetsSyndicatedTo(): void
    {
        $bean = $this->storeReply("---\nsyndicated-to: https://old.example/me\n---\nBody text");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['syndication' => ['https://bsky.app/profile/me']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('https://bsky.app/profile/me', $updated->syndicated_to);
    }

    public function testUpdateReplaceCategoryReplacesTheWholeSet(): void
    {
        // Replace is not add: the categories the client names become the whole
        // set, where before the operation was silently ignored.
        $bean = $this->storeReply('A post #old');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['category' => ['new']]]
        );

        $this->assertTrue($result);
        $updated = R::load('post', $bean->id);
        $this->assertStringNotContainsString('#old', $updated->body);
        $this->assertStringContainsString('#new', $updated->body);
    }

    public function testUpdateReplaceUnsupportedPropertyIsRejected(): void
    {
        // Micropub requires invalid_request for an operation the server cannot
        // honour: a 200 for a published date that was never stored reads to the
        // client as "saved".
        $bean = $this->storeReply('Body text');
        $created = (string) $bean->created;

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['published' => ['2024-01-02T03:04:05Z']]]
        );

        $this->assertSame('invalid_request', $result);
        $updated = R::load('post', $bean->id);
        $this->assertSame($created, (string) $updated->created);
    }

    public function testUpdateReplaceNameWithAValueCarryingNoTextIsRejected(): void
    {
        $bean = $this->storeReply('Body text');

        $result = (new LambMicropubAdapter())->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['name' => [['unexpected' => 'object']]]]
        );

        $this->assertSame('invalid_request', $result);
        $this->assertSame('', (string) R::load('post', $bean->id)->title);
    }

    public function testUpdateAddNameIsRejected(): void
    {
        // A title is one front-matter line, so there is nothing for `add` to
        // append to — replace is the operation that fits.
        $bean = $this->storeReply("---\ntitle: Old Title\n---\nBody text");

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['add' => ['name' => ['Second Title']]]
        );

        $this->assertSame('invalid_request', $result);
        $updated = R::load('post', $bean->id);
        $this->assertSame('Old Title', $updated->title);
    }

    public function testUpdateDeleteUnsupportedPropertyIsRejected(): void
    {
        $bean = $this->storeReply('Body text');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['photo']]
        );

        $this->assertSame('invalid_request', $result);
        $this->assertSame('Body text', R::load('post', $bean->id)->body);
    }

    public function testUpdateDeleteUnsupportedPropertyValuesIsRejected(): void
    {
        $bean = $this->storeReply('Body text');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['delete' => ['photo' => ['https://example.com/a.jpg']]]
        );

        $this->assertSame('invalid_request', $result);
        $this->assertSame('Body text', R::load('post', $bean->id)->body);
    }

    // --- has_micropub_scope ---

    public function testHasMicropubScopeTrueWhenScopePresent(): void
    {
        $user = ['me' => ROOT_URL . '/', 'scope' => ['create', 'update']];
        $this->assertTrue(has_micropub_scope($user, 'create'));
    }

    public function testHasMicropubScopeFalseWhenScopeAbsent(): void
    {
        // Regression: the Micropub media endpoint accepted any valid token
        // regardless of scope, unlike createCallback()/updateCallback().
        $user = ['me' => ROOT_URL . '/', 'scope' => ['update']];
        $this->assertFalse(has_micropub_scope($user, 'create'));
    }

    public function testHasMicropubScopeFalseWhenNoScopeKey(): void
    {
        $user = ['me' => ROOT_URL . '/'];
        $this->assertFalse(has_micropub_scope($user, 'create'));
    }

    public function testHasMicropubScopeFalseForFailedToken(): void
    {
        $this->assertFalse(has_micropub_scope(false, 'create'));
    }
    // Microformats values are not necessarily strings, and casting one stored
    // the literal "Array" (with an "Array to string conversion" warning).

    public function testCreateCallbackDropsCategoriesWithNoText(): void
    {
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type'       => ['h-entry'],
            'properties' => [
                'content'  => ['Categories of every shape'],
                // A nested list collapses to its first entry, as front matter
                // does; a boolean and an empty list carry no text at all.
                'category' => ['ok', ['nested'], true, []],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Categories of every shape%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('#ok', $post->body);
        $this->assertStringContainsString('#nested', $post->body);
        $this->assertStringNotContainsString('#Array', $post->body);
        $this->assertStringNotContainsString('#1', $post->body);
    }

    public function testCreateCallbackDropsAPhotoWithNoUsableUrl(): void
    {
        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type'       => ['h-entry'],
            'properties' => [
                'content' => ['Photos of every shape'],
                'photo'   => [
                    ['value' => ['/one.jpg'], 'alt' => 'first'],
                    ['value' => [], 'alt' => 'nothing'],
                    '/two.jpg',
                ],
            ],
        ]);

        $post = R::findOne('post', ' body LIKE ? ', ['%Photos of every shape%']);
        $this->assertNotNull($post);
        $this->assertStringContainsString('![first](/one.jpg)', $post->body);
        $this->assertStringContainsString('![](/two.jpg)', $post->body);
        $this->assertStringNotContainsString('(Array)', $post->body);
        $this->assertStringNotContainsString('nothing', $post->body);
    }

    public function testUpdateCallbackDropsCategoriesWithNoText(): void
    {
        $post = $this->storedPost("Tagged post\n", 'tagged-post');

        $adapter = new LambMicropubAdapter();
        $result = $adapter->updateCallback('http://localhost/tagged-post', [
            'add' => ['category' => ['real', ['nested'], false]],
        ]);

        $this->assertTrue($result);
        $updated = R::load('post', $post->id);
        $this->assertStringContainsString('#real', $updated->body);
        $this->assertStringContainsString('#nested', $updated->body);
        $this->assertStringNotContainsString('#Array', $updated->body);
    }
    public function testContentReplaceKeepsEachTagOnce(): void
    {
        // The old body's tags are carried across a content replace so
        // categories survive it — but a tag the new content already carries
        // must not be appended again, or every update grows the trailing run.
        $post = $this->storedPost('hello #php world', 'replace-tags');

        $adapter = new LambMicropubAdapter();
        $this->assertTrue($adapter->updateCallback(
            'http://localhost/replace-tags',
            ['replace' => ['content' => ['goodbye #php']]]
        ));
        $this->assertSame('goodbye #php', R::load('post', $post->id)->body);

        // And a replacement that drops the tag from its text keeps it.
        $this->assertTrue($adapter->updateCallback(
            'http://localhost/replace-tags',
            ['replace' => ['content' => ['again']]]
        ));
        $this->assertSame('again #php', R::load('post', $post->id)->body);
    }
    public function testNamingAStatusPostMintsAUniqueSlug(): void
    {
        // Naming a titleless status post derives a slug from the title. That
        // slug used to skip the uniqueness check every other save path
        // applies, so two posts could end up sharing a URL — one of them
        // unreachable at its own permalink.
        $taken = $this->storedPost("---\ntitle: Shared Name\nslug: shared-name\n---\n\ntaken", 'shared-name');

        $post = $this->storedPost('a status post', '');

        $adapter = new LambMicropubAdapter();
        $this->assertTrue($adapter->updateCallback(
            'http://localhost/status/' . $post->id,
            ['replace' => ['name' => ['Shared Name']]]
        ));

        $renamed = R::load('post', $post->id);
        $this->assertNotSame('shared-name', $renamed->slug);
        $this->assertSame(1, R::count('post', ' slug = ? ', ['shared-name']));
    }

    public function testRenamingAPostKeepsItsExistingSlug(): void
    {
        $post = $this->storedPost("---\ntitle: Original\n---\n\nbody", 'original');

        $adapter = new LambMicropubAdapter();
        $this->assertTrue($adapter->updateCallback(
            'http://localhost/original',
            ['replace' => ['name' => ['Renamed Entirely']]]
        ));

        $renamed = R::load('post', $post->id);
        $this->assertSame('original', $renamed->slug);
        $this->assertSame('Renamed Entirely', $renamed->title);
    }

    // --- Post\save() event matrix (#717) ---
    // Both callbacks route through Post\save(), so this proves the funnel's
    // events fire the same way through the Micropub seam.

    public function testCreateCallbackEmitsCreatedThenPublished(): void
    {
        reset_subscribers();
        $events = [];
        foreach (['post.created', 'post.updated', 'post.published'] as $event) {
            on($event, function () use (&$events, $event): void {
                $events[] = $event;
            });
        }

        $adapter = new LambMicropubAdapter();
        $adapter->createCallback([
            'type' => ['h-entry'],
            'properties' => ['content' => ['Event matrix: create']],
        ]);

        reset_subscribers();
        $this->assertSame(['post.created', 'post.published'], $events);
    }

    public function testUpdateCallbackEmitsUpdatedThenPublished(): void
    {
        $bean = $this->storedPost('Event matrix: original', '');

        reset_subscribers();
        $events = [];
        foreach (['post.created', 'post.updated', 'post.published'] as $event) {
            on($event, function () use (&$events, $event): void {
                $events[] = $event;
            });
        }

        $adapter = new LambMicropubAdapter();
        $adapter->updateCallback(
            ROOT_URL . '/status/' . $bean->id,
            ['replace' => ['content' => ['Event matrix: updated']]]
        );

        reset_subscribers();
        $this->assertSame(['post.updated', 'post.published'], $events);
    }
}
