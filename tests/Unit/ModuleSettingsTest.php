<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Config\compose_config;
use function Lamb\Network\feed_urls;
use function Lamb\Config\form_to_ini;
use function Lamb\Config\get_default_ini_text;
use function Lamb\Config\module_settings;
use function Lamb\Config\parse_ini_safe;
use function Lamb\Config\settings_form_checkboxes;
use function Lamb\Config\settings_form_errors;
use function Lamb\Config\settings_form_fields;
use function Lamb\Config\settings_form_prefill;
use function Lamb\Config\settings_form_sections;
use function Lamb\Config\shape_warnings;
use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\reset;

use const Lamb\Config\SETTING_CHECKBOX;
use const Lamb\Config\SETTING_SECTION;

/**
 * Settings a module declares through `settings.fields` (Config\module_settings()): they join the
 * default INI, the shape schema and the /settings form while the module is loaded, and the stored
 * values outlive it.
 */
class ModuleSettingsTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $hooks;

    protected function setUp(): void
    {
        $this->hooks = \hooks_snapshot();
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
    }

    /**
     * The default INI includes the defaults declared by the shipped modules.
     *
     * @group module-network
     * @group module-micropub
     * @group module-websub
     * @group module-standardsite
     */
    public function testTheShippedModulesSeedTheExpectedDefaults(): void
    {
        $this->assertEquals(
            [
                'theme' => '2026',
                'site_title' => 'My Microblog',
                'timezone' => 'UTC',
                'feeds_draft' => 'true',
                'standardsite_enabled' => 'false',
                'authorization_endpoint' => 'https://indieauth.com/auth',
                'token_endpoint' => 'https://tokens.indieauth.com/token',
                'menu_items' => ['Home' => '/', 'Feed' => '/feed'],
                'footer_items' => [],
                'me' => [],
                'redirections' => [],
                'feeds' => [],
                'syndicate_to' => [],
            ],
            parse_ini_safe(get_default_ini_text())
        );
        $this->assertStringContainsString(';websub_hubs = https://hub.example.com/', get_default_ini_text());
        $this->assertStringContainsString(';indieauth_metadata = ', get_default_ini_text());
    }

    /**
     * @group module-network
     * @group module-micropub
     * @group module-websub
     */
    public function testEachSettingMovedWithItsModule(): void
    {
        $owners = [];
        foreach (['network' => 'Lamb\Network\add_settings_fields', 'websub' => 'Lamb\Websub\settings_fields', 'micropub' => 'Lamb\Micropub\settings_fields'] as $module => $callback) {
            foreach (array_keys($callback([])) as $key) {
                $owners[$key] = $module;
            }
        }

        $this->assertSame([
            'feeds' => 'network',
            'feeds_draft' => 'network',
            'websub_hubs' => 'websub',
            'authorization_endpoint' => 'micropub',
            'token_endpoint' => 'micropub',
            'indieauth_metadata' => 'micropub',
            'syndicate_to' => 'micropub',
        ], $owners);
    }

    public function testWithoutTheModulesCoreSeedsOnlyItsOwnSettings(): void
    {
        reset('settings.fields');

        $defaults = parse_ini_safe(get_default_ini_text());

        foreach (['feeds', 'feeds_draft', 'websub_hubs', 'authorization_endpoint', 'token_endpoint', 'syndicate_to'] as $key) {
            $this->assertArrayNotHasKey($key, $defaults);
        }
        $this->assertSame([], module_settings());
        $this->assertNotContains('websub_hubs', settings_form_fields());
        $this->assertNotContains('feeds', settings_form_sections());
    }

    public function testAModuleTextSettingIsSeededSavedAndShown(): void
    {
        $this->declare(['example_url' => ['label' => 'Example', 'ini' => ";; An example.\nexample_url = https://default.example"]]);

        $default = get_default_ini_text();
        $this->assertSame('https://default.example', compose_config('', $default)['example_url']);
        // A single value written after a section header would belong to that section.
        $this->assertLessThan(strpos($default, '[menu_items]'), strpos($default, 'example_url ='));

        $this->assertContains('example_url', settings_form_fields());
        $this->assertSame('Stored', settings_form_prefill("example_url = Stored\n")['fields']['example_url']);
        $this->assertSame('Typed', parse_ini_safe(form_to_ini(['example_url' => 'Typed'], ''))['example_url']);
        $this->assertArrayNotHasKey('example_url', parse_ini_safe(form_to_ini(['example_url' => ''], '')));
        $this->assertContains('`example_url` must fit on one line.', settings_form_errors(['example_url' => "a\nb"]));
    }

    public function testAModuleSectionIsASectionEvenWithNoDefaultEntries(): void
    {
        $this->declare(['example_links' => ['type' => SETTING_SECTION]]);

        $this->assertStringEndsWith('[example_links]', get_default_ini_text());
        $this->assertContains('example_links', settings_form_sections());
        // The shape schema coerces a single value to an empty section, and says so on save.
        $this->assertSame([], compose_config("example_links = https://a.example\n", get_default_ini_text())['example_links']);
        $this->assertNotSame([], shape_warnings("example_links = https://a.example\n"));

        $saved = parse_ini_safe(form_to_ini(['example_links' => "a = https://a.example\n"], ''));
        $this->assertSame(['a' => 'https://a.example'], $saved['example_links']);
        $this->assertSame('a = https://a.example', settings_form_prefill("[example_links]\na = https://a.example\n")['fields']['example_links']);
    }

    /**
     * @dataProvider checkboxProvider
     * @param array<string, string> $posted
     */
    public function testAModuleCheckboxDefaultsFromItsIniAndSavesTrueOrFalse(string $default_ini, string $stored, array $posted, bool $checked): void
    {
        $this->declare(['example_on' => ['type' => SETTING_CHECKBOX, 'ini' => $default_ini]]);

        $this->assertSame(['example_on'], settings_form_checkboxes());
        $this->assertSame($checked, settings_form_prefill($stored, $posted)['checks']['example_on']);
    }

    /**
     * @return array<string, array{string, string, array<string, string>, bool}>
     */
    public static function checkboxProvider(): array
    {
        return [
            'unset takes the default, on' => ['example_on = true', '', [], true],
            'unset takes the default, off' => ['example_on = false', '', [], false],
            'no default is off' => ['', '', [], false],
            'stored wins' => ['example_on = true', "example_on = false\n", [], false],
            'posted wins' => ['example_on = false', "example_on = false\n", ['site_title' => 'x', 'example_on' => '1'], true],
            'posted without it is off' => ['example_on = true', '', ['site_title' => 'x'], false],
        ];
    }

    public function testACheckboxIsAlwaysWritten(): void
    {
        $this->declare(['example_on' => ['type' => SETTING_CHECKBOX]]);

        $this->assertSame('true', parse_ini_safe(form_to_ini(['example_on' => '1'], ''))['example_on']);
        $this->assertSame('false', parse_ini_safe(form_to_ini([], "example_on = true\n"))['example_on']);
    }

    /**
     * @dataProvider unusableProvider
     * @param array<mixed, mixed> $declared
     */
    public function testAnUnusableDeclarationIsSkipped(array $declared): void
    {
        $this->declare($declared);

        $this->assertSame([], module_settings());
    }

    /**
     * @return array<string, array{array<mixed, mixed>}>
     */
    public static function unusableProvider(): array
    {
        return [
            'a core setting' => [['site_title' => ['label' => 'Mine']]],
            'a core section' => [['menu_items' => ['type' => SETTING_SECTION]]],
            'a removed setting' => [['posts_per_page' => []]],
            'a name the form posts' => [['action' => []]],
            'a theme section' => [['theme_mine' => ['type' => SETTING_SECTION]]],
            'a key that is not a plain name' => [['Has Space' => []]],
            'a key with markup' => [['x"><b' => []]],
            'an unknown type' => [['example' => ['type' => 'radio']]],
            'not an array' => [['example' => 'text']],
        ];
    }

    /**
     * @dataProvider strayIniProvider
     */
    public function testDefaultIniThatSetsSomethingElseIsLeftOutButTheFieldStays(string $type, string $ini): void
    {
        $this->declare(['example' => ['type' => $type, 'ini' => $ini]]);

        $this->assertSame('', module_settings()['example']['ini']);
        $defaults = parse_ini_safe(get_default_ini_text());
        $this->assertArrayNotHasKey('site_title_hijack', $defaults);
        $this->assertSame('My Microblog', $defaults['site_title']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function strayIniProvider(): array
    {
        return [
            'another key' => ['text', "example = a\nsite_title_hijack = b"],
            'a section header' => ['text', "[site_title_hijack]\nx = y"],
            'a section header in a section' => [SETTING_SECTION, "a = b\n[site_title_hijack]"],
            'INI that does not parse' => ['text', "example = a\n[unclosed"],
        ];
    }

    /**
     * @group module-websub
     */
    public function testAThrowingCallbackLeavesTheOthersSettings(): void
    {
        $this->declare(['example' => []]);
        \register_module_settings();
        add_filter('settings.fields', static fn(array $fields): array => throw new \RuntimeException('broken module'));

        $this->assertArrayHasKey('example', module_settings());
        $this->assertArrayHasKey('websub_hubs', module_settings());
    }

    /**
     * Deleting a module must not lose what the author stored for it: the form carries its keys
     * over like the author's own, and they apply again once the module returns.
     */
    public function testAModulesStoredSettingsOutliveIt(): void
    {
        $stored = "site_title = Blog\nwebsub_hubs = https://hub.example/\nfeeds_draft = false\n\n"
            . "[feeds]\nreleases = https://example.com/releases.atom\n\n[syndicate_to]\nhttps://bsky.app/profile/ada = Bluesky\n";
        reset('settings.fields');

        $saved = parse_ini_safe(form_to_ini(['site_title' => 'Blog'], $stored));

        $this->assertSame('https://hub.example/', $saved['websub_hubs']);
        $this->assertSame('false', $saved['feeds_draft']);
        $this->assertSame(['releases' => 'https://example.com/releases.atom'], $saved['feeds']);
        $this->assertSame(['https://bsky.app/profile/ada' => 'Bluesky'], $saved['syndicate_to']);
    }

    /**
     * @group module-network
     */
    public function testAStoredFeedsSectionReadsBackWithoutTheSettingsDeclared(): void
    {
        reset('settings.fields');

        $config = compose_config("[feeds]\nreleases = https://example.com/releases.atom\n", get_default_ini_text());

        $this->assertSame(['releases' => 'https://example.com/releases.atom'], feed_urls($config));
    }

    /**
     * @group module-network
     */
    public function testFeedUrlsIgnoresASingleValueWithoutTheFeedReader(): void
    {
        reset('settings.fields');

        $config = compose_config("feeds = https://example.com/feed\n", get_default_ini_text());

        $this->assertSame([], feed_urls($config));
    }

    /**
     * Replaces the `settings.fields` callbacks with one that adds the given declarations.
     *
     * @param array<mixed, mixed> $declared
     * @return void
     */
    private function declare(array $declared): void
    {
        reset('settings.fields');
        add_filter('settings.fields', static fn(array $fields): array => $fields + $declared);
    }
}
