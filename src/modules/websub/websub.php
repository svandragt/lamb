<?php

/** @noinspection PhpUnused */

namespace Lamb\Websub;

use RedBeanPHP\OODBBean;
use RedBeanPHP\R;

use function Lamb\get_option;
use function Lamb\is_notifiable;
use function Lamb\is_scheduled;
use function Lamb\notifiable_clause;
use function Lamb\set_option;

use const Lamb\SQL_PUBLISHED;
use const ROOT_URL;

/**
 * Option key holding the wall-clock time of the last scheduled-publish sweep.
 */
const SCHEDULED_PUBLISH_WATERMARK = 'websub_last_scheduled_publish';

/**
 * Seconds before a hub ping is abandoned. Pings run in the publish request,
 * so this is kept short to avoid a dead hub holding up the redirect.
 */
const WEBSUB_PING_TIMEOUT = 2;

/**
 * The `settings.fields` callback: the `websub_hubs` setting.
 *
 * @param array<string, array<string, mixed>> $fields The settings declared so far.
 * @return array<string, array<string, mixed>>
 */
function settings_fields(array $fields): array
{
    return [
        ...$fields,
        'websub_hubs' => [
            'group' => 'Feeds',
            'label' => 'WebSub hubs',
            'help' => 'Optional. Hubs that push new posts to feed subscribers. Separate several with commas.',
            'ini' => <<<'INI'
                ;; WebSub hubs used to push new posts to feed subscribers in real time.
                ;; Hubs are advertised in the Atom and JSON feeds, and pinged when you publish.
                ;; Separate multiple hubs with commas.
                ;websub_hubs = https://hub.example.com/
                INI,
        ],
    ];
}

/**
 * The configured WebSub hub URLs.
 *
 * `websub_hubs` is a comma-separated list; most sites need just one. Entries that
 * are not absolute http(s) URLs are dropped, matching the filtering get_feeds()
 * applies to feed sources: without it a stray value goes straight to the fetcher,
 * which would happily open any scheme PHP has a stream wrapper for (`file://`,
 * `php://…`) on the author's behalf.
 *
 * @param array<string, mixed>|null $config Config array; defaults to the global config.
 * @return list<string>
 */
function hub_urls(?array $config = null): array
{
    if ($config === null) {
        global $config;
    }
    $value = (string) (($config ?? [])['websub_hubs'] ?? '');

    $hubs = array_map('trim', explode(',', $value));
    return array_values(array_filter($hubs, fn($hub) => \Lamb\Http\is_valid_http_url($hub)));
}

/**
 * Notify the configured hubs that the site's feeds have new content.
 *
 * Sends one `hub.mode=publish` ping per hub per feed URL (Atom and JSON).
 * A no-op when no hub is configured. Fire-and-forget: WebSub is best-effort,
 * subscribers fall back to polling if a ping is missed. The sender is
 * injectable for testing; in production it defaults to {@see send_ping}.
 *
 * @param array<string, mixed>|null $config Config array; defaults to the global config.
 * @param callable|null $sender fn(string $hub, string $topic): void.
 * @return void
 */
function ping_hub(?array $config = null, ?callable $sender = null): void
{
    $sender ??= __NAMESPACE__ . '\\send_ping';

    foreach (hub_urls($config) as $hub) {
        foreach ([ROOT_URL . '/feed', ROOT_URL . '/feed.json'] as $topic) {
            $sender($hub, $topic);
        }
    }
}

/**
 * Ping the hub for a freshly saved post, if it is eligible.
 *
 * Skips what is_notifiable() refuses (drafts, ingested feed items) and future-dated scheduled posts — the
 * same eligibility rules as outbound webmentions.
 *
 * @param OODBBean      $bean   A stored post bean.
 * @param array<string, mixed>|null $config Config array; defaults to the global config.
 * @param callable|null $sender Injectable sender, see {@see ping_hub}.
 * @return void
 */
function ping_for_post(OODBBean $bean, ?array $config = null, ?callable $sender = null): void
{
    if (!$bean->id || !is_notifiable($bean)) {
        return;
    }
    if (is_scheduled($bean)) {
        return;
    }

    ping_hub($config, $sender);
}

/**
 * POST a publish notification to the hub.
 *
 * @param string $hub   The hub endpoint URL.
 * @param string $topic The feed URL that changed.
 * @return void
 */
function send_ping(string $hub, string $topic): void
{
    // Every outbound POST goes through fetch_guarded(): it refuses loopback/
    // private/link-local destinations and re-validates every redirect hop, so a
    // hub URL cannot aim the publish request at an internal service.
    \Lamb\Http\fetch_guarded($hub, [
        'method' => 'POST',
        'headers' => [
            'Content-Type: application/x-www-form-urlencoded',
            'User-Agent: Lamb-WebSub',
        ],
        'content' => http_build_query(['hub.mode' => 'publish', 'hub.url' => $topic]),
        'timeout' => WEBSUB_PING_TIMEOUT,
        'max_bytes' => 65536,
    ], 1);
}

/**
 * Ping the hub for scheduled posts whose publication time has arrived since the
 * last cron run. Intended to run from `/_cron`.
 *
 * ping_for_post() skips future-dated posts at save time, and a scheduled post
 * with no external links has no webmention queue row to piggyback on, so the
 * publication-time notification has to happen here. A watermark records the
 * wall-clock time of the previous sweep; a scheduled post that crossed from the
 * future into the past during the window pings the hub once (one ping covers
 * all crossings in the window, since the feed is the topic).
 *
 * Scheduled posts are distinguished from ordinary posts — which already pinged
 * at save time — by `created > updated`: their publish date is later than the
 * last save. The first sweep on an install records the watermark without
 * pinging, so a backlog of already-published posts is not swept into a single
 * catch-up ping.
 *
 * @param array<string, mixed>|null $config Config array; defaults to the global config.
 * @param callable|null $sender Injectable sender, see {@see ping_hub}.
 * @return int Number of scheduled posts found to have published this run.
 */
function ping_scheduled_publishes(?array $config = null, ?callable $sender = null): int
{
    $option = get_option(SCHEDULED_PUBLISH_WATERMARK, 0);
    $now    = time();

    if ((int) $option->id === 0) {
        set_option($option, $now);
        return 0;
    }

    $since   = date('Y-m-d H:i:s', (int) $option->value);
    $now_str = date('Y-m-d H:i:s', $now);

    $posts = R::find(
        'post',
        SQL_PUBLISHED
        . ' AND ' . notifiable_clause()
        . ' AND created > updated AND created > ? AND created <= ? ',
        [$since, $now_str]
    );

    $count = count($posts);
    if ($count > 0) {
        ping_hub($config, $sender);
    }

    set_option($option, $now);

    return $count;
}

/**
 * The /_cron line for the scheduled-post ping.
 *
 * Says nothing when no post went live or no hub is configured, because then no
 * hub was pinged.
 *
 * @param int          $count Scheduled posts that went live since the last run.
 * @param list<string> $hubs  The configured hub URLs.
 * @return string The line including its newline, or ''.
 */
function scheduled_ping_line(int $count, array $hubs): string
{
    if ($count === 0 || $hubs === []) {
        return '';
    }

    return sprintf('WebSub: pinged %d hub(s) for %d scheduled post(s) now published.', count($hubs), $count) . PHP_EOL;
}
