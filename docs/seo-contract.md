# SEO module - internal contract

Binding for everyone who works on the SEO module. Scope and reasons: `PLAN-seo.md` (Czech). This file fixes the
names and shapes so parts can be written in parallel. Change it only together with the code that uses it.

## 1. Ground rules

1. Clean room. Rank Math and Yoast are references for behaviour and stored data formats only. Never copy their
   code, comments, texts, regex lists, word lists, CSS or images. This repository is public.
2. The module id stays `ai-markdown` (shown as "SEO"). SEO output has its own master switch, **off by default**.
   A site that only uses AI Markdown must render byte-identical pages after an update.
3. While Rank Math, Yoast, AIOSEO or SEOPress is active, no SEO part prints anything on the public site.
4. Everything is native. No SEO feature may call UX1 Network app (`SeoAiClient`, `Broker`, `CentralApp`).
5. Performance budget (public page): max 1 extra SQL by primary key (names of the terms in the breadcrumbs), 2 on a subcategory (labels of the categories above) and on a parent category without posts of its own, 0 on pages without terms, no JS, no HTTP, no DB writes on
   anonymous GET, autoloaded options of the module up to 10 KB in total, head built in up to 2 ms.
6. No `posts_per_page => -1`. Batches use keyset paging (`ID > %d ORDER BY ID LIMIT %d`).
7. Input validation on the server, prepared statements, escaped output, `current_user_can` on every route,
   `Seo\Meta::can_edit( type, id )` on object routes (users also need `edit_posts`: everybody may `edit_user` self). JSON-LD through `wp_json_encode` with
   `JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`.
   Regex from users via `Core\SafeRegex`, outgoing requests to user-supplied addresses via `Core\PinnedHttp`,
   secrets via `Core\Security::store_secret()`. Never `unserialize()` foreign data without
   `allowed_classes => false`.
8. Source strings are English, text domain `ux-studio`. Do not edit `languages/*`: put a dictionary
   `{ "English": "Czech" }` into `docs/i18n/cs-pkg-seo-<area>.json`. Czech must have full diacritics.
9. No em or en dashes as punctuation. PHP 8.1+, tabs, WordPress style as in the neighbouring code. TypeScript
   strict, never `any`. Admin UI uses existing components and tokens (`DESIGN.md`), Lucide icons only, light and dark.
10. In user-visible texts the product is called "UX1 Studio".

## 2. Files

```
includes/Seo/                     namespace UxStudio\Seo
  Bootstrap.php                   boot( Settings $module_settings ), called by AiMarkdown\Module::boot()
  Parts.php                       registry of parts (see 3)
  Config.php                      settings + compiled runtime (see 4)
  Coexist.php                     other_plugin(): '' | rank-math | yoast | aioseo | seopress ; output_allowed(): bool
  Meta.php                        per-object data (see 5)
  Context.php                     what the current request / a given object is (see 6)
  Variables.php                   template variables (see 7)
  Resolver.php                    final title, description, robots, canonical, og for a Context (see 8)
  Index.php                       table uxstudio_seo_index (see 9)
  Queue.php                       background queue (see 10)
  Head/ Sitemap/ Urls/ Breadcrumbs/ Schema/ Social/ Images/ Links/ Local/ Woo/ News/ Video/ Stats/ Ai/ Compat/ Tools/
  Rest/<Area>Controller.php       routes uxstudio/v1/seo/<area>/...
src/modules/seo/<Tab>.tsx         tabs of the SEO page, listed in src/modules/seo/tabs.ts
src/seo-editor/                   separate webpack entry `seo-editor` (post, term, user, Elementor panel)
packages/seo-analyzer/            pure TypeScript, no DOM, no WordPress
packages/seo-preview/             React components + pure helpers, no WordPress
tests/seo-<area>.php|.mjs         standalone tests, picked up by `npm run test:fast`
```

## 3. Parts

`Parts::all()` returns `id => [ 'class' => FQCN, 'default' => bool, 'front' => bool ]`. A part class implements
`UxStudio\Seo\Part`: `public static function boot(): void`. Bootstrap boots a part only when it is switched on;
on the public site only parts with `front => true` are loaded at all. `boot()` registers hooks, nothing else.

Ids: `meta`, `social`, `sitemap`, `urls`, `breadcrumbs`, `schema`, `images`, `links`, `local`, `woo`, `news`, `video`,
`stats`, `ai`, `compat`, `editor`, `tools`. Shared additions touch only one line in `Parts.php`.

## 4. Settings

- `uxstudio_seo` (option, autoload **no**): full settings, nested array by part, for example
  `[ 'enabled' => false, 'parts' => [ 'meta' => true ], 'titles' => [...], 'social' => [...], 'sitemap' => [...] ]`.
- `uxstudio_seo_runtime` (option, autoload yes, max 8 KB): only what a public request needs, compiled from it.
- `Config::get( string $path, mixed $default = null )` dotted path, admin/cron use, reads the full settings.
- `Config::runtime( string $path, mixed $default = null )` public request use.
- `Config::update( string $section, array $values )` validates against `Config::schema( $section )`, saves,
  recompiles, fires `do_action( 'uxstudio_seo_settings_saved', $section )`.
- A part adds its section with `add_filter( 'uxstudio_seo_settings_schema', ... )` and its public values with
  `add_filter( 'uxstudio_seo_runtime', ... )`. Schema fields use the types of `Core\Settings`.

`titles` section keys: `separator`, `capitalize`, `robots_default` (robots shape), `noindex_empty_terms`,
`noindex_search`, `noindex_paged`, `noindex_subpages`, `noindex_protected`, `home`, `search`, `error404`, `author`,
`date`, `pt.<post_type>`, `archive.<post_type>`, `tax.<taxonomy>`; each template entry is
`{ title, description, robots|null, og_title?, og_description?, og_image?, schema?, primary_taxonomy? }`.

`entity` section: `type` (organization|person), `name`, `alternate_name`, `logo_id`, `url`, `email`, `phone`, `address`
`{street, city, region, zip, country}`, `geo {lat, lng}`, `business_type`, `price_range`, `profiles[]`.

## 5. Per-object data

One meta row `_uxstudio_seo` for posts, terms and users. Missing key = inherit. Never store defaults.

```
title, description            string, may contain variables
canonical                     absolute URL
robots                        { index: bool|null, follow: bool|null, noarchive, noimageindex, nosnippet: bool,
                                max_snippet, max_video_preview: int|null, max_image_preview: none|standard|large|null }
keywords                      string[]  first = primary
score                         int 0-100
og                            { title, description, image_id: int, image_url, focal: [x, y] 0..1, template: string }
x                             { title, description, image_id, image_url, card: summary|summary_large_image, use_og: bool }
primary                       { <taxonomy>: term_id }
breadcrumb                    string
pillar                        bool
schema                        [ { id, type, data: object, primary: bool, source: template|custom } ]
news, video, product          objects owned by those parts
lock_modified                 bool
source                        manual | ai | import | rule   (who wrote title/description last)
```

`Meta::get( 'post'|'term'|'user', int $id ): array` normalised, reads only primed meta, falls back to the old
`_uxstudio_ai_seo_title|_description|_keywords|_focus_keyword|_score` keys.
`Meta::update( string $type, int $id, array $patch, string $source = 'manual' ): array` deep-merges, `null` deletes a
key, sanitises, updates `Index`, fires `do_action( 'uxstudio_seo_meta_updated', $type, $id, $old, $new )`.
`Meta::history( $type, $id )` last 10 values of title/description (meta `_uxstudio_seo_history`).

## 6. Context

`Context::current(): Context` for the main query, `Context::for_post( int )`, `for_term( int )`, `for_user( int )`,
`for_home()`, `for_archive( string $post_type )`. Public readonly: `kind` (home|post|term|author|date|search|404|
archive|other), `id`, `subtype` (post type or taxonomy), `page`, `object`.

## 7. Variables

Syntax `%name%` and `%name(args)%`, case-insensitive. A literal `%` stays. An unknown token is removed on the public
site and reported by `Variables::unknown( string $template ): string[]`. Empty values never leave doubled separators.
`Variables::replace( string $template, Context $c ): string`, `Variables::register( name, callback, label )`,
`Variables::list(): array` for the UI. Names follow `PLAN-seo.md` 6.4 and equal those of Rank Math.

## 8. Resolver

`( new Resolver( Context $c ) )->title() | description() | robots(): array | canonical() | og(): array | x(): array |
source( 'title' ): string` (object|template|default). Everything (head, REST, previews, llms.txt, jobs, comparison
in the migration wizard) uses it, nobody builds titles elsewhere. Filters: `uxstudio_seo_title`,
`uxstudio_seo_description`, `uxstudio_seo_robots`, `uxstudio_seo_canonical`, `uxstudio_seo_og`, `uxstudio_seo_x`,
`uxstudio_seo_schema_graph`, `uxstudio_seo_breadcrumbs`; second argument is the Context.

## 9. Index

`uxstudio_seo_index`: `object_type, object_id, subtype, noindex, canonical_other, score, keyword_hash, title_hash,
description_hash, has_title, has_description, has_og_image, links_in, links_out, links_external, og_fingerprint,
modified_gmt, updated_at`, PK `(object_type, object_id)`. `noindex` leaves out the automatic rule for empty terms (`Resolver::index_robots()`); the sitemap applies it with
`TermContent`. `Index::touch( type, id )` recomputes one row,
`Index::rebuild_batch( int $cursor, int $limit )` for the queue.

## 10. Queue

`Queue::push( string $job, string $key, array $payload = [], int $delay = 0 )` deduplicates on job + key.
`Queue::handler( string $job, callable $fn, int $batch )`. Worker: single cron event `uxstudio_seo_queue`, 20 s budget,
three attempts, lock against parallel runs. Table `uxstudio_seo_queue`.

## 11. REST

Base `uxstudio/v1/seo/`. Controllers extend `Core\Rest\Controller` conventions of the neighbours.
`GET|POST seo/settings/<section>`, `GET|POST seo/meta/<type>/<id>`, `POST seo/resolve` (type, id, unsaved patch ->
resolved values for previews; with `templates` it fills unsaved title templates, `manage_options`), `GET seo/variables`. Other areas own their sub-path.

## 12. Definition of done for a part

Code, REST, UI, standalone test, dictionary file, `php -l` clean, `npm run test:fast` green, one paragraph in
`docs/seo/<area>.md` (behaviour, options, filters, known limits). Commit on your own branch, English imperative subject,
**no `Co-Authored-By` or "Generated with" lines**, no push, no version bump, no edits of PLAN*.md, CHANGELOG.md.
