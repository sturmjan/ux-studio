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

Load plugins and theme (no `--skip-plugins`, `--skip-themes`): without them post types and
taxonomies are unknown, so addresses and field definitions are missing.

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
| `modules.json` | settings and data of the modules that exist on EmDash |
| `report.json` | everything that does not move, with the reason |
