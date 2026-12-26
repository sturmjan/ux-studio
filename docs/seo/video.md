# Video (part `video`)

Off by default. On save the content is searched for YouTube, Vimeo, Dailymotion and VideoPress addresses (embed and
video blocks included) and for self hosted files (`<video>`, `[video]`, a file address on its own line), at most 10
per post. The list is stored in `_uxstudio_seo_videos`; data of new ones is fetched by the queue job `video_meta`
(oEmbed on fixed hosts, `wp_safe_remote_get`), never on a public request. Existing content:
`POST seo/video/scan` (job `video_scan`).

VideoObject joins the graph (schema part) and `video-sitemap.xml` lists the posts (sitemap part). A video needs a
name, a thumbnail (from the service, the poster or the featured image) and a player or file address.

**REST:** `GET seo/video/status`, `POST seo/video/scan`.

**Known limits.** YouTube gives no duration or upload date through oEmbed (the post date is used); descriptions come
from the post. Videos kept in custom fields or page builder data are not seen. The sitemap pages by number.
