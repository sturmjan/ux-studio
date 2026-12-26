# Site analyzer (part `stats`)

**Site analysis** runs in the queue (needs the SEO master switch): content of indexed posts in batches of 50 by ID
(under 300 words, H1 in the text, images without alt), then counting queries over `uxstudio_seo_index` (missing and
duplicate titles and descriptions, noindex, canonical elsewhere), over the link tables when the `links` part is on
and has data (orphans, broken and redirected links), redirect chains of the Redirects module, and requests to the
own front page, `robots.txt` and sitemap. The last 60 results of each kind are kept in `uxstudio_seo_analysis`.

**Page check** of any public address (also a competitor): `PinnedHttp`, only public IPs, every redirect hop checked
(new optional argument `uxs_max_hops`), at most 5 hops, 2 MB, 12 s per request. Without the cURL transport the
address is checked but not pinned (limit of `PinnedHttp`).

**Score** = weighted share of passed checks, a warning counts half, information does not count.

**REST** `uxstudio/v1/seo/analysis` (GET), `analysis/start`, `analysis/page`, `analysis/<id>`; `manage_options`.

**Known limits.** Text of page builders is counted only as far as it is in `post_content`; images added by the theme
are not seen by the site analysis (the page check sees them). Terms and authors are tested for titles and
descriptions only.
