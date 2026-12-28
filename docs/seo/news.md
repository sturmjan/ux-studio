# News (part `news`)

Off by default. `news-sitemap.xml` (`google-news-sitemap.xml` when a post type is called `news`): content of the
chosen types published in the last 48 hours, newest first, at most 1000, with publication name, language and date.
Left out: noindex, foreign canonical, password protected, excluded categories and tags, objects with
`news.exclude` in their SEO data (switch "Leave out of the news sitemap" on the Advanced tab of the panel, shown for the news content types). The file is dropped on publish or unpublish and hourly by
`uxstudio_seo_news_refresh`, then rebuilt by the next request. Needs the sitemap part.

With `article_type` the chosen types default to NewsArticle (a type set in Titles stays).

**Settings** (`seo/settings/news`): `publication_name`, `post_types`, `excluded_terms`, `article_type`.
