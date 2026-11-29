<?php

/**
 * The "Also on: …" links under a post that records `syndicated-to` targets,
 * labelled from the module's `[syndicate_to]` setting. Loaded on every
 * request, unlike micropub.php.
 */

namespace Lamb\Micropub;

use RedBeanPHP\OODBBean;

use function Lamb\Http\is_valid_http_url;
use function Lamb\Theme\escape;

/**
 * The `theme.after_entry_content` callback: prints the post's syndication links.
 *
 * @param OODBBean $bean The post bean.
 * @return void
 */
function the_syndication_links(OODBBean $bean): void
{
    echo syndication_links($bean);
}

/**
 * "Also on: <a u-syndication>" links for the post's `syndicated_to` targets.
 * A target named in `[syndicate_to]` shows that name, any other its host.
 *
 * @param OODBBean $bean The post bean.
 * @return string The links, or '' when the post records none.
 */
function syndication_links(OODBBean $bean): string
{
    $raw = (string) ($bean->syndicated_to ?? '');
    if ($raw === '') {
        return '';
    }
    global $config;
    // A config read without this module's settings schema leaves a stored `syndicate_to = x` a string.
    $targets = is_array($config['syndicate_to'] ?? null) ? $config['syndicate_to'] : [];
    $links = [];
    foreach (preg_split('/\s+/', trim($raw)) ?: [] as $uid) {
        // escape() doesn't cover URL schemes, and syndicated_to can be set by a
        // Micropub client holding just `create` scope. See theme/README.md
        // ("Escaping is per-context").
        if ($uid === '' || !is_valid_http_url($uid)) {
            continue;
        }
        $name = $targets[$uid] ?? (parse_url($uid, PHP_URL_HOST) ?: $uid);
        $links[] = '<a class="u-syndication" href="' . escape($uid) . '" rel="syndication">'
            . escape((string) $name) . '</a>';
    }
    if (empty($links)) {
        return '';
    }
    return '<small>Also on: ' . implode(', ', $links) . '</small>';
}
