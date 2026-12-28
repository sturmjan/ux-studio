# SEO core (phase F1)

The `ai-markdown` module (shown as "SEO") calls `Seo\Bootstrap::boot()`. SEO output has its own master switch,
off by default: with it off no output hook is registered and nothing is written on a public request; only the REST
routes and the sync of the legacy meta keys exist. With Rank Math, Yoast, AIOSEO or SEOPress active, front parts
are not booted on the public site (filter `uxstudio_seo_output_allowed`). `Head\MetaPart` prints title, description,
`wp_robots`, canonical (instead of core `rel_canonical`), prev/next and verification tags (homepage only);
`Social\SocialPart` prints Open Graph and X tags. Value order everywhere: object meta `_uxstudio_seo`, template of
the kind of page, built-in default, all through `Resolver`.

Options: `uxstudio_seo` (saved non-default values, not autoloaded), `uxstudio_seo_runtime` (autoloaded, up to 8 KB;
a save that would exceed it is refused). Tables `uxstudio_seo_index`, `uxstudio_seo_queue`; cron event
`uxstudio_seo_queue`. Switching the output on queues an indexing of all posts and terms.

Filters: `uxstudio_seo_title|description|robots|canonical|og|x` (second argument: Context), `uxstudio_seo_og_image`
(replaces the sharing image), `uxstudio_seo_settings_schema`, `uxstudio_seo_runtime`, `uxstudio_seo_output_allowed`.
Actions: `uxstudio_seo_settings_saved`, `uxstudio_seo_meta_updated`.

For authors of other parts: the class name of each part is fixed in `Seo\Parts::all()`. A queue handler is
registered in the part's `boot()` with `Queue::handler()`, called once per item as `( array $payload, string $key )`.
A part with its own settings section filters both the schema and the runtime.

Known limits:
- The size and address of a featured or custom sharing image are cached in `_uxstudio_seo_og_cache` when the object
  is saved or indexed. Until then (and after replacing a file in the media library without saving the post) a public
  page reads the attachment, which costs queries, or shows the old address.
- Themes without `title-tag` support keep their own `<title>`.
- The old score panel (`AiAssistant\SeoScoreEditor`) still edits the legacy keys; its writes are copied into the new
  row. MCP `SeoTools` still reads the legacy keys, which `Meta::update()` keeps as plain resolved text.
- Terms without a featured image and authors are not covered by the attachment cache until they are indexed.
- Users are not part of the automatic reindex.

## Previews of title templates

The tab "Titles & meta" shows a search result and a sharing card while the templates are typed. It calls
`POST seo/resolve` with `type` (kind of page), `subtype` and `templates` (`title`, `description`, `og_title`,
`og_description`), which needs `manage_options` and writes nothing. Variables come from a sample: the newest post,
the term with the most items, the current user; homepage and archive pages use themselves, and their own title or
description still wins (the answer says so in `own`). Kinds without content leave those variables empty.
