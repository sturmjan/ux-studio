# Compatibility layer (part `compat`)

`Seo\Compat\CompatPart` keeps content and theme code of Rank Math and Yoast working. It registers **nothing while
one of them is active**. The migration stores a scan of the theme and mu-plugins (`Compat\Usage`, option
`uxstudio_seo_compat`); it decides which plugin is stood in for. Without a scan both are covered. A theme that declares
`rank-math-breadcrumbs` or `yoast-seo-breadcrumbs` support is covered for that plugin whatever the scan says.
Registration runs no query.

| What | Behaviour |
|---|---|
| Blocks `rank-math/faq-block`, `howto-block` | Drawn from their attributes (images included) |
| `rank-math/toc-block`, `yoast/faq-block`, `yoast/how-to-block` | Registered, their saved HTML is shown |
| `rank-math/rich-snippet`, `local-business`, `related-posts`, `yoast-seo/breadcrumbs` | Simple server output |
| FAQ and HowTo blocks | Added to the graph through `uxstudio_seo_schema_graph` (not for protected posts) |
| Shortcodes `rank_math_breadcrumb`, `rank_math_rich_snippet`, `rank_math_review_snippet`, `rank_math_contact_info`, `rank_math_html_sitemap`, `wpseo_breadcrumb`, `wpseo_address`, `wpseo_sitemap` | Replaced; `wpseo_map`, `wpseo_opening_hours` print nothing |
| `rank_math_the_breadcrumbs`, `rank_math_get_breadcrumbs`, `yoast_breadcrumb` | Declared under `function_exists`, output of our breadcrumbs |
| Filters in `Compat\Filters::MAP` | Bridged to `uxstudio_seo_*` only when somebody hooked the old name; a failing callback keeps our value |
| Old sitemap addresses that would be 404 | 301 to `/sitemap_index.xml` (sitemap part on) or `/wp-sitemap.xml`; filter `uxstudio_seo_sitemap_path` |

Callbacks of the old filters get `null` where the old plugin passed its own objects. Filters outside the map are
listed in the readiness report.

## Converting blocks (optional)

`POST /wp-json/uxstudio/v1/seo/compat/convert` (`manage_options`, each post also `edit_post`), parameters
`cursor`, `limit` (max 20), `dry_run` (default true, it reports the posts that cannot be converted too). FAQ and HowTo blocks become core blocks, the structured data
moves into the SEO data of the post, the previous content stays as a revision; content without revisions is left as
it is. In the admin: SEO, tab Tools, "Blocks of Rank Math and Yoast SEO" (count, confirm, convert in batches).

## WPML / Polylang

`wpml-config.xml` marks `_uxstudio_seo` as "copy once". It also lists the title and description templates and the breadcrumb texts of
`uxstudio_seo_runtime`, so both plugins offer them for translation (Polylang: Languages, Translations).

## Where the stand-ins are declared

Old shortcodes, blocks and template functions are declared on `template_redirect`, only while a public page or feed is rendered and only when neither old plugin is loaded. Never in the admin, REST, AJAX, cron or WP-CLI: a declared `rank_math_get_breadcrumbs()` or `yoast_breadcrumb()` would end the activation of the old plugin with "Cannot redeclare function". A consequence: the REST field `content.rendered` does not render their shortcodes and dynamic blocks.
