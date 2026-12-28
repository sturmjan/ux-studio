# SEO links (part `links`, off by default)

**Output.** `the_content` and `comment_text` get `rel` (nofollow, sponsored, ugc, noopener) and `target="_blank"` on
external links and links to image files; include, exclude, sponsored and ugc domain lists. Existing `rel` tokens stay,
an existing `target` is never replaced, class `uxstudio-keep-link` skips a link, a second run changes nothing. With
the Link Manager module on, content is left to it (filter `uxstudio_seo_links_handed_over`), comments stay here.
The HTML is read by the own scanner `Links\Html` (not `WP_HTML_Tag_Processor`, which cannot edit anchor texts or
unlink).

**Index.** Table `uxstudio_seo_links`, filled by queue jobs `links_index` (after save) and `links_scan` (full scan,
keyset). It also writes `links_in`, `links_out` (internal), `links_external` to `uxstudio_seo_index`.

**Broken links.** Table `uxstudio_seo_link_checks`, job `links_check`: HEAD then GET through `Core\PinnedHttp` (public
addresses only), per host delay, 10 requests per run, reported after `check_retries` failures. 401, 403, 405, 999 are
"refuses checks", 429 and 503 with Retry-After are postponed. Off until `check_enabled`.

**Bulk change.** `post_content` only, preview first, at most 50 posts per step, revision plus history
(`uxstudio_seo_link_history`), revert only while the post is as the change left it. Block comments holding the same
address are updated; a button block only loses its `href`; anchors with markup inside are skipped.

**Keyword map.** Option `uxstudio_seo_keywords`; compiled regex autoloaded only up to 1.5 KB, larger maps cost one
query on pages where rendering is on. Never in headings, links, code, buttons, captions, shortcode tags; class
`uxstudio-no-autolink` excludes an element. Writing into content only touches text of p, li, td in core text blocks.

**Related.** `[uxstudio_related count="5" title=""]` or the block `uxstudio/related` (same renderer, links part only), cached ids in `_uxstudio_seo_related`, recomputed by the queue,
status checked at view (one query).

REST `uxstudio/v1/seo/links/`: `report`, `scan`, `broken`, `broken/action`, `broken/redirect`, `changes/preview|apply|
revert|history`, `keywords` (manage_options), `suggest/<post id>` (edit_post of that post).

Known limits: only links written in `post_content` are indexed (not widgets, menus, custom fields, builders, output of
shortcodes and dynamic blocks); the checker does not report working redirects; a site on a private address cannot
check its own links; the Czech inflection is a rough suffix rule (no consonant changes such as ruka/ruce).
