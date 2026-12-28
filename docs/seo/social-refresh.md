# Refresh of caches, networks and search engines

## Behaviour

Triggers: publishing or saving, featured image, SEO data of a post, term or author, term edits, site name and
homepage options, saved SEO title or social settings (a walk over the site), replaced media file
(`uxstudio_media_replaced`).

A queue job then, in this order: builds the sharing image, updates the index, compares the fingerprint (og title,
description, image address and content, canonical), empties the page cache of the address, and only then queues
Facebook (own keys) and IndexNow. No change means nothing is sent. A content change that leaves the preview alone
goes to IndexNow only. The send queue reuses the rules of `SocialQueue`: 120 s delay, 10 minutes between two sends
of one address, three attempts, 20 addresses per run, a rate limit answer stops the run.

A walk over the site pauses while 100 addresses are waiting. Pages never tracked before are only recorded (no
send), unless the index shows that their preview differs from before. Switching the template on therefore does not
announce pages the first time they are seen.

Not sent: discouraged site, unpublished, password, noindex, maintenance mode, paused site copy, another SEO plugin
active, SEO output off.

## Caches

LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Cache Enabler, SiteGround Optimizer, Breeze
(whole cache, once per request), Cloudflare plugin. Each call is guarded. WP Fastest Cache and the Cloudflare
plugin are told about posts only. The calls were **not tested against the installed plugins**. Others hook
`do_action( 'uxstudio_seo_purge_url', $url, $type, $id )`.

## Living with Indexing & Sharing

- Network app mode on: posts stay with that module, status shows "handled". The tab offers to switch to own keys.
- Own keys: this module takes over the Facebook step of posts (filter `uxstudio_indexing_auto_steps`).
- IndexNow of posts stays with that module when it has it on; terms, home and archives are sent from here.
- Keys: `facebook_app_id` and the encrypted secret of this module, else the own keys of Indexing & Sharing.
- Its manual "Refresh social preview" action is unchanged.

The share panel also shows the picture the network reported (http(s) only, without a referrer). The settings tab has
a short guide to creating the Facebook app.

## Options and REST

`social.refresh_enabled`, `social.refresh_indexnow`. `GET status?ref=`, `POST refresh` (now), `GET overview`,
`POST keys`, `POST switch`, `POST bulk`.

## Known limits

Instagram, Threads, WhatsApp, LinkedIn, X, Slack, Discord and Pinterest cannot be forced; existing shares usually
keep the old preview. A page that stops being public is not announced.
