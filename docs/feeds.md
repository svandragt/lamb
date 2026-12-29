---
title: Feeds
parent: Sharing & discovery
---

# Feeds

Lamb publishes its content as both an [Atom](https://www.rfc-editor.org/rfc/rfc4287) feed and a [JSON Feed](https://www.jsonfeed.org/) (v1.1). Readers and indieweb tools can pick whichever format they prefer.

## Available endpoints

| Path | Format |
|------|--------|
| `/feed` | Atom |
| `/feed.json` | JSON Feed |
| `/tag/<tag>/feed` | Atom (single tag) |
| `/tag/<tag>/feed.json` | JSON Feed (single tag) |

Both formats are autodiscoverable via `<link rel="alternate">` tags in the HTML `<head>`, so a feed reader given the site URL will find them automatically.

Each post has a permanent UUID. For new posts, Lamb uses `urn:uuid:` followed by that UUID as the entry ID in both formats. For older posts, Lamb keeps the permalink from the upgrade as the entry ID. If you have no [configured site URL]({{ site.baseurl }}{% link site-configuration.md %}), Lamb saves the path and uses the host and scheme of the feed request. Set the site URL before upgrading if readers use more than one address. When you change a title or slug, the link can change while the ID stays the same. Readers that match entries by ID can then update the original entry.

## Titleless posts

Status-style posts without a title produce a feed entry with an empty `<title>` (Atom) or no `title` field at all (JSON Feed). This follows the [micro.blog convention](https://book.micro.blog/) so timeline-style readers can render them as short notes rather than empty-titled articles.

## Feed icon and logo

The Atom feed can advertise an avatar and a banner image. Feed readers such as
micro.blog render the icon as the feed's avatar in their timeline.

These are sourced by convention from the web root (next to `index.php`) — no
configuration is needed:

| File | Atom element | Aspect ratio ([RFC 4287](https://www.rfc-editor.org/rfc/rfc4287)) |
|------|--------------|------------------------------------------------------------------|
| `favicon.png` | `<icon>` | 1:1 — small square avatar ([§4.2.5](https://www.rfc-editor.org/rfc/rfc4287#section-4.2.5)) |
| `logo.png` | `<logo>` | 2:1 — twice as wide as tall ([§4.2.8](https://www.rfc-editor.org/rfc/rfc4287#section-4.2.8)) |

The RFC recommends these aspect ratios but does not mandate pixel sizes. Drop
either file into the `src/` directory (the web root). Each element is only
included when its file exists, so the feed never points at a missing image.

## Real-time push (WebSub)

Feed readers normally poll for changes. With [WebSub](https://www.w3.org/TR/websub/),
subscribers can instead be pushed new posts the moment you publish.

Enter one or more hubs, comma-separated, in the **WebSub hubs** field of the **Feeds** group on the
**Configuration** tab at `/settings` (see [site configuration]({{ site.baseurl }}{% link site-configuration.md %})),
for example `https://hub.example.com/`.

With a hub configured, Lamb:

* advertises it in the Atom feed (`<link rel="hub">`) and the JSON Feed (`hubs` field), so WebSub-aware readers subscribe automatically;
* pings the hub whenever a post is published or updated (from the web interface or via Micropub), so it fetches the updated `/feed` and `/feed.json` and pushes them to subscribers.

Any public hub works — the IndieWeb wiki keeps a
[list of hubs](https://indieweb.org/WebSub#Hubs) to choose from.
Drafts and cross-posted feed items do not trigger pings. A **scheduled** post
can't ping at save time (its publication time hasn't arrived yet), so the hub
is pinged for it on the next [`/_cron`]({{ site.baseurl }}{% link cron-scheduled-tasks.md %})
run after it goes live — keep `/_cron` on a schedule for timely real-time push of scheduled posts.

## Related

* [Export]({{ site.baseurl }}{% link export.md %}#the-manifest) describes how Lamb saves post IDs.
* [SocialSpec]({{ site.baseurl }}{% link socialspec.md %}) — profile, contact and following files that apps read alongside these feeds
* [Search Engines]({{ site.baseurl }}{% link search-engines.md %}) — `sitemap.xml` / `robots.txt`; webmaster tools can ingest these feeds too
* [Cross-posting From Feeds]({{ site.baseurl }}{% link cross-posting.md %}) — consuming external feeds into Lamb
* [Site Configuration]({{ site.baseurl }}{% link site-configuration.md %}) — the `websub_hubs` setting
* [Social Embeds]({{ site.baseurl }}{% link social-embeds.md %}) — the related `og-image.*` web-root convention for social preview cards
* [Themes]({{ site.baseurl }}{% link themes.md %}) — the feeds are rendered by Lamb, not a theme part, so a theme cannot override them
