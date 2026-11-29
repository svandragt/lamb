<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Theme\image_dimensions;
use function Lamb\Theme\og_local_path;
use function Lamb\Theme\the_indieauth_metadata;
use function Lamb\Theme\the_meta_description;
use function Lamb\Theme\the_opengraph;

class ThemeMetaTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $hooks;

    protected function setUp(): void
    {
        // the_indieauth_metadata() prints what the micropub module renders.
        $this->hooks = \hooks_snapshot();
        \Lamb\Hooks\reset('theme.indieauth_metadata');
        \Lamb\Hooks\add_filter('theme.indieauth_metadata', 'Lamb\Micropub\indieauth_metadata_link');

        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::exec("DELETE FROM post");

        global $config;
        $config = ['site_title' => 'Test Blog'];

        global $template;
        $template = 'home';

        global $data;
        $data = [];

        $_SERVER['HTTP_HOST'] = 'localhost';
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
        global $template, $data;
        $template = null;
        $data     = [];
    }

    // -------------------------------------------------------------------------
    // the_opengraph — guard: only emits output for the 'status' template
    // -------------------------------------------------------------------------

    public function testOpenGraphOutputsNothingWhenTemplateIsHome(): void
    {
        global $template;
        $template = 'home';

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    public function testOpenGraphOutputsNothingWhenTemplateIsTag(): void
    {
        global $template;
        $template = 'tag';

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    public function testOpenGraphOutputsNothingWhenTemplateIsSearch(): void
    {
        global $template;
        $template = 'search';

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    // -------------------------------------------------------------------------
    // the_opengraph — output when template === 'status'
    // -------------------------------------------------------------------------

    public function testOpenGraphDoesNotOutputNameDescriptionTag(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->description = 'A test post description';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertStringNotContainsString('<meta name="description"', $output);
    }

    public function testOpenGraphOutputsOgDescriptionWhenTemplateIsStatus(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->description = 'My OG description';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertStringContainsString('og:description', $output);
    }

    public function testOpenGraphOutputsOgTypeArticle(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->description = 'Test description';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertStringContainsString('og:type', $output);
        $this->assertStringContainsString('article', $output);
    }

    public function testOpenGraphIncludesTitleTagsWhenBeanHasTitle(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->title       = 'My Post Title';
        $bean->description = 'Description here';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertStringContainsString('og:title', $output);
        $this->assertStringContainsString('My Post Title', $output);
    }

    public function testOpenGraphIncludesTwitterCardTag(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->description = 'Twitter description';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertStringContainsString('twitter:card', $output);
    }

    public function testOpenGraphEscapesDescriptionContent(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->description = 'Description with <script>alert(1)</script>';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        $output = ob_get_clean();

        $this->assertStringNotContainsString('<script>', $output);
    }

    // -------------------------------------------------------------------------
    // the_meta_description
    // -------------------------------------------------------------------------

    public function testMetaDescriptionOutputsNameDescriptionForStatusTemplate(): void
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->description = 'Hello world post';
        $bean->created     = date('Y-m-d H:i:s');
        $bean->updated     = date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_meta_description();
        $output = ob_get_clean();

        $this->assertStringContainsString('<meta name="description"', $output);
        $this->assertStringContainsString('Hello world post', $output);
    }

    public function testMetaDescriptionOutputsSiteDescriptionForHomeTemplate(): void
    {
        global $template, $config;
        $template = 'home';
        $config['site_description'] = 'A personal microblog';

        ob_start();
        the_meta_description();
        $output = ob_get_clean();

        $this->assertStringContainsString('<meta name="description"', $output);
        $this->assertStringContainsString('A personal microblog', $output);
    }

    public function testMetaDescriptionOutputsNothingWhenNoDescriptionAvailable(): void
    {
        global $template, $config;
        $template = 'home';
        unset($config['site_description']);

        ob_start();
        the_meta_description();
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    public function testMetaDescriptionEscapesContent(): void
    {
        global $template, $config;
        $template = 'home';
        $config['site_description'] = 'A blog with <script>bad</script>';

        ob_start();
        the_meta_description();
        $output = ob_get_clean();

        $this->assertStringNotContainsString('<script>', $output);
    }

    // -------------------------------------------------------------------------
    // the_indieauth_metadata
    // -------------------------------------------------------------------------

    public function testIndieauthMetadataOutputsTheLinkTagWhenConfigured(): void
    {
        global $config;
        $config['indieauth_metadata'] = 'https://indiekey.id/.well-known/oauth-authorization-server/s/abc123';

        ob_start();
        the_indieauth_metadata();
        $output = ob_get_clean();

        $this->assertStringContainsString(
            '<link rel="indieauth-metadata" href="https://indiekey.id/.well-known/oauth-authorization-server/s/abc123">',
            $output
        );
    }

    public function testIndieauthMetadataOutputsNothingWhenUnsetOrEmpty(): void
    {
        global $config;

        ob_start();
        the_indieauth_metadata();
        $unset = ob_get_clean();

        $config['indieauth_metadata'] = '';
        ob_start();
        the_indieauth_metadata();
        $empty = ob_get_clean();

        $this->assertSame('', $unset);
        $this->assertSame('', $empty);
    }

    public function testIndieauthMetadataEscapesTheUrl(): void
    {
        global $config;
        $config['indieauth_metadata'] = 'https://example.com/m"><script>bad</script>';

        ob_start();
        the_indieauth_metadata();
        $output = ob_get_clean();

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

        ob_start();
        the_indieauth_metadata();
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    public function testIndieauthMetadataOutputsNothingWithoutTheMicropubModule(): void
    {
        global $config;
        $config['indieauth_metadata'] = 'https://indiekey.id/.well-known/oauth-authorization-server/s/abc123';
        \Lamb\Hooks\reset('theme.indieauth_metadata');

        ob_start();
        the_indieauth_metadata();

        $this->assertSame('', ob_get_clean());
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

    // -------------------------------------------------------------------------
    // the_opengraph — embed image selection: post image → web-root default → shipped
    // -------------------------------------------------------------------------

    public function testOpenGraphUsesFirstEmbeddedPostImage(): void
    {
        $url = 'http://localhost/assets/2024/06/example.webp';
        $output = $this->renderStatus([
            'transformed' => '<p>Hi</p>'
                . '<img src="' . $url . '" alt="x">'
                . '<img src="http://localhost/assets/2024/06/second.webp">',
        ]);

        $this->assertStringContainsString('property="og:image" content="' . $url . '"', $output);
        $this->assertStringContainsString('property="twitter:image" content="' . $url . '"', $output);
        $this->assertStringContainsString('content="summary_large_image"', $output);
        $this->assertStringNotContainsString('og-image-lamb.webp', $output);
    }

    public function testOpenGraphAbsolutisesRootRelativeEmbeddedImage(): void
    {
        // Uploaded/pasted images are stored root-relative ("/assets/..."). OG and
        // Twitter scrapers require an absolute URL, so the embedded image must be
        // absolutised or the social card image is broken.
        $output = $this->renderStatus([
            'transformed' => '<p>Hi</p><img src="/assets/2026/06/abc.webp" alt="pasted-1-0.png">',
        ]);

        $this->assertStringContainsString(
            'property="og:image" content="' . ROOT_URL . '/assets/2026/06/abc.webp"',
            $output
        );
        $this->assertStringContainsString(
            'property="twitter:image" content="' . ROOT_URL . '/assets/2026/06/abc.webp"',
            $output
        );
        $this->assertStringNotContainsString('content="/assets', $output);
    }

    public function testOpenGraphUsesWebRootOgImageConventionWhenPostHasNoImage(): void
    {
        $webRoot = $this->resetWebRoot();
        // A real 1x1 PNG so getimagesize() can read its dimensions/type.
        file_put_contents(
            $webRoot . '/og-image.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=')
        );

        $output = $this->renderStatus(['transformed' => '<p>No image here</p>']);

        @unlink($webRoot . '/og-image.png');

        $this->assertStringContainsString(ROOT_URL . '/og-image.png', $output);
        $this->assertStringNotContainsString('/images/og-image-lamb.webp', $output);
        $this->assertStringContainsString('og:image:width', $output);
        $this->assertStringContainsString('image/png', $output);
    }

    public function testOpenGraphFallsBackToShippedDefaultWhenNoConvention(): void
    {
        $this->resetWebRoot();

        $output = $this->renderStatus(['transformed' => '<p>Just text, no image</p>']);

        $this->assertStringContainsString(ROOT_URL . '/images/og-image-lamb.webp', $output);
        $this->assertStringContainsString('content="summary"', $output);
    }

    /**
     * Ensures ROOT_DIR points at a (temp) web root and clears any og-image.* convention
     * files from it. ROOT_DIR is a process-wide constant that other unit tests may have
     * already pointed at their own temp dir, so we operate on the actual ROOT_DIR rather
     * than assume our define() wins.
     */
    private function resetWebRoot(): string
    {
        if (!defined('ROOT_DIR')) {
            define('ROOT_DIR', sys_get_temp_dir() . '/lamb_og_test_' . getmypid());
        }
        $dir = ROOT_DIR;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        foreach (['png', 'jpg', 'jpeg', 'webp', 'gif'] as $ext) {
            @unlink($dir . '/og-image.' . $ext);
        }
        return $dir;
    }

    // -------------------------------------------------------------------------
    // og_local_path — a body-supplied src must not escape the web root
    // -------------------------------------------------------------------------

    public function testOgLocalPathRefusesAnImageOutsideTheWebRoot(): void
    {
        // The src is the first <img> in a post's rendered body, and the body is
        // not always the author's: a subscribed feed's item description reaches
        // here as Markdown, so `![](/../../secret.png)` is remote input. Sizing
        // it published the existence, pixel size and MIME type of a file
        // outside the web root into the page's og:image meta tags.
        $webRoot = $this->resetWebRoot();
        file_put_contents($webRoot . '/og-image.png', $this->onePixelPng());

        $outside = sys_get_temp_dir() . '/lamb_og_outside_' . getmypid() . '.png';
        file_put_contents($outside, $this->onePixelPng());
        // Enough `..` segments to climb out of ROOT_DIR wherever it points.
        $climb = str_repeat('/..', substr_count(trim(str_replace('\\', '/', (string) realpath(ROOT_DIR)), '/'), '/') + 1);

        try {
            // Positive control: a file genuinely inside the web root still resolves.
            $this->assertNotNull(og_local_path(ROOT_URL . '/og-image.png'));
            $this->assertNotSame([], image_dimensions(ROOT_URL . '/og-image.png'));

            // The same file, reached by climbing out of the root, does not.
            $this->assertSame($outside, realpath($outside));
            $this->assertNull(og_local_path(ROOT_URL . $climb . $outside));
            $this->assertSame([], image_dimensions(ROOT_URL . $climb . $outside));
            // The root-relative spelling (no ROOT_URL prefix) is the same path.
            $this->assertNull(og_local_path($climb . $outside));
        } finally {
            @unlink($webRoot . '/og-image.png');
            @unlink($outside);
        }
    }

    /** A real 1x1 PNG, so getimagesize() can read its dimensions and type. */
    private function onePixelPng(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        );
    }

    // -------------------------------------------------------------------------
    // the_opengraph — published/modified times map to the right columns
    // -------------------------------------------------------------------------

    public function testOpenGraphMapsPublishedAndModifiedTimesToTheirColumns(): void
    {
        // Asserted together, against distinct dates, so a swap of the two
        // properties cannot satisfy either assertion.
        $output = $this->renderStatus([
            'created' => '2024-01-02 03:04:05',
            'updated' => '2025-06-07 08:09:10',
        ]);

        $this->assertStringContainsString(
            '<meta property="og:published_time" content="2024-01-02 03:04:05"/>',
            $output
        );
        $this->assertStringContainsString(
            '<meta property="og:modified_time" content="2025-06-07 08:09:10"/>',
            $output
        );
    }

    /**
     * Renders the_opengraph() for a status post and returns the emitted markup.
     *
     * @param array $fields Post bean fields (transformed, title, description, created, updated).
     */
    private function renderStatus(array $fields = []): string
    {
        global $template, $data;
        $template = 'status';

        $bean              = R::dispense('post');
        $bean->title       = $fields['title'] ?? 'Image Post';
        $bean->description = $fields['description'] ?? 'A description';
        $bean->transformed = $fields['transformed'] ?? '';
        $bean->created     = $fields['created'] ?? date('Y-m-d H:i:s');
        $bean->updated     = $fields['updated'] ?? date('Y-m-d H:i:s');
        R::store($bean);
        $data = ['posts' => [$bean]];

        ob_start();
        the_opengraph();
        return ob_get_clean();
    }
}
