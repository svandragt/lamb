<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Micropub\indieauth_metadata_link;

/**
 * The micropub module's <link rel="indieauth-metadata"> tag, which it prints
 * from `theme.head` (see MicropubModuleTest).
 *
 * @group module-micropub
 */
class MicropubIndieauthMetadataTest extends TestCase
{
    protected function setUp(): void
    {
        global $config;
        $config = ['site_title' => 'Test Blog'];
    }

    public function testIndieauthMetadataOutputsTheLinkTagWhenConfigured(): void
    {
        global $config;
        $config['indieauth_metadata'] = 'https://indiekey.id/.well-known/oauth-authorization-server/s/abc123';

        $output = indieauth_metadata_link();

        $this->assertStringContainsString(
            '<link rel="indieauth-metadata" href="https://indiekey.id/.well-known/oauth-authorization-server/s/abc123">',
            $output
        );
    }

    public function testIndieauthMetadataOutputsNothingWhenUnsetOrEmpty(): void
    {
        global $config;

        $unset = indieauth_metadata_link();

        $config['indieauth_metadata'] = '';
        $empty = indieauth_metadata_link();

        $this->assertSame('', $unset);
        $this->assertSame('', $empty);
    }

    public function testIndieauthMetadataEscapesTheUrl(): void
    {
        global $config;
        $config['indieauth_metadata'] = 'https://example.com/m"><script>bad</script>';

        $output = indieauth_metadata_link();

        $this->assertStringNotContainsString('<script>', $output);
        $this->assertStringContainsString(
            'href="https://example.com/m&quot;&gt;&lt;script&gt;bad&lt;/script&gt;"',
            $output
        );
    }

    /**
     * @dataProvider nonHttpMetadataUrls
     */
    public function testIndieauthMetadataOutputsNothingForAValueThatIsNotAnHttpUrl(string $value): void
    {
        global $config;
        $config['indieauth_metadata'] = $value;

        $output = indieauth_metadata_link();

        $this->assertSame('', $output);
    }

    /** @return array<string, array{string}> */
    public static function nonHttpMetadataUrls(): array
    {
        return [
            'javascript scheme' => ['javascript:alert(1)'],
            'mailto scheme'     => ['mailto:x'],
            'relative path'     => ['/metadata'],
        ];
    }
}
