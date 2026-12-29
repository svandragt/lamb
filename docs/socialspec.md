---
title: SocialSpec
parent: Sharing & discovery
---

# SocialSpec

[SocialSpec](https://socialspec.org/) lets feed readers and social apps turn
your site into a full profile, without scraping your HTML. Next to your
[feeds]({{ site.baseurl }}{% link feeds.md %}), Lamb serves three small files
under `/.well-known/`. Each one is built from something you already set up, and
stays switched off (`404`) until you do.

| Path | Spec | Built from |
|------|------|------------|
| `/.well-known/about.md` | [AboutSpec](https://aboutspec.org/) | Your page with the slug `about` |
| `/.well-known/contact.vcf` | [ContactSpec](https://contactspec.org/) | `author_name`, `author_email`, your site URL and profile links |
| `/.well-known/following.opml` | [FollowSpec](https://followspec.org/) | A copy of the list at `following_url` |

All three can be read from other sites (CORS), and support conditional
requests, so apps can check for changes cheaply.

## About

Publish a page with `slug: about`:

```markdown
---
title: About me
slug: about
summary: Web engineer writing about Linux tooling.
---
I write short notes about…
```

`about.md` serves the page's Markdown with its title as a heading. The
`summary` comes from the page's `summary` (or `description`), and falls back to
`site_description`. Links and images that start with `/` are made absolute, except inside code.
Adding the page as a [menu item]({{ site.baseurl }}{% link menu-items.md %})
(`About = about`) keeps it out of your timeline.

## Contact

Set `author_email` in [site configuration]({{ site.baseurl }}{% link site-configuration.md %}).
The vCard lists that address, your `author_name` (or `site_title`), your site
URL, and every `http(s)` link in profile links. Without an `author_email`, there's no
contact file.

## Following

Lamb doesn't keep a list of who you follow. Your feed reader does, so Lamb
copies its list instead of making you maintain a second one. Enter its public
OPML address in the **Following list** field at `/settings`, for example
`https://reader.example/following/your-token.opml`.

The [scheduled tasks]({{ site.baseurl }}{% link cron-scheduled-tasks.md %})
fetch that URL at most every 30 minutes and serve the copy from your own
domain. If the reader is down, or returns something that isn't OPML, the last
good copy stays. Clear the following list field and the file goes away.

Use a list your reader publishes on purpose. It will be public on your site.

## Fediverse alias

To help readers find your Fediverse account by searching for an address on
your domain, open **Settings** and go to **Identity links**.

1. In **Fediverse alias**, enter a name such as `alex`. If your site runs at
   `https://blog.example`, readers can search Mastodon for `@alex@blog.example`.
2. In **Fediverse account**, enter your full handle, such as `@writer@social.example`.
3. Save your settings. Lamb checks the account with its server using WebFinger.
   If the check fails, Lamb keeps your previous settings.

Your account keeps its original handle and followers. Your domain must serve
`/.well-known/webfinger` through Lamb. To disable discovery, clear both fields
and save. If your provider changes your account’s ActivityPub URL, disable
discovery and set it up again.

## Related

* [Feeds]({{ site.baseurl }}{% link feeds.md %}) — the Atom and JSON feeds SocialSpec builds on
* [Site Configuration]({{ site.baseurl }}{% link site-configuration.md %}) — `author_email`, `author_name`, `following_url` and profile links
* [Menu Items]({{ site.baseurl }}{% link menu-items.md %}) — keep the about page out of the timeline
* [Cron Scheduled Tasks]({{ site.baseurl }}{% link cron-scheduled-tasks.md %}) — where the following list is refreshed
