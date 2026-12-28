# AI Markdown (llms.txt, AI sitemap, markdown version of content)

**Behaviour.** `/llms.txt` and `/ai-sitemap.md` are built once and kept in a transient (per address and locale), then
sent with `ETag`, `Last-Modified` and `Cache-Control: no-cache`; a matching `If-None-Match` or `If-Modified-Since` gets
304. The copy is dropped when a public post, a term, a noindex meta, the module or SEO settings, the site title,
tagline or permalink structure change; the daily job warms it. Its lifetime is the "Cache validity" setting, else a
week. `?format=markdown` answers with `X-Robots-Tag: noindex` and `Link: <canonical>; rel="canonical"`.

Saving a post generates nothing: its copy is marked stale and rebuilt by one cron event (setting
"Auto-regenerate on save"), or on the next access. "Regenerate all" (`POST ai-markdown/regenerate-all`) works for up
to 10 s, returns `{running, processed, regenerated, total}` and continues in cron in batches of 50 by post ID (20 s per
run); calling it again while it runs continues the same run. `GET ai-markdown/stats` reports it under `regeneration`.

**Eligibility.** Published, no password, a public and viewable post type that is not excluded, ID not excluded, not
noindex (post meta of Rank Math or Yoast). Only eligible posts are listed, served or cached.

**Options** (besides the earlier ones): `llms_post_types` (empty = all enabled types), `llms_limit` (items per type,
0 to 2000; 0 = the 200 newest of all types together), `llms_text_before`, `llms_text_after`.

**Filters.** `uxstudio_ai_markdown_eligible( bool $eligible, WP_Post $post )`: `$eligible` is false for noindex posts;
it cannot expose unpublished, protected or excluded content. `uxstudio_ai_markdown_canonical( string $url, int $post_id )`.

**Conversion.** `HtmlToMarkdown` handles headings, emphasis, nested lists, links, images, inline and fenced code,
quotes and tables without any PHP extension and without patterns that span elements.

**Known limits.** Noindex set for a whole post type or taxonomy in Rank Math or Yoast is not read, and term lists are
not filtered for noindex (the SEO core can add the former through the filter). Shortcodes stay as text and dynamic
blocks are not rendered. Each sitemap section holds at most 500 items, taxonomies 50 (llms.txt) and 200 (sitemap)
terms. Without working WP-Cron a full regeneration only advances when the button is pressed again.
