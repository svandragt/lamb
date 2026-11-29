<?php

/**
 * The Micropub module's settings and the IndieAuth discovery it advertises on
 * every page. Loaded on every request, unlike micropub.php.
 */

namespace Lamb\Micropub;

use function Lamb\Theme\escape;

use const Lamb\Config\SETTING_SECTION;
use const ROOT_URL;

/**
 * The IndieAuth server Micropub clients sign in with, unless `authorization_endpoint` names another.
 */
const DEFAULT_AUTHORIZATION_ENDPOINT = 'https://indieauth.com/auth';

/**
 * The IndieAuth server that verifies Micropub tokens, unless `token_endpoint` names another.
 */
const DEFAULT_TOKEN_ENDPOINT = 'https://tokens.indieauth.com/token';

/**
 * Where module.php registers settings_fields(): after the default priority, so
 * the IndieWeb fieldset follows the feed reader's on /settings.
 */
const SETTINGS_PRIORITY = 20;

/**
 * The `settings.fields` callback: the IndieAuth endpoints, the optional
 * IndieAuth metadata URL and the `[syndicate_to]` targets.
 *
 * @param array<string, array<string, mixed>> $fields The settings declared so far.
 * @return array<string, array<string, mixed>>
 */
function settings_fields(array $fields): array
{
    $authorization = DEFAULT_AUTHORIZATION_ENDPOINT;
    $token = DEFAULT_TOKEN_ENDPOINT;

    return [
        ...$fields,
        'authorization_endpoint' => [
            'group' => 'IndieWeb',
            'label' => 'Authorization endpoint',
            'help' => 'The IndieAuth server Micropub clients sign in with. Leave empty for the default.',
            'inputmode' => 'url',
            'placeholder' => $authorization,
            'ini' => <<<INI
                ;; IndieAuth endpoints used for Micropub discovery. Override to use your own server.
                authorization_endpoint = {$authorization}
                INI,
        ],
        'token_endpoint' => [
            'group' => 'IndieWeb',
            'label' => 'Token endpoint',
            'help' => 'The IndieAuth server that verifies Micropub tokens. Leave empty for the default.',
            'inputmode' => 'url',
            'placeholder' => $token,
            'ini' => "token_endpoint = {$token}",
        ],
        'indieauth_metadata' => [
            'group' => 'IndieWeb',
            'label' => 'IndieAuth metadata',
            'help' => 'The metadata URL your IndieAuth server gives you, for example IndieKey. Leave empty if your server does not use one.',
            'inputmode' => 'url',
            'ini' => <<<'INI'
                ;; The metadata URL your IndieAuth server gives you, for servers that use one
                ;; (IndieKey does). Lamb publishes it as a <link rel="indieauth-metadata"> tag.
                ;indieauth_metadata = https://indiekey.id/.well-known/oauth-authorization-server/s/SITE_ID
                INI,
        ],
        'syndicate_to' => [
            'type' => SETTING_SECTION,
            'group' => 'IndieWeb',
            'label' => 'Syndication targets',
            'help' => 'Shown to Micropub clients. One per line, written as <code>profile URL = name</code>, for example <code>https://mastodon.social/@you = Mastodon</code>.',
            'ini' => <<<'INI'
                ;; Add POSSE syndication targets shown to Micropub clients (e.g. Quill).
                ;; Format: <uid>=<name>  where uid is the profile URL of the target silo.
                ;https://bsky.app/profile/yourusername = Bluesky
                ;https://mastodon.social/@yourusername = Mastodon
                INI,
        ],
    ];
}

/**
 * The configured IndieAuth endpoints, falling back to the defaults for a value
 * that is not an absolute http(s) URL: it reaches a `Link` header and an href,
 * where a `javascript:` URL, a stray `>` or a line break would do harm.
 *
 * @param array<string, mixed> $config The effective configuration.
 * @return array{authorization_endpoint: string, token_endpoint: string}
 */
function indieauth_endpoints(array $config): array
{
    $configured = static fn(string $key, string $default): string =>
        is_string($config[$key] ?? null)
        && \Lamb\Http\is_valid_http_url($config[$key])
        && strpbrk($config[$key], "<> \t\r\n\"") === false ? $config[$key] : $default;

    return [
        'authorization_endpoint' => $configured('authorization_endpoint', DEFAULT_AUTHORIZATION_ENDPOINT),
        'token_endpoint' => $configured('token_endpoint', DEFAULT_TOKEN_ENDPOINT),
    ];
}

/**
 * The `http.link_headers` callback: the IndieAuth endpoints and the Micropub endpoint.
 *
 * @param list<string> $links The `Link:` header values so far.
 * @return list<string>
 */
function add_link_headers(array $links): array
{
    global $config;

    foreach (indieauth_endpoints($config ?? []) as $rel => $url) {
        $links[] = '<' . $url . '>; rel="' . $rel . '"';
    }
    $links[] = '<' . ROOT_URL . '/micropub>; rel="micropub"';

    return $links;
}

/**
 * The `theme.head` callback: the same endpoints as <link> tags, and the
 * `indieauth_metadata` link when it is set.
 *
 * @return void
 */
function the_discovery_links(): void
{
    global $config;

    foreach (indieauth_endpoints($config ?? []) as $rel => $url) {
        echo '<link rel="' . $rel . '" href="' . escape($url) . '">' . "\n";
    }
    echo indieauth_metadata_link('');
    echo '<link rel="micropub" href="' . escape(ROOT_URL . '/micropub') . '">' . "\n";
}

/**
 * The `theme.indieauth_metadata` callback: <link rel="indieauth-metadata"> for
 * the `indieauth_metadata` setting, appended to $html. Nothing when the setting
 * is unset, empty or not an absolute http(s) URL.
 *
 * IndieAuth servers such as IndieKey read this link from the home page to
 * confirm the domain belongs to your account there.
 *
 * @param string $html The tags other callbacks returned, usually ''.
 * @return string $html, followed by the link when the setting is usable.
 */
function indieauth_metadata_link(string $html): string
{
    global $config;

    $url = (string) ($config['indieauth_metadata'] ?? '');
    if (!\Lamb\Http\is_valid_http_url($url)) {
        return $html;
    }

    return $html . sprintf('<link rel="indieauth-metadata" href="%s">' . PHP_EOL, escape($url));
}
