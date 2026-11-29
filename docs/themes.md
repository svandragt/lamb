---
title: Themes
parent: Site customisation
---

# Themes

Lamb comes with two built-in themes: `base` and `2026`.

I'm not a designer.

* _2026_ is a worklog-style theme: light, warm-tinted, deep-amber accent, mono headings on a humanist sans body. Designed for a calm, attention-respecting personal microblog. **New installs use this theme by default.**
* _Base_ is a traditional blog theme. It also acts as the fallback theme: any file an active theme does not provide is loaded from here.

Existing sites keep whatever theme they already use; only fresh installs start on `2026`. The exception is `2024`, which was removed in 0.17: a site set to `2024` renders with `2026`, and saving the theme at `/settings` stores `2026`.

To switch between themes, choose it in the **Theme** field at `/settings`.

The field lists every theme directory Lamb finds, including your own, except one named `2024` (see [Upgrading to 0.17]({{ site.baseurl }}{% link upgrading.md %}#upgrading-to-017)). To add a theme of your own, create its directory and select it here.
It's recommended to version control your theme as it's own git repo. This allows you to update Lamb and your theme
separately using git.

## Screenshots

Default:
![Screenshot of the default Lamb theme](https://github.com/user-attachments/assets/3d80d860-b54c-4d64-ad7b-7c548157e610)


---

2026:
![Screenshot of the 2026 Lamb theme]({{ site.baseurl }}/2026-theme.png)

## Theme documentation

* All functions available in theme.php can be reused in the theme.
* A theme does not need to provide every file. Lamb falls back to `src/themes/base/` when a file is missing in the active theme.
* The only file path that is always expected in the active theme is `styles/styles.css`, because `the_styles()` always loads that stylesheet from the selected theme.
* `html.php` is only needed when you want to change the outer page layout. A custom `html.php` must call `<?php \Lamb\Hooks\do_action_safely('theme.head'); ?>` inside `<head>`: optional features add tags there, such as the `<link rel="micropub">`, `authorization_endpoint` and `token_endpoint` links that [Micropub]({{ site.baseurl }}{% link micropub.md %}) clients look for, the `indieauth-metadata` link that IndieAuth servers such as IndieKey read, and the `<link rel="webmention">` for [Webmentions]({{ site.baseurl }}{% link webmentions.md %}). Don't hard-code those tags as well, or they appear twice. It must also call `<?php \Lamb\Hooks\render_safely('theme.after_content'); ?>` after the main content, where the received webmentions are shown to you when you are logged in.
* A custom `parts/_items.php` that renders the post loop itself must call `<?php \Lamb\Hooks\render_safely('theme.after_entry_content', $bean); ?>` right after each post's `e-content` element. One that calls `render_post_list()`, as the 2026 theme's does, already fires it, so don't add the call there or the links appear twice. [Micropub]({{ site.baseurl }}{% link micropub.md %}#syndicating-a-post) prints a post's "Also on: …" links there.
* The Atom and JSON feeds are rendered by Lamb itself (`Lamb\Response`), not by a theme part, so a theme needs no `feed.php` or `feed_json.php` to have working feeds. Neither file is read any more: a theme that still ships one can delete it.
* Use the `part($basename)` function to load any other theme includes. This enables a fallback to the base theme's
  files if the file does not exist in the theme. This makes the base theme a requirement for the 2026 theme.
* Some parts come with an optional feature rather than with a theme, so they are not in `src/themes/base/`. `part()` looks for them after the base theme, in the feature's own directory. To change one, copy it into your theme's `parts/` folder under the same name: your copy wins. See [Changing how mentions look](#changing-how-mentions-look) for the Webmention parts.
* CSS stylesheets must be saved in a subfolder of the theme called `styles/` and are loaded using `the_styles()`.
* `the_styles()` takes no arguments and loads `styles/styles.css` from the active theme.
* `the_scripts()` takes no arguments and loads application scripts from `src/scripts/`, not from the active theme directory.
* To add a script, drop a `.js` file into `src/scripts/` (every page), `src/scripts/logged_in/` (logged-in users only) or `src/scripts/<template>/` (pages using that template only).
* Post bodies are stored at the author's literal heading levels (`#` → `<h1>`, `##` → `<h2>`, …). A theme decides where those headings sit in its own outline at render time with `anchor_headings($bean->transformed, $top)`: it shifts the body so its highest heading lands at level `$top`, keeping the rest relative (clamped at `<h6>`) so the outline stays in order for screen readers. The shift is signed — a body written deeper than `$top` is pulled up just as a shallower one is pushed down — so the level the author typed is immaterial. The built-in themes render the post title at `<h2>` and pass `$top = 3`, so the body's first heading always becomes `<h3>`. A theme that titles posts differently passes a different level, and one that wants the literal levels can echo `$bean->transformed` without anchoring.

* Images inside `$bean->transformed` carry intrinsic `width` and `height` attributes (see [Media]({{ site.baseurl }}{% link media.md %})), so a theme's stylesheet **must** leave the aspect ratio free. If you constrain image width — the usual `img { max-width: 100% }` — pair it with `height: auto`, or images wider than their container will be squashed to the attribute's height. Both built-in themes set both.

Have a look at the pre-existing themes for examples of the above.

Any suggestions to improve theming are welcomed.

## Theme settings

A theme can add settings fields of its own to `/settings`. Add a `settings.php` file to the theme directory that returns the fields, each with a label and a default:

```php
<?php
// src/themes/news/settings.php
return [
    'accent_colour' => ['label' => 'Accent colour', 'default' => '#0a7'],
    'tagline' => ['label' => 'Footer tagline', 'default' => ''],
];
```

When the theme is active, `/settings` shows a **Theme** tab with one text field for each key. The label names the field and the default shows as its placeholder. The tab does not appear for a theme without `settings.php`, such as the built-in themes, or when the file returns something other than an array.

Lamb stores the values in a `[theme_<name>]` section of the stored settings, where `<name>` is the theme directory name, and passes them to the theme in `$config`. An empty field is not stored. The theme falls back to its own default when a value is missing:

```php
<?php

use function Lamb\Theme\escape;

global $config;

$accent = $config['theme_news']['accent_colour'] ?? '#0a7';
?>
<body style="--accent: <?= escape($accent) ?>">
```

* Escape every value you print, as you would any other setting.
* Each theme keeps its own section, so switching themes keeps the values you set for each of them.
* The Theme tab shows only the keys the file declares. A stored key the file no longer declares stays in the settings.
* A key must work as a settings key: it cannot contain `[`, `"`, `&` or `=`, or be one of `yes`, `no`, `on`, `off`, `true`, `false`, `null` or `none`. Lamb skips a field whose key does not.
* If `settings.php` throws or has a syntax error, `/settings` hides the Theme tab and names the file in a notice, so you can still switch to another theme.
* The fields are plain text inputs.

## Changing how mentions look

The [Webmention]({{ site.baseurl }}{% link webmentions.md %}) feature brings its own two parts, in `src/modules/webmention/theme/parts/`:

* `_webmentions.php` lists the mentions a post received, under that post, when you are logged in. It is printed where your `html.php` calls `render_safely('theme.after_content')`.
* `mentions.php` is the `/mentions` page.

To change either, copy it into your theme's `parts/` folder under the same name and edit the copy. Lamb uses your copy instead of the feature's. Keep the logged-in check at the top of `_webmentions.php`: mentions are a private notification for you, not public comments.

Neither part has styles of its own. They use plain elements and the classes `webmentions`, `mentions` and `webmention-author`, and the built-in themes style them through their general rules. Add rules for those classes to your theme's `styles/styles.css` if you want them to look different.

## Related

* [Theme Functions]({{ site.baseurl }}{% link theme-functions.md %}): reference for the helper functions theme parts call.
* [Webmentions]({{ site.baseurl }}{% link webmentions.md %}): the feature whose parts [Changing how mentions look](#changing-how-mentions-look) covers.
* [Media]({{ site.baseurl }}{% link media.md %}): rendered images carry intrinsic dimensions a theme's CSS has to accommodate.
* [Personal modules]({{ site.baseurl }}{% link personal-modules.md %}): add your own pages and home page sections without changing Lamb.
* [Site Configuration]({{ site.baseurl }}{% link site-configuration.md %}): Pick a theme in the **Theme** dropdown of the **Site** group on the **Configuration** tab at `/settings` to activate it.
