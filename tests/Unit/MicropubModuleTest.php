<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Config\compose_config;
use function Lamb\Config\get_default_ini_text;
use function Lamb\Config\module_settings;
use function Lamb\Hooks\apply_filters;
use function Lamb\Hooks\do_action;
use function Lamb\Hooks\reset;
use function Lamb\Theme\syndication_links;
use function Lamb\Theme\the_indieauth_metadata;

use const Lamb\Config\SETTING_SECTION;

/**
 * The micropub module's wiring: its routes, its Link header, its <head> links
 * and the syndication links under a post.
 */
class MicropubModuleTest extends TestCase
{
    protected function setUp(): void
    {
        reset();
        (require dirname(__DIR__, 2) . '/src/modules/micropub/module.php')();
    }

    protected function tearDown(): void
    {
        reset();
    }

    public function testRegistersBothEndpointRoutes(): void
    {
        global $routes;

        do_action('routes.register', 'home', false, false);

        $this->assertSame('Lamb\\Micropub\\respond_micropub', $routes['micropub'][0]);
        $this->assertSame('Lamb\\Micropub\\respond_micropub_media', $routes['micropub-media'][0]);
        $this->assertTrue(function_exists('Lamb\\Micropub\\respond_micropub'));
    }

    public function testAdvertisesTheEndpointsInTheLinkHeaders(): void
    {
        global $config;
        $config = compose_config('', get_default_ini_text());

        $this->assertSame(
            [
                '<a>; rel="x"',
                '<https://indieauth.com/auth>; rel="authorization_endpoint"',
                '<https://tokens.indieauth.com/token>; rel="token_endpoint"',
                '<' . ROOT_URL . '/micropub>; rel="micropub"',
            ],
            apply_filters('http.link_headers', ['<a>; rel="x"'])
        );
    }

    public function testAdvertisesTheEndpointsInTheHead(): void
    {
        global $config;
        $config = compose_config(
            "authorization_endpoint = https://auth.example/a\nindieauth_metadata = https://auth.example/meta\n",
            get_default_ini_text()
        );

        ob_start();
        do_action('theme.head');

        $this->assertSame(
            '<link rel="authorization_endpoint" href="https://auth.example/a">' . "\n"
            . '<link rel="token_endpoint" href="https://tokens.indieauth.com/token">' . "\n"
            . '<link rel="indieauth-metadata" href="https://auth.example/meta">' . "\n"
            . '<link rel="micropub" href="' . ROOT_URL . '/micropub">' . "\n",
            ob_get_clean()
        );
    }

    public function testDeclaresItsSettingsAfterTheFeedReaders(): void
    {
        // Registered after Micropub's own (setUp), so only the priority puts them first.
        \Lamb\Hooks\add_unique('settings.fields', 'Lamb\Network\add_settings_fields');
        \Lamb\Hooks\add_unique('settings.fields', 'Lamb\Websub\settings_fields');

        $settings = module_settings();

        $this->assertSame('IndieWeb', $settings['authorization_endpoint']['group']);
        $this->assertSame(SETTING_SECTION, $settings['syndicate_to']['type']);
        $this->assertSame(
            ['feeds', 'feeds_draft', 'websub_hubs', 'authorization_endpoint', 'token_endpoint', 'indieauth_metadata', 'syndicate_to'],
            array_keys($settings)
        );
    }

    /**
     * @dataProvider unusableEndpointProvider
     */
    public function testAnEndpointThatIsNotAnHttpUrlFallsBackToTheDefault(string $value): void
    {
        global $config;
        $config = ['authorization_endpoint' => $value, 'token_endpoint' => $value];

        $headers = apply_filters('http.link_headers', []);
        ob_start();
        do_action('theme.head');
        $head = (string) ob_get_clean();

        $this->assertContains('<https://indieauth.com/auth>; rel="authorization_endpoint"', $headers);
        $this->assertContains('<https://tokens.indieauth.com/token>; rel="token_endpoint"', $headers);
        $this->assertStringContainsString('<link rel="authorization_endpoint" href="https://indieauth.com/auth">', $head);
        $this->assertStringNotContainsString('javascript', $head . implode('', $headers));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableEndpointProvider(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'relative' => ['/auth'],
            'empty' => [''],
            'breaks out of the Link header' => ['https://a.example/>; rel="javascript"'],
            'carriage return and line feed' => ["https://a.example/auth\r\nX-Injected: 1"],
            'line feed' => ["https://a.example/auth\nfoo"],
        ];
    }

    public function testDefaultsTheEndpointsWhileLoaded(): void
    {
        $config = compose_config('', get_default_ini_text());

        $this->assertSame('https://indieauth.com/auth', $config['authorization_endpoint']);
        $this->assertSame('https://tokens.indieauth.com/token', $config['token_endpoint']);
        $this->assertSame([], $config['syndicate_to']);
    }

    public function testRendersTheSyndicationLinksCoreThemesPrint(): void
    {
        global $config;
        $config = compose_config("[syndicate_to]\nhttps://bsky.app/profile/me = Bluesky\n", get_default_ini_text());
        $bean = new \RedBeanPHP\OODBBean();
        $bean->initializeForDispense('post');
        $bean->syndicated_to = 'https://bsky.app/profile/me';

        $this->assertSame(
            '<small>Also on: <a class="u-syndication" href="https://bsky.app/profile/me" rel="syndication">Bluesky</a></small>',
            syndication_links($bean)
        );
    }

    public function testRendersTheIndieauthMetadataLinkCustomThemesPrint(): void
    {
        global $config;
        $config = ['indieauth_metadata' => 'https://auth.example/meta'];

        ob_start();
        the_indieauth_metadata();

        $this->assertSame('<link rel="indieauth-metadata" href="https://auth.example/meta">' . "\n", ob_get_clean());
    }

    public function testCoreReadsNoneOfItsSettings(): void
    {
        // Deleting the module must leave nothing in core that reads its settings.
        $root = dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $readers = [];
        foreach ($files as $file) {
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || str_starts_with($path, $root . '/modules/')) {
                continue;
            }
            if (preg_match('/\[[\'"](syndicate_to|indieauth_metadata|authorization_endpoint|token_endpoint)[\'"]\]/', (string) file_get_contents($path))) {
                $readers[] = substr($path, strlen($root) + 1);
            }
        }

        $this->assertSame([], $readers);
    }
}
