# ux1-site, schema version 1

A whole WordPress site as files, for `scripts/import-site.mjs` of the EmDash plugin ux1-connector.
It is separate from `ux1-bundle` (security, logs, reviews, content sync).

```sh
wp uxstudio bundle site --output=/outside/webroot/export
# or without installing the plugin on the site:
wp eval-file /path/to/ux-studio/tools/site-export.php /outside/webroot/export
```

The export only reads the site and refuses a directory inside the web root. It holds personal data
(authors, comments, subscribers): delete it after the import. User logins, password hashes and
secrets of modules are never written; the names of the secrets are in `report.json`.

Only public post types are exported. Form submissions, form definitions, orders, bookings and logs
never are. Another non-public type (also one whose plugin is not loaded) is kept only when named in
`--keep-types=a,b`; its entries are drafts without addresses. Files in protected folders
(`woocommerce_uploads/`, `edd/`, form uploads, folders closed by `.htaccess`, downloads that need a
sign-in) and fields, meta, options and settings that look like passwords or keys are left out. All of
it is named in `report.json`.

Load plugins and theme (no `--skip-plugins`, `--skip-themes`): without them post types and
taxonomies are unknown, so addresses and field definitions are missing.

## SEO

SEO data are read through the sources of the migration wizard: Rank Math, Yoast SEO, All in One SEO, SEOPress,
The SEO Framework, Slim SEO, SmartCrawl and Squirrly SEO, active or not. The active plugin is used; when none is
active, the first one that left data behind. What UX1 Studio itself has wins, and once its
SEO output is on, only its own data count. Variables in texts are filled in,
image numbers become addresses, and a type hidden from search engines is written to each of its entries.

## Files

| File | Content |
|---|---|
| `manifest.json` | format, schema version, source, record count and sha256 of every file |
| `types.json`, `taxonomies.json` | post types and taxonomies with custom field definitions |
| `content.ndjson` | entries of every content type, one per line |
| `terms.ndjson` | terms with term meta and SEO |
| `media.ndjson` | attachments (files stay in `wp-content/uploads`) |
| `users.ndjson` | authors and accounts without logins and hashes |
| `comments.ndjson` | comments and product reviews |
| `menus.json`, `redirects.ndjson`, `options.json` | menus, redirects, ACF option pages |
| `seo.ndjson`, `seo.json` | SEO data of entries and terms, and the templates and organization of the site, in the shape of UX1 Studio (for `scripts/import-seo.mjs`) |
| `modules.json` | settings and data of the modules that exist on EmDash |
| `report.json` | everything that does not move, with the reason |
