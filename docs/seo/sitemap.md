# Sitemaps and robots.txt

Part `sitemap` (on by default, output only with the SEO master switch and without another SEO plugin).

**XML.** `/sitemap_index.xml` and `/{type}-sitemap.xml`, or `/{type}-sitemap{n}.xml` when a type has more files (post
types, taxonomies, `author`): the same addresses as Rank Math and Yoast. `/sitemap.xml` and `wp-sitemap*.xml`
redirect (301) to the index, the core sitemap is off. `/main-sitemap.xsl` makes the files readable. Sites without
rewrites can use `?uxs_sitemap=sitemap_index.xml`. Entries: `lastmod`, images (featured, content, `[gallery]`),
hreflang with Polylang or WPML. Left out: noindex and foreign canonical (from `uxstudio_seo_index`), password
protected content, excluded IDs, terms and roles, terms without content, types whose template says noindex (an
object of such a type set to index is left out too).

**Files.** `uploads/uxstudio-sitemaps/<hash of home URL>/`, written beside the target and renamed. A chunk is a range
of IDs (keyset queries, boundaries in `manifest.json.php`); the last one is open and splits when it overflows. A
change of an object queues only its chunk (job `sitemap_chunk`, 30 s later). A missing file is built by the request
that asks for it, and only that one. A change of the sitemap, titles, addresses or part settings drops all files
(job `sitemap_rebuild`). Requests answer with ETag, Last-Modified and 304; compression is left to the server.

**Settings** (`seo/settings/sitemap`): `per_page` (1000), `excluded_types`, `excluded_taxonomies`, `authors`, `images`,
`empty_terms`, `exclude_posts`, `exclude_terms`, `exclude_roles`.

**For other parts and themes**
- filter `uxstudio_seo_sitemaps`: `name => { count(), entries( page, per_page ), per_page?, lastmod( page )?,
  namespaces?, document( page )? }`
- action `uxstudio_seo_sitemap_invalidate` ( name, id )
- filters `uxstudio_seo_sitemap_entry`, `uxstudio_seo_sitemap_images` (galleries outside the content),
  `uxstudio_seo_sitemap_alternates`

**HTML sitemap.** `[uxstudio_sitemap types="page,post" taxonomies="category" limit="500" dates="yes" order="title|date"]`
and the block `uxstudio/sitemap`. At most 2000 items per list, pages nested by parent.

**robots.txt** (also with only the `urls` part on). Settings `seo/settings/robots`: `content` (empty = WordPress'
text), `blocked_bots`, `sitemap_line`. REST `seo/robots/status|preview|test`; the tester follows RFC 9309. A physical
robots.txt is reported and never touched. A site hidden from search engines keeps WordPress' answer.

**Known limits.** Until the queue runs (WP-Cron) a changed chunk shows the previous content. Custom sitemaps are paged
by number, not by ID, and are rebuilt whole. Objects not yet in the index (first rebuild still running) are listed.
