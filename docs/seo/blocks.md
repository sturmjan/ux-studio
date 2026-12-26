# Blocks

`uxstudio/faq`, `uxstudio/howto`, `uxstudio/toc`, `uxstudio/schema`. The editor (webpack entry `seo-blocks`,
`src/seo-blocks/`) saves plain markup, so content stays readable without the plugin; on the site PHP
(`Schema\Blocks`) renders the same from the attributes, escaped. Inline CSS (under 1 KB) only on pages that render a
block, no JavaScript. FAQ, How-to and Schema blocks feed the graph. The table of contents lists h2 to the chosen
level and gives the headings an `id` through `the_content` (existing ids are kept). `[uxstudio_schema id="..."
post_id="..."]` prints the visible form of a stored schema or template; another post only when it is public.

**Known limits.** Blocks are registered while the SEO output and the `schema` part are on; otherwise the saved markup
shows and the editor does not offer them. Blocks inside reusable blocks are not described in the graph. Without the
plugin the table of contents links only headings that have an HTML anchor. The visible copy saved by the Schema block
leaves out values with variables.
