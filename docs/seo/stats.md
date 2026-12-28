# Statistics (part `stats`)

Off by default, never loaded on public pages. Background work needs the SEO master switch (it runs in the module
queue from the daily event `uxstudio_seo_stats_daily`); it keeps running while another SEO plugin prints the output.

**Connection.** Service account JSON of the site, stored with `Security::store_secret()` in
`uxstudio_secret_seo_google` (only client e-mail and private key are kept). `token_uri` of the file is ignored.
Scopes `webmasters.readonly` and `analytics.readonly`. JWT code is shared with the dashboard widget
(`Core\GoogleAuth`). PageSpeed key: `uxstudio_secret_seo_psi`, sent in the `X-Goog-Api-Key` header.

**Collection.** One queue item = one request: per day `total`, `device`, `country`, `page`, `page+query`
(5000 rows per request, at most 50000 per day and dimension), Pacific dates, days D-2 to D-4 every day. A day is
replaced when read again. History up to 16 months, a week of days at a time. GA4: sessions of the channel
"Organic Search" per landing page. Summaries for 7, 28 and 90 days are precomputed after the collection.
Retention `retention_days` (60 to 800, default 480).

**Tables** `uxstudio_seo_stats_days|pages|queries|ga|terms|summary|inspect|psi`.

**Settings** section `stats`: `property`, `ga4_property`, `retention_days`, `inspect_daily` (default 50, Google allows
2000), `psi_daily` (default 0), `cannibal_min`, `tracked` (up to 50), `report_frequency` (off), `report_recipients`
(up to 10).

**REST** `uxstudio/v1/seo/stats/`: `status`, `credentials` (POST, DELETE), `psi-key`, `test`, `sync`, `overview`,
`items`, `tracked`, `export`, `page/<hash>` (+ `/inspect`, `/pagespeed`), `query/<hash>`, `measure`,
`report/preview`, `report/test`. All need `manage_options`.

**Known limits.** Search Console returns top rows only and hides rare queries, so page totals and query sums differ.
GA4 pages are matched to Search Console by scheme of the site + host + path with query. URL Inspection and
PageSpeed accept only addresses of the site's host. No Google Trends, AdSense, "AI visibility" or usage telemetry.
