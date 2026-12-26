# SEO images (part `images`, off by default)

Missing `alt`, `title` and image block captions are filled while the page is shown (`wp_content_img_tag`,
`wp_get_attachment_image_attributes`, `render_block_core/image`, `get_avatar_data`); nothing is saved and no SQL is
added. Formats are template variables plus `%filename%` and `%image_title%`; letter case is an option. An existing alt
is never replaced; the alt of the media library wins over the format. `alt=""` stays by default ("decorative"). The
block editor writes `alt=""` for images without a description, so switch `keep_empty` off to fill those.

Bulk fill: images without an alt, with proposals from the title, file name or parent page, saved only where still
empty (REST `seo/images/missing|fill|ai/<id>`). AI proposals appear when `UxStudio\Seo\Ai\Suggester::alt_text( int
$attachment_id ): string|WP_Error` exists.

Known limits: a theme passing `alt=""` to `wp_get_attachment_image()` for an image without stored alt gets it filled;
images outside content and attachment functions are not touched.
