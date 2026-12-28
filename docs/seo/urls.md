# Addresses and indexing

Part `urls`, off by default. Settings `seo/settings/urls`; the switches are compiled into the runtime, the feed texts
are read only in a feed. Rewrite rules are written again after a change of these settings or of the part switch, and,
while the category base is removed, after a change of categories or of a page or post that takes a category's address.

- `strip_category_base`: `/category/news/` becomes `/news/`, the old address redirects (301). A category whose path is
  also the address of a page (or of a post with `/%postname%/`) keeps its base; the list is the option
  `uxstudio_seo_category_collisions`.
- `disable_date`, `disable_author`: 301 to the home page. Disabled author archives also leave the sitemap.
- `author_base`: new base of author addresses, `/author/...` redirects.
- `attachment_redirect` = `parent`: attachment pages go to the published parent, else to `attachment_url`, else home.
- `remove_replytocom`: 301 to the post with `#comment-N`.
- `term_shortcodes`: shortcodes in term descriptions.
- `rss_before`, `rss_after`: HTML with SEO variables plus `%postlink%`, `%authorlink%`, `%bloglink%`,
  `%blogdesclink%`.

**IndexNow** (module Indexing & Sharing): an address that was public is submitted again when the content is trashed,
deleted or unpublished. With SEO output on, noindex is judged by `Seo\Resolver` instead of the Rank Math and Yoast meta.

**Known limits.** WooCommerce product and category bases are not covered. A changed slug of a published post submits
only the new address. Very large numbers of categories make the rewrite rules long.

## .htaccess editor

Indexing tab, `GET|POST uxstudio/v1/seo/htaccess`, `POST .../htaccess/restore` (registered with the robots.txt
routes, so with part `sitemap` or `urls`). `manage_options`; offered only on Apache and LiteSpeed, not under
`DISALLOW_FILE_EDIT` / `DISALLOW_FILE_MODS` / `wp_is_file_mod_allowed( 'uxstudio_htaccess' ) === false`, and on a
network only to a super administrator. The last 5 versions are stored in the option
`uxstudio_seo_htaccess_history` (not autoloaded, base64), nothing is put under the web root. A save needs the hash of
the content the editor loaded, writes through a temporary `.htaccess.uxs-*` file and then requests the home page; a
5xx or a failed request restores the previous file. When the site cannot request itself before the change, nothing is
written. Limits: the check sees only the home page (a rule that breaks other addresses passes), and a page cache in
front of the server could hide an error (the request carries a random query argument).
