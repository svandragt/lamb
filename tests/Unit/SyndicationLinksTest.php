<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\reset;
use function Lamb\Theme\syndication_links;

/**
 * Theme\syndication_links() prints what the micropub module's
 * `theme.syndication_links` callback renders, and nothing without it.
 */
class SyndicationLinksTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $hooks;

    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);

        global $config;
        $config = $config ?? [];

        $this->hooks = \hooks_snapshot();
        reset('theme.syndication_links');
        add_filter('theme.syndication_links', 'Lamb\Micropub\syndication_links');
    }

    protected function tearDown(): void
    {
        global $config;
        unset($config['syndicate_to']);
        \hooks_restore($this->hooks);
    }

    private function makeBean(string $syndicatedTo = ''): \RedBeanPHP\OODBBean
    {
        $bean = R::dispense('post');
        $bean->syndicated_to = $syndicatedTo;
        return $bean;
    }

    public function testSyndicationLinksReturnsEmptyWhenBeanHasNone(): void
    {
        $bean = $this->makeBean('');
        $this->assertSame('', syndication_links($bean));
    }

    public function testSyndicationLinksRendersUSyndicationLink(): void
    {
        $bean = $this->makeBean('https://bsky.app/profile/me');
        $html = syndication_links($bean);
        $this->assertStringContainsString('u-syndication', $html);
        $this->assertStringContainsString('https://bsky.app/profile/me', $html);
        $this->assertStringContainsString('rel="syndication"', $html);
    }

    public function testSyndicationLinksUsesConfigNameWhenAvailable(): void
    {
        global $config;
        $config['syndicate_to'] = ['https://bsky.app/profile/me' => 'Bluesky'];

        $bean = $this->makeBean('https://bsky.app/profile/me');
        $html = syndication_links($bean);
        $this->assertStringContainsString('Bluesky', $html);
    }

    public function testSyndicationLinksFallsBackToHostname(): void
    {
        global $config;
        unset($config['syndicate_to']);

        $bean = $this->makeBean('https://mastodon.social/@me');
        $html = syndication_links($bean);
        $this->assertStringContainsString('mastodon.social', $html);
    }

    public function testSyndicationLinksRendersMultipleUrls(): void
    {
        $bean = $this->makeBean('https://bsky.app/profile/me https://mastodon.social/@me');
        $html = syndication_links($bean);
        $this->assertStringContainsString('https://bsky.app/profile/me', $html);
        $this->assertStringContainsString('https://mastodon.social/@me', $html);
    }

    public function testSyndicationLinksContainsAlsoOnLabel(): void
    {
        $bean = $this->makeBean('https://bsky.app/profile/me');
        $html = syndication_links($bean);
        $this->assertStringContainsString('Also on', $html);
    }

    public function testSyndicationLinksRendersTheSameMarkupAsBeforeTheModuleOwnedIt(): void
    {
        global $config;
        $config['syndicate_to'] = ['https://bsky.app/profile/me' => 'Bluesky'];

        $this->assertSame(
            '<small>Also on: <a class="u-syndication" href="https://bsky.app/profile/me" rel="syndication">Bluesky</a>, '
            . '<a class="u-syndication" href="https://mastodon.social/@me" rel="syndication">mastodon.social</a></small>',
            syndication_links($this->makeBean('https://bsky.app/profile/me https://mastodon.social/@me'))
        );
    }

    public function testSyndicationLinksIsEmptyWithoutTheMicropubModule(): void
    {
        global $config;
        $config['syndicate_to'] = ['https://bsky.app/profile/me' => 'Bluesky'];
        reset('theme.syndication_links');

        $this->assertSame('', syndication_links($this->makeBean('https://bsky.app/profile/me')));
    }

    public function testSyndicationLinksIsEmptyWhenTheCallbackThrows(): void
    {
        reset('theme.syndication_links');
        add_filter('theme.syndication_links', static function (): string {
            throw new \RuntimeException('broken module');
        });

        $this->assertSame('', syndication_links($this->makeBean('https://bsky.app/profile/me')));
    }

    /**
     * @dataProvider nonHttpTargetProvider
     */
    public function testSyndicationLinksDropsNonHttpTargets(string $uid): void
    {
        // escape() encodes HTML metacharacters, not URL schemes, so a
        // `javascript:` target reached the href intact. The value is reachable
        // from a Micropub client holding only `create` scope, via
        // mp-syndicate-to, so it is not author-trusted.
        $html = syndication_links($this->makeBean($uid));

        $this->assertStringNotContainsString($uid, $html);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonHttpTargetProvider(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'data'       => ['data:text/html,<script>alert(1)</script>'],
            'relative'   => ['/not-a-silo'],
        ];
    }

    public function testSyndicationLinksKeepsHttpTargetsAlongsideADroppedOne(): void
    {
        $html = syndication_links($this->makeBean('javascript:alert(1) https://bsky.app/profile/me'));

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('https://bsky.app/profile/me', $html);
    }
}
