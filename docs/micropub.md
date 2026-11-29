---
title: Micropub
parent: Sharing & discovery
---

# Micropub

Lamb supports the [Micropub](https://micropub.net/) protocol, allowing you to publish posts from any Micropub-compatible client app (e.g. iA Writer, Quill, or Indigenous).

## How it works

Lamb exposes a `/micropub` endpoint. Clients discover it via a `<link rel="micropub">` tag in your home page `<head>`. Authentication is handled via [IndieAuth](https://indieauth.com/), which verifies your identity by checking `rel="me"` links on your site.

## Setup

### 1. Set your site URL

Enter your canonical site URL, such as `https://example.com`, in the **Site URL** field of the **Site** group on the **Configuration** tab at `/settings`, then save.

Until it is set, the Micropub endpoint refuses every token. Give the domain on its own, with no path. [Site Configuration]({{ site.baseurl }}{% link site-configuration.md %}#site-url) explains why, and covers the `LAMB_SITE_URL` environment variable.

### 2. Add `rel="me"` identity links

IndieAuth verifies who you are by checking that your site links to your profiles and those profiles link back. Add each profile to the **Profile links** box at `/settings`:

```ini
Github = https://github.com/yourusername
Email = mailto:you@example.com
```

Each entry is rendered as a `<link rel="me">` tag in the HTML `<head>` — invisible to visitors but readable by IndieAuth. You can add as many entries as you like.

Make sure each linked profile (e.g. GitHub) has your site URL in its profile page so IndieAuth can verify the two-way link.

### 3. Configure your Micropub client

Point your client at your site URL. It will auto-discover the endpoints from your home page `<head>`:

| Link tag | Default value |
|---|---|
| `rel="authorization_endpoint"` | `https://indieauth.com/auth` |
| `rel="token_endpoint"` | `https://tokens.indieauth.com/token` |
| `rel="micropub"` | `https://yoursite.com/micropub` |

### Using your own IndieAuth server (optional)

To use a different authorization or token server, open `/settings` and fill in the **Authorization endpoint** and **Token endpoint** fields in the IndieWeb group. Leave a field empty to use its default.

If your server gives you a metadata URL, as IndieKey does, enter it in the **IndieAuth metadata** field. Lamb then adds a `<link rel="indieauth-metadata">` tag to your home page, as long as the value is a full `http://` or `https://` address. Leave the field empty if your server does not use one.

### Moving to IndieKey

[IndieKey](https://indiekey.id/) is an IndieAuth server that is replacing indieauth.com. As of 15 November 2026, indieauth.com has announced no shutdown date, and Lamb keeps the indieauth.com endpoints as its defaults. You can move to IndieKey now or wait.

Lamb checks a Micropub token by sending a `GET` request to your `token_endpoint` with the token in an `Authorization: Bearer` header. That is the way older versions of IndieAuth worked. Lamb does not check IndieKey's newer token formats, which need a credential or a signature check.

To move your site to IndieKey, follow these steps. They match IndieKey's guide, [Moving from indieauth.com](https://indiekey.id/migrate).

1. Create an account on IndieKey and add your domain. Your domain's page in IndieKey shows the values to copy in the next step. Each website has its own authorization endpoint and metadata URL.
2. Open `/settings` and fill in these fields in the IndieWeb group:
   * **Authorization endpoint**: the value from your domain's page, such as `https://indiekey.id/s/SITE_ID/auth`.
   * **Token endpoint**: `https://indiekey.id/token`.
   * **IndieAuth metadata**: the value from your domain's page, such as `https://indiekey.id/.well-known/oauth-authorization-server/s/SITE_ID`.
3. Verify your domain in IndieKey. IndieKey reads the `indieauth-metadata` tag on your home page to confirm that the domain belongs to your account, and it checks the tag again from time to time. Keep the field filled in.
4. Turn on the old token check on your domain's page, so IndieKey answers Lamb's `GET` request.

Lamb publishes the three fields as `authorization_endpoint`, `token_endpoint` and `indieauth-metadata` tags on your home page.

IndieKey calls the old token check a stopgap. Tokens issued under it never expire, and only disconnecting the app ends one.

## What gets created

A Micropub `h-entry` with a `content` property creates a status post (no title, no slug). If a `name` property is also present, it creates a titled post with a slug derived from the title.

A create or update whose `content` opens with a front-matter block that is not valid YAML is refused with a 400 `invalid_request` response. Its `error_description` carries the YAML parser's message, and Lamb does not save the post. This applies when the content's block is the post's front matter. A create with a `name`, `in-reply-to` or `mp-syndicate-to` property makes Lamb write its own block first, and an update to a post that already has front matter keeps that block, so a block in the content after it is plain text.

## Draft and scheduled post previews

Posts created with `post-status: draft` or a future `published` date are not publicly visible, so their permalink returns a 404 to anyone who isn't logged in. Because Micropub clients open the post URL right after creating it, Lamb appends a preview token to the URL it returns (`?preview=…`). [Drafts]({{ site.baseurl }}{% link drafts.md %}#preview-links) explains how preview links work. The plain permalink (without the token) stays hidden until the post is published.

## Troubleshooting

If a client can't connect — for example it reports "something went wrong setting up your Micropub endpoint" — you can turn on diagnostic logging to see exactly what the client sent and why Lamb responded as it did.

The first thing to check is that `site_url` is set (see [Set your site URL](#1-set-your-site-url)); without it every token is refused, with a `no_site_url` reason in the log below.

The second is that your site is served from the root of a domain. Under a subdirectory such as `https://example.com/blog` every request is refused with a `me_mismatch` reason. See [Serve from the root of a domain]({{ site.baseurl }}{% link site-configuration.md %}#serve-from-the-root-of-a-domain).

Set the `LAMB_MICROPUB_DEBUG` environment variable to `true` (`1`, `yes` and `on` also work) and reload PHP:

```
LAMB_MICROPUB_DEBUG=true
```

Reproduce the problem with your client, then read `data/micropub.log` (next to your `lamb.db`). Each line is one event: the incoming request (method, client `User-Agent`, whether a token was supplied), the token-verification outcome (including a `me_mismatch` reason when the token's identity doesn't match your site URL), and the response status. The bearer token itself is never written — only a non-reversible fingerprint.

Comparing the log from a client that works against one that fails usually pinpoints the difference. **Turn it back off (set `LAMB_MICROPUB_DEBUG=false`) when you're done** so the log stops growing.

## POSSE syndication

Lamb supports advertising syndication targets to Micropub clients so you can publish once and syndicate elsewhere (POSSE).

### Configure targets

Add each target to the **Syndication targets** box at `/settings`:

```ini
https://bsky.app/profile/yourusername = Bluesky
https://mastodon.social/@yourusername = Mastodon
```

Each entry is a `profile URL = name` pair. The profile URL identifies the syndication target: a client sends it back as `mp-syndicate-to` to select the target. The `name` is the human-readable label shown in Micropub clients (e.g. Quill). Clients discover the list from `GET /micropub?q=config`.

### Syndicating a post

When your Micropub client sends `mp-syndicate-to` on create, Lamb records the selected targets on the post as `syndicated-to`. The `syndicated-to` field is also visible in the `q=source` response as a `syndication` property.

The status page then shows "Also on: …" links (with `u-syndication` microformat class) for any recorded targets. A target listed under **Syndication targets** shows its name, and any other target shows its host name. Micropub prints them from a hook that each theme's post list fires; a custom theme fires it as described in [Themes]({{ site.baseurl }}{% link themes.md %}#theme-documentation).

The links come from the micropub module that ships with Lamb (`src/modules/micropub/`), as do the IndieAuth discovery links, including the [`indieauth-metadata` tag](#moving-to-indiekey) that IndieKey reads to verify your domain. Without the module, posts keep their `syndicated-to` front matter but show no "Also on: …" links, and pages carry none of those `<link>` tags. Both come back when you add the module back.

Actual delivery to silos is handled by [Bridgy](https://brid.gy/) via outbound webmentions — Lamb only configures, records, and surfaces the targets.

## How to test

Visit [MicroPub Rocks](https://micropub.rocks/) and enter your site. Lamb's implementation report is available at [micropub.rocks/implementation-reports/servers/962](https://micropub.rocks/implementation-reports/servers/962/GYKIHp3O03m9vNil9Qcq).

## Related

* [Media]({{ site.baseurl }}{% link media.md %}): Uploaded photos are stored under `src/assets/` and JPEG/PNG are converted to WebP.
* [Site Configuration]({{ site.baseurl }}{% link site-configuration.md %}): The `[me]`, `authorization_endpoint`, and `token_endpoint` settings, and the optional `indieauth_metadata` setting.
* [Scheduling]({{ site.baseurl }}{% link scheduling.md %}): Send a future `published` date or `post-status: scheduled` to schedule a post.
* [Webmentions]({{ site.baseurl }}{% link webmentions.md %}): Receive notifications when other sites link to your posts.
* [Themes]({{ site.baseurl }}{% link themes.md %}): The hooks a custom theme fires so Micropub can add its links.
