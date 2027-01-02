---
title: Standard.site
parent: Sharing & discovery
---

# Standard.site

Publish your new Lamb posts as Standard.site records so compatible apps can find your blog and readers can subscribe to it. Readers open each post at its original Lamb URL. Lamb marks the publication for discovery. [Bluesky supports a Subscribe button on links to Standard.site posts](https://bsky.network/docs/about-bluesky-content/app-integrations/#standardsite).

## Connect your account

1. Set your public HTTPS address as the **Site URL** in **Settings**.
2. Under **Standard.site**, open the account connection page and enter your AT Protocol handle.
3. Authorise Lamb to manage publication and document records, then select **Finish connecting**.
4. In **Settings**, enable **Publish new posts to Standard.site** and save.
5. Set up [scheduled cron requests]({{ site.baseurl }}{% link cron-scheduled-tasks.md %}) if you haven't already. The next run creates your publication.

The OAuth server reads Lamb's client metadata while Lamb starts the connection. If you test with PHP's built-in server on Linux, set `PHP_CLI_SERVER_WORKERS=4` before starting it so both requests can run at once.

## What gets published

Lamb syncs new posts you write after you connect and enable publishing. It sends the title, description when available, and publication date. Untitled notes use the description as their title when available. New drafts sync when you publish them, and scheduled posts sync after they go live. Lamb leaves your existing posts and imported feed items out of the sync.

Editing a synced post updates its record. Trashing it or reverting it to a draft removes its record when cron next reaches your AT Protocol server. Copies already collected by other services may remain.

To pause syncing, clear **Publish new posts to Standard.site**. Existing records stay available, and queued changes resume when you enable publishing again. Lamb leaves posts created during the pause out of the sync.

## Check publishing

Open the Standard.site account connection page from **Settings** to see the sync status. If your account loses publishing access, reconnect the same account.

To keep managing your existing Standard.site records after moving your site, copy the entire Lamb data directory. It holds the connection and the links to your records.

Lamb serves publication verification at `/.well-known/site.standard.publication` and puts a verification link in each synced post's HTML head. If you use a custom theme, make sure it calls the [`theme.head` hook]({{ site.baseurl }}{% link themes.md %}).

## Related

- [Cron scheduled tasks]({{ site.baseurl }}{% link cron-scheduled-tasks.md %})
- [Standard.site verification](https://standard.site/docs/verification/)
