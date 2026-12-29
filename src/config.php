<?php

namespace Lamb\Config;

use RedBeanPHP\R;

use function Lamb\get_option;
use function Lamb\set_option;

/**
 * Returns the default INI configuration text: core's settings, then each module's
 * (see module_settings()), then core's sections, then each module's.
 *
 * A first boot stores this text, and compose_config() parses it as both the
 * defaults and the shape schema, so a module's settings default and parse the
 * same way core's do while the module is installed.
 *
 * @return string The default INI configuration text.
 */
function get_default_ini_text(): string
{
    $settings = [DEFAULT_INI_SETTINGS];
    $sections = [DEFAULT_INI_SECTIONS];
    foreach (module_settings() as $key => $setting) {
        if ($setting['type'] === SETTING_SECTION) {
            // Always written, even with no entries: an empty `[header]` is what
            // makes the key a section in the shape schema (is_config_section()).
            $sections[] = rtrim("[{$key}]\n" . $setting['ini']);
        } elseif ($setting['ini'] !== '') {
            $settings[] = $setting['ini'];
        }
    }

    return implode("\n\n", [...$settings, ...$sections]);
}

/**
 * Core's single-value settings in the default INI, written before every section.
 */
const DEFAULT_INI_SETTINGS = <<<'INI'
;; Theme used to render the site. Bundled themes: 2026 (default, "Notes"), base.
;; Custom themes live in src/themes/<name>/ and only need to override the parts they change.
theme = 2026

;; Author email in feed
;author_email = you@example.com

;; Author name in feed
;author_name = Your Name

;; Title of the site, in html and feed views
site_title = My Microblog

;; The canonical URL of your site, e.g. https://example.com (no trailing slash).
;; Set this if you use Micropub: it is how Lamb tells that an IndieAuth token was
;; issued for your identity rather than someone else's, so the endpoint refuses
;; every token while it is unset. It also pins the absolute URLs in feeds and
;; social embeds to your real domain instead of whatever host the request claimed.
;; The LAMB_SITE_URL environment variable overrides this value.
;site_url = https://example.com

;; Short description of the site, used as the meta description on listing pages.
;site_description = A personal microblog

;; Your timezone, used for post dates and scheduling (the server is often UTC).
;; Use a name from https://www.php.net/manual/en/timezones.php.
timezone = UTC

;; A public OPML list of the feeds you follow, e.g. the one your feed reader publishes.
;; Lamb copies it during scheduled tasks (/_cron) and serves the copy at
;; /.well-known/following.opml for SocialSpec apps (https://followspec.org/).
;following_url = https://reader.example/following/your-token.opml
INI;

/**
 * Core's sections in the default INI, written after every single-value setting.
 */
const DEFAULT_INI_SECTIONS = <<<'INI'
[menu_items]
;; Add <label>=<url> entries here where URL is either:
;;   - Slugs of an existing post, which is then hidden in the feed and the timeline (
;About Me = about
;;   - Root relative links which can be used to signpost important functionality such as tags, feeds etc.
;Subscribe = /feed
;;   - Full URLs to external sites
;Source = https://github.com/svandragt/lamb
Home = /
Feed = /feed

[footer_items]
;; Add <label>=<url> entries here for the site footer. Same format as [menu_items],
;; including that a slug hides its post from the timeline and the feeds.
;; Useful for secondary navigation: privacy policy, colophon, social links, etc.
;Privacy = /privacy

[me]
;; Add rel="me" identity links for IndieAuth verification.
;; Each entry is <label>=<url>. Links appear as <link rel="me"> in the HTML head.
;Github = https://github.com/yourusername
;Email = mailto:you@example.com

[redirections]
;; Add 301 redirects for old URL path segments.
;; Format: <old-slug> = <destination>
;; Destination can be a root-relative URL, a bare slug, or a full external URL.
;old-post = /new-post
INI;

/**
 * Parses INI text with warnings suppressed, returning [] when unparseable.
 *
 * The tolerant counterpart to validate_ini(): readers treat broken INI as
 * empty config rather than surfacing errors, so a bad edit can't take the
 * site down between save and fix.
 *
 * @param string $ini_text The raw INI text.
 * @return array<string, mixed> The parsed sections/keys, or [] on failure.
 */
function parse_ini_safe(string $ini_text): array
{
    return @parse_ini_string($ini_text, true, INI_SCANNER_RAW) ?: [];
}

/**
 * Loads the configuration settings.
 *
 * @return array<string, mixed> The configuration settings.
 */
function load(): array
{
    return compose_config(get_ini_text(), get_default_ini_text());
}

/**
 * Merges stored config over the seeded defaults to produce the effective config.
 *
 * The seeded INI (`get_default_ini_text()`) is the single source of truth for the
 * real defaults (timezone, and the modules' feeds_draft and IndieAuth endpoints),
 * so they no longer live in a parallel hardcoded array. Precedence (lowest to highest): seeded
 * defaults → stored config. An unset author_name or author_email is an empty
 * string rather than a placeholder, and author_name is trimmed, so themes can
 * read both keys directly.
 *
 * @param string $stored_ini  The raw stored INI text.
 * @param string $default_ini The seeded default INI text.
 * @return array<string, mixed> The effective configuration.
 */
function compose_config(string $stored_ini, string $default_ini): array
{
    $defaults = parse_ini_safe($default_ini);
    $config = normalize_config(parse_ini_safe($stored_ini), $defaults);

    // Theme is intentionally not defaulted here. An install without an explicit
    // theme falls back to the base theme in Theme\resolve_theme() (index.php);
    // inheriting the seeded theme here instead would silently re-theme
    // existing sites.
    unset($defaults['theme']);

    $config = array_merge(['author_name' => '', 'author_email' => ''], $defaults, $config);
    $config['author_name'] = author_name($config);

    return $config;
}

/**
 * Returns the configured author name, trimmed, or '' when there is none.
 *
 * A whitespace-only name counts as unset, so every reader (feeds, page
 * metadata, the h-card, the vCard) falls back or leaves the author out in the
 * same cases.
 *
 * @param array<string, mixed> $config The effective configuration.
 * @return string The author name, or ''.
 */
function author_name(array $config): string
{
    return trim((string) ($config['author_name'] ?? ''));
}

/**
 * Returns the name to publish for the author: the author name, else the site
 * title, else the host of the canonical site URL. The host comes from canonical_site_url(),
 * never from the request's Host header (ROOT_URL), which a client chooses and a cache could keep.
 *
 * Compares with `!== ''` rather than testing truthiness, so an author named "0"
 * is kept. Feeds name the same author, and the Atom feed needs one.
 *
 * @param array<string, mixed> $config The effective configuration.
 * @return string The author name, the trimmed site title, the host of the site URL, or ''.
 */
function author_display_name(array $config): string
{
    foreach ([author_name($config), trim((string) ($config['site_title'] ?? ''))] as $name) {
        if ($name !== '') {
            return $name;
        }
    }

    return (string) parse_url((string) canonical_site_url($config), PHP_URL_HOST);
}

/**
 * The settings Lamb 0.17 removed, each with what replaces it.
 *
 * The replacement text is the one in the "Removed settings" table of
 * docs/site-configuration.md (a test keeps the two in step). form_to_ini() drops
 * every key listed here, and removed_setting_warnings() reports the ones that
 * were in use.
 */
const REMOVED_SETTINGS = [
    'posts_per_page' => 'None. Lamb uses 10 posts per page.',
    '404_fallback' => 'Add a `[redirections]` entry for each old address you still want to forward.',
    'preconnect' => 'None. Lamb adds preconnect hints for the sites your posts load images and video from.',
    'micropub_debug' => 'Set the `LAMB_MICROPUB_DEBUG` environment variable.',
    'experimental_features' => 'Pass `--experimental` to `bin/lamb import <source> <path>`.',
];

/**
 * Returns true when the named config key holds a section rather than a value.
 *
 * A key is a section when the seeded defaults parse it as an array, so every
 * `[header]` in get_default_ini_text() counts, even when all its entries are
 * commented out.
 *
 * @param string $key The config key.
 * @param array<string, mixed> $defaults The parsed seeded defaults.
 * @return bool
 */
function is_config_section(string $key, array $defaults): bool
{
    return is_array($defaults[$key] ?? null);
}

/**
 * Returns true when the named config key is one of Lamb's single-value settings.
 *
 * A section the author invents is neither this nor a section Lamb defines.
 *
 * @param string $key The config key.
 * @param array<string, mixed> $defaults The parsed seeded defaults.
 * @return bool
 */
function is_scalar_setting(string $key, array $defaults): bool
{
    return in_array($key, settings_form_scalars(), true)
        || (isset($defaults[$key]) && !is_array($defaults[$key]));
}

/**
 * Coerces the parsed INI into the shapes its readers assume.
 *
 * `parse_ini_string()` is called with sections enabled, so the author picks
 * each key's PHP type by how they write it, and the two spellings are only one
 * bracket apart:
 *
 *   [site_title]        a scalar setting arrives as an array
 *   feeds = <url>       a section arrives as a string
 *   Home[] = /          a section entry arrives as a nested array
 *
 * None of the ~50 consumers expect the other shape. Most of them fatal on it —
 * `escape()`, `wrap_title()` and `str_starts_with()` all take a `string`, so a
 * `[site_title]` header 500s every HTML page, including `/settings`, which is
 * the page the author would use to undo it. The quieter cases are worse: a
 * wrongly-shaped `feeds_draft` made `filter_var()` return false and silently
 * published third-party feed items that should have been held for review.
 *
 * Rather than guard 50 call sites, normalise once here, on the way out of the
 * parser. The seeded defaults declare each documented key's shape, so they are
 * also the schema: a key the defaults hold as an array is a section, anything
 * else is a scalar setting. There is a third category: a section the author or
 * a theme owns, which is any other array and is kept for themes to read. A
 * value of the wrong shape is dropped, which in
 * compose_config() means the seeded default applies — the same
 * fall-back-to-something-renderable stance parse_ini_safe() takes for INI that
 * does not parse at all. Keys the defaults do not mention (the author's own)
 * keep their value: a section is filtered to scalar entries.
 *
 * @param array<string, mixed> $config   The parsed stored config.
 * @param array<string, mixed> $defaults The parsed seeded defaults, used as the shape schema.
 * @return array<string, mixed> The config with every value in its expected shape.
 */
function normalize_config(array $config, array $defaults): array
{
    $normalized = [];

    foreach ($config as $key => $value) {
        $is_section = is_config_section((string) $key, $defaults)
            || (is_array($value) && !is_scalar_setting((string) $key, $defaults));
        if ($is_section) {
            $normalized[$key] = normalize_config_section($value);
            continue;
        }

        // A single-value setting written as a section has no meaning to any
        // consumer, so drop it and let the default stand.
        if (is_array($value)) {
            continue;
        }

        $normalized[$key] = (string) $value;
    }

    return $normalized;
}

/**
 * Reduces a config section to the `label => string` map its readers iterate.
 *
 * A section is only ever consumed as flat label/value pairs — menu links, feed
 * URLs, redirect targets, rel="me" links. A repeated key (`Home[] = /`) nests
 * an array under the label, which then reaches `str_starts_with()` or
 * `escape()` as an array and throws; there is no sensible single value to
 * recover from it, so the entry is dropped and its siblings still render.
 *
 * @param mixed $section The raw parsed section value.
 * @return array<string, string> The section as flat label/value pairs.
 */
function normalize_config_section(mixed $section): array
{
    if (!is_array($section)) {
        return [];
    }

    $normalized = [];
    foreach ($section as $label => $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $normalized[(string) $label] = (string) $value;
    }

    return $normalized;
}

/**
 * Returns the site's explicitly configured canonical URL, or null when unset.
 *
 * Everything else the app knows about its own address is derived from the
 * client-supplied Host header, which an attacker can set at will (see
 * Lamb\Http\request_root_url()). This is the one value the author states
 * deliberately, so it is the only one safe to make a security decision against —
 * notably the IndieAuth `me` comparison that decides whether a Micropub bearer
 * token was issued for *this* site.
 *
 * Read from LAMB_SITE_URL in the environment first (so a deployment can pin it
 * without touching the database), then the `site_url` key in the settings INI.
 * The value is normalised to `scheme://host[:port]` with no trailing slash, and
 * rejected unless it is an absolute http(s) URL with a host.
 *
 * @param array<string, mixed> $config The loaded configuration.
 * @return string|null The canonical site URL, or null when not configured or unusable.
 */
function canonical_site_url(array $config): ?string
{
    return normalize_site_url((string) (getenv('LAMB_SITE_URL') ?: ($config['site_url'] ?? '')));
}

/**
 * Normalises a site URL to `scheme://host[:port]`, or null when it is unusable.
 *
 * The check canonical_site_url() applies to the configured value, kept apart
 * from the environment lookup so the settings form can validate what the
 * author typed even when LAMB_SITE_URL overrides it.
 *
 * @param string $candidate The URL as written.
 * @return string|null The normalised URL, or null unless it is an absolute http(s) URL with a host.
 */
function normalize_site_url(string $candidate): ?string
{
    $candidate = trim($candidate);
    if ($candidate === '') {
        return null;
    }

    $parts = parse_url($candidate);
    if ($parts === false || empty($parts['host'])) {
        return null;
    }
    $scheme = strtolower($parts['scheme'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    $port = isset($parts['port']) ? ':' . $parts['port'] : '';

    return $scheme . '://' . strtolower($parts['host']) . $port;
}

/**
 * Applies the author's configured timezone as the default for all date handling.
 *
 * The server clock is often UTC while the author lives elsewhere; setting the
 * timezone here makes scheduling, "now", post dates, and human times all use the
 * author's wall clock. Falls back to UTC when the configured value is missing or
 * not a recognised timezone identifier.
 *
 * @param array<string, mixed> $config The loaded configuration.
 * @return string The timezone identifier that was applied.
 */
function apply_timezone(array $config): string
{
    $timezone = $config['timezone'] ?? 'UTC';
    if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
        $timezone = 'UTC';
    }
    date_default_timezone_set($timezone);

    return $timezone;
}

/**
 * Retrieves the raw INI text from the database or bootstraps it if not present.
 *
 * @return string The raw INI configuration text.
 */
function get_ini_text(): string
{
    $option = get_option('site_config_ini', '');
    if ($option->id > 0) {
        return $option->value;
    }

    // Bootstrap from the built-in defaults; the author edits from there at
    // /settings.
    $ini_text = get_default_ini_text();
    save_ini_text($ini_text);

    return $ini_text;
}

/**
 * Saves the raw INI configuration text to the database.
 *
 * @param string $ini_text The INI configuration text to save.
 *
 * @return void
 */
function save_ini_text(string $ini_text): void
{
    // Valid UTF-8, like a post body (see Lamb\normalize_utf8): a stray byte
    // pasted into a setting reaches json_encode() through the JSON feed and the
    // export manifest, and json_encode() refuses the whole document over it.
    $ini_text = \Lamb\normalize_utf8($ini_text);
    $option = get_option('site_config_ini', '');
    // Stamp the edit time so conditional-GET validators invalidate cached pages
    // immediately on a settings change (see Response\latest_content_timestamp).
    // Advance the timestamp monotonically: two saves landing in the same
    // wall-clock second must still move it forward, otherwise the composite
    // ETag is unchanged and anonymous clients are served a stale 304 (#279).
    $previous = !empty($option->updated) ? (strtotime($option->updated) ?: 0) : 0;
    $option->updated = date('Y-m-d H:i:s', max(time(), $previous + 1));
    set_option($option, $ini_text);
}

/**
 * Returns the Unix timestamp of the last config edit, or 0 if config was never saved.
 *
 * Used to fold config changes into the cache validator so editing settings
 * (title, menu, theme, …) invalidates anonymous cached pages right away.
 *
 * @return int
 */
function config_modified_timestamp(): int
{
    $option = get_option('site_config_ini', '');
    if ($option->id === 0 || empty($option->updated)) {
        return 0;
    }
    return strtotime($option->updated) ?: 0;
}

/**
 * Validates the syntax of the given INI text.
 *
 * @param string $ini_text The INI configuration text to validate.
 *
 * @return array{valid: bool, error: ?string} The validation result.
 */
function validate_ini(string $ini_text): array
{
    set_error_handler(function ($errno, $errstr) {
        throw new \Exception($errstr);
    });

    try {
        $parsed = parse_ini_string($ini_text, true, INI_SCANNER_RAW);
        if ($parsed === false) {
            return ['valid' => false, 'error' => 'Invalid INI syntax.'];
        }
        return ['valid' => true, 'error' => null];
    } catch (\Exception $e) {
        return ['valid' => false, 'error' => $e->getMessage()];
    } finally {
        restore_error_handler();
    }
}

/**
 * Describes the settings normalize_config() will ignore, in the author's terms.
 *
 * The normalisation is deliberately quiet at render time — a wrongly-shaped
 * value falls back to its default rather than taking the site down. But quiet
 * at *save* time would mean typing a setting, being told "Settings saved
 * successfully", and watching it have no effect with nothing to explain why.
 * This is the "communicate failure" half: the settings handler flashes these
 * alongside the success message.
 *
 * Only shape is reported. Whether a value is a usable timezone, URL or theme
 * name is each reader's business and each already has its own fallback.
 *
 * The one exception is a path in `site_url` (see site_url_warning), because that
 * value has no fallback the author can observe — it is silently narrowed and the
 * damage surfaces somewhere else entirely, as a Micropub endpoint refusing every
 * token.
 *
 * @param string $ini_text The raw INI text as the author submitted it.
 * @return list<string> Human-readable warnings, empty when every value fits.
 */
function shape_warnings(string $ini_text): array
{
    $defaults = parse_ini_safe(get_default_ini_text());
    $warnings = [];

    $parsed = parse_ini_safe($ini_text);
    $site_url = $parsed['site_url'] ?? null;
    if (is_scalar($site_url)) {
        $site_url_warning = site_url_warning((string) $site_url);
        if ($site_url_warning !== null) {
            $warnings[] = $site_url_warning;
        }
    }

    foreach ($parsed as $key => $value) {
        $expects_section = is_config_section((string) $key, $defaults);

        if ($expects_section && !is_array($value)) {
            $warnings[] = "`{$key}` is a list of entries: write it as a `[{$key}]` section. "
                . 'The single value was ignored.';
            continue;
        }

        if (!is_array($value)) {
            continue;
        }

        foreach ($value as $label => $entry) {
            if (!is_scalar($entry)) {
                $warnings[] = "`{$label}` appears more than once in `[{$key}]`, "
                    . 'which makes it a list. The entry was ignored.';
            }
        }
    }

    return $warnings;
}

/**
 * Reports the removed settings the stored INI still uses, and what replaces them.
 *
 * The settings form drops every REMOVED_SETTINGS key on save, so this reports
 * each one once, on the save that drops it. It is given the stored INI because
 * the submitted one no longer has them. Only a setting that changed something is
 * reported: the INI seeded before 0.17 holds `posts_per_page = 10`,
 * `experimental_features = false` and an empty `[preconnect]`, so every install
 * has those and a notice would greet authors who never set them.
 *
 * @param string $stored_ini The INI text stored before the save.
 * @return list<string> Human-readable notices, empty when no removed setting was in use.
 */
function removed_setting_warnings(string $stored_ini): array
{
    $warnings = [];
    foreach (removed_settings_in_use($stored_ini) as $name => $replacement) {
        $warnings[] = "`{$name}` was removed, so saving the settings dropped it. Replacement: {$replacement}";
    }

    return $warnings;
}

/**
 * Lists the removed settings the stored INI still uses, with what replaces each.
 *
 * @param string $stored_ini The stored INI text.
 * @return array<string, string> Replacement text by setting name, `[preconnect]` for a section.
 */
function removed_settings_in_use(string $stored_ini): array
{
    $in_use = [];
    foreach (parse_ini_safe($stored_ini) as $key => $value) {
        if (isset(REMOVED_SETTINGS[$key]) && removed_setting_in_use((string) $key, $value)) {
            $in_use[is_array($value) ? "[{$key}]" : (string) $key] = REMOVED_SETTINGS[$key];
        }
    }

    return $in_use;
}

/**
 * Whether a removed setting's stored value changed anything while Lamb read it.
 *
 * @param string $key   A REMOVED_SETTINGS key.
 * @param mixed  $value The value parse_ini_safe() returned for it.
 * @return bool False for an empty section or a value that matches the default.
 */
function removed_setting_in_use(string $key, mixed $value): bool
{
    if (is_array($value)) {
        return $value !== [];
    }
    $text = trim((string) $value);

    return match ($key) {
        'posts_per_page' => $text !== '' && $text !== '10',
        'micropub_debug', 'experimental_features' => filter_var($text, FILTER_VALIDATE_BOOLEAN),
        // The old redirect only fired for a value that was a URL.
        '404_fallback' => filter_var($text, FILTER_VALIDATE_URL) !== false,
        default => $text !== '',
    };
}

/**
 * Warns when a configured site URL carries a path, or null when it is fine.
 *
 * Lamb serves from the root of a domain. canonical_site_url() narrows the
 * configured value to `scheme://host[:port]`, so a path is dropped — and because
 * that value is the author's IndieAuth identity, an install at
 * `https://example.com/blog` ends up comparing `https://example.com` against a
 * token issued for `https://example.com/blog`. Every Micropub token is refused
 * with `me_mismatch`, and nothing on the settings page suggests why (issue #580).
 *
 * A value canonical_site_url() cannot read at all is left alone: it already has
 * its own handling and its own message, and a second one here is noise.
 *
 * @param string $site_url The `site_url` value as the author wrote it.
 * @return string|null The warning, or null when the value has no path.
 */
function site_url_warning(string $site_url): ?string
{
    $site_url = trim($site_url);
    if ($site_url === '' || canonical_site_url(['site_url' => $site_url]) === null) {
        return null;
    }

    $path = trim((string) (parse_url($site_url, PHP_URL_PATH) ?? ''), '/');
    if ($path === '') {
        return null;
    }

    return "`site_url` has a path (`/{$path}`), and Lamb serves from the root of a domain. "
        . 'The path is ignored, so Micropub refuses every token: your identity is the whole '
        . "address including `/{$path}`, and Lamb compares tokens against the domain alone. "
        . 'Serve the site from its own domain or subdomain.';
}

/**
 * Core's single-value settings the /settings form owns, in the order they are written.
 * Modules add theirs through `settings.fields`; settings_form_fields() lists both.
 */
const SETTINGS_FORM_FIELDS = [
    'site_title',
    'site_url',
    'site_description',
    'timezone',
    'theme',
    'author_name',
    'author_email',
    'following_url',
    'fediverse_alias',
    'fediverse_account',
];

/**
 * Core's sections the /settings form owns, each posted as one textarea of `label = value` lines.
 * Modules add theirs through `settings.fields`; settings_form_sections() lists both.
 *
 * Every other section in the stored INI (an author's own) is carried over
 * untouched by form_to_ini().
 */
const SETTINGS_FORM_SECTIONS = [
    'menu_items',
    'footer_items',
    'me',
    'redirections',
];

/**
 * The name of the posted array that holds the active theme's settings fields, keyed by field.
 */
const THEME_SETTINGS_FIELD = 'theme_settings';

/**
 * What theme_settings() returns for a theme that declares no fields.
 */
const NO_THEME_SETTINGS = ['section' => '', 'fields' => [], 'error' => ''];

/** A module setting shown as a one-line text field. */
const SETTING_TEXT = 'text';

/** A module setting shown as a checkbox, stored as `true` or `false`. */
const SETTING_CHECKBOX = 'checkbox';

/** A module section, shown as a textarea of `label = value` lines. */
const SETTING_SECTION = 'section';

/**
 * Names the settings form posts for itself, which no module setting may take.
 */
const SETTINGS_FORM_RESERVED = ['settings_form', 'action', 'csrf', 'fediverse_actor', THEME_SETTINGS_FIELD];

/**
 * Returns the settings modules declare through the `settings.fields` filter, by key, in the order declared.
 *
 * A module's settings exist only while the module is loaded: its `ini` text joins the default INI
 * (get_default_ini_text()), so it seeds a first boot and is the default and shape schema, and the
 * /settings form shows, validates and saves it like core's own. Stored values of a module that is
 * gone are kept, as an author's own keys are (form_to_ini()), so they return with the module.
 *
 * A declaration is skipped, and logged, when its key is not lower-case letters, digits and
 * underscores starting with a letter, when core owns the key (see is_core_setting()), or when its
 * type is unknown. A declaration whose `ini` text could not be merged safely keeps its field but
 * seeds nothing (see module_ini_fits()). The filter is fired safely, so a callback that throws or
 * returns a non-array is skipped.
 *
 * @return array<string, array{type: string, label: string, help: string, group: string, ini: string, placeholder: string, inputmode: string, rows: int}>
 *     Each setting: its type (SETTING_TEXT, SETTING_CHECKBOX or SETTING_SECTION), form label, help
 *     HTML, the /settings fieldset legend it shows under, its default INI text, and the text field's
 *     placeholder and inputmode or the textarea's rows.
 */
function module_settings(): array
{
    $declared = \Lamb\Hooks\apply_filters_safely('settings.fields', [], 'is_array');
    $settings = [];
    foreach ($declared as $key => $field) {
        $setting = is_array($field) ? module_setting((string) $key, $field) : null;
        if ($setting === null) {
            error_log(sprintf('settings.fields: the declaration of `%s` was skipped.', $key));
            continue;
        }
        $settings[(string) $key] = $setting;
    }

    return $settings;
}

/**
 * Shapes one `settings.fields` declaration, as module_settings() describes.
 *
 * @param string               $key   The setting's INI key.
 * @param array<mixed, mixed>  $field The declaration.
 * @return array{type: string, label: string, help: string, group: string, ini: string, placeholder: string, inputmode: string, rows: int}|null
 *     The setting, or null when it cannot be used.
 */
function module_setting(string $key, array $field): ?array
{
    $type = $field['type'] ?? SETTING_TEXT;
    $usable = preg_match('/^[a-z][a-z0-9_]*$/', $key) === 1
        && !is_core_setting($key)
        && in_array($type, [SETTING_TEXT, SETTING_CHECKBOX, SETTING_SECTION], true);
    if (!$usable) {
        return null;
    }

    $text = static fn(string $name): string => is_scalar($field[$name] ?? null) ? (string) $field[$name] : '';
    $ini = trim($text('ini'), "\r\n");
    if (!module_ini_fits($key, $type, $ini)) {
        error_log(sprintf('settings.fields: the default INI of `%s` sets something else, so it was left out.', $key));
        $ini = '';
    }

    return [
        'type' => $type,
        'label' => $text('label') !== '' ? $text('label') : $key,
        'help' => $text('help'),
        'group' => $text('group') !== '' ? $text('group') : 'Modules',
        'ini' => $ini,
        'placeholder' => $text('placeholder'),
        'inputmode' => $text('inputmode'),
        'rows' => is_int($field['rows'] ?? null) ? max(1, $field['rows']) : 3,
    ];
}

/**
 * Whether core owns a settings key, so no module may declare it: core's form fields and sections,
 * the form's own posted names, the removed settings, and the `theme_` prefix of theme sections.
 *
 * @param string $key The setting's INI key.
 * @return bool
 */
function is_core_setting(string $key): bool
{
    return in_array($key, [...SETTINGS_FORM_FIELDS, ...SETTINGS_FORM_SECTIONS, ...SETTINGS_FORM_RESERVED], true)
        || isset(REMOVED_SETTINGS[$key])
        || str_starts_with($key, 'theme_');
}

/**
 * Whether a module setting's default INI text can join the default INI without changing anything
 * else in it: it parses, and sets only its own key (a single value for a text field or checkbox,
 * plain `label = value` entries for a section, whose `[key]` header core writes).
 *
 * @param string $key  The setting's INI key.
 * @param string $type SETTING_TEXT, SETTING_CHECKBOX or SETTING_SECTION.
 * @param string $ini  The declared INI text.
 * @return bool
 */
function module_ini_fits(string $key, string $type, string $ini): bool
{
    if ($type === SETTING_SECTION) {
        $parsed = @parse_ini_string("[{$key}]\n{$ini}", true, INI_SCANNER_RAW);

        return is_array($parsed) && array_keys($parsed) === [$key] && array_filter($parsed[$key], 'is_array') === [];
    }

    $parsed = @parse_ini_string($ini, true, INI_SCANNER_RAW);

    return is_array($parsed) && array_diff_key($parsed, [$key => true]) === [] && !is_array($parsed[$key] ?? null);
}

/**
 * The keys of the module settings of one type, in the order declared.
 *
 * @param string $type SETTING_TEXT, SETTING_CHECKBOX or SETTING_SECTION.
 * @return list<string>
 */
function module_setting_keys(string $type): array
{
    $keys = [];
    foreach (module_settings() as $key => $setting) {
        if ($setting['type'] === $type) {
            $keys[] = (string) $key;
        }
    }

    return $keys;
}

/**
 * The single-value text settings the /settings form owns: core's, then the modules'.
 *
 * @return list<string>
 */
function settings_form_fields(): array
{
    return [...SETTINGS_FORM_FIELDS, ...module_setting_keys(SETTING_TEXT)];
}

/**
 * The checkbox settings the /settings form owns. Only modules declare them.
 *
 * @return list<string>
 */
function settings_form_checkboxes(): array
{
    return module_setting_keys(SETTING_CHECKBOX);
}

/**
 * Every single-value setting the /settings form owns: its text fields and its checkboxes.
 *
 * @return list<string>
 */
function settings_form_scalars(): array
{
    return [...settings_form_fields(), ...settings_form_checkboxes()];
}

/**
 * The sections the /settings form owns: core's, then the modules'.
 *
 * @return list<string>
 */
function settings_form_sections(): array
{
    return [...SETTINGS_FORM_SECTIONS, ...module_setting_keys(SETTING_SECTION)];
}

/**
 * Returns the settings fields a theme declares in its `settings.php`.
 *
 * The file returns an array of field key => `['label' => …, 'default' => …]`. The label
 * names the field on the /settings Theme tab, and the default is what the theme falls back to
 * when the field is empty, shown as the placeholder. A missing label is the key, a missing
 * default is empty, and an entry that is not an array, or whose key cannot be an INI key
 * (see is_ini_label()), is skipped. A theme without the file, or one whose file returns
 * something other than an array, declares no fields.
 *
 * A file that throws or does not parse also declares no fields, and `error` says so, because
 * /settings is the way back from a broken theme and has to keep working. The file runs once
 * per request: a second `require` of one that declares a function would be a fatal error.
 *
 * @param string $theme_dir The theme directory, such as THEME_DIR. '' means no theme.
 * @return array{section: string, fields: array<string, array{label: string, default: string}>, error: string}
 *     The `[theme_<name>]` section the values are stored under, the fields in declared order, and
 *     a message naming the file when it could not be loaded, otherwise ''.
 */
function theme_settings(string $theme_dir): array
{
    static $loaded = [];

    $file = rtrim($theme_dir, '/') . '/settings.php';
    if ($theme_dir === '' || !is_file($file)) {
        return NO_THEME_SETTINGS;
    }

    return $loaded[$file] ??= read_theme_settings($file);
}

/**
 * Loads a theme's `settings.php` and shapes what it returns, as theme_settings() describes.
 *
 * @param string $file The path of the theme's `settings.php`.
 * @return array{section: string, fields: array<string, array{label: string, default: string}>, error: string}
 */
function read_theme_settings(string $file): array
{
    $theme = basename(dirname($file));

    try {
        $declared = require $file;
    } catch (\Throwable $e) {
        return [
            ...NO_THEME_SETTINGS,
            'error' => "`themes/{$theme}/settings.php` could not be loaded, so the Theme tab is hidden: {$e->getMessage()}",
        ];
    }
    if (!is_array($declared)) {
        return NO_THEME_SETTINGS;
    }

    $fields = [];
    foreach ($declared as $key => $field) {
        if (!is_array($field) || !is_ini_label((string) $key)) {
            continue;
        }
        $label = is_scalar($field['label'] ?? null) ? (string) $field['label'] : '';
        $fields[(string) $key] = [
            'label' => $label !== '' ? $label : (string) $key,
            'default' => is_scalar($field['default'] ?? null) ? (string) $field['default'] : '',
        ];
    }

    return ['section' => 'theme_' . $theme, 'fields' => $fields, 'error' => ''];
}

/**
 * Returns the posted values of the active theme's settings fields.
 *
 * @param array<string, mixed> $post The submitted form fields.
 * @return array<string, mixed> The values keyed by field, or [] when the post carries none.
 */
function posted_theme_values(array $post): array
{
    $values = $post[THEME_SETTINGS_FIELD] ?? null;

    return is_array($values) ? $values : [];
}

/**
 * @param array<string, mixed> $post Validated settings form.
 * @param string $stored_ini Settings before this edit.
 * @param callable|null $fetch Replaces the guarded HTTP client in tests.
 * @return string|null The actor URL, an empty string when disabled or null if discovery failed.
 */
function discover_actor(array $post, string $stored_ini, ?callable $fetch = null): ?string
{
    $account = settings_form_value($post, 'fediverse_account');
    if ($account === '') {
        return '';
    }
    $stored = parse_ini_safe($stored_ini);
    $actor = $stored['fediverse_actor'] ?? null;
    $previous = $stored['fediverse_account'] ?? null;
    $handle = ltrim($account, '@');
    $same_account = is_string($previous) && strcasecmp(ltrim($previous, '@'), $handle) === 0;
    if ($same_account && valid_actor_url($actor)) {
        return $actor;
    }

    $subject = 'acct:' . $handle;
    $domain = substr(strrchr($account, '@') ?: '', 1);
    $url = 'https://' . $domain . '/.well-known/webfinger?resource=' . rawurlencode($subject);
    $fetch ??= \Lamb\Http\fetch_guarded(...);
    $result = $fetch($url, [
        'headers' => ['Accept: application/jrd+json, application/json'],
        'https_only' => true,
        'timeout' => 5,
        'max_bytes' => 65536,
    ]);
    if (($result['status'] ?? null) !== 200) {
        return null;
    }
    $doc = json_decode($result['body'], true);
    $returned = $doc['subject'] ?? null;
    if (!is_string($returned) || strcasecmp($returned, $subject) !== 0 || !is_array($doc['links'] ?? null)) {
        return null;
    }
    foreach ($doc['links'] as $link) {
        $href = $link['href'] ?? null;
        $is_actor = ($link['rel'] ?? null) === 'self'
            && in_array($link['type'] ?? null, [
                'application/activity+json',
                'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
            ], true);
        if ($is_actor && valid_actor_url($href)) {
            return $href;
        }
    }
    return null;
}

/**
 * @param mixed $url The self link from the provider or stored settings.
 * @return bool Whether the link is an HTTPS URL without credentials.
 * @phpstan-assert-if-true string $url
 */
function valid_actor_url(mixed $url): bool
{
    return is_string($url) && str_starts_with($url, 'https://')
        && filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_USER) === null;
}

/**
 * Builds the stored INI text from the settings form fields.
 *
 * Storage stays one INI blob, so existing installs need no migration. The form
 * owns the keys in settings_form_scalars() and settings_form_sections(), core's
 * and the loaded modules': they are rebuilt from the post, and a checkbox is
 * written `true` or `false`. Every other key and section in the current INI
 * (an author's own keys, and those of a module that is not loaded) is carried
 * over unchanged, so
 * saving the form cannot drop a setting it does not show, except the
 * REMOVED_SETTINGS, which nothing reads any more. Comments in the
 * current INI are not kept. An empty text field is left out so the default
 * applies; an owned section is always written, because an absent `[menu_items]`
 * brings back the default menu while an empty one means no menu.
 *
 * The active theme's `[theme_<name>]` section is rebuilt from the post for the declared fields the
 * post carries. Other themes' sections, keys the theme no longer declares, and declared keys the
 * post lacks keep their stored value, so a post without the theme fields leaves the section as stored.
 *
 * Call settings_form_errors() first: lines it reports as malformed are skipped here.
 *
 * @param array<string, mixed> $post        The submitted form fields.
 * @param string               $current_ini The INI text currently stored.
 * @param array{section: string, fields: array<string, array{label: string, default: string}>} $theme_settings
 *     What theme_settings() returned for the active theme.
 * @return string The INI text to store.
 * @throws \InvalidArgumentException When a posted value spans lines (settings_form_errors() reports it).
 */
function form_to_ini(
    array $post,
    string $current_ini,
    array $theme_settings = NO_THEME_SETTINGS,
    string $actor = ''
): string {
    $values = [];
    foreach (settings_form_fields() as $key) {
        $value = settings_form_value($post, $key);
        if ($value !== '') {
            $values[$key] = $value;
        }
    }
    foreach (settings_form_checkboxes() as $key) {
        $values[$key] = array_key_exists($key, $post) ? 'true' : 'false';
    }

    $sections = [];
    foreach (settings_form_sections() as $name) {
        $sections[$name] = parse_section_text(settings_form_value($post, $name, false))['entries'];
    }

    if ($actor !== '') {
        $values['fediverse_actor'] = $actor;
    }
    $owned = ['fediverse_actor', ...settings_form_scalars(), ...array_keys($sections)];
    foreach (parse_ini_safe($current_ini) as $key => $value) {
        if (in_array((string) $key, $owned, true) || isset(REMOVED_SETTINGS[$key])) {
            continue;
        }
        if (is_array($value)) {
            // A repeated label (`Home[] = /`) nests an array; readers drop it
            // anyway (see normalize_config_section), so it is not carried over.
            $sections[$key] = array_filter($value, 'is_string');
            continue;
        }
        $values[$key] = (string) $value;
    }

    $typed = posted_theme_values($post);
    $posted_fields = array_intersect_key($theme_settings['fields'], $typed);
    if ($posted_fields !== []) {
        $entries = [];
        foreach (array_keys($posted_fields) as $key) {
            $value = settings_form_value($typed, (string) $key);
            if ($value !== '') {
                $entries[$key] = $value;
            }
        }
        $stored = $sections[$theme_settings['section']] ?? [];
        $sections[$theme_settings['section']] = $entries + array_diff_key($stored, $posted_fields);
    }

    return write_ini($values, $sections);
}

/**
 * Lists what stops the settings form being saved, in the author's terms.
 *
 * Site title, site URL and author name are required: the author name is what
 * feeds and page metadata name as the author. The site URL must pass the check
 * canonical_site_url() applies. A section line that cannot be read, or a value
 * that would not survive the INI file, is reported with the section and line.
 *
 * The stored INI is checked too: form_to_ini() carries over what it holds, and
 * INI that does not parse has nothing to carry, so saving over it would silently
 * drop every setting the form does not show. Comments-only or empty INI parses
 * fine and is not refused.
 *
 * A value of the active theme's settings fields must fit on one line too, and is reported by its label.
 *
 * @param array<string, mixed> $post        The submitted form fields.
 * @param string               $current_ini The INI text currently stored.
 * @param array{section: string, fields: array<string, array{label: string, default: string}>} $theme_settings
 *     What theme_settings() returned for the active theme.
 * @return list<string> Human-readable errors, empty when the form can be saved.
 */
function settings_form_errors(array $post, string $current_ini = '', array $theme_settings = NO_THEME_SETTINGS): array
{
    $errors = [];

    if (@parse_ini_string($current_ini, true, INI_SCANNER_RAW) === false) {
        $errors[] = "The settings stored on this site can't be read, so saving this form would lose them. "
            . 'Fix the stored settings first, or reset them to the defaults.';
    }

    $required = ['site_title' => 'Site title', 'site_url' => 'Site URL', 'author_name' => 'Author name'];
    foreach ($required as $key => $label) {
        if (settings_form_value($post, $key) === '') {
            $errors[] = "{$label} is required.";
        }
    }

    $site_url = settings_form_value($post, 'site_url');
    if ($site_url !== '' && normalize_site_url($site_url) === null) {
        $errors[] = 'Site URL must be a full web address, such as https://example.com.';
    }

    $alias = settings_form_value($post, 'fediverse_alias');
    $account = settings_form_value($post, 'fediverse_account');
    if ($alias !== '' || $account !== '') {
        $host = parse_url((string) canonical_site_url(['site_url' => $site_url]), PHP_URL_HOST);
        $invalid = !preg_match('/^[a-z0-9_.-]+$/iD', $alias)
            || !preg_match('/^@?[a-z0-9_.-]+@([^@]+)$/iD', $account, $match)
            || !filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
        if ($invalid) {
            $errors[] = 'Enter a Fediverse alias such as alex and a Fediverse account such as @writer@social.example, or clear both.';
        } elseif (strcasecmp(ltrim($account, '@'), $alias . '@' . $host) === 0) {
            $errors[] = 'The Fediverse account must differ from the alias.';
        }
    }

    foreach (settings_form_fields() as $key) {
        if (preg_match('/[\r\n\0]/', settings_form_value($post, $key)) === 1) {
            $errors[] = "`{$key}` must fit on one line.";
        }
    }

    foreach (settings_form_sections() as $name) {
        foreach (parse_section_text(settings_form_value($post, $name, false))['errors'] as $error) {
            $errors[] = "`[{$name}]` {$error}";
        }
    }

    $typed = posted_theme_values($post);
    foreach ($theme_settings['fields'] as $key => $field) {
        if (preg_match('/[\r\n\0]/', settings_form_value($typed, (string) $key)) === 1) {
            $errors[] = "{$field['label']} must fit on one line.";
        }
    }

    return $errors;
}

/**
 * Returns the values the /settings form shows.
 *
 * They come from the stored INI, not from load(): the effective config also
 * holds the seeded defaults, and a form prefilled with those would save them as
 * the author's own. A field the stored INI lacks is
 * empty, except `timezone` (UTC, as apply_timezone() falls back to) and a
 * module's checkbox, which takes its value in the default INI (`feeds_draft`
 * is on). `theme` is returned as stored: the template resolves an unset one to
 * the theme in use. Keys the form does not own are not offered.
 *
 * Fields in $posted, a refused submission (see respond_settings()), replace the
 * stored ones, even when posted empty. A submission without a checkbox means
 * the box was unchecked.
 *
 * The active theme's fields follow the same rule, from its `[theme_<name>]` section: one that was
 * never set is empty, and the theme's default applies (the form shows it as a placeholder, and a
 * save leaves it out).
 *
 * @param string               $stored_ini     The INI text currently stored.
 * @param array<string, mixed> $posted         The refused submission, or [] to show the stored settings.
 * @param array{section: string, fields: array<string, array{label: string, default: string}>} $theme_settings
 *     What theme_settings() returned for the active theme.
 * @return array{fields: array<string, string>, checks: array<string, bool>, theme: array<string, string>} The
 *     text of every field and section textarea (one `label = value` line per entry), whether each checkbox
 *     is checked, and the text of every field the active theme declares.
 */
function settings_form_prefill(string $stored_ini, array $posted = [], array $theme_settings = NO_THEME_SETTINGS): array
{
    $stored = parse_ini_safe($stored_ini);
    $fields = [];

    foreach (settings_form_fields() as $key) {
        $fields[$key] = array_key_exists($key, $posted)
            ? settings_form_value($posted, $key)
            : (is_scalar($stored[$key] ?? null) ? trim((string) $stored[$key]) : '');
    }
    if (!in_array($fields['timezone'], \DateTimeZone::listIdentifiers(), true)) {
        $fields['timezone'] = 'UTC';
    }

    foreach (settings_form_sections() as $name) {
        if (array_key_exists($name, $posted)) {
            $fields[$name] = settings_form_value($posted, $name, false);
            continue;
        }
        $lines = [];
        foreach (normalize_config_section($stored[$name] ?? null) as $label => $value) {
            $lines[] = "{$label} = {$value}";
        }
        $fields[$name] = implode("\n", $lines);
    }

    $theme = [];
    $typed = posted_theme_values($posted);
    $theme_stored = normalize_config_section($stored[$theme_settings['section']] ?? null);
    foreach (array_keys($theme_settings['fields']) as $key) {
        $theme[$key] = array_key_exists($key, $typed)
            ? settings_form_value($typed, (string) $key)
            : trim($theme_stored[$key] ?? '');
    }

    $checks = [];
    $checkboxes = settings_form_checkboxes();
    $defaults = $checkboxes === [] ? [] : parse_ini_safe(get_default_ini_text());
    foreach ($checkboxes as $key) {
        $value = is_scalar($stored[$key] ?? null) ? $stored[$key] : ($defaults[$key] ?? false);
        $checks[$key] = $posted === []
            ? is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN)
            : array_key_exists($key, $posted);
    }

    return [
        'fields' => $fields,
        'checks' => $checks,
        'theme' => $theme,
    ];
}

/**
 * Reads a posted form field as text, treating a missing or array value as empty.
 *
 * A section textarea is read untrimmed, so the line numbers in its errors
 * count from the first line the author sees.
 *
 * @param array<string, mixed> $post The submitted form fields.
 * @param string               $key  The field name.
 * @param bool                 $trim Whether to trim surrounding whitespace.
 * @return string The value.
 */
function settings_form_value(array $post, string $key, bool $trim = true): string
{
    $value = \Lamb\Http\request_string($post[$key] ?? null) ?? '';

    return $trim ? trim($value) : $value;
}

/**
 * Parses a section textarea of `label = value` lines into ordered entries.
 *
 * Blank lines and `;` comment lines are skipped, and the line splits at its
 * first `=`, so a value may contain more of them (`/search?q=a`). A line is
 * reported, and left out of the entries, when it has no `=`, no label, a label
 * already used above it, a label the INI file cannot hold (a `[`, `"`, `&`
 * and so on, which would fail to parse or turn the entry into a list), or a
 * NUL byte.
 *
 * @param string $text The textarea content.
 * @return array{entries: array<string, string>, errors: list<string>} The entries in order, and one
 *     error per rejected line, each starting with its 1-based line number.
 */
function parse_section_text(string $text): array
{
    $entries = [];
    $errors = [];

    foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === ';') {
            continue;
        }

        $number = $index + 1;
        if (str_contains($line, "\0")) {
            $errors[] = "line {$number}: it contains a NUL byte, which cannot be saved.";
            continue;
        }

        $split = strpos($line, '=');
        if ($split === false) {
            $errors[] = "line {$number}: `{$line}` needs a label, an `=` and a value, like `label = value`.";
            continue;
        }

        $label = trim(substr($line, 0, $split));
        if ($label === '') {
            $errors[] = "line {$number}: there is no label before the `=`.";
        } elseif (!is_ini_label($label)) {
            $errors[] = "line {$number}: `{$label}` cannot be used as a label.";
        } elseif (array_key_exists($label, $entries)) {
            $errors[] = "line {$number}: `{$label}` appears more than once.";
        } else {
            $entries[$label] = trim(substr($line, $split + 1));
        }
    }

    return ['entries' => $entries, 'errors' => $errors];
}

/**
 * Returns true when the INI file can hold the text as a key and read it back unchanged.
 *
 * A `[`, `"`, `&` or `=` cannot be a key, and neither can a word the parser reads as a
 * value (`yes`, `no`, `on`, `off`, `true`, `false`, `null`, `none`).
 *
 * @param string $label The key or label.
 * @return bool
 */
function is_ini_label(string $label): bool
{
    return parse_ini_safe("[s]\n{$label} = x\n") === ['s' => [$label => 'x']];
}

/**
 * Writes settings as INI text that parse_ini_safe() reads back exactly.
 *
 * Single values come first, then one `[section]` block per section, empty
 * ones included. A value is wrapped in double quotes when the INI_SCANNER_RAW
 * parser would otherwise misread it: leading or trailing space, an empty value,
 * or a `;`, `=`, `"`, `[` or `]` in it. The raw parser has no escape for a line
 * break, so a value or label containing one is refused.
 *
 * @param array<string, string>                $values   The single-value settings.
 * @param array<string, array<string, string>> $sections The sections, as label => value entries.
 * @return string The INI text.
 * @throws \InvalidArgumentException When a key, label or value contains a line break or NUL.
 */
function write_ini(array $values, array $sections): string
{
    $lines = [];
    foreach ($values as $key => $value) {
        $lines[] = ini_line((string) $key, $value);
    }
    foreach ($sections as $name => $entries) {
        if ($lines !== []) {
            $lines[] = '';
        }
        $lines[] = "[{$name}]";
        foreach ($entries as $label => $value) {
            $lines[] = ini_line((string) $label, $value);
        }
    }

    return implode("\n", $lines) . "\n";
}

/**
 * Writes one `key = value` INI line, quoting the value when the raw parser needs it.
 *
 * @param string $key   The key or label.
 * @param string $value The value.
 * @return string The line, without a line break.
 * @throws \InvalidArgumentException When the key or value contains a line break or NUL.
 */
function ini_line(string $key, string $value): string
{
    if (preg_match('/[\r\n\0]/', $key . $value) === 1) {
        throw new \InvalidArgumentException("The setting `{$key}` cannot be saved: it contains a line break.");
    }

    $needs_quotes = $value === '' || $value !== trim($value) || preg_match('/[;"=\[\]]/', $value) === 1;

    return $key . ' = ' . ($needs_quotes ? '"' . $value . '"' : $value);
}

/**
 * Retrieves a list of slugs derived from menu and footer items that should be excluded from the timeline.
 *
 * @return list<string> An array of slugs to exclude.
 */
function get_menu_slugs(): array
{
    global $config;

    $items = [...array_values($config['menu_items'] ?? []), ...array_values($config['footer_items'] ?? [])];
    $slugs = [];

    foreach ($items as $value) {
        // "The home link must never match slugs."
        if ($value === '/') {
            continue;
        }

        // If it starts with a slash, we take the part after it.
        if (str_starts_with($value, '/')) {
            $slug = trim($value, '/');
            if ($slug !== '') {
                $slugs[] = $slug;
            }
            continue;
        }

        // Otherwise, if it's not a full URL, we treat it as a slug.
        if (!filter_var($value, FILTER_VALIDATE_URL)) {
            $slugs[] = (string) $value;
        }
    }

    return array_values(array_unique($slugs));
}

/**
 * Checks if a given menu item exists in the configuration array.
 *
 * @param string $slug The menu item slug to check.
 *
 * @return bool Returns true if the menu item exists in the configuration array, false otherwise.
 */
function is_menu_item(string $slug): bool
{
    return in_array($slug, get_menu_slugs(), true);
}
