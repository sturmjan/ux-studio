# SEO tools (part `tools`, on by default)

**Settings.** JSON export of `uxstudio_seo` and the keyword map, never keys that look like secrets. Import validates
through the schema, replaces each section of the file, skips sections of switched-off parts, restores on failure.

**CSV.** Posts, terms, users; 200 rows per step; formula-safe cells; empty cell keeps, `!clear` removes; dry run;
rows are written only for objects the user may edit. Max 2 MB.

**Maintenance.** Rebuild index and link scan, clear sitemap cache (action `uxstudio_seo_clear_sitemap_cache`), empty
queue, repair tables (dbDelta, data stay), drop change history older than 90 days.

**Headless.** `GET uxstudio/v1/seo/head?url=` (public): title, description, robots, canonical, og, x of a publicly
viewable address of this site (homepage, content, terms, post type archives, authors with posts). 60 requests per
minute per IP, cached 10 minutes. 404 while SEO output is off or another SEO plugin is active.

**WP-CLI.** `wp ux1 seo status|reindex|sitemap`, `export <file>` and `import <file> [--dry-run]` with
`--type=settings|post|term|user`. Registered only while SEO output is on.
