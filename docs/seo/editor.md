# SEO editor (part `editor`)

One React panel (webpack entry `seo-editor`, loaded only on edit screens of content that is switched on) in the
block editor (sidebar and a summary in the document panel), classic editor (meta box), Elementor (floating button
and drawer), term edit screens and the user profile. Tabs: General (keywords, live analysis, title and description
with variables, width bars, rule based and AI suggestions, history), Previews, Social, Schema, Advanced, Links.
Suggestions are offered for the SEO title and description and, on the Social tab, for the sharing texts and those of
X (AI asks the `og` task for them). Every variant shows its width and the same score; nothing changes until a variant
is clicked.
Texts update while typing; `POST seo/resolve` is called only for variables the browser cannot compute. With the part
on, the old `AiAssistant\SeoScoreEditor` sidebar is not loaded.

Saving sends a patch of the changed fields only. Block editor: REST field `uxstudio_seo` of the post (saved with the
post, not by autosave). Classic, term and user forms: hidden JSON field with its own nonce; autosaves and revisions
are skipped. Elementor: `POST seo/meta/post/<id>` on the panel's button and after a save of the builder. The score
is saved only together with another change. "Keep the date of the last change" applies from the save after the one
that turns it on.

Lists: columns score, title, description, indexing, keyword; filters and sorting from `uxstudio_seo_index` (published
content only, so a filter leaves drafts out); quick edit (posts), bulk actions (posts and terms). Also an admin bar
item, a dashboard widget and, on the SEO screen, the tabs Bulk editor (inline edit, filters, CSV, score
recalculation in the browser) and Editor panel (permissions, content types).

Options: section `editor` (`roles.<role>.general|social|schema|advanced|links`, `off_post_types`, `off_taxonomies`).
Administrators have everything; other roles default to general and social. The limits also apply to `POST seo/meta`.
Filters: `uxstudio_seo_capabilities`, `uxstudio_seo_editor_post_types`, `uxstudio_seo_editor_taxonomies`,
`uxstudio_seo_analysis_content` (server side, ACF text fields are added already).

REST: `GET|POST seo/editor/bulk`, `GET seo/editor/content`, `GET seo/editor/keyword`, `GET seo/editor/options`.

Extension points: `src/seo-editor/slots.ts` (schema editor, share panel). The panel shares the merged translation
file of the admin app (`load_script_translation_file`), so `bin/merge-json-translations.php` needs no change.

Known limits: "Too long" in the bulk editor counts characters (60 and 160), not pixels. Scores recalculated in bulk
do not know whether the keyword is used elsewhere. The share panel and the AI image are limited by the edit right of
the object, not by the role sections. Quick edit of terms is missing.

## Score on the public site

`[uxstudio_seo_score id="" label=""]` shows the stored score of the current (or given) published content, nothing
without a score or for protected content. Needs the SEO master switch and part `editor`. The few lines of CSS are
added only on pages that use it. Meta is read from the primed cache, so the current content costs no query; another
`id` costs the reads of that post.
