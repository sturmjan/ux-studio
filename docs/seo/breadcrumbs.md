# Breadcrumbs

Part `breadcrumbs` (on by default). Placement: `uxstudio_breadcrumbs( array( 'echo' => false, 'class' => '' ) )`
(call it behind `function_exists()`), shortcode `[uxstudio_breadcrumbs]`, block `uxstudio/breadcrumbs`, Elementor widget
"Breadcrumbs" (loaded only when Elementor registers widgets). Markup: `nav.uxs-breadcrumbs > ol`, one small inline
style, no script, no structured data.

Data: `UxStudio\Seo\Breadcrumbs\Trail::for( Context )` returns `array<{label, url}>` (plain text, current page last;
`hide_current` affects only the HTML). The schema part reuses it. Filter `uxstudio_seo_breadcrumbs` ( items, context ).

Settings `seo/settings/breadcrumbs`: `separator`, `show_home`, `home_label`, `prefix_archive`, `prefix_search` (`%s`),
`label_404`, `blog_page`, `ancestors`, `primary_term`, `hide_current`. The main term is the primary one of the object
(taxonomy from the post type template, default `category` or `product_cat`), else the first. A label can be set per
object (`breadcrumb`).

**Known limits.** While SEO output is off or another SEO plugin is active, the function and shortcode do not exist.
