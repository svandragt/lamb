<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Config\compose_config;
use function Lamb\Config\get_default_ini_text;
use function Lamb\Config\module_settings;
use function Lamb\Hooks\apply_filters;
use function Lamb\Hooks\do_action;
use function Lamb\Hooks\reset;

use const Lamb\Config\SETTING_SECTION;

/**
 * The micropub module's wiring: its routes, its Link header and its <head> link.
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
        $settings = module_settings();

        $this->assertSame('IndieWeb', $settings['authorization_endpoint']['group']);
        $this->assertSame(SETTING_SECTION, $settings['syndicate_to']['type']);
        $this->assertSame(['authorization_endpoint', 'token_endpoint', 'indieauth_metadata', 'syndicate_to'], array_keys($settings));
    }

    public function testDefaultsTheEndpointsWhileLoaded(): void
    {
        $config = compose_config('', get_default_ini_text());

        $this->assertSame('https://indieauth.com/auth', $config['authorization_endpoint']);
        $this->assertSame('https://tokens.indieauth.com/token', $config['token_endpoint']);
        $this->assertSame([], $config['syndicate_to']);
    }
}
