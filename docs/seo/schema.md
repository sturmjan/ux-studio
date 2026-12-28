# Structured data (part `schema`, part `local`)

**Behaviour.** One `<script type="application/ld+json" class="uxstudio-schema">` with an `@graph` per page: WebSite
(SearchAction), Organization or Person (settings `entity`), WebPage (AboutPage, ContactPage, CollectionPage,
SearchResultsPage, ProfilePage), author Person, primary ImageObject, BreadcrumbList (`Breadcrumbs\Trail::for()` when
it exists, else a short own trail), optional SiteNavigationElement. `@id`: `{home}#website|#organization|#person|#logo`,
`{home}#/schema/person/<id>`, `{page}#webpage|#primaryimage|#breadcrumb|#schema-<id>|#faq`.
A page gets the schemas stored with the object (`_uxstudio_seo.schema`) plus matching templates; with neither, the
default of its post type (`titles.pt.<type>.schema`, else BlogPosting for posts and Product for products, `none`
switches it off); plus what the FAQ, How-to and Schema blocks show. All FAQ entries merge into one FAQPage. Password
protected content adds no data of its own. Types, fields, required and recommended levels and variable defaults live
in `Schema\Registry`; a type outside it is custom and every data key becomes a property (`data.extra` adds free
properties to a known type). Locations of the Opening Hours module keep their `@id` and join the graph instead of
printing their own script.

**Templates.** Option `uxstudio_seo_schema_templates`, compiled on save into the autoloaded
`uxstudio_seo_schema_compiled` (limit 4 KB, a larger save is refused). Rules: all, singular, post_type, post,
taxonomy, term, archive, home; include any, exclude wins.

**Options** (section `schema`): `website_search` (on), `about_page`, `contact_page`, `navigation_menu` (top level
items, at most 12, read when saved), `job_expired`: `remove` (default) leaves the expired JobPosting out,
`unpublish` also drafts the content by a daily queue job when every posting stored with it is over (templates never
unpublish anything).

**Local.** `local` part: `[uxstudio_contact show="name,address,phone,email,url,profiles"]` from settings `entity`, and
the business type becomes a list. A LocalBusiness subtype turns the Organization node into that type.

**REST** (`uxstudio/v1/seo/schema/`): `GET types`, `POST validate` {type, data, post_id}, `POST preview/<type>/<id>`
{schema, subtype}, `GET|POST templates`, `DELETE templates/<id>`.

**Filters.** `uxstudio_seo_schema_graph` (nodes, Context), `uxstudio_seo_schema_types`,
`uxstudio_seo_schema_local_business`, `uxstudio_seo_schema_active`.

**Known limits.** The fallback breadcrumb has no parent terms or pages. Author name and address are cached in post
meta when a post is saved; older posts read the user (the theme's loop needs the same data). `tests/seo-perf.php`
does not measure this part yet.

**Import.** `POST seo/schema/import` {source: `url`|`code`, value} (`edit_posts`, writes nothing) reads a page, HTML or
JSON-LD and returns entries the editor appends. Addresses go through `Core\PinnedHttp` (public addresses only, every
redirect checked), at most 1 MB, 20 attempts per user in 10 minutes, one common error message. A registry type keeps
only fields whose values pass the registry checks, the rest is listed as left out; an unknown type becomes a custom
schema. Parts of the page the plugin builds itself (WebSite, WebPage, breadcrumbs, images) are ignored, at most 10
schemas are returned.

**Easy Digital Downloads.** `Schema\Edd`: a download page gets a Product node from the registry builder (price,
currency, InStock, SKU; variable prices as AggregateOffer), unless a Product schema was chosen for it or the content
type says `none`; the plugin's own download data is switched off through `edd_generate_download_structured_data`.
Tested with stubs only, not against a real Easy Digital Downloads install.

**Not covered (reduced phase F9).** Podcast feeds, AMP, Web Stories, bbPress QAPage (forum topics are not questions
with accepted answers, and the replies would cost extra queries) and BuddyPress titles and robots.
