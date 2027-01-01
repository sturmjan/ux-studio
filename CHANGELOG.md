# Changelog

## 0.44.0 - 2027-01-01

- Added: Security - "Block requests to known suspicious hosts" (on by default). Requests from the site to hosts on a short block list (now norefer.fyi, used by modified copies of Elementor Pro to download templates over plain HTTP without certificate checks) fail before they leave the server. Extend the list with the `uxs_security_blocked_hosts` filter.
- Added: Security - "Do not rewrite the Elementor Pro licence on every request" (on by default). Some modified copies of Elementor Pro save the licence data on every page view; the option is now written only when its value changes or less than an hour of validity is left. A genuine licence works as before.
- Fixed: Post Type Order - dragging rows no longer empties the whole site cache. Until now every saved order called the full LiteSpeed purge (page cache, object cache, opcache, optimised CSS/JS), so a busy shop went cold after each drag. Now only the moved posts, their term and post type archives and the home page are purged (WP Rocket: the moved posts and home page). The `ux_studio/post_order/reordered` action gets the moved IDs as a second argument.

## 0.43.0 - 2026-12-30

- Changed: CSP - Inventory and Policy test no longer let every browser report every blocked request. A small script gathers the violations, drops repeats and sends one batch; repeated sources (a video stream, a map) are sent once a day per visitor. Enforce reports as before.
- Changed: CSP - Inventory collects from every visitor for the first week, then from one in ten, and goes to sleep after a week without a new source (it still collects one day a week and for two days after an update).
- Fixed: CSP - reports from pages and tabs with an older policy are answered before WordPress loads, so they no longer overload a busy site.

## 0.42.1 - 2026-12-30

- Fixed: CSP - a source on a non-standard port was allowed without the port, so the browser kept blocking and reporting it (a video stream on :1943 sent a report for every segment), and Enforce mode would have stopped it.
- Fixed: Maps - the Google and Mapy.com keys of Opening Hours were printed into pages with a map. They now stay on the server and serve only the address search in the editor; keys for the website are entered in the Maps module. A map that relied on them is drawn with OpenStreetMap until a key is entered. If a page with a map was already public, create new keys (the old ones may have been read from its source) and purge the page cache.
- Fixed: Maps - only public Mapbox tokens (pk.) are accepted.
- Fixed: Tables - Czech and ISO dates sort by date.

## 0.42.0 - 2026-12-30

- Added: AI Search module (off by default): live search field with suggestions in 6 designs, results page with 3 layouts, `[uxs_search]` / `[uxs_search_results]` and two blocks, optional replacement of the WordPress search. Uses the AI Assistant content and product index with its synonyms (falls back to the WordPress search), includes WooCommerce products and can offer the chat on the results page. Searching uses no AI credits and is rate limited.
- Added: Maps module (off by default): maps with draggable pins (OpenStreetMap, Mapy.com, Mapbox, Google Maps), shortcode, Elementor widget and block.
- Added: Tables module (off by default): grid editor with paste from Excel and CSV import, optional sorting, search and pagination, shortcode and Elementor widget.
- Added: Social Feed (formerly Instagram Feed) - also YouTube, Pinterest, Facebook, TikTok and LinkedIn, mixed in one feed.
- Added: Migration wizard - takes over tables from TablePress and maps from Mapster WP Maps; their old shortcodes keep working once the plugin is deactivated.
- Changed: UX1 Studio now always updates itself, three days after a release is offered to the site, whatever the auto-update switch says. Opt out with `define( 'UXSTUDIO_FORCE_AUTO_UPDATE', false )`. Updates of WordPress, themes and other plugins that were switched off stay off.
- Added: Service requests are offered in the starter pack.
- Added: AI Assistant - add-ons of one site: a mu-plugin, plugin or theme registers its own tool and rules for the model (`docs/ai-assistant-addons.md`). Works with tool calling on.
- Added: CSP - the module now says when to take the next step. When the list of sources looks complete (at least 14 days and 7 days without a new one, at the latest after 30 days) and when the test passed, the dashboard widget, the CSP tab and an e-mail explain what turning it on does and what the risks are, with a link that opens the confirmation. Nothing is switched automatically.
- Added: CSP - in Enforce mode an e-mail when a new script, connection or frame is blocked for visitors, with the advice to approve it or to treat it as a possible hack.
- Changed: Instagram Feed: the editor covers the whole window with Content, Layout, Appearance and Settings sections; seven colour schemes with accent swatches, per-part colours and font, seven post styles, a scrolling popup, carousel dots, automatic columns, feed language, share button, Google Analytics events and custom JavaScript (only for users with unfiltered HTML).
- Changed: Instagram Feed: "3 days ago" dates are written when the page is built, so a page cache can keep them for as long as it lives.
- Changed: Instagram Feed: visual feed editor with a live preview (computer, tablet, phone), six layouts, four post styles, profile header, colour schemes, popup, carousel arrows and autoplay, "Load more", sorting.
- Changed: Instagram Feed: like and comment counts are now actually downloaded; the Highlight and two-row layouts no longer look like a plain grid.
- Changed: Instagram Feed: older feeds with both captions and likes on now show the counts under the picture instead of on hover; older "slider" feeds keep their columns as "carousel".
- Added: `wp uxstudio bundle site` exports a whole site (`ux1-site`) for UX1 Studio on EmDash, with the SEO data of eight SEO plugins; only public content types, without form submissions, protected files and secrets.
- Added: product reviews of WooCommerce are part of the EmDash bundle (module `reviews`): rating, sub-ratings, author name as shown, text, date, status and replies, without e-mail or IP address. The readiness report no longer calls them lost, and the bundle report counts comments that belong to no existing content.
- Fixed: EmDash readiness report now names what the WordPress importer of EmDash silently drops or leaves unfinished: product reviews and other comment types, product prices, SKU, stock and galleries, custom post types without addresses, redirect rules still only in another plugin. Modules that ux1-marketing offers are no longer reported as having no counterpart.
- Added: signed node routes `migration/scan` and `migration/export`, so UX1 Network app can run the move to EmDash. Both only read the site.
- Added: migration wizard - Contact Form 7 (with the Flamingo submissions), WPForms and Fluent Forms move into the UX1 Studio forms module as drafts; stored submissions only when ticked. The old plugin is only read and is never deactivated, its shortcodes stay in the pages.
- Added: EmDash readiness report: `wp uxstudio bundle readiness`, and `readiness` in report.json of the bundle. Forms are not part of the bundle, they are listed there.
- Fixed: Forms - creating a form without layout settings stored null values and raised PHP warnings.
- Fixed: Dashboard - the "Recent media" widget: one image without a small thumbnail (or a broken one) stretched its grid column and blew up the whole row. The grid uses `minmax(0,1fr)` columns and the thumbnails are cropped to equal squares.

## 0.41.0 - 2026-12-29

- Changed: SEO - the author of content is no longer published by default: no author person in structured data (articles name the organization or person of the site instead), no author meta tag, no "Written by" in sharing previews. Switch it on in SEO, Titles, General rules. A name you typed into a schema yourself stays. The same switch covers the author line in the markdown copies for AI. Author archive pages still name their author.
- Added: SEO - with the author switched on, posts also get the author meta tag and "Written by" in Slack previews.
- Fixed: Migration wizard - the safe preview showed pages with neither the old SEO plugin's tags nor ours. It now shows the output as it will be after the switch. XML sitemaps are not available in the preview.
- Fixed: SEO - right after the switch from another SEO plugin, some values (such as the organization logo) reached the public pages only after the SEO settings were saved again.

## 0.40.1 - 2026-12-29

- Fixed: e-mails from the site arrived from "WordPress". Unless a form, the SMTP module or another plugin sets a sender name, the name of the site is used.
- Fixed: Forms - a sender name filled in without a sender address was ignored.

## 0.40.0 - 2026-12-29

- Fixed: Forms - sending a form with a single attached file or with a signature ended with a server error and the submission was lost.
- Fixed: Forms - on block themes, and for forms inserted with the block, the form script was damaged: the form was sent with the answers in the page address and nothing was saved. Clear the page cache after the update; if you used such a form, the server access logs may contain the answers.
- Added: Forms - closing a form by date or number of submissions, with your own message.
- Added: Forms - rating, NPS and slider fields.
- Added: Forms - statistics, a live preview in the builder, undo and redo, and a wizard for a new form.

## 0.39.0 - 2026-12-28

- Added: Instagram Feed - connect the account with a plain Instagram sign-in through UX1 Network app, no Meta app of your own needed (the site has to be connected to UX1 Network app). Your own app stays available as an advanced option. Until Meta approves the UX1 app, only accounts added to it as testers can sign in.
- Added: SEO module. AI Markdown is now part of a full SEO module: titles, descriptions, robots and canonical addresses with templates and variables, Open Graph and X cards, structured data (61 types, templates with conditions, import from a page), XML and HTML sitemaps including news and video, robots.txt and .htaccess editors, breadcrumbs, IndexNow, internal links and broken link check, local SEO with branches, WooCommerce and Easy Digital Downloads data, Search Console statistics. Its output stays off until you switch it on, and it steps aside while another SEO plugin is active.
- Added: SEO - analysis of the content with a score and live previews of search results and social networks in the block editor, the classic editor and Elementor, and a bulk editor.
- Added: SEO - suggestions of titles, descriptions and keywords by rules or by AI with your own key. The AI assistant can prepare bulk changes; nothing is written until you approve it on a card, and it can be taken back.
- Added: SEO - sharing images made from a template, and automatic refresh of the previews kept by Facebook and other networks after a title or an image changes.
- Added: Migration wizard - Rank Math and Yoast SEO: texts, settings, redirects, structured data and blocks, with a comparison before the switch and a way back.
- Added: Migration wizard - All in One SEO, SEOPress, The SEO Framework, Slim SEO, SmartCrawl and Squirrly SEO: texts, templates, robots, canonical addresses, social data, organization, sitemap settings and redirects. The wizard lists what cannot move, such as tracking codes or link building.
- Added: Redirects - 451, "contains / starts with / ends with", categories, schedule and export to Apache and nginx.
- Changed: the Czech translation is also shipped as a PHP file that WordPress 6.5+ keeps in opcache, so public pages no longer parse the 1.4 MB .mo file.
- Added: `wp uxstudio bundle site` exports a whole site (`ux1-site`) for UX1 Studio on EmDash, with the SEO data of eight SEO plugins; only public content types, without form submissions, protected files and secrets.
- Added: product reviews of WooCommerce are part of the EmDash bundle (module `reviews`): rating, sub-ratings, author name as shown, text, date, status and replies, without e-mail or IP address. The readiness report no longer calls them lost, and the bundle report counts comments that belong to no existing content.
- Fixed: EmDash readiness report now names what the WordPress importer of EmDash silently drops or leaves unfinished: product reviews and other comment types, product prices, SKU, stock and galleries, custom post types without addresses, redirect rules still only in another plugin. Modules that ux1-marketing offers are no longer reported as having no counterpart.
- Added: signed node routes `migration/scan` and `migration/export`, so UX1 Network app can run the move to EmDash. Both only read the site.
- Added: migration wizard - Contact Form 7 (with the Flamingo submissions), WPForms and Fluent Forms move into the UX1 Studio forms module as drafts; stored submissions only when ticked. The old plugin is only read and is never deactivated, its shortcodes stay in the pages.
- Added: EmDash readiness report: `wp uxstudio bundle readiness`, and `readiness` in report.json of the bundle. Forms are not part of the bundle, they are listed there.
- Fixed: Forms - creating a form without layout settings stored null values and raised PHP warnings.

## 0.38.0 - 2026-12-28

- Added: module Icons - single icons from 11 open icon sets (block, shortcode, menu icon) stored on your site and printed as inline SVG, and whole libraries (Font Awesome, Lucide, Tabler, Bootstrap) served locally or from a CDN. The wizard first scans the site for libraries a plugin or theme already loads and asks before loading one a second time.
- Added: Image Optimizer - thumbnails are converted too, `<picture>` delivery, HEIC uploads, exclusions, optional backups of the originals, bulk run with per-image state, error list and Stop button, HTTP delivery test.
- Changed: Image Optimizer - a result bigger than the original is discarded, animated and CMYK images are skipped. New copies are named `photo.jpg.webp` (old `photo.webp` copies are still served), backups `photo.uxs-original.jpg`. The .htaccess block is rewritten on the next admin visit.
- Changed: unused image scan also sees ACF fields, WooCommerce galleries and Elementor.

## 0.37.3 - 2026-12-26

- Fixed: Content-Security-Policy audit flooded the site with violation reports. The audit policy allowed only the site's own domain and never learned, so every sampled page view reported the same analytics, font and pixel hosts again (about 16 000 requests a day on one site, each loading WordPress). A source reported in the last 24 hours is now allowed by the audit policy: a new source is still reported straight away, a known one about once a day. The hit count of a source therefore grows much more slowly than before.
- Fixed: the hourly report cap never paused the sampling when most requests were already refused by the per-visitor limit. Refused requests are now counted too (separately), and 1200 of them in an hour pause the sampling.

## 0.37.2 - 2026-12-23

- Fixed: CAPTCHA - after a failed attempt to fetch the keys (for example a connection that did not finish), connecting the site to UX1 Network app again now fetches them on the next admin page instead of up to an hour later.

## 0.37.1 - 2026-12-23

- Fixed: Post Type Order - the "Order" column was missing on lists whose columns a theme replaces (WoodMart slides).

## 0.37.0 - 2026-12-23

- Added: Post Type Order - optional sortable "Order" column (setting "Show the Order column").
- Fixed: Post Type Order - dragging a row made it and the pointer jump around. SortableJS is replaced with jQuery UI sortable from WordPress core.
- Fixed: Post Type Order - dragging in a filtered list or on the second page numbered the rows from 1 and moved them to the top of the whole list. Only the places the visible rows already hold are swapped now.
- Fixed: Post Type Order - every visit of an ordered list could rewrite all posts of the type (and their modification dates).
- Changed: Post Type Order no longer touches WooCommerce products; WooCommerce sorts them itself and a second drag and drop on that list clashed with it.
- Changed: dragging is offered only where the list is sorted by order, and the page cache (LiteSpeed, WP Rocket) is purged after a new order is saved.

## 0.36.2 - 2026-12-22

- Added: Czech translation of the CAPTCHA keys notice (0.36.1).

## 0.36.1 - 2026-12-21

- Fixed: a site connected to UX1 Network app quietly stayed on the Shield when its CAPTCHA was "Automatic" with the key source "manual" and no keys (seen on ski-smejdir.cz). The keys of the Network app were fetched only when the settings were saved with the source "ca", and that was set only by the wizard step or by the very first connection (0.36.0), so a site connected earlier was never switched. Now, on an admin page load of an administrator, a connected site with the CAPTCHA on, "Automatic" (or Turnstile with the Network app as source) and no key pair fetches the keys once and stores them with the source "ca". The administrator's own keys, even half a pair, the Shield and reCAPTCHA chosen on purpose are never touched. The wizard switch stays opt-in; this only closes the gap after connecting.
- Added: when the keys cannot be fetched (Network app down, domain not allowed) the reason is shown in an admin notice with a "Try again" button and written to the activity log (`captcha_auto_keys_failed`, success `captcha_auto_keys_fetched`). The attempt repeats at most once an hour, saving the Security settings clears the wait, and the login stays on the Shield, so nobody is locked out.
- Added: tests/captcha-keys-auto.php.

## 0.36.0 - 2026-12-18

- Changed: when a site is connected to UX1 Network app (URL and node key both set for the first time) and its CAPTCHA is on, Security -> CAPTCHA switches to "Automatic" (Turnstile with the keys of UX1 Network app, the Shield when there are none) - but only when the choice was not deliberate: the Shield, or Turnstile without any keys. reCAPTCHA, the admin's own keys and "Automatic" are left alone. Action `uxstudio_central_app_connected`.
- Added: safety net against a login nobody can pass. When the CAPTCHA provider rejects the site's secret (`invalid-input-secret`, `missing-input-secret`; a visitor cannot cause it), every keyed CAPTCHA is replaced by the Shield for an hour, the visitor is let through once, and the event is written to the activity log (`captcha_fallback_to_shield`). Saving the Security settings clears it and tries the keys again.
- Added: `define( 'UXSTUDIO_CAPTCHA_SHIELD_ONLY', true );` in wp-config.php forces the Shield whatever the settings say - the way back in when the administrator is already locked out.
- Added: tests/captcha-fallback.php.

## 0.35.3 - 2026-12-17

- Fixed: the CAPTCHA Shield challenge (`GET /wp-json/uxstudio/v1/shield/challenge`) was served from the cache of LiteSpeed Cache (option "cache-rest") for days, always expired or already used, so nobody could log in ("CAPTCHA verification failed"). LiteSpeed ignores a plain `Cache-Control: no-store`; the response now also sends `X-LiteSpeed-Cache-Control: no-cache`, calls the `litespeed_control_set_nocache` action and defines `DONOTCACHEPAGE` (WP Rocket and others). The plugin no longer depends on the cache settings of the site.
- Added: `Core\NoCache` (`send()` for own output, `response()` for REST) and a `rest_post_dispatch` filter that applies it to every `uxstudio/` REST response, except GET routes that deliberately send a public `Cache-Control` (Notice Board open data, Consent catalogue).
- Added: tests/no-cache.php.

## 0.35.2 - 2026-12-14

- Changed: a fresh install of UX1 Studio now also switches on Admin Customiser with the login screen customisation ("Turn on login screen customization") in the current default layout (`login_style` = split is stored, so the upgrade step that pins the old classic layout leaves it alone). Same rule as for Service Requests: only a site that has never saved a choice; an update, a reactivation and a site that switched everything off keep what they have. The settings can be changed with the filter `uxstudio_default_module_settings`.
- Changed: tests/default-modules.php covers the default settings.

## 0.35.1 - 2026-12-14

- Changed: Service Requests is switched on right after a fresh install of UX1 Studio (CoreModules::seed_defaults(), run by the activation hook). Only a site that has never saved a choice gets it; an update, a reactivation and a site that switched everything off keep exactly what they have. The list can be changed with the filter `uxstudio_default_modules`.
- Added: tests/default-modules.php.

## 0.35.0 - 2026-12-11

- Added: Service Requests - requests reach UX1 Network app even when the site is NOT paired. The site signs every call with its own Ed25519 key (CentralApp\SiteKey, secret key stays in the database, encrypted) and shows the public key on the public route `GET /wp-json/uxstudio/v1/identity`; UX1 Network app reads it from there to check the key belongs to the site, then trusts the signature. Same calls as when paired (create, reply, status, thread, attachments). Setting "Send requests to UX1 Network app even without pairing" (on by default); a site UX1 Network app does not know (404) pauses sending for a day and keeps requests local. UX1 Network app side: CA PLAN 46.
- Changed: Service Requests - a request opened in the admin fetches the newest reply and status from UX1 Network app first (at most every 30 s per request), so an answer written in UX1 Network app shows up at once; the 5-minute pass stays.
- Added: Service Requests works on its own. Every request is kept on the site and managed in the admin; when the site is paired with UX1 Network app, each request is also sent there (requests filed before pairing are sent once it is paired; migrated requests only on demand with the send button). Status and conversation come from UX1 Network app only for requests that exist there.
- Added: Service Requests - several private attachments per request (up to 10 files of 10 MB; images, PDF, Office, text, ZIP). Uploaded by choosing or dropping files, stored outside the media library in a folder the web server refuses to serve (random names without extension), downloaded only through an administrator-only route, deleted together with the request, sent to UX1 Network app one by one. Requests filed earlier keep their media library file (shown read-only). On nginx point the folder outside the web root (UXSTUDIO_PRIVATE_DIR or the filter uxstudio_service_requests_dir).
- Added: Service Requests - new fields phone, budget and deadline (past-deadline highlight in the list, in the widget and in the detail); phone, budget and deadline travel to UX1 Network app as a block under the description.
- Added: Service Requests - list with search, status filter, date range, sortable columns, paging, bulk delete and bulk status change, status change in the row, new status "rejected".
- Added: Service Requests - detail with editing of all fields, an internal note (stays on the site) and a history of changes (who, when, from what to what).
- Added: Service Requests - HTML notification e-mail with a table of the fields, the attached files (up to 10 MB in total) and Reply-To of the requester; the subject carries the request number.
- Added: Service Requests - own item on the first level of the WordPress menu (icon, bubble for new requests and requests waiting for the client) and an own dashboard widget (counts + latest five).
- Added: a calendar for date fields in the look of UX1 Studio (components/DatePicker.tsx: month grid, Czech weekdays starting Monday, Today / Clear) instead of the picker of the browser; used for the deadline and the date filter of Service Requests.
- Changed: Service Requests - compact detail and new request form (fields in a grid, description next to the internal note, conversation, history and site details in collapsible sections).
- Changed: migration of the legacy Service Requests now carries phone, budget, deadline, internal note, history and author; legacy statuses new/completed map to open/done (completed used to become open). Legacy files are not migrated.
- Changed: the Content Sync node returns budget, deadline, internal note and the status "rejected" of service requests.


## 0.34.2 - 2026-12-10

- Fixed: AI Assistant - a post that has ended (UPLYNULO, e.g. "Víkendový provoz skiareálu" with "(5.-6.12.)") was passed over for ANY current post, even an unrelated or half-year-old one, and in `newest` mode it was put behind every other post. On benecko.info the questions about the Husky rental and the lift got "I do not have the information" with posts from June or last season. Now a current post of the last 60 days still comes first, but an ended recent post beats an old current one, and when the ended post is newer than the pick it goes along as a second row (marked UPLYNULO), so the model can say "this applied on the weekend of 5.-6.12., it is over". In `newest` mode the posts are strictly newest first, an ended one stays in the results with its mark.
- Fixed: AI Assistant - `search_content` with `newest=true`: a recurring event stored as several copies with one title (five times "Veselá sobota") filled the whole limit and pushed every other event out. The copies of one title collapse to the newest one.
- Added: AI Assistant - today's date (with the weekday) is part of the system prompt of the chat. Without it the model answered "I do not know today's date" and could not judge the 14-day warning or an ended post.
- Changed: tests - ended posts stay visible (tests/ai-recency.php, tests/ai-search-db.php), copies of one event collapse.


## 0.34.1 - 2026-12-10

- Fixed: AI Assistant - "Sources" of an answer listed candidates the model did not use (the answer about the Husky rental came from "Víkendový provoz skiareálu", but four copies of "Pohádkový večer u Huskyho" and, for "běžky", posts from January and March were listed too). Now, when a current post (not older than 14 days, not expired) is among the results, only the current ones are shown (at most three); older ones only when no current one exists. The same title is one entry (the newest copy).
- Fixed: AI Assistant - the mark UPLYNULO worked only for the field `uxstudio_ai_valid_until`, which nobody fills in. The last day of validity is now derived when a post is indexed, from its title and the FIRST paragraph of its text ("(5.-6.12.)", "5. 12.", "od 5.12. do 6.12.", "10.-11.1."; the year is the year of the post, a range in January of a December post goes to the next year; "od 5. 12." alone is a start and does not count) and saved as the post field `_uxstudio_ai_valid_until_auto`. The field filled in by hand still wins. Posts indexed before this version are derived on the fly, no reindex is needed. After the last day the result says UPLYNULO for the model (it is told not to offer it as the current state, and `latest_of_topic` takes a current post first) and the Sources of the conversation in the admin show it in red as "no longer applies".
- Changed: AI Assistant - the description of the tool option `latest_of_topic` now says it is the default choice for questions about how things are now ("how is / how are", "is it open", "until when today", "what are the conditions", anything with today / now), with short keywords instead of the whole question. The model used `newest` instead in most cases. The site's own custom prompt is not touched.
- Added: tests - sources of an answer (candidates of different age), validity from the first paragraph, today after / inside / before the range, no date, a range over New Year (tests/ai-recency.php), and the same on real SQL (tests/ai-search-db.php).

## 0.34.0 - 2026-12-10

- Fixed: AI Assistant - the search for the latest news depended on the exact words of the query (found on benecko.info after 0.33.0: "půjčovna Husky otevírací doba" returned the price list, the bowling page and last season's post but not the post of 2. 12. 2026, "běžky" did not find "Běžkujeme"). The query is now reduced to its keywords before searching: stop words and time words ("dnes", "teď", "aktuální", "otevřeno", "otevírací doba", "stav", "jaký", "kdy", "kolika"...) are dropped, every keyword is searched as a word stem without diacritics ("běžky" matches "Běžkujeme"), the stems are searched with OR next to the FULLTEXT index, and the results are ordered by how many keywords they hold (a keyword in the title counts more).
- Fixed: AI Assistant - `search_content` with `newest=true` now filters in the database itself: only posts and events (not pages and listings), published, with at least one keyword, newest first, and only after that the limit (before, it reordered only the few best text matches). A post older than a season is left out as long as a newer one exists. When the question has several keywords, posts that hold clearly fewer of them are dropped (the newest post that mentions only "půjčovna" does not beat the one about "půjčovna Husky").
- Added: AI Assistant - setting "Search vocabulary (synonyms)": one group per line, words separated by commas ("běžky, běžkování, běžkujeme, běžecké tratě"). A keyword that belongs to a group is searched together with the whole group, in the pages and posts and also in the vector search of RAG Training (the chunks) and in the snippet picked from the page.
- Added: AI Assistant - `search_content` option `latest_of_topic=true`: returns only the one newest post of the topic - the best match among the dated posts of the last 60 days, with its date (when nothing is that fresh, the newest one, its date warns the model). The default rules of the prompt tell the model to call it for current operation, with short keywords instead of the whole sentence.
- Added: AI Assistant - "valid until": the news post is read for the last day it applies - from the custom field `uxstudio_ai_valid_until` (Y-m-d), a date or a range in the title ("5.-6.12.", "5. 12. - 6. 12. 2026"; "od 1. 12." is a start, not an end) or "platí do / do 6. 12." at the start of the text. After that day the first line says "UPLYNULO (platilo do ...)" and the post goes down in the ranking and to the end of "newest"; the admin shows it among the sources in red. Until then the line says "platí do ...".
- Added: tests - tests/ai-query.php (keywords, vocabulary, stems), tests/ai-recency.php (valid until, latest of topic), tests/ai-search-db.php (the real SQL on a local MySQL with posts like those of benecko.info; skipped when there is no MySQL).

## 0.33.0 - 2026-12-10

- Fixed: AI Assistant - the chat answered from last season's post when a newer one existed on the same topic (found on benecko.info: "Husky rental opening hours" returned the post of 19. 12. 2025 and not "Weekend operation" of 2. 12. 2026). The results of `search_content` now carry the date: the first line of the text is "Publikováno 2. 12. 2026" (plus "upraveno ..." when edited later) and the fields `date` and `modified`; the same line is in the prompt of the mode without tool calling. Pages have no date line.
- Added: AI Assistant - recency boost. Posts and events (every type except pages and listings; filter `uxstudio_ai_assistant_undated_post_types`) rank higher when newer and lower when older than a year, pages are untouched. The search looks at twice as many candidates, so a newer post that matched worse can still win. Setting "Prefer newer posts" (Normal / Strong / Off) in the Chat settings.
- Added: AI Assistant - the tool `search_content` has a parameter `newest`: with true the posts come newest first and posts older than a season are left out as long as a newer one exists (for questions about current operation).
- Added: AI Assistant - FAQ and knowledge-base results carry the date of their last edit ("Aktualizováno 2. 12. 2026"), so an old answer does not look as current as a new one.
- Changed: AI Assistant - the default rules of the prompt (a site without a shop): use the newest post, always state its date and warn when it is older than 14 days that it may not apply today.
- Added: AI Assistant - the conversation in the admin shows the sources of each answer (title, date; in red when older than 14 days), so you can see when the chat answered from an old post. Saved with the assistant message, never sent back to the model.
- Fixed: AI Assistant - addresses (http/https) in the chat are clickable (they were plain text and the visitor had to copy them). Built through the DOM, never innerHTML: target _blank, rel noopener noreferrer, trailing dot, comma and bracket are cut off, [text](url) works for http(s) only, also for messages loaded from the history and for operator messages. An address of a page on the same website is shown as a small card with the name of the page.
- Added: tests/ai-recency.php - tests of the ranking, the dates and the source records without WordPress (`php tests/ai-recency.php`).

## 0.32.0 - 2026-12-09

- Changed: Third-Party Login - while the list of allowed roles has never been saved, the Administrator is allowed (before: nobody, and the buttons ended in an error). The administrator can connect their own account at once; the other roles are switched on by hand. A saved list, also an emptied one, is never changed. Auto-created accounts still never get the administrator role. The settings point out that a hacked provider account opens the administration and advise two-step verification.
- Fixed: Third-Party Login - when a provider is on but no role is allowed, the login page shows no provider buttons (and the address that starts a sign-in refuses with a message), the module settings show a yellow box "Sign-in is on, but no role is allowed", and administrators get a notice in wp-admin with a link to the settings. The buttons were already hidden when the UX1 Network app address or the secret is missing.
- Added: Third-Party Login - section "Connected accounts" at the top of profile.php and user-edit.php: every enabled provider with its state (connected, e-mail, date) and a Connect / Disconnect button. On your own profile both work (a user whose role is not allowed sees a note); on somebody else's profile an administrator can only disconnect. The "link your account" notice stays as a quick link.

## 0.31.0 - 2026-12-09

- Added: AI Assistant - switch "Let visitors send a message by e-mail" (default on). Off: the envelope button and the contact form are gone from the chat, a failed answer shows only the message (no way to a form), and the server answers the form with 403.
- Changed: AI Assistant - "Let visitors call an operator" now switches the whole operator feature off: no button, no banner, no waiting timer, no polling, and the server refuses the request, the customer message, the poll and the cancel with 403. The Handoff tab warns that it is off. When both the operator call and the e-mail form are off, the prompt no longer offers "support" or "the operator" and points to the contacts on the website.
- Added: AI Assistant - protection of the contact form against robots: a honeypot field (filled in = silently dropped), a time trap (a signed token issued when the form opens, valid for this chat session, accepted after 3 seconds and for 2 hours), the form is accepted only for a chat session that holds a message of the visitor, no HTML, a limit of links (default 2), banned words, the same message from one address is stored once an hour, shorter name and phone.
- Added: AI Assistant - optional captcha for the contact form: Cloudflare Turnstile, Google reCAPTCHA v3 or hCaptcha (site key in the settings, secret key stored encrypted like the API keys; the script is loaded only when the form opens, the answer is verified on the server and a failed or unreachable verification refuses the form).
- Added: AI Assistant - "Protect the chat itself too" (off by default): /chat and the operator request need a pass the widget gets first (after the captcha, when one is set), so a robot cannot use up the monthly token limit by posting to the endpoint.
- Added: AI Assistant - blocked attempts go to the error log as type "spam" (only a salted hash of the address) and the Widget tab shows how many were blocked in the last 30 days.

## 0.30.0 - 2026-12-09

- Fixed: AI Assistant - answers about long pages (a price list) were unreliable. The model was handed five WHOLE pages (tens of KB, every Czech letter written as a six-byte escape) and lost the row it needed. The content search now returns, for each page, only the part that answers the question, as plain unicode: a price question gets the whole price tables (with the headings above them, so "online" and "on the box office" stay apart), other questions the best matching lines; words count by how rare they are on the page, and a few everyday equivalents are known ("celodenní" ~ "1 den", "pokladna" ~ "kasa"). Tested on the real price list of benecko.info: all six questions of the report get their rows. When the vectors of RAG Training exist, the best chunks found by meaning come first. The same snippet replaces the "first 500 characters" in the prompt of the non-tool mode.
- Fixed: AI Assistant - the index kept page text without structure ("1 den (9-17)740 Kč560 Kč"). Table cells are now separated by " | ", rows, paragraphs, list items and headings by line breaks, and shortcodes are dropped. Pages are re-indexed on save; run "Reindex" in the module to rebuild the pages already indexed.
- Changed: AI Assistant - the default rules of the prompt for a site without WooCommerce speak about the website (pages, prices and numbers taken exactly as written, search again before saying the information is missing) instead of products and customers.
- Added: AI Assistant - setting "Log tool calls (for debugging)": saves what the model searched for and what it got back to the error log (type "tool"). Off by default.
- Changed: AI Assistant - the chat stream sends `X-LiteSpeed-Cache-Control: no-cache`, switches off output compression and drops every output buffer. Note: with MCP (tool calling) on, the answer is produced in one piece by design and is sent at once; it streams only with tool calling off.

## 0.29.0 - 2026-12-09

- Changed: the active tab, pill and chip have a black frame instead of an orange one (the dark theme uses a light frame).
- Added: AI Assistant - the switch "Let visitors call an operator" (Handoff tab). When off, the "call an operator" button is gone from the chat and the server refuses such requests. On by default.
- Fixed: Menu Organizer - when the current page is a sub-item that was moved under another top-level item (for example "Events" under "Content"), that item is now open and highlighted in the WordPress menu instead of staying collapsed.

## 0.28.1 - 2026-12-08

- Fixed: Hide admin notices - notices that a plugin or theme prints through the WordPress settings API (class `settings-error`, for example the TGM Plugin Activation notice "This theme recommends the following plugin ..." of themes such as Ave) stayed on every screen instead of moving under the bell. They now move into the tray; only on the screen that results from saving ("Settings saved.", a validation error) they stay in place.

## 0.28.0 - 2026-12-08

- Changed: UX1 Studio screens use the colours of ux1.cz - ink black (#0b0d12) for buttons and the active item, orange (#ff5b2e) as the accent, the light grey page (#eef1f4) and the same greys for text and borders. The dark theme follows (black page, orange accent).
- Added: the animated UX1 lightning bolt (the drawing from the ux1.cz logo, drawn in a loop on a black rounded tile) in the header of the UX1 Studio sidebar.
- Changed: Login page, split layout - the badge above the form is the animated lightning bolt on its black rounded tile with the light ring (an uploaded logo still replaces it), and focus and the sign-in button use the new palette. The bolt stands still for visitors who prefer reduced motion.

## 0.27.2 - 2026-12-08

- Changed: Menu Organizer, vertical layout - a thin separator line sits between every two top-level items of the WordPress menu (before, only between groups, so it looked uneven), and none is drawn under an item whose submenu is open (for example the expanded Dashboard).
- Changed: AI Assistant in the WordPress menu - the item is highlighted while the module is open (instead of "UX1 Studio") and has the tabs of the module as sub-items (Settings, Widget, Usage, Conversations, Handoff, Inquiries, ...). The current tab is in the address (`&tab=`), so the sub-items, the sidebar and the browser's back button all switch it and the menu highlight follows.

## 0.27.1 - 2026-12-08

- Fixed: AI Assistant - the link in the WordPress menu (0.27.0) showed only with the Admin Customiser switch "module links", so on most sites it was missing. The AI Assistant now has its own top-level menu item (with the count bubble of chats waiting for an operator and new inquiries), independent of that switch.
- Changed: AI Assistant settings - a saved API key shows dots in its (otherwise empty) field and the help line under every key field says whether a key is saved. A stored key is never sent back to the browser, which made a saved key look lost.

## 0.27.0 - 2026-12-08

- Changed: AI Assistant - Claude models are now the 5.5 family (Opus 5.5, Sonnet 5.5, Haiku 5.5). A model saved from an older list (Opus 4.8, Sonnet 5, Haiku 4.5) moves to the current model of the same family once.
- Added: AI Assistant - the list of Claude models updates itself. Once a day (and when an admin page is opened with a list older than a day) the plugin asks Anthropic's model list with the site's own key and offers the newest Opus, Sonnet and Haiku; without a key or offline the built-in 5.5 list is used.
- Changed: AI Assistant settings - only the key and model fields of the chosen provider are shown (no more OpenAI or DeepSeek fields while Claude is selected). The new button "Add a backup provider" reveals a "Backup AI provider" choice; the backup answers only when the default provider fails. Sites that never chose a backup keep the earlier behaviour (any other provider with a key) until the settings are saved.
- Added: AI Assistant in the WordPress menu (Content, or under Posts when the hub is off) with a count bubble: visitors waiting for an operator plus new inquiries, refreshed every 30 seconds. Shown with the other module links.

## 0.26.1 - 2026-12-08

- Fixed: the release zip (0.24.0 - 0.26.0) was missing `vendor/ux1-ai-core/src`, so the AI Assistant module fataled with `Class "Ux1\AiCore\Provider\ClaudeProvider" not found`. The package now ships the complete AI core, and the release build verifies the unpacked zip against the core's `checksums.json`.

## 0.26.0 - 2026-12-08

- Added: Dashboard Widgets - at the bottom of the wp-admin dashboard (administrators only) a link "Dashboard settings" to the module screen and a button "Edit the dashboard here". The button opens a dialog with every dashboard widget and its settings, as on the module screen: Enabled (widgets of UX1 Studio), Shown (hide for everybody) and Show to (roles), as switches. Every change is saved at once through the same rules as the module screen and the box on the page follows when it can. Translated to Czech together with the new strings of 0.25.0 and 0.25.1.

## 0.25.1 - 2026-12-08

- Added: AI Assistant - new setting "Show the chat only to logged-in administrators (for testing)" on the Widget tab. When ticked, the chat bubble is rendered only for users who can manage options, so the chat can be tried on the live site while visitors see nothing.

## 0.25.0 - 2026-12-08

- Fixed: Migration wizard, Redirects - rules are imported with the target they have in the old plugin. A switched-off rule no longer repoints the rules in front of it (a chain `/pary/ -> /leto/pary/ -> /leto/pary-old/` with the second rule off used to end as `/pary/ -> /leto/pary-old/`), and the import no longer flattens chains at all. The module's own flattening of hand-made rules is unchanged, except that a switched-off rule is never treated as a way out of an address.
- Fixed: Migration wizard, Redirects - a rule that is switched off in the old plugin is no longer reported as an error (e.g. "would create a loop"). If the module would refuse it, or UX1 Studio already has a rule for the address, it is listed as "turned off in the old plugin, not transferred".
- Changed: Migration wizard, Redirects - when UX1 Studio already has a different rule for an address, the report shows both targets side by side, and a new option "use the rule from the old plugin" replaces the existing rule (off by default, the existing rule is kept).
- Fixed: Migration wizard, Post Types Order - menu labels ("Příspěvky") and admin URLs (`edit.php?post_type=page`) in the old settings are converted to post type slugs; entries the module cannot order are skipped with a warning and the valid ones are transferred instead of the whole setting being dropped.
- Fixed: Migration wizard - the switch no longer deactivates the old plugin of a source whose verification failed (a rule that was not transferred, a value the module did not accept). The plan lists such plugins as staying active and the switch result says why.
- Changed: Login page, split layout - an uploaded logo now replaces the round black badge above the form instead of being drawn over the media panel; the logo and the heading are centred. The setting "show logo over the media panel" is gone.

## 0.24.0 - 2026-12-01

- Changed: CAPTCHA placement now defaults to "Inline widget in the form" (new installs): the Cloudflare Turnstile check sits inside the login form, so there is no separate verification page and no extra "Continue" click. Sites that already saved the "Standalone page before login" option keep it.
- Changed: the split login screen draws its media panel as a rounded card (10 px radius) with a 15 px white frame around it.

## 0.23.0 - 2026-12-01

- Added: Content Sync - the "Role and connection" tab has a one-click "Connect to UX1 Network app" card (until now the connection existed only in the new-site wizard). After the connection UX1 Network app sends the browser back to this tab. A site that is not connected and manages no nodes opens the module on this tab instead of the empty node list.

## 0.22.0 - 2026-11-26

- Changed: AI Assistant, Blog Pilot - articles are now written by the shared AI core (ux1-ai-core 0.4.0, content pipeline) instead of the plugin's own prompt: all 33 article types, a clean HTML body (no Markdown conversion), SEO structure rules, the date of today in the prompt, links to the site's own latest posts, and an automatic second attempt when the article comes out shorter than the chosen length. Existing generators, schedules and settings keep working unchanged; token usage is logged once per article (all attempts summed).
- Added: Blog Pilot - "Suggest topics" in the generator form: the AI proposes topics from a brief (by default built from the site name and tagline), never repeating the titles that already exist on the site or in the generator. Tick, edit or replace single proposals, then add them to the generator's topics (the angle, keyword and article type are remembered for the article) or write the posts straight away.
- Added: Blog Pilot - calendar scheduling: a new post status "Scheduled (publish plan)" creates the posts as WordPress scheduled posts. The publish plan sets a number of posts per day or week, or spreads them over a date range, inside a time window on chosen weekdays, in the site time zone; days and minutes already taken by scheduled posts are avoided.
- Added: Blog Pilot - "Calendar" view: a month grid with the generated and every scheduled post; click a post to open it in the editor, change the date and time of a scheduled post right in the grid (REST `POST .../blog-pilot/posts/{id}/schedule`).
- Added: Blog Pilot - "Approval" view: generated drafts and pending posts with a sandboxed preview and the decision per post - approve (publish now, at a chosen time or in the next planned slot), edit in WordPress, write the article again, reject (trash) - plus bulk approval that plans the dates automatically.
- Changed: Blog Pilot - the generated-post routes now need only edit_posts and check the capability for each post (edit_post, publish_post, delete_post); generator and topic routes still need manage_options. The AI routes (suggest, replace a topic, write again, run) share a budget of 20 calls per 10 minutes per user. Bulk actions touch only posts Blog Pilot wrote.
- Fixed: Blog Pilot - saving a generator no longer drops its author, category and extra instructions: the config is merged into the stored one. Generator input (topics, article types, schedule, config) is now cleaned and validated on the server.
- Changed: database upgrade 3 for the AI Assistant: the generated-post log gets `keyword` and `summary` columns (empty for old rows).

## 0.21.1 - 2026-11-26

- Fixed: AI Assistant inquiries inbox - the table no longer overflows the content area: date and type share a column, name, e-mail and phone are grouped as Contact, the page shows its path (full URL on hover) and the row actions are icons. "Contact" is translated to Czech.

## 0.21.0 - 2026-11-26

- Fixed: AI Assistant - a product re-vectorization queue whose next batch was lost (two overlapping WP-Cron runs) now resumes by itself in the next admin or cron request instead of staying stuck.
- Changed: AI Assistant - when an image requested in the internal chat cannot be created (e.g. an invalid image key), the error is now written to the AI error log, like in the Content tab.
- Added: AI Assistant - new "Inquiries" tab: the contact messages and callback requests collected by the chat widget (until now only e-mailed and stored) can be browsed with date, type, name, e-mail, phone, message and page, filtered by type and status, marked as handled or new, deleted (also in bulk) and opened together with the related conversation. A badge on the tab counts the new inquiries.
- Fixed: AI Assistant - the product index (used by chat product search and RAG) stored attributes and categories as JSON with escaped characters (`sta u nás. Vyberete si ještě dnes!`) and that raw JSON was also embedded for vector search, which hurt matching of Czech words. Product text is now plain and readable. After the update the products are re-indexed and their vectors re-computed once in the background (batched, once per site); until then search keeps working on the old data.
- Fixed: AI Assistant - a chat session can no longer have two conversation rows: `session_id` is now a UNIQUE key (database upgrade 2). Duplicate rows that already exist are merged first - the oldest row keeps all messages in time order and the most advanced operator handoff state, the extra rows are removed.
- Added: AI Assistant - image generation (Google Gemini or OpenAI gpt-image, through the shared AI core). Settings: image provider, a separate encrypted API key per image provider and the OpenAI image model. The Content Creator tab has a new "Generate an image" card (prompt, style, aspect ratio, resolution or quality, live cost estimate); the result is saved to the Media Library with the prompt as alt text and shown with a link to the media item. It needs the upload_files capability, respects the AI usage limits and is logged in Usage as feature "image" (the usage table has no cost column, so Gemini rows show 0 tokens; the estimated USD cost is stored on the attachment).
- Added: AI Assistant - "Allow images in chat" (off by default): the internal staff chat can generate an image when the user asks for one, using the shared generate_image tool. At most 2 images per reply; the image is shown under the answer from the Media Library attachment, never from a URL written by the model. Needs an image API key and a chat provider with tool support (the Claude Code Bridge has none, so the setting has no effect there). The public visitor widget never creates images.
- Fixed: AI Assistant chat widget - a slow operator poll that returned after the "no operator available" timeout (or after cancelling) brought the "Waiting for an operator" banner back for good and hid the operator button. Late poll answers are now ignored and a hung poll times out after 20 s.
- Fixed: AI Assistant - saving a chat answer no longer overwrites the conversation: the "customer requested / cancelled an operator" notes and operator replies added while the answer was still streaming were lost. Messages are now appended to the stored conversation.
- Fixed: AI Assistant - one chat session could end up with two conversation rows (chat save and operator request inserting at the same moment); the duplicate is now removed.
- Fixed: AI Assistant handoff - an operator can no longer take over (or write to) a request the visitor already cancelled or another operator holds; the inbox shows "The customer has cancelled the operator request" instead of silently succeeding.
- Changed: AI Assistant - knowledge search (chunking, embeddings, vector and hybrid search) now comes from the shared AI core. Fixed on the way: the built-in fallback embedding weighted a question differently from the stored texts (worse matches), vectors of different embedding models were searched together, and documents used a second, different text splitter. Vectors of the old fallback model are re-computed once in the background after the update; until then answers use the knowledge base and full-text search.
- Changed: AI Assistant - the AI providers (Claude, OpenAI, DeepSeek, Claude Code Bridge) now come from the shared AI core ux1-ai-core (vendor/ux1-ai-core), which UX1 Network app uses too. Settings, models and saved keys are unchanged.
- Fixed: AI Assistant - when OpenAI or DeepSeek refused a streamed chat answer (wrong key, quota, unknown model), the visitor got an empty answer and nothing was logged; the error is now logged and the chat falls back to another provider with a key.
- Added: AI Assistant - "Claude Code Bridge (local PC)" provider for development and internal use: talks to a local Claude Code Bridge daemon (token stored encrypted, URL and working directory in Settings). Answers are not streamed and tool calling is not offered; token usage is estimated so limits and statistics count these calls.
- Fixed: AI Assistant settings - a saved Claude or OpenAI model that is no longer in the provider list showed an empty select ("Choose an option"); it is now offered as "(saved, no longer listed)" and saving the form keeps it.
- Fixed: AI Assistant chat widget - product cards under an answer were empty (no name, price or image, link "#") and the FAQ chips under the greeting never appeared. The widget did not unwrap the { data, meta } envelope of the REST API.
- Changed: AI Assistant chat widget - product card prices are grouped by the page language ("11 890 Kč" instead of "11890.00 Kč").

## 0.20.1 - 2026-11-25

- Fixed: the text of a consent field (Form Builder, "Acceptance" and "Checkbox") accepts a link, so you can write e.g. `I agree with the <a href="/gdpr">GDPR policy</a>`. Until now the tags were stripped when saving. Only links (http, https, mailto) and basic emphasis (strong, em, br) are kept; any other HTML is removed.

## 0.20.0 - 2026-11-20

- Added: a new Cookie Consent template "Categories" (accordion). One light card in the corner with a centred heading and a close cross, the categories as grey rows with a switch (necessary ones marked "Always on") and a chevron that opens the description and the services, equal "Accept all" and "Reject all" buttons side by side and "Save settings" under them, the policy link at the bottom. Its own indigo and slate palette is used until you set your own colours. The close cross declines when nothing has been chosen yet.

## 0.19.1 - 2026-11-19

- Added: the e-mail action of Form Builder has Sender name, Sender e-mail and Reply to (merge tags such as {email} work in Reply to and the sender name). Left empty, the mail goes out as before, from WordPress / the SMTP module.
- Changed: "Send to" of a new e-mail action and of the notification in the ready-made templates is preset to the site administrator e-mail instead of an empty field. Existing actions are not touched; their empty field shows the administrator e-mail as a hint.

## 0.19.0 - 2026-11-19

- Changed: Form Builder opens on what you use most. The list of forms is on top, the ready-made templates and the new-form field hide behind the "New form" button (they are open from the start while there is no form yet). Under the list there is a "Submitted data" table with what each visitor filled in (up to three fields per row), filters by form, status, date range and full text, CSV export and the detail with the action log. A click on the number of submissions of a form filters the table to that form. The separate "Submission archive" button is gone.
- Changed: the Form Builder dashboard widget (Dashboard Widgets module, "Dashboard widget: form submissions") shows the last 15 submissions with the fields the visitor filled in and an unread marker, and lets you filter them by form.
- Added: the quick navigation overlay (UX1 Studio menu item) has a search field, like the module list in the app. It filters cards by name and description without regard to diacritics and hides empty groups. Enter opens the first match, Esc clears the query first and closes the overlay second.

## 0.18.5 - 2026-11-19

- Fixed: in the vertical admin menu (Admin Customiser, Menu Organizer) an expanded submenu no longer spills out of the sidebar; it keeps the width of its parent item. The stray black pointer arrow WordPress draws on the right edge of the current menu item is hidden, as it clashed with the expand chevron.

## 0.18.4 - 2026-11-18

- Changed: the UX1 logo in the Cookie Consent banner is much quieter again, as the original signature was: smaller (24 px) and faint (14 % opacity, 30 % on hover or focus), still white on a dark banner and grey on a light one. Full contrast in forced-colours mode.

## 0.18.3 - 2026-11-18

- Changed: the UX1 logo in the Cookie Consent banner is now monochrome and follows the banner background: white on a dark banner, light grey on a light one (computed from the banner background colour; browsers without relative colour support use the text colour). The bolt still draws itself once.

## 0.18.2 - 2026-11-18

- Changed: the UX1 signature in the Cookie Consent banner now matches the logo on ux1.cz: an orange lightning bolt that draws itself once when the banner appears, followed by the heavy UX1 wordmark (the old grey italic "by UX1" is gone). It still sits in the same corner of every template, stays a single link with an accessible name, respects `prefers-reduced-motion` and forced colours, and can be switched off with `uxstudio_consent_show_branding`.

## 0.18.1 - 2026-11-14

- Changed: Dashboard Widgets on a new installation (including the module switched on by the setup wizard) now also hides the WordPress widgets Activity and At a Glance. Hidden at once, for everybody: Activity, At a Glance, Site Health Status, Welcome, WordPress Events and News. The UX1 Studio Notes widget now starts switched off (it used to be on and hidden at once). A site that already has settings for the module is not touched; the widgets can be shown again in the module's table. The setup wizard card for this module says what it does now.

## 0.18.0 - 2026-11-14

- Added: Pixel & Tag Manager takes a Google Tag Manager container ID (`GTM-XXXXXXX`). The container script goes into the head, the noscript iframe right after the opening body tag (through `wp_body_open`). With the Cookie Consent module on, the container is held back until the visitor allows statistics or marketing (in advanced Consent Mode it loads at once, as a Google tag), and the noscript iframe is left out. The consent module lists it as a statistics service.
- Added: Czech translation of the new field and its help, `tests/pixel-gtm.php`.

## 0.17.4 - 2026-11-14

- Changed: the Third-Party Login buttons now sit above the login form, under the "Welcome back" heading, with a divider ("or sign in") between them and the fields, like the login screen of UX1 Network app. They show only on the plain sign-in screen (not on lost password, reset, registration or the "check your e-mail" page). They are added through the `login_message` filter instead of `login_form`.
- Added: Czech translation of the divider.

## 0.17.3 - 2026-11-14

- Changed: the Third-Party Login buttons on the login screen look like those of UX1 Network app: two columns, white with a thin border, the logo of Google, Facebook, Apple or Seznam and just the name (the full "Sign in with ..." stays as the accessible name). They follow the 44 px / 10 px rounding of the Split login layout and no longer turn blue under the WordPress button styles.
- Added: `tests/third-party-login-buttons.php`.

## 0.17.2 - 2026-11-14

- Fixed: Third-Party Login (Google, Seznam, ...) works on a site connected to UX1 Network app without typing anything in. The setup wizard stores only the node key, so the module's own "HMAC secret" stayed empty and no login buttons appeared. The module now fetches the secret from UX1 Network app (`site_config&action=google_secret`, signed with the node key, cached encrypted) and takes the UX1 Network app URL from Content Sync. A "regenerate" in UX1 Network app can no longer leave a stale copy: the secret is fetched fresh on every login start. The two fields in the module stay only as an override for a site that is not connected, or one that uses another UX1 Network app. "Allowed roles" is unchanged (empty still blocks everybody).
- Added: `Core\CentralApp\LoginSecret` (the shared fetch), `tests/login-secret.php`.

## 0.17.1 - 2026-11-13

- Changed: the central application is now called UX1 Network app in every text shown to the user (module screens, setup wizard, help, notices, module descriptions, translations and docs). The name is not declined and has no article in English. Identifiers stay as they are: class names, namespaces, option keys, REST routes, hooks and URLs.

## 0.17.0

- Changed: the product is now called UX1 Studio (display name in the plugin header, admin menu, texts, translations and docs). Identifiers stay as they are: slug and folder `ux-studio`, text domain, `uxstudio_` prefixes, `UxStudio` namespace, REST namespace and GitHub repo.
- Changed: the Cards view of the module launcher now always shows 4 equal columns (was: as many 240 px columns as fit).

## 0.16.2

- Fixed: Forms e-mails (notification and autoresponse) no longer arrive as raw quoted-printable text with a broken subject ("=??Q?..."). The multipart/alternative body was built by hand and handed to wp_mail(), which left PHPMailer with an empty charset and quoted-printable on the whole multipart; the HTML now goes out as a normal text/html body with the plain text as PHPMailer's AltBody, so PHPMailer builds a valid multipart itself.

## 0.16.1

- Added: Cookie Consent setting "What opens when the visitor wants to change the choice" (Display): the category settings (default, as before) or the banner as on the first visit, from which Customize leads on to the categories. Applies to the floating button, the shortcode and links to #uxc-open.
- Changed: the UX1 signature in the Cookie Consent banner is now the text "by UX1" in the system font (set by CSS `::before`/`::after`, no SVG, no text node): UX1 in italic black weight 32 px with a thin stroke so it stays heavy where the system font has no black weight, "by" at half size; very light (opacity .1, only slightly darker on hover: .18) and 5 px further from the top right corner, in all four templates. Headings keep room for it on the right, the classic bar and the slim bar give it its own column (under the buttons on a phone) and the settings dialog of the slim bar gets space above the text, so it covers nothing (checked in 14 variants on desktop and phone, axe clean).

## 0.16.0

- Changed: the help of an option is a round "?" button next to the control instead of the expanding "Details" under it (PLAN 43). Hover, focus or click opens a floating window with the same content (up to 460 px wide, kept inside the screen, closes with Escape, a click outside or when the pointer leaves); a click pins it, Enter moves the focus into it. Works with the keyboard and by touch, in the light and dark theme, also in the setup wizard.
- Changed: the module "Classic WordPress screens" is now called "Classic WordPress editor and widgets" (Czech: Klasický editor/widgety WordPressu), in the module list, the launcher and the search.
- Changed: the default layout of the login screen is Split (media panel and form) for new setups (PLAN 43). The starter pack ("Hide WordPress") sets it when it turns the login customisation on for a plain login page. A site that already had the login customisation on but never saved a layout keeps the classic one (one-time upgrade step `login_style`), and so does a site that was migrated from LoginPress or White Label CMS. A layout that is saved is never touched.
- Changed: Dashboard Widgets, one screen for all widgets (PLAN 43). The tabs Hidden widgets, Custom widgets and Widgets from other modules are one table of every widget of the dashboard with filters by type (WordPress, plugins and themes, UX Studio widgets, UX Studio modules), state (on, off, hidden, limited to roles, not found), source and a search. Each row says what the widget is (type and the name of the plugin or module), has a switch "On" for the widgets of UX Studio (they used to be toggles in two other tabs), the existing "Hide" and "Show to" controls, and a detail with a description and help. A widget that is switched off stays in the list so it can be switched on; a widget whose module is off shows "module off" with a link to the module. Bulk actions got "Turn on" and "Turn off", "Revert changes" also reverts the switches. The old addresses (`tab=hidden`, `tab=custom`, `tab=modules`) open the table with the matching filter. Keys for PageSpeed and Google Analytics stay in the API keys tab (the row detail links there).
- Added: preview of a widget. Point at the eye (or focus it with the keyboard) in a row and a small popover shows the widget as the dashboard draws it, also for widgets that are hidden or switched off. It is drawn by the server (`admin-ajax.php?action=uxstudio_dw_preview`, administrators only, nonce, frame allowed for the same site only, nothing stored, rules and snapshot switched off for the request); a widget that fails, draws nothing without its own scripts or does not answer in 12 seconds shows "Preview not available".
- Changed: a NEW installation of the module (first switch-on, no stored settings) starts with: hidden Notes, Site Health, Welcome and WordPress Events and News, and the two Yoast SEO widgets as soon as they first appear on the dashboard; own widgets on: recent media, tasks, notes, recent user activity; off: disk usage, recent posts, PageSpeed, Elementor forms, visits (GA4); widgets of other modules on: service requests, blocked IP addresses, form submissions, bot throttle, DNS changes, AI Panel; off: WooCommerce orders and top products. Existing settings are never changed. New hook `BaseModule::on_enable()`, called once when a module is switched on.

## 0.15.0

- Added: a small grey UX1 signature in the Cookie Consent banner (PLAN 42.23), in all four templates: the word UX1 drawn as a 315 B inline SVG (no font, no request), a link to https://ux1.cz/ that opens in a new window, with an accessible name, a visible focus ring and the place after the buttons in the tab order. It sits in a free corner of each template (padding corner of the classic box and of the card, the button row of the tabs, a reserved column or strip of the slim bar) and never covers a button or text. Switch it off with `add_filter( 'uxstudio_consent_show_branding', '__return_false' );` (no setting in the admin). The live preview shows it too. `consent.min.js` +582 B (+217 gzip), the template styles +95 to +385 B.
- Added: the appearance settings of the Cookie Consent module differ by the chosen template (PLAN 42.22). Only the fields that make sense for the template are shown, the colours are shared. Classic: layout, side of the box (only for the box), corner radius. Tabs: placement (a panel at the bottom centre or a bar across the full width), the tab About cookies on or off, maximum width of the panel (480 to 1400 px). Card: side, the cookie icon on or off, shape of the buttons (round or rounded rectangle, reject and accept equally strong in both), corner radius of the card (0 to 40 px). Slim bar: placement (bottom or top of the page), the link to the privacy policy on or off. The defaults are the look the templates had, so nothing changes on existing sites. The live preview shows every choice at once. The banner config gets a short `o` object with the options of the chosen template only. The `show_if` of the settings form can now also say "or" (`{ any: [ ... ] }`, nested lists are "and").
- Added: the template of the cookie banner is chosen with tiles with a picture (a small drawing of the page and of where the banner sits, the name and one sentence) instead of a drop-down, and the live preview changes at once. It is a general field type `image_choice` of the settings schema (`options`, `images`, optional `descriptions`; a radio group with arrow keys, validated on the server like a `select`, also in the export and import of settings), usable by any module. The four drawings are own SVG files of about 1 kB (`assets/consent/templates/`).
- Fixed: a drop-down (and the new tiles) of the settings form showed "Select an option" instead of the default value while the saved values were still loading or when the saved value was empty or no longer one of the options. The form now shows the default of the field in such a case. The drop-downs and number fields of the form also got the `id` that their label points to (screen readers read the name).
- Added: four looks of the cookie banner, chosen in the new "Template" setting of the Cookie Consent module (Appearance, PLAN 42.20) and shown at once in the live preview. Classic (the default, unchanged, so existing sites look the same), Tabs (a wide panel at the bottom with the tabs Consent, Details and About cookies, a row of switches for the categories, and the buttons Reject, Allow selection, Allow all), Card (a light rounded card in the corner with a small cookie icon and two round buttons of the same size and strength for rejecting and accepting; it uses the same default colours as the other templates; shorter default button texts that your own texts always override) and Slim (one thin bar across the bottom with a short text and three buttons). The behaviour is the same in all of them (categories, Consent Mode, consent records, `uxConsent`, keyboard, screen readers). The style of the chosen template is a small separate file (`consent-cookiebot`, `consent-cookie`, `consent-slim` as `.min.css`, 0.4 to 0.9 kB gzip) loaded only when that template is chosen. The Layout setting shows only for Classic.
- Fixed: Cookie Consent banner on screens up to 480 px wide: the centred settings dialog of the corner box was pushed out of the screen to the left. A theme that greys every `<label>` no longer greys the category names (contrast).
- Added: the legal pages wizard of the Cookie Consent module fills in the details of the controller from what the site already has (PLAN 42.19). The button "Load details from the site" (and automatically the first time, when nothing is saved yet) suggests the name, company number, VAT number, address, register entry, e-mail, telephone, and the purposes of processing, each with its source: the WooCommerce shop address, the Organization of Yoast SEO, Rank Math, SEOPress or All in One SEO, Complianz, the Contact page and the footer, and last the administrator e-mail (marked "check it"). "Verify in ARES" looks the company number up in the Czech public register and offers the official name, seat and VAT number; it runs only when pressed. Only empty fields are filled, a different value is offered next to a filled field, and nothing is saved until you press Save. New route `GET consent/legal/detect`.
- Added: live preview of the cookie banner in the Cookie Consent settings (tabs Display, Texts and Appearance). It shows the real banner (the same `consent.min.js` and `consent.min.css` as on the site) and redraws while you type, before you save; switches for the first layer, the category settings, the floating button and the placeholder of an embedded video, and for a desktop or a 390 px wide screen. The server builds the preview config from the unsaved values with the same code as the live banner (`POST consent/preview-config`, administrators only, nothing is stored). The preview runs in an iframe with `sandbox="allow-scripts"` and no `allow-same-origin`, so it cannot write the consent cookie of the admin, send consent records or ask for the region; the banner script has a preview mode (`cfg.preview`) in which nothing is stored, sent or reloaded. `TopicSettings` got an optional `aside` panel next to the form.
- Fixed: Cookie Consent, browser QA of the whole module. The placeholder of a held-back iframe was wider than its container on narrow screens (missing `box-sizing`), which made phones scroll sideways. The CSV export of consent records lost its security token (the link was HTML-escaped) and answered 403. The Services and cookies tab now says that a script pasted directly into a page is held back only with the option "Also catch snippets pasted directly into the page". Czech translations of all phases of the module and of the migration step are added.
- Added: Cookie Consent module (PLAN section 42, phase F1). A light banner (about 4 kB over the wire) with necessary, preferences, statistics and marketing categories; equal accept and reject buttons; a small button and the shortcode `[uxstudio_cookie_settings]` to change the choice later. Tracking scripts and third-party iframes (YouTube, maps and others) are held back until the visitor agrees. Google Consent Mode v2 (off, basic by default, or advanced), an option to show the banner only to European visitors (Cloudflare `CF-IPCountry`), integration with Pixel & Tag Manager and GTM Kit. Complianz, Cookie Notice, CookieYes and Cookiebot are reported as a conflict.
- Added: the banner pushes a `uxc_consent` event (`uxc_preferences`, `uxc_statistics`, `uxc_marketing`) to the dataLayer on every page, so Google Tag Manager tags that do not read Consent Mode (Meta Pixel, Sklik, TikTok, Hotjar) can be fired only with consent. The Consent Mode help explains how.
- Changed: the Forms marketing-consent detection (Sklik) also reads the new banner.
- Added: Cookie Consent, phase F2. The cookie catalogue is now shared with the CSP module (`CspServices::consent_services()`): for every known service the provider, country, transfer mechanism, privacy policy and its cookies with purpose and lifetime (Czech and English), including the necessary cookies of WordPress, WooCommerce and the banner itself. Services without a list of their own use the bundled Open Cookie Database (Apache License 2.0, reduced copy; import script `bin/import-open-cookie-database.php`). The banner shows the cookies of every service when the visitor opens the detail; they are loaded on demand, so the page and the banner config stay small. New tab Services and cookies on the module page: a weekly (and on request) inventory of the external hosts of your pages and CSP reports, with a queue of unknown hosts that you put in a category or mark as necessary (stored as an own blocking rule). `Report::site()` returns the complete list of services and cookies by category for the cookie policy and the scanner of later phases.
- Fixed: the Cookie Consent public routes (`consent/region`, `consent/cookies`) are now on the public REST list, so the region check also works when REST is limited to logged-in users. A Google tag script with a GA4 id is listed as Google Analytics and with an Ads id as Google Ads; `analytics.google.com` is classified by the catalogue, not by the google.com embed rule.
- Added: consent records in the Cookie Consent module (PLAN section 42, phase F5), the proof of consent under GDPR article 7. Every answer to the banner is saved with a random anonymous consent ID (also kept in the `uxs_consent` cookie and shown in the cookie settings of the banner), the time, the consent version, the categories allowed, the kind of answer (accept all, reject all, own choice, withdrawal) and the page path. No IP address, no browser details, no query string. Records are kept for 3 years by default (30 to 3650 days, deleted daily). The module page has a "Consent records" tab with an overview, a look-up by consent ID and a CSV export; the dashboard shows the share of answers. The banner script grows by about 0.4 kB gzip.
- Added: legal pages in the Cookie Consent module (PLAN section 42, phase F4). A new tab "Legal pages" has a short wizard for the controller (name, company number, address, contacts, data protection officer, supervisory authority, purposes of processing with their legal basis and retention, recipients) and makes the cookie policy, the privacy policy and, for a shop, the consumer terms and conditions as normal WordPress pages. A page holds the shortcode `[uxstudio_legal doc="cookies|privacy|terms"]` and is filled live: the list of cookies and services comes from the same report as the banner, recipients and transfers outside the EEA are pre-filled from the services found on the site, and delivery and payment methods are read from WooCommerce. Czech and English texts (by the site language), written for this plugin. Every change of the text makes a new numbered version with the date it came into force; earlier versions stay in a history in the admin and under the text on the page. The privacy page, the cookie page and the terms page are set as the WordPress privacy page, the link of the banner and the WooCommerce terms page where nothing is set yet. The terms version (number, date, fingerprint) is stored in the meta of each new WooCommerce order and shown on the order screen. `[uxstudio_cookie_table]` prints just the tables of cookies. The texts are templates, not legal advice: have a lawyer check them.
- Added: Cookie Consent, phase F3, the dynamic scan. UX1 Network app opens your home page and a few more pages in a real browser three times with a clean profile (without consent, after "Accept all", after "Reject all") and sends the plugin what it saw: cookies (never their values), storage keys and requests to other hosts, each with the moment it appeared. The plugin judges it with its own catalogue: a cookie or a request to a tracking host that needs consent but appears without consent or after the visitor rejected is a violation (unknown cookies are never violations, they wait to be classified; with Consent Mode advanced the Google pings before consent are not counted). New tab Scan on the module page with the result, the violations, the unknown cookies and a button to ask UX1 Network app for a scan; unknown hosts of the scan join the queue of the Services and cookies tab; `Report::site()` gets `scan_at` and `scan_cookies`. Two new signed routes for UX1 Network app (`content-sync/node/consent/scan-plan` and `scan-result`) and two admin routes (`consent/scan`, `consent/scan/request`).
- Added: migration from Complianz (free and premium) in the migration wizard (PLAN section 42.16, Cookie Consent phase F6). The plan lists what moves (consent mode, expiry, blocking, banner texts, colours and position, own blocking rules from the Script Center, company details for the legal pages, a Google Analytics ID for Pixel & Tag Manager) and what does not (Do Not Track, soft cookie wall, custom CSS, logo and animation, own cookie descriptions, scripts added in the Script Center, other legal documents). Pages that hold `[cmplz-document]`, `[cmplz-manage-consent]`, `[cmplz-cookies]` or the Complianz document block are rewritten at the switch to `[uxstudio_legal]`, `[uxstudio_cookie_settings]` and `[uxstudio_cookie_table]`: the page, its address and its slug stay, the original content is kept (post meta and a WordPress revision) and written back when the switch is undone. While Complianz is off, its shortcodes and block still work in content the migration did not touch. Visitors who already chose in Complianz are not asked again (the old `cmplz_*` cookies are read once, only for the same policy number). Things that would silently stop when Complianz goes (scripts from the Script Center, a Google Tag Manager container or another analytics tool that only Complianz inserts) show as a failing test of the safe preview, so the switch needs an explicit confirmation. New smoke test "one banner, converted legal pages render".
- Added: `window.uxConsent.acceptAll()`, `rejectAll()` and `set( { preferences, statistics, marketing } )` for automation (the dynamic scan of UX1 Network app uses them). They do exactly what the buttons do: cookie, consent record and `uxc_consent` event.

## 0.14.3

- Security: automatic updates of UX Studio now check the Ed25519 signature of the release package (`ux-studio.zip.sig`). An update without a valid signature is refused and the installed version is kept.

## 0.14.2

- Changed: release packages are now signed (Ed25519, `ux-studio.zip.sig` next to the zip). This version does not check the signature yet; the next version turns the check on.

## 0.14.1

Security release: fixes found by a security review of the REST lock, the MCP tokens and several modules.

### REST API only for logged-in users (Security)

- Fixed: the lock decides by the route and method WordPress really serves, not by the URL. A public address with another route in the POST body (`rest_route=`), `?_method=` or `X-HTTP-Method-Override` no longer gets an anonymous visitor into a locked route. The check runs again right before the endpoint, so another plugin's filter cannot undo it.
- Fixed: every sub-request of a WooCommerce Store API batch and every embedded link (`_embed`) of an anonymous request is checked against the same list, so a public route is no way into `/wc/v3`, `wp/v2/users` and other locked routes.
- Changed: the WooCommerce Store API (products, cart, checkout) and Contact Form 7 stay reachable for visitors with the lock on, only with the plugin active. Store API product reviews stay locked (they list reviewer names and avatars); a site that uses the WooCommerce review blocks can open them with the `uxstudio_rest_lock_private_routes` filter.
- Unchanged: requests that another sign-in method lets in (for example Jetpack and WooCommerce services signed by WordPress.com) and logged-in users without a REST nonce (they run as a visitor) pass as in 0.14.0.

### MCP tokens and AI tools

- Fixed: a token works only on the MCP route the REST server really serves; the same request with another route in the body or a method override is refused and logged out.
- Changed: a token without the `admin` scope (read, write, migration) never has `unfiltered_html`: what the AI tools write goes through the same HTML filter as for an editor without that capability.
- Changed: creating, changing and deleting users, changing WordPress settings, creating WooCommerce orders and editing Elementor widgets need a token with the `admin` scope. New AI tools that change something need `admin` by default until they are listed as safe for `write`.
- Changed: a `write` token cannot change protected meta (keys starting with `_`, for example Elementor data or product prices) or meta with non-ASCII keys, and cannot change order meta rows by id; sending back the value that is already stored is allowed. Other meta values are HTML-filtered. Admin-scope tokens are not limited by this, also on sites without `unfiltered_html` (multisite, `DISALLOW_UNFILTERED_HTML`).
- Changed: WooCommerce download files of a `write` token must be a canonical URL in an approved download directory, and only with WooCommerce "Approved download directories" turned on; a local path or a URL outside the list is refused.

### Other hardening

- Fixed: JSON-LD structured data and inline JSON of scheduled tasks escape `<` and `>`, so a title or text with `</script>` cannot break out of the script block.
- Fixed: HTML generated by AI is sanitized before the preview in the administration.
- Fixed: the Post Type Switcher changes only to the post types on its list of switchable types.
- Fixed: Cron Control accepts only a valid IPv4/IPv6 address or CIDR range in the IP allowlist (prefix 0-32 / 0-128); invalid entries are ignored and shown on the module page with the request to fix them. The `.htaccess` rules of `wp-cron.php` are rewritten once after the update.
- Note: signing of plugin updates is not turned on yet in this release.

## 0.14.0

- Added: Indexing Notice is now "Indexing & Sharing". After you save a change to a published post, page or product, Facebook fetches the new title, description and image of the link about two minutes later (only the saved post, every public content type). The Facebook keys come from UX1 Network app, or you enter your own App ID and App Secret (the fields show only with that choice, with a "Verify keys" button; the secret is stored encrypted and never exported).
- Added: IndexNow in the same module tells Bing, Seznam and other search engines about the changed page right away. The key is served at `/<key>.txt` without a file in the site root. It stays off while Rank Math, Yoast or the IndexNow plugin already send IndexNow.
- Added: nothing is sent from a site hidden from search engines, in maintenance mode, for password protected or noindex posts, or from a copy of a site. A refresh button in the post row and in the editor, plus a link to the LinkedIn Post Inspector (LinkedIn has no API for this).
- Added: UX1 Network app step of the new-site wizard comes right after Welcome, so the recommended modules already use the connection. Coming back from UX1 Network app (also after cancelling) continues on the module step.
- Added: a stable site id. The connection with UX1 Network app survives moving the site to another domain: the site reports the new address and UX1 Network app updates it by itself and keeps the history. A copy of a site (staging made from production) is recognised, its connection pauses with a notice and a "Connect as a new site" button; a paused site asks once a day and resumes when UX1 Network app takes it back.
- Changed: sites already connected to UX1 Network app get Indexing & Sharing switched on once after the update, with a notice. A module switched off on the Modules screen from now on stays off.

## 0.13.0

- Added: the migration wizard switches over by itself once the verification shows that everything matches: the modules are turned on and the migrated plugins are deactivated, without a click. A box on the verification step turns this off. The safe preview becomes optional in this path; the undo (30 days), the live check after the switch and the automatic revert stay. A preview that was run and failed still blocks the switch, and a new login address still waits for your confirmation.
- Fixed: a migrated plugin could stay active after the switch. Other editions of a plugin (for example FileBird Pro next to FileBird, or a Lite and a Pro of the same plugin) are now deactivated together with it, a plugin that stays on is deactivated again silently (and network-wide on a network), and the switch reports any plugin that still could not be deactivated instead of passing over it.
- Added: Czech translations of the Top Bar slideshow, the repeater field, the module links and the Content hub of the WordPress menu, the count badges and the new wizard texts.

## 0.12.0

- Added: UX Studio modules in the WordPress menu (Admin Customiser, "Sidebar menu"). "Add UX Studio modules to the menu" puts a link to each module that is switched on into the matching place: Content, Media, Tools, Settings, Users and Appearance. The main "UX Studio" item stays as it is. Administrators only.
- Added: "Merge content into one "Content" item" moves Posts, Pages and your own content types out of the top level into one "Content" item (WooCommerce products and Elementor templates keep their own item). With the module links on, the content modules (Top Bar, Popups, Exit Popup, Forms, Opening Hours, Notice Board, Reviews, Redirects, Folders) are listed there too. The Menu Organizer files the hub under its Content category.
- Added: small counts next to module links for unread form entries, open Vulnerability Scanner findings and e-mails that failed in the last 7 days (switch "Show counts next to module links"; cached for 5 minutes).
- Added: the setup wizard has a recommended, pre-ticked item "Tidy WordPress menu" that turns on the Menu Organizer, the Content hub and the module links.
- Added: the filters `uxstudio_module_menu_links` and `uxstudio_content_hub_exclude` adjust the links and the types the hub does not take over.

## 0.11.0

- Added: the Top Bar can rotate several messages like a slideshow. Next to the simple bar text there is a new list "More messages": each message is either text only or heading and text, has its own "Show from" and "Show until" time and a Published switch, and can be reordered or removed. The seconds per message are configurable. A single active message behaves as before (long text scrolls); with two or more the bar switches between them and pauses on hover.
- Added: a reusable `repeater` settings field type (a list of items with their own sub-fields), also understood by the settings export and import.
- Changed: the migration wizard draws yes/no values with icons instead of the check and cross characters, which rendered inconsistently in some fonts.

## 0.10.1

- Chat language has a new option "Automatic (language of the site)": Czech sites chat in Czech, all others in English. It also drives the language of generated content and of the SEO topic research.
- Wording: the 25 "Enable ..." labels of toggles and buttons now read "Turn on ...", in line with "Turn on/Turn off" used elsewhere. "Disable ..." labels were left as they are, because they name what the option blocks (for example "Disable theme updates").

## 0.10.0

Post-audit release: plain-language help for the settings of almost every module, a glossary of technical terms, a
cleaner and more consistent admin UI, and fixes found by the audit.

### Help and glossary

- Added: plain-language help (what it does, what changes, the risk, when to turn it off) for the settings of Security,
  Disable Auto Updates, Vulnerability Scanner, SMTP E-mail, E-mail Log, E-mail Health, Bot Throttle, Third-Party Login,
  AI Assistant, AI Markdown, Admin Customiser, Clean Profiles, Dashboard Widgets, User Last Login, Exit Popup,
  Maintenance Mode, Push Notifications, Review Aggregator, Opening Hours, Link Manager, Redirects, Pixel and Tag
  Manager, Instagram Feed, Notice Board, Google Review Request, Post Gallery, Top Bar, Image Optimizer, Auto Image
  Upload, Content Sync, Cron Control, Page Load, DNS Manager, Code Snippets, Download Files, Duplicate Post, Export
  Posts, Export Users, Folder Manager, Quick Image and SVG Upload. The coverage test baseline is now empty.
- Added: help lines for the fields of the AI Assistant tabs (BlogPilot, Content Creator, Knowledge Hub, RAG Training)
  and the Elementor Import page, and for pages of Forms, Notice Board, Push Notifications, Redirects, Instagram Feed,
  Service Requests and Google Review Request.
- Added: the glossary explains 20 more terms (CAPTCHA, CVE, reverse DNS, tokens, system prompt, YAML, speculative
  loading, prefetch, prerender, exit intent, GA4, Retry-After, HMAC, must-use plugin, post meta, taxonomy, revisions,
  DISABLE_WP_CRON, ALTERNATE_WP_CRON, GDPR). A test checks that every `[[term]]` marker has a glossary entry.
- Changed: option names are shorter and the detail moved to the help (for example the client IP source choices in
  Security). The help for the login attempt limit states the real defaults (3 attempts, 30 minutes).
- Changed: settings that only matter for another value are hidden until it is chosen (Maintenance Mode, Exit Popup,
  Link Manager, Push Notifications, Review Aggregator, Opening Hours, Notice Board, Redirects). Saved values are kept.

### Fixed

- Fixed: Bot Throttle reverse DNS check now has an effect. A robot that claims to be a search engine but whose address
  belongs to somebody else is treated as a generic crawler (strong throttling). A real search engine is let through, and
  an address that gives no DNS answer at all is never punished. IPv6 crawlers are checked with AAAA records.
- Fixed: Bot Throttle blocklisted User-Agents now get the strict plan the setting promises (they were only lightly
  throttled).
- Fixed: Third-Party Login no longer creates an account for a role that is not allowed to sign in; the role is checked
  before the account exists.
- Fixed: the visitor chat widget speaks the language chosen in "Chat language" everywhere: buttons, forms, rating,
  errors, FAQ, default texts and the answers of the public REST routes. No Czech is hard-coded in the script.
- Fixed: AI Panel, the AI toolbar, the SEO score panel and the Elementor import messages are translatable (English
  source texts with Czech translations); the 33 BlogPilot article types are translated.
- Fixed: the help of Exit Popup, Maintenance Mode, Push Notifications, Review Aggregator, Opening Hours, Link Manager,
  Redirects, Pixel and Tag Manager, Instagram Feed, Notice Board, Google Review Request, Post Gallery and Top Bar was
  not shown (the help files had keys with trailing spaces). The coverage test found it.
- Fixed: the activity log and the dashboard widgets show module names, readable actions, object types and user names
  instead of internal identifiers (actions without a user show "System"); the log filters list only values that really occur.
- Fixed: Email Log shows "Plugin: Disable Emails" instead of "plugin: disable-emails" and an "Unconfirmed" status with an
  explanation instead of the raw "Pending"; the tabs of SMTP E-mail and E-mail Log have distinct names.
- Fixed: Vulnerability Scanner names its real data source (Wordfence Intelligence through UX1 Network app).
- Fixed: Post Gallery lightbox buttons (Close, Previous, Next) are translated; the Gmail "no connected account" error
  of SMTP E-mail is translatable; the Czech plural of "Note" has all forms.

### UI

- Changed: Modules list: plugin conflicts are one summary line (Show / Hide) with a compact list of one row per
  conflict; all counts (All, tabs, Enabled, Disabled) count features and a note explains it; names may wrap to two lines.
- Changed: global settings: one dark mode switch (the sidebar one), the language is shown by name, values line up with
  their labels. Color fields show the color in effect, "Default (theme color)" in plain text and a real Reset button.
- Changed: the Admin Customiser meta box explanation is shown once at the top of the card.
- Changed: media fields: "Select icon / Change icon" for icons, and "Remove" is a small button.
- Changed: Cron Control events are paginated (25 per page), searchable, show the plugin that owns each hook, human
  schedule names and dates in the user's format, and have compact icon actions; the Mode tab explains DISABLE_WP_CRON and
  ALTERNATE_WP_CRON.
- Changed: DNS Manager warns about immediate changes only when DNS management is active; TTL and the Cloudflare proxy are
  explained in the record form. Image Optimizer capabilities are a compact list; Page Load shows the last 24 hours as a
  grid of values.
- Changed: Top bar schedule uses date and time pickers; Reviews buttons sit in a proper row without technical wording;
  the Redirects test box has a clear layout; Instagram steps are a neutral numbered box; AI Markdown cache list is
  paginated, skips deleted posts and has a proper "Regenerate" button.
- Changed: Performance Optimization and Rollback Manager ask for confirmation before they delete data or replace files.
- Changed: long options in select boxes end with an ellipsis instead of being cut in the middle of a word.
- Changed: group names "Export" and "Duplication" are now "Data export" and "Content copying"; "Redirects and 404 errors"
  and "Redirect rules" no longer share one name; "Classic WordPress screens" (group) differs from its features.

### Terminology and translations

- Changed: one wording in English: color, e-mail, allowlist and blocklist, UX1 Network app, turn on and turn off (about 330
  source strings). No dashes in user-facing source strings; options such as "Select a form" no longer have decorations.
- Changed: the Czech translation covers every string of the code (1,869 new entries); themes are "motiv", deleting is
  "smazat", e-mail is spelled with a hyphen.
- Removed: 343 unused md5-named JSON translation files. The app loads one file, `ux-studio-cs_CZ-ux-studio-app.json`;
  `bin/merge-json-translations.php` builds only that file.

### Developer

- Added: `tests/glossary-resolve.php`, `tests/bot-throttle-detector.php`, `tests/third-party-login-role.php`,
  `tests/cron-events-list.mjs`; `tests/chat-locale.php` covers the public chat routes.
- Added: translation helpers `languages/.build/po-apply-dict.py`, `po-set.py`, `po-prune.py` (see `languages/README.md`).
- Fixed: `npx tsc --noEmit` is clean (style sheet typings, Instagram feed editing state, Admin Columns).

## 0.9.4

- Fixed - Admin notices panel: the "New version available" line in the rows of the Plugins list disappeared, so there
  was no update link even though WordPress counted available updates. WordPress marks that line as an inline notice
  (`update-message notice inline`) and the panel moved it into the bell. Inline notices and notices inside list tables,
  forms, meta boxes and the theme browser now stay where they are (also with "hide" instead of "move").

## 0.9.3

- Fixed - Rollback Manager: the list of versions of a plugin or theme returned an error (HTTP 500, `version_compare()`
  was called with the invalid operator `===`, a ValueError on PHP 8), so no row offered a version and the screen kept
  retrying. The installed version is now marked "(current)" in the list, and a row that cannot load shows its own
  "Could not load versions" message without retrying.
- Fixed - Dark mode: headings (feature names in group cards, section headings of settings forms, widget headings),
  the back arrow in page headers, check boxes, the active module filter chip and the colour badges ("Partial overlap",
  "Full overlap", status badges) had a contrast far below WCAG AA (down to 1.05:1). Text, icons and borders now use
  dedicated brand and state colours per theme (>= 4.5:1 for text, >= 3:1 for icons and component borders).
- Fixed - Quick search: every media result is listed once (by object type and ID), the media query no longer passes
  through other plugins' search filters, and a file whose name differs from its title shows the file name next to the
  type, so two uploads of the same picture are no longer taken for one result shown twice.

## 0.9.2

- Changed - The UX Studio launcher (the panel that opens from the UX Studio menu item on every admin screen) shows the
  module icon on every card, the same icon as in the Modules list, also for module groups and their features.
- Added - The launcher can be switched between cards and compact rows (icon, name, description in one line, arrow).
  The switch sits in the header, works with the keyboard (arrow keys) and the choice is remembered in this browser for
  the next opening. Cards stay the default. Only active modules are listed, as before.
- Changed - "Quick Add Post" moved under a new "Dashboard" group together with "Dashboard Widgets" (the same kind of
  group as "Admin appearance"). Each part keeps its own switch and settings; module ids, settings and activation do not
  change, and the old links (`#/module?id=quick-add-post`, `#/module?id=dashboard-widgets`) still open the page. The
  Modules overview, the launcher and the export and import lists show it under the group (once).

## 0.9.1

- New - New-site wizard: two more items are switched on after the installation: "Quick search in the admin bar" and
  "Tidy admin notices" (notices of plugins and WordPress move into the panel under the bell instead of staying on top of
  every screen). Both can be unticked in the wizard. The "Hide WordPress" item no longer decides about the quick search.
- Fixed - Admin notices panel: the cross of a notice no longer reloads the screen. Plugins that dismiss with a plain link
  (`?dismiss=...`) or a small form used to make the browser follow the link; the dismissal is now sent in the background
  and the card disappears at once (the plugin's own script still runs when it has one).
- Changed - Admin notices panel: a green notice from a plugin ("WP Rocket is good to go!", offers, tips) now moves into
  the panel too. A green notice stays on the page only on a screen that is the result of an action (settings saved,
  plugin activated, item deleted ...); WordPress removes those arguments from the address bar early, so PHP decides.

## 0.9.0

- Changed - Admin Customiser settings are laid out in cards. Every tab (Admin screens, Login page, Sidebar menu, Admin
  bar, Custom CSS, Meta boxes) is split into cards with a heading and a one-line description. The first card and every
  card that holds a changed value start open, the rest start closed. The login page tab alone went from 38 loose fields
  to 8 short cards (switch, look and texts, split layout, page colors, background image, form box, input fields, button).
- Added - Fields that only matter when another one is set are shown only then, with a short collapse and expand
  animation (none with reduced motion). On the login page: the split layout card only for the split layout, the MP4
  field only for "Video", the YouTube field only for "YouTube", the image field for "Static image" and "Video" (it is the
  poster of a video), the background image only for the classic layout, and all login settings only while the login
  customization switch is on. Quick search post types, notice options, the server clock position, the menu lock and
  horizontal merge (menu organizer), the admin bar tidy-up options and the icon color follow their switches the same
  way. A hidden field keeps its stored value; it is still saved, exported and imported as before.
- Added - Generic `show_if` schema property (`key` with `equals`, `in` or `truthy`; a list means all must hold) and
  `group` / `group_help` for the cards, drawn by the shared settings form, so any module can use them. Older schemas
  work as before.

## 0.8.9

- Fixed - Custom login address: the page is now marked as not cacheable (DONOTCACHEPAGE and no-cache headers). A page
  cache plugin (found live with WP Rocket) took the address for an ordinary page and kept serving a stored copy of the
  login page, so a changed design or logo did not appear and one copy of the form and its tokens was shared by all
  visitors. After the update clear the cache of the login address once.
- Fixed - Custom login address: wp-login.php is loaded with its global variables ($error, $user_login, $action,
  $interim_login) declared, so every load of the address no longer writes "Undefined variable" warnings to the error log.

## 0.8.8

- Fixed - Login page, split layout: the logo was drawn twice, in the round badge above the form and again over the
  media panel. When "Split layout: show logo over the media panel" is on, the badge now shows its default icon and
  the logo appears only once (over the media). With that option off the badge shows the logo as before. The classic
  layout is unchanged.
- Fixed - Starter pack, "Hide WordPress": it no longer touches a login page that already has its own design. When the
  login page has any of: a layout other than classic, a logo, a background or split media image, a split media address,
  custom CSS, a message above the form, a login color, or customization already switched on, the pack leaves all login
  keys alone (it still hides the admin bar logo, sets the footer text, hides the Help tab and the WordPress version and
  cleans the page head) and says so: "The login page already has its own design, the site logo was not added to it."
- Changed - Starter pack: on a plain login page the site logo is still put on it, but it is now said out loud, as a
  separate line in "What will be set" and in the result, with how to remove it (clear the logo in Admin Customiser >
  Login page, or switch off login screen customization).
- Fixed - Settings: an image field (for example the login logo) now shows a small preview of the chosen image next to
  its buttons. Before, an image set outside the form (such as the site logo set by the starter pack) looked empty.
- Existing sites where the starter pack already put the site logo on the login page are not changed. To remove it,
  open Admin Customiser > Login page and press "Remove" at the login logo.

## 0.8.7

- Added - Admin Customiser, "Admin screens": **Hide Rocket Insights (WP Rocket)**. One toggle (off by default) turns off
  Rocket Insights through the official WP Rocket filter `rocket_rocket_insights_enabled`: the tab on the WP Rocket
  settings page, the score and recommendations in its sidebar and dashboard, the column in the post lists, its notices and
  the scheduling of tests are gone. Caching and the rest of WP Rocket are untouched and nothing of WP Rocket is edited;
  switching the toggle off brings it all back. The option is part of the settings export and import.

## 0.8.6

- Fixed - Custom login address: "Lost password" (and the registration confirmation) ended on a page that does not
  exist. WordPress redirects to the relative `wp-login.php?checkemail=confirm`, which it resolves against the custom
  address into `/administrace/wp-login.php`. Such redirects now land on the custom address
  (`/administrace/?checkemail=confirm`); the protected-post password form and every other redirect are untouched.
- Fixed - Shield CAPTCHA: the tick of the "I am not a robot" checkbox sat off the centre on the login page (WordPress
  draws its own tick for a smaller box). The checkbox is now drawn by the plugin, centred, in light and dark mode.

## 0.8.5

- Changed - The PHP version is shown only when there is a problem: the green "PHP x.y.z, no known security problem" card
  in the first step of the new-site wizard and the "PHP x.y.z is up to date" row in the Security module are gone. A safe
  version needs no message; a vulnerable or soon unsupported version still gets the red or yellow card, the dashboard
  widget, the notice and the admin bar node.

## 0.8.4

- Changed - Dashboard Widgets, "Hidden widgets": one table of every widget the dashboard has (WordPress, plugins, UX Studio)
  instead of a "hide specific" list and one multi-select per role. Each row has **Hide** (for everybody) and **Show to**
  (roles; default "Everybody", no limit). A widget limited to roles is shown only to users who have at least one of them.
  Search, filters (hidden, limited to roles, not found, by source), counters, bulk bar (hide, show, show to roles, reset,
  select all / none), "Revert changes", sticky header, cards on narrow screens. Changes show at once and save in the
  background. "Hide all dashboard widgets" and the welcome panel stay where they were.
- Added - The widget list is a stored snapshot taken when an administrator opens the Dashboard (late, before anything is
  removed), with title, area and a guess of the source (plugin from the file of its callback, marked "estimate"). "Refresh
  list" loads the Dashboard in the background; widgets missing in the latest scan are shown dimmed as "not found" (the rule is
  kept, the entry can be removed). REST `GET/POST dashboard-widgets/rules`, `POST dashboard-widgets/refresh`,
  `DELETE dashboard-widgets/snapshot/{id}`.
- Changed - UX Studio's own widgets (Tasks, Notes, PageSpeed, Security, the widgets of other modules) are in the same table and
  follow the same rules; "Hide all" still leaves them alone.
- Changed - Settings saved before 0.8.4 are converted once: widgets hidden for everybody stay hidden; a widget hidden for some
  roles is now shown to all the other roles (hidden when every role hid it). The old keys stay readable and are no longer used.
  A notice explains the conversion. Export and import carry the new `widget_rules` (unknown roles and bad ids are dropped,
  at most 300 rules); a file from an older version with the old keys is converted on import.

## 0.8.3

- Added - **UX Studio Shield**, a CAPTCHA with no keys, no account and no cookies (Security > CAPTCHA, provider "UX Studio
  Shield"). The browser solves a small proof of work (SHA-256, in a Web Worker, plain JS on the main thread when a worker is
  not allowed); the server signs the challenge (HMAC), checks the answer, refuses an expired, too fast (fill time, default
  1.2 s) or replayed answer (one-time use, atomic) and an invisible honeypot field. Difficulty Easy / Medium / Hard
  (highest number 50k / 150k / 500k), one step harder for an address with recent failed logins. Public route
  `GET uxstudio/v1/shield/challenge` (rate limited per IP, never cached). Without JavaScript, or when the check cannot run,
  the login, registration, lost password, gate and WooCommerce account forms show a simple signed sum instead, so nobody is
  locked out. It stops mass scripted attempts; it does not tell a person from a determined script.
- Added - Provider "Automatic" (default for a fresh install; a site that already stores CAPTCHA settings keeps Turnstile):
  keys from UX1 Network app while connected, then own keys, then the Shield. New setting "Type of your own keys".
- Added - The CAPTCHA field of the Forms module no longer depends on the Security CAPTCHA switch: UX1 Network app keys,
  then own keys, then the Shield. The field inspector shows what is used and offers "Get keys from UX1 Network
  app" (`POST forms/captcha/provision`); the keys go into the same store as the login CAPTCHA keys. A form with a
  CAPTCHA field now always protects (before, it did nothing without the switch and keys).
- Added - Starter pack item "CAPTCHA without keys" (login, registration, lost password, comments when the pack leaves them
  on). Left out when a CAPTCHA is already set up, a CAPTCHA plugin is active or the site is behind a non-Cloudflare proxy.
- Changed - CAPTCHA settings screen hides the key fields for the Shield and the Shield settings for providers with keys.

## 0.8.2

- Added - Starter pack, item "Security hardening and cleanup": these protections are now switched on for a NEW site
  (sites that already applied the pack keep their settings; applies only when the pack is applied):
  - "Lock out IPs that try a blocked username" and "Block reserved usernames" (together with the login attempt limit).
    Left out when the limit is not applied (unknown reverse proxy, a login plugin does it) and when an existing account
    already has a reserved name: a failed login with such a name locks the IP at once, also for that real account, so
    one typo in its password would lock the owner out.
  - "Harden the login page": generic error for a wrong username or password, Application Passwords switched off (new
    ones cannot be created; switch it off in Security > Login to use MCP or REST clients that sign in with them).
    Left out when any user already has an Application Password.
  - "Disable RSS feeds" (feeds answer 403, feed links leave the page head). Left out with more than 5 published posts or
    when a plugin that needs feeds is active (Mailchimp for WP, Seriously Simple Podcasting, PowerPress, Feedzy,
    FeedWordPress, WP RSS Aggregator).
  - "Protect wp-config.php", "Disable directory listing" and "Block readme.html / license.txt" (also wp-config-sample.php)
    through `.htaccess`, only on Apache or LiteSpeed with a writable file.
  - "Block user enumeration" (`?author=N` and the public REST users list; the core users sitemap is not changed).
    Left out when WPGraphQL, Faust.js or WPGatsby is active.
  - "Hide author slugs" (author pages get a code instead of the user name; old `/author/name/` addresses answer 404).
    Left out with more than 5 published posts.
  - "Permissions-Policy" header. Left out with WooCommerce or when a header plugin is active.
  - "Force HTTPS", only when the site address and this request are https, plain http answers, and no unknown proxy is in
    front. A redirect loop (for example Cloudflare in the Flexible mode) is detected and the setting is taken back.
  - The canonical URL redirect and HSTS stay off on purpose.
- Added - Safety net for the rules the pack writes into `.htaccess`: after saving, the site asks itself for its home page
  and wp-login.php; on an HTTP 5xx the file is put back byte for byte, the pack retries once without "Disable directory
  listing" (the line some hosts refuse) and, if that fails too, takes all `.htaccess` rules back. When the site cannot
  ask itself, the item says so. After success the rules are verified (403 on wp-config.php and readme.html, no file list
  in uploads, redirect to https, closed users route) and the result is shown as "Verified" / "Could not be verified".
- Added - Plain-language explanation of every option of the item: what it does, the risk, when to switch it off and
  when the pack leaves it out. The same wording (one PHP class, `SettingHelp`) is shown under the option in Security
  ("Details") and in the wizard under "What will be set"; options left out on the site are listed with the reason.
- Fixed - "Harden the login page" no longer hides the messages that explain why a login is refused: the lockout of the
  attempt limiter, CAPTCHA and two-step verification keep their own text. Only the wrong username and wrong password
  errors become generic.
- Changed - The `.htaccess` rules for wp-config.php and the sensitive files use the Apache 2.4 syntax with the old
  syntax as a fallback (`<IfModule mod_authz_core.c>` / `<IfModule !mod_authz_core.c>`): without the compatibility module
  the old `Order`/`Deny` lines gave HTTP 500 for the whole site. Sites that use these options get the new rules written on
  the next visit to the admin.
- Changed - Overlap catalog: Disable Feeds (full, for "Disable RSS feeds"), Stop User Enumeration (full, for "Block user
  enumeration") and Disable Application Passwords (information only, for "Harden the login page").

## 0.8.1

- Added - Notice history: the bell panel of hidden admin notices now remembers what it caught. A new page "Notice
  history" (Admin appearance > Admin customiser > Notice history, and a "Show history" link in the panel footer) lists
  every notice with its type, title, text, estimated source plugin, state (active, closed, gone), first and last
  sighting, how many times it was shown and who closed it. Filter by state, type, source and period, search the text,
  page through 20 at a time, delete one or many records, clear the whole history, export a CSV (safe to open in Excel)
  and show a notice that was hidden by the panel again. Notices closed through the plugin's own control are marked
  "closed by the plugin" and cannot be restored from here. A notice that has not been seen for 7 days is marked gone;
  records are kept for 90 days after the last sighting (at most 1000). Only administrators can read it, nothing is
  recorded while hiding of notices is off, and the history is never part of a settings export.
- Changed - Notices that the panel's cross closes without a control of the plugin stay out of the panel until you show
  them again on the history page (before, they came back on the next page load).

## 0.8.0

- Added - Export and import of settings (Settings > "Export and import"). Export: tick the modules (grouped like the
  Modules screen, search, "Select all", a badge for modules that are off), choose what goes in (on/off state of the
  modules, module content, secret values) and download a JSON file or copy it. Every module's header has an "Export this
  setting" link that opens the export with that module ticked. The file only holds settings declared by each module's
  schema; UX1 Network app connection, licence and OAuth tokens, CAPTCHA keys of a host name, ids of pages, posts and
  users, wizard markers, caches, logs and database versions never travel (the file lists the fields to fill in again).
  Secret values (API keys, passwords) are off by default; when you turn them on they are encrypted with a passphrase of
  at least 12 characters (libsodium, argon2id; the option is off with an explanation on a server without the sodium
  extension). Module content that can travel: form definitions, redirect rules, code snippets (need `unfiltered_html`),
  popups, locations with opening hours and notice categories; never submissions, logs or statistics.
- Added - Import: drop or paste a file, see a server-side preview with a diff per module (old and new value in words,
  secrets masked, counts of changes and unchanged settings, what is skipped and why), pick modules, choose "Merge" (only
  the listed settings) or "Replace the whole setting", optionally switch modules on and off as in the file (through the
  same overlap check as the Modules screen), then import. A snapshot is taken first and "Undo the import" restores it for
  30 days. Safety measures: the Content-Security-Policy is never switched to Enforce, a new login address starts in the
  pending state (wp-login.php stays open until confirmed) and is checked afterwards, forced two-factor login needs your
  own second factor, country blocks need your IP on the allowlist, the menu lock must keep key screens open for you,
  maintenance mode needs an extra tick, code needs `unfiltered_html` (snippets arrive switched off), HTTPS redirects need
  an HTTPS session. Everything is saved through the module's own save path, never straight into an option.

## 0.7.6

- Fixed - Quick search: the field in the admin bar is dark again, like the rest of WordPress' bar (it takes the bar's
  text color and a translucent tint of it); only the results dropdown stays light.
- Fixed - Hidden admin notices: notices of plugins that use the Freemius SDK (their own "Dismiss / Skrýt" block) now get
  the same cross as all other cards and can be closed from the panel; the plugin's own dismissal still runs. Other
  plugins' dismiss links (buttons or links with "dismiss", "close" or "hide" classes) are recognised the same way.

## 0.7.5

- Changed - Admin Customiser, "Quick search": the dropdown is redesigned, light in every admin color scheme. Compact
  36 px rows with a type icon (post, page, product, other content, user, tag), a thumbnail for images and the avatar for
  users, the title as stored (markup stripped, emoji images replaced by their character, the match highlighted) and a
  muted label on the right ("Page", "Product tag", "PNG"). The whole row opens the item (Edit when you may edit it,
  otherwise View); small pencil and eye buttons appear on hover and on the keyboard-active row, Shift+Enter takes the
  second action. Group headings stay at the top while scrolling and show the number of matches, at most 5 rows per
  group, and "Show all (N)" opens the matching admin list with the search. Loading shows skeleton rows, empty results a
  short message; "WordPress commands..." is a footer that stays visible. The open field is a light pill with the
  magnifier inside.
- Changed - Admin Customiser, "Hide admin notices" (tray in the admin bar): the notices dropdown is light and compact. Each
  notice is a card with a bar by type (error red, warning amber, success green, info blue), the foreign plugin's
  backgrounds, colors, labels, icons, logos and large paddings stripped, links and buttons restyled as small controls,
  three lines with "Show more", and an "x" that triggers the plugin's own dismiss button (so its AJAX dismissal still
  runs). Header with the count, empty state "No notices", a smaller bell badge. The panel now lives in the page body
  under the bell, so it no longer inherits the admin bar's styles. The critical PHP version notice still stays on the
  page.
- Fixed - Admin Customiser, "Hide admin notices": notices that core or a plugin moved back into the page after they had
  been moved to the tray (core does this for every notice on DOM ready) could disappear instead of staying in the tray.
- Fixed - Admin Customiser, "Quick search": WordPress emoji images in a title no longer show as broken images.

## 0.7.4

- Changed - Form Builder, "Conversion tracking": the Sklik consent flag is no longer a fixed value. When the conversion
  fires, the plugin reads the visitor's real choice from the cookie banner on the page (Complianz, CookieYes, Cookiebot,
  Google Consent Mode `ad_storage`, or `window.uxstudioConsent.marketing`). The new setting "Consent for Sklik" is
  "According to the cookie banner (recommended)", "Always 1" or "Always 0", with a fallback for pages where no banner is
  found (default 0, so Sklik counts the conversion without personalization). Forms that had Sklik on keep their fixed
  1 or 0; new forms use the banner. Meta Pixel and Google Ads are unchanged.
- New - Security, Content Security Policy: UX Studio's own inline scripts (the shared form script and every active
  form's custom "after submit" script) are allowed by a SHA-256 hash when the policy is strict, i.e. its `script-src`
  has no `'unsafe-inline'`. Hashes are cache safe (unlike nonces) and are added only to a strict policy, because a browser
  ignores `'unsafe-inline'` as soon as a hash is present. The CSP tab lists which scripts are covered; the list is limited
  to 200 hashes.
- Changed - Form Builder: the form configuration is printed as a JSON data block instead of an inline script per form,
  so a strict CSP has nothing extra to allow for it.
- Changed - Admin Customiser, "Quick search": one merged search control. A magnifier on the right side of the admin bar
  grows into an inline field (Ctrl+K / Cmd+K, Esc or a click outside closes it) with a keyboard-driven results dropdown.
  When quick search is on, WordPress's own command palette button is removed from the admin bar and Ctrl+K opens ours;
  the last dropdown entry "WordPress commands..." opens the core palette. Works with light and dark admin color
  schemes, and as a full-width row on small screens.
- Fixed - Admin Customiser, "Quick search": on the front-end admin bar the field did nothing, because WordPress prints
  the bar after the script ran.

## 0.7.3

- New - Security, "Delete unused default themes": removes unused Twenty* themes (the starter pack turns it on), but only
  those WordPress itself brought - part of the install or copied by a core update. A Twenty* theme installed by hand
  (upload, wordpress.org, WP-CLI, FTP) is never deleted; the origin of each default theme is tracked. The active theme,
  its parent, parents of other themes and the newest default theme (the fallback) always stay.
- Fixed - Form Builder, "Conversion tracking": the Google Ads fields Value and Currency now sit side by side.
- New - Form Builder, "Actions after submit": a new card "After submit" decides what the visitor sees after sending the
  form - a thank-you that replaces the form (default), a message above the form, or a redirect to a page or address.
  The thank-you has a title, a message written in the WordPress editor (bold, links, images from the Media Library),
  merge tags such as {name} (escaped on the server), an animated check mark or no icon, an accent color, a "Send another
  response" button and scrolling to the thank-you. A live preview with a light and dark background and "Play animation
  again" sits next to the settings. The animation respects "reduce motion", focus moves to the title for screen readers.
- Changed - Form Builder: the success message moved from Appearance to the new card; existing forms keep their text
  and their redirect action becomes the redirect mode (a form has one redirect, so two can no longer collide). Every
  template has its own thank-you title.
- New - Form Builder, "Conversion tracking": every counted submit fires a `uxstudio:form-submitted` DOM event and a
  dataLayer push `uxstudio_form_submit` (form id, title and submission id, never field values). Optional presets for GA4,
  Google Ads conversion, Meta Pixel and Sklik run only when that tracker is already on the page - the plugin loads no
  third-party script, so your cookie consent tool stays in control. With a redirect the conversion is sent first.
- New - Form Builder: a custom script after submit, edited with CodeMirror. Only a user with the `unfiltered_html`
  capability (on multisite a super admin) can write or change it; it runs after the thank-you is shown, in a
  `try/catch`, and needs a Content Security Policy that allows inline scripts.

## 0.7.2

- New - Form Builder: template gallery under "New form title" - nine ready-made forms (contact, service inquiry,
  booking, event registration, job application, order, newsletter signup, feedback and rating, complaint) with a live
  mini preview, field count, a "Multi-step" badge with the number of steps and category chips. A click creates the form
  with fields, widths for desktop, tablet and mobile, step breaks, a required GDPR consent where personal data is
  collected, an e-mail to the site admin and a confirmation to the sender, then opens the builder.
- Changed - Form Builder, public form: multi-step forms now work properly. Numbered progress (or a bar), Back and
  Next with validation of the current step, focus moves to the step heading, errors are announced and linked to their
  field, Enter moves to the next step instead of sending a half-filled form, a server error takes the visitor to the
  right step, and a thank-you panel replaces the form after sending.
- Fixed - Form Builder, public form: the tablet and mobile widths set in the builder are used (a 12 column grid), and
  two fields of 50 percent no longer wrap under each other.
- New - Form Builder, Appearance: presets "Card with header and footer", "Two columns" and "Numbered sections",
  frame (plain, card, one row), columns, section numbers and the text of the submit button. Radio and checkbox groups
  can be drawn as cards or as a row of buttons (for example a 1 to 5 rating); a step can have a description.
- New - Form Builder, e-mail notification: two columns with a live preview of the real e-mail (desktop and mobile),
  the message in the WordPress editor with Add Media and a merge tag menu, a header with a logo from the Media Library
  (left, center or right, width), header and link colors with a contrast warning. Works for the confirmation to the
  sender too. Images are sent with absolute addresses; scripts, event handlers and `javascript:` links are removed, and
  submitted values are escaped in the HTML body.

## 0.7.1

- Fixed - Forms: the module no longer fails to start on sites where Elementor is missing or not loaded yet (the
  Elementor widget class was loaded too early, a fatal error that skipped the whole module since 0.4.0).
- Changed - PHP version warning works with no module enabled: the daily refresh from php.net, the e-mail to the
  administrator (once when the site first turns critical, then at most weekly), the dashboard widget and the admin notice
  now run from the plugin core, so a freshly installed site is warned right after activation. The notice shows on every
  admin screen, also on the UX Studio page, and the Admin Customiser option "hide admin notices" never hides it. While
  critical it has no close button (only "Verified with hosting, hide for 30 days"); the end-of-support warning can be
  hidden per user. Administrators also get a red (critical) or yellow (warning) node in the admin bar, on the site and in
  the admin, hidden while the 30 day snooze is on. Visitors and users without `manage_options` get nothing. A site that
  updates from 0.7.0 keeps its single schedule (same cron hook) and the Security module no longer registers a second copy.
- Changed - Starter pack: the e-mail log (14 days), the last login of users and the Content Security Policy inventory
  (audit only, 20 percent sample, never enforces) are now ticked by default. The CSP item is left out when a CSP mode is
  already set, so report-only or enforce is never downgraded.
- Changed - Wizard step "UX1 Network app" is now a short presentation of what UX1 Network app does (nine
  cards, how it works, what changes on the site, questions) with a toolbar fixed to the bottom of the screen holding
  "Connect" and a clear "Skip".
- Fixed - Wizard last step: the success badge now animates in, the summary and module boxes are apart, and the module
  buttons show the module icon.
- Fixed - Form Builder: the "New form title" row (and the same row in Popup Manager, Opening Hours, Stock Photos,
  Activity Log, Redirects and DNS Manager) is one aligned line with a 46 px field and button; new shared form variants
  `uxs-form--stacked` and `uxs-form--inline`.
- Changed - Form Builder "Generate fields with AI": prompt card with a growing text box, a multi-step option, a character
  counter (1000 at most, also checked on the server), example chips and Ctrl+Enter. A clear message with a link to the AI
  Assistant settings replaces the form when the module is off or no API key is set.
- New - Admin Customiser: "Hide the WordPress version in the admin footer" (off by default), part of the starter pack item
  "Hide WordPress". An update notice in the footer is never hidden.

## 0.7.0

- New - Wizard for a new site: on a fresh WordPress the plugin opens `#/wizard?mode=new` right after activation (it is
  also offered after a migration and as a hint on the Modules screen). It shows the detected environment (server,
  Cloudflare, proxy, WooCommerce, permalinks) and the PHP version check, then the recommended modules by topic with every
  preset value in words. Modules a foreign plugin already covers are left alone (or just that one setting is left out).
  Everything is applied item by item with progress, and "Undo everything" restores modules, settings and the
  login address from one snapshot taken before the first change.
- New - Starter pack: Security hardening (comments, file editor, XML-RPC, WordPress version, security headers, login
  attempt limit, revisions, Heartbeat, emoji), update e-mails, Hide WordPress, classic editor and widgets, tidy profiles,
  dashboard widgets, duplicate posts and menus, external links, AI readable site (llms.txt and Markdown), Bot Throttle
  (Ahrefs and Semrush are never slowed down), image optimization, media trash, stock photos, vulnerability scanner,
  activity log, indexing notice, SMTP and e-mail log, redirects, media replace, last login, hidden admin bar for
  subscribers and the CSP audit. Every item can be unticked; WooCommerce sites keep product reviews working.
- New - Custom login address `/administrace` in two steps: first the login form also works on the new address while
  wp-login.php stays open, and only when you confirm that you saw the form is wp-login.php closed (404) and wp-admin
  redirected to the new address. The address is e-mailed to the administrator. An unconfirmed address never locks you out.
- New - Hide WordPress: removes the WordPress logo from the admin bar, replaces the admin footer text with the site name,
  hides the Help tab, shows the site logo on the login page (no logo at all when the site has none) and removes the
  generator and other WordPress links from the page head (Security > Hide WordPress links in the head).
- New - Update e-mails: Security can switch off the automatic update e-mails WordPress sends to the administrator.
- New - PHP version check in Security: tells administrators when the PHP version of the site has a known critical
  vulnerability (the php.net advisory of 2026-10-21, CVE-2026-109618 and CVE-2026-109619, fixed in 8.5.12, 8.4.27,
  8.3.36 and 8.2.35), is no longer supported (8.1 and older, or past the end of security support) or loses support within
  90 days. A dashboard widget (red or yellow) and an admin notice without a close button; the notice can be hidden for
  30 days with "Verified with hosting" (a different PHP version shows it again, useful for distribution builds that
  backport fixes). One e-mail when the site first turns critical, then at most weekly. The bundled table is refreshed
  daily from php.net (short timeout, size limit, validated; it can only make the verdict stricter, and the last good data
  is kept on a failure). The result is also shown in Security > Site hardening and in the wizard, and the exact PHP
  version and the verdict are sent to UX1 Network app with the software inventory.
- New - Overlap rules: AI Markdown against the llms.txt of Yoast, Rank Math and All in One SEO (a full overlap only when
  their llms.txt is switched on) and Image optimization against EWWW, Smush, ShortPixel, Imagify, Converter for Media,
  Optimole (and LiteSpeed Cache or Jetpack when their image optimization is on).
- New - Connect the site to UX1 Network app from the wizard (one-click connect): switches Content Sync to node mode,
  keeps or creates the node key, checks that the site answers the signed ping and posts the signed connect form to the
  UX1 Network app (key in the POST only, never logged). Optional CAPTCHA with Turnstile keys from UX1 Network app (off by
  default). Administrator sign-in and package installation from UX1 Network app stay off.
- Fixed - Undoing the starter pack (or switching Security off) now removes the whole `UX Studio Security` block from
  .htaccess, including the empty marker lines WordPress leaves behind.

## 0.6.0

- New - SMTP Email: SendGrid (global / EU), Mailgun (US / EU), Postmark (message stream) and Amazon SES (the SES v2 HTTPS
  API signed with Signature Version 4 in PHP, no SDK) next to SMTP, Brevo and Gmail. They send HTML or plain text, Cc /
  Bcc, Reply-To and attachments; keys are encrypted and never sent back to the browser. Optional FALLBACK connection used
  when the primary send fails or is not set up; both attempts are in the log (new columns connection and attempt). Each
  service has its own tab with a test button that sends through that connection only. The migration moves SendGrid,
  Mailgun, Postmark and Amazon SES from WP Mail SMTP and Easy WP SMTP, Post SMTP and FluentSMTP, and the fallback
  connection of Post SMTP (its fallback SMTP server) and FluentSMTP; only more than a primary and a fallback is reported.
  Fixed: the Brevo mailer of WP Mail SMTP / Post SMTP / FluentSMTP was written with a value the module rejected.
- New - Disable Auto Updates: hide the update notices per type (WordPress, plugins, themes) from everybody except the
  listed users, stop the update check per type (cron events, load-time checks and the requests to api.wordpress.org),
  and an exception that still installs security (minor) core releases. All off by default, with a clear warning that
  this hides security fixes. The migration takes it from Disable WordPress Updates (Security Mode) and Easy Updates
  Manager (off, excluded users).
- New - Cron Control: events that call a URL (GET or POST, any interval, timeout, last result and HTTP status). No event
  runs PHP code. Private, loopback and link-local addresses are blocked (checked when saving and at every run) unless a
  developer opens one address with the filter `uxstudio_cron_url_allow_private`. The migration turns the URL events of
  WP Crontrol into these events, switched off until the switch so nothing is called twice.
- New - Auto Image Upload: address of the uploaded images (CDN), file name and alt text patterns with the placeholders of
  Auto Upload Images, largest width / height, excluded domains and content types, custom fields with HTML. The migration
  moves all of them.
- Changed - Menu Organizer: every item of the sub-item editor is a collapsed row with a one-line summary of its rules
  ("Renamed to X, hidden for Editor, never shown to: jan"); the fields open under it. Shorter placeholders, hints below.
- New - Duplicate Post: the copy can keep the status of the original (published, private, pending, draft; a scheduled
  post becomes a draft, a user who cannot publish always gets a pending copy), custom fields that are not copied
  (one per line, `*` as wildcard, for example `_edit_*`) and taxonomies that are not copied, the roles that may
  duplicate (empty = everybody who can edit the post, administrators always) and the link for every post type
  that has a list screen. The role check also covers the edit screens and the REST route.
- New - Link Manager: rules per domain (host, `*.sub.example`, or a path) with new tab yes / no, the exact rel tokens
  (nofollow, sponsored, ugc, noopener, noreferrer, external) and icon yes / no; a list of addresses that are never
  external; "subdomains of this site are internal"; the default target and rel for all external links; the icon is
  the arrow, a Dashicon (before or after the text) or none, and image links can go without it. The content is parsed
  once per `the_content` and not at all when it has no link; the decision for an address is cached for the request.
  Fixed: a relative address without a leading slash and `//host` links were treated as internal / external wrongly,
  `mailto:`, `tel:`, `javascript:` and other schemes are skipped, http / https and www of the own host count as internal.
  Sites that had "Disable external link arrow" keep it (shown as "No icon").
- New - Classic Editor: "Users can choose their editor". Every user has a Default editor in the profile, the list of
  posts offers Edit (classic editor) / Edit (block editor), the editor each post was last opened in is remembered, the
  classic edit screen has a link to the block editor and the block editor a menu item for the classic one. The stored
  values are those of the Classic Editor plugin (user option `classic-editor-settings`, post meta
  `classic-editor-remember`), so a site that used the plugin keeps every choice. New setting "Site default editor".
- New - Maintenance Mode: countdown on the page (days / hours / minutes / seconds, no external script) to a date and
  time of the site; the end also sets Retry-After of the 503 page; optionally the site opens by itself at the end (off
  by default, the saved mode is not changed, only ignored after the end); addresses that stay open (exact path,
  `/section/*`, `*text*` or `regex:`), RSS feeds, and IP addresses / ranges that see the normal site. The background
  image that was already there is used by the migration.
- New - Folder Manager: folder colours and manual order (up / down in the sidebar and on the settings screen, explicit
  order through the API); folders for posts, pages and other post types keep one tree per type, as before.
- New - Settings: a date and time field type.
- New - Migration: Yoast Duplicate Post (status of the copy, excluded fields incl. the template switch, excluded
  taxonomies incl. the format switch, roles with copy_posts), Duplicate Page (all post types), Post Duplicator (same
  status, excluded fields, all types, roles with duplicate_posts); WP External Links (target, rel tokens, Dashicon and
  its position, skip images, subdomains, excluded URLs, "switched off" state); Classic Editor ("users choose" and the
  block default); WP Maintenance Mode (background image from the library, countdown end, excluded addresses and IPs),
  Under Construction (end date opens the site), Maintenance (planned end, whitelisted URLs and IPs), SeedProd (access
  by role and the open addresses of the page); FileBird, Folders and Wicked Folders (colours, order, folders of posts,
  pages and other post types, FileBird post type taxonomies), Real Media Library (order).
- New - Redirects: every rule counts its hits and remembers the time of the last one (shown in the list, sortable
  through the API, can be reset per rule or for all). The count is written after the redirect is sent, so it never
  delays it. A rule can be case sensitive (default: letter case is ignored) and can handle the query string in its
  own way: by the module setting (default), exact (a request with other parameters does not match), ignore, or
  ignore and pass on to the new URL. Existing rules behave exactly as before. CSV, REST, the AI tools and the MCP
  server take the new fields (a new tool resets the counters).
- New - Code Snippets: run conditions per snippet (all must hold): type of page (front page, posts page, single,
  archive, author, search, 404, wp-admin), post type, specific posts, logged in / out, role, mobile / desktop and a
  time window. They narrow where a snippet runs, never widen it; PHP still never runs in REST, AJAX or cron. A PHP
  snippet with a page or post condition is loaded at the `wp` action.
- New - Menu Icons: the whole WordPress Dashicons set next to Lucide, picked on Appearance > Menus. The stylesheet
  comes with WordPress and is loaded on the front end only on pages whose menu uses a Dashicon.
- New - Security: exceptions to "Disable comments": roles that may still comment (and visitors who are not logged
  in), pingbacks / trackbacks that stay allowed, comment types to refuse (pingback, trackback, product review) even
  without disabling comments, and closing comments on posts older than N days. The module filters whether comments
  are open; the WordPress options for closing old posts are never written.
- New - Migration: Redirection case sensitivity, query string handling and hit counters with the last hit; WPCode
  conditional logic (one AND group; "hide" on a single rule) and device type, Header Footer Code Manager targeting
  (site wide with exclusions, specific posts and pages, post types, home, archives, search, device); Menu Icons
  Dashicons 1:1; Disable Comments role exceptions, allowed and refused comment types and closing after N days.
  What cannot be expressed (several OR groups, taxonomy terms, page URLs, categories, schedules) stays reported and
  the snippet stays switched off for review.
- Fixed - Migration: the plan said Redirection rules with "case insensitive" were case sensitive (the plugin's
  flag means the opposite).

- New - Admin Customiser, Menu Organizer: sub-items can be renamed, hidden for chosen roles (or everybody), moved under
  another parent and re-ordered; every item and sub-item can require a capability and be shown or hidden for single
  users (by login). Hidden sub-items are refused by address with "Block access to hidden pages" like top-level items;
  users who can manage options and UX Studio, Plugins, Users and Settings stay protected.
- New - Admin Customiser: own CSS for the admin area and for the login page (plain CSS, HTML tags stripped, 50 KB,
  never printed on the front end), login background image with fit, hover colours of the button and the links, hidden
  meta boxes on the edit screens per post type and role (the list of boxes is learned from the edit screens you open).
- New - Dashboard Widgets: widgets hidden per role (on top of the global list) and a custom welcome panel (text with
  basic HTML, optionally only for some roles).
- New - Admin Columns: columns of post type lists can be sortable and filterable (custom field, taxonomy, author, ID).
- New - Migration: Admin Menu Editor (renamed, hidden and moved sub-items, extra capability, rules for single users),
  Adminimize (sub-menu items and dashboard widgets per role, meta boxes per post type and role), White Label CMS
  (login background, hover colours, own CSS of login and admin, widgets per role, welcome panel), LoginPress
  (background image, hover colours, own CSS) and Admin Columns (sorting and filtering) now transfer what they could not.
- Fixed - Admin Columns: the column key suggestions failed with an error on some requests.
- New - Admin Customiser: "Block access to hidden pages" (off by default). A menu item the Menu Organizer
  hides from a role (limited to other roles, hidden for everybody, or in a group limited to roles) is also
  refused when its address is typed in ("Sorry, you are not allowed to access this page", 403). Sub-items
  follow their parent, except a sub-item moved to the top level that the user can see. Never blocked: users
  who can manage options, the dashboard, profile, UX Studio, Plugins, Users and Settings, AJAX, REST. Rescue
  constant `UXSTUDIO_DISABLE_MENU_LOCK` in wp-config.php.
- New - Menu Visibility: besides logged in / logged out an item can be shown only to some roles or hidden
  from some roles, and several conditions can be combined (all must hold). Children of a hidden item are
  hidden with it. Existing settings keep working.
- New - Migration: Admin Menu Editor and Adminimize switch the access lock on when the old plugin really
  blocked the pages (Adminimize does by default, "Allow Page Access" turns it off); Nav Menu Roles, If Menu
  and Menu Items Visibility Control roles and combined rules become Menu Visibility rules (PHP expressions
  stay lossy, only a few fixed forms are recognized without running anything).
- New - Migration: when Adminimize (or Admin Menu Editor with "Access" unticked) switches "Block access to hidden pages" on,
  UX Studio remembers where it came from. Admin Customiser shows a note under the toggle ("Switched on by the
  migration from the plugin Adminimize ... You can switch it off") with a link to the migration history, the
  Menu Organizer tab shows a badge with the state, and the migration check says where the setting is. The note
  disappears on rollback, when the switch is undone, or when you change the setting yourself.
- Fixed - Adminimize migration read "Allow Page Access" the wrong way round.
- Fixed - Security: a percent-encoded dot segment (`/complianz/v1/%2e%2e/wp/v2/users`) is recognised again
  when the REST API is restricted (the route was sanitized before the check).
- Fixed - The Czech translation of the e-mail about a changed login address was missing.
- Fixed - Security: the custom login address could be bypassed with a look-alike `action` (`POSTPASS`, `post.pass`);
  only a real password form of a protected post (POST, `action=postpass`) is let through.
- Fixed - Security: CSP auto rollback counts reporting networks (IPv4 /24, IPv6 /64) instead of IP and user agent;
  "approve all safe" no longer approves hosts on shared or user-content domains (CDNs, buckets) for scripts, frames and workers.
- Fixed - Security: the Menu Organizer lock reads the post id and page the way WordPress does (query string `post`, body `post_ID`).
- Fixed - Security: over MCP, enabling or disabling a security module needs the admin scope; more settings that guard the site are admin-write.
- Fixed - Security: one shared check for public IP addresses in all places that download from a visitor-supplied URL.
- Fixed - A harmless duplicate key or column error no longer blocks a module's database upgrade; the expected tables are verified.

- New - Redirects: a rule can have conditions (logged in / logged out, role or capability, referrer,
  user agent, IP address or CIDR range, cookie, domain, HTTP header; text conditions are "contains",
  "is exactly" or a regex, each can be inverted). One old URL can have several rules, the first one
  whose conditions hold wins and a rule without conditions is the fallback. The URL tester can
  simulate a visitor, the AI tools and the MCP server take the same fields.
- New - Code Snippets: a snippet can be a shortcode [uxstudio_snippet id="N"], can be inserted before
  or after the post content (for chosen post types) or can run once (on the next admin page, then it
  switches itself off and stores the result). PHP never runs in REST, AJAX or cron requests.
- New - Migration: Redirection login / role / referrer / agent / cookie / IP / server / header rules
  become rules with conditions; Code Snippets "content" and "single-use", WPCode manual and
  before / after content, Header Footer Code Manager before / after content and shortcode snippets
  are transferred (run-once snippets are never switched on automatically).

- New - Security: two-step verification (authenticator app, 6-digit code, recovery
  codes) that every user switches on in their own profile; optional requirement per
  role with a grace period (nobody is locked out), reset by an administrator on the
  Users screen, rescue constant `UXSTUDIO_DISABLE_2FA` in wp-config.php. Application
  passwords are not affected. A login outside wp-login.php (for example WooCommerce) of
  an account with 2FA says so and points to the login page, and it is not counted as a
  failed login. Before the setup is done, only requests from the admin are blocked; the
  public site keeps working, and heartbeat can no longer autosave.
- New - Security: lockouts can grow with every repeated lockout of the same IP within
  24 hours (up to a maximum), and the lockout e-mail can go to its own address.
- New - Security: CAPTCHA also for comments and for WooCommerce login, registration,
  lost password and checkout, with a choice of widget theme and size.
- New - Migration: allow and block IP lists of Limit Login Attempts Reloaded and
  Loginizer go to the Firewall (blocked addresses wait for the switch), together with
  progressive lockouts and the notification address; the CAPTCHA plugins' comment and
  WooCommerce forms and widget look are transferred too.
- New - Migration wizard (Migration wizard in the menu): finds plugins whose job a
  UX Studio module does, copies their settings and data (36 plugins in 14 sources,
  including Admin Menu Editor, Adminimize, White Label CMS, Adminify, LoginPress and
  Admin Columns), checks the result, lets you look at the site without the old
  plugins in a safe preview (only your browser, 30 minutes), runs live tests and
  switches only when you confirm. The old plugins are only read, a snapshot keeps
  the whole migration reversible for 30 days, and no plugin is deactivated
  automatically. The first activation of UX Studio from the Plugins screen opens the
  wizard once when something can be taken over (not on bulk, network or WP-CLI
  activation); the Modules screen shows a dismissible hint until a migration ran.
- New - The check and verify steps print complex values (menu configuration, list
  columns, lists of slugs) as a short summary ("6 categories", "3 renamed items")
  with an expandable detail that uses labels instead of internal ids.
- New - Overlap guard: enabling a module while a plugin that does the same job is
  active is refused with an offer to start the wizard; activating such a plugin
  later only warns. Nothing is switched off for you.
- New - MCP server in the core (Settings > MCP server): works without the AI module,
  tokens with scopes (read, write, migration, admin), expiry, IP allowlist and
  rate limit, every call is in the Activity Log, ready-made configuration for
  Claude Code, Claude Desktop and Cursor.
- New - Security: Content-Security-Policy inventory of sources with a risk rating,
  a mandatory dashboard widget and a gate before switching to Enforce.
- Change - Module pages are organised by topic (data and its settings together),
  buttons and selects look the same everywhere, dates and numbers use the Czech
  format.
- Fix - Security: the custom login URL now really activates on sites in a
  subdirectory, and the slug collision check no longer blocks a free slug. Sites that
  had "Enable custom login URL" switched on while it silently did nothing will now have
  wp-login.php blocked after this update, so the first admin page load shows every
  administrator a notice with the new address (copy button, link to turn it off) and
  sends ONE e-mail with it to the site e-mail. The setting is never changed
  automatically; `define( 'UXSTUDIO_DISABLE_LOGIN_LOCK', true );` in wp-config.php
  still switches the feature off. Refinements after the update review: the e-mail and the notice are only sent to
  sites that had the address configured BEFORE this release (an upgrade routine records that on the first request of
  the new code, so setting it up later never triggers them) and are worded neutrally ("is in force", not "has
  changed"); the password form of protected posts (`wp-login.php?action=postpass`) is never blocked and never
  rewritten to the secret address (it would have leaked the slug into every public page); on a site with plain
  or `/index.php/` permalinks the address cannot be served, so the lock is NOT enforced (wp-login.php stays open) and
  administrators get a notice to choose pretty permalinks (before, wp-login.php was closed for good there); the
  slug-collision entry in the Activity Log is written at most once a day (it used to be one row per request).
- Change - Update from 0.5.0, Security / CSP: the schema step of the violation table no longer rates every stored row
  in the first request after the update. The structure (dbDelta) is changed at once, the old rows are re-rated 200 at a
  time by a short WP-Cron chain protected by a lock. Rows that existed before the update never trigger the high-risk
  e-mail, only new reports do. CSP rows are still purged automatically: resolved ones after 90 days, any after 180
  days. A site that already ran report-only or audit in 0.5.0 starts counting the days for the Enforce gate from the
  update (before, the gate showed "0 days" forever). A site that already ran Enforce keeps `enforce_since = 0`, so the
  72 hour auto-rollback does not apply to a policy that was enforced before the rollback existed.
- Fix - Module tables: a module's schema version is no longer recorded when a CREATE / ALTER TABLE failed (the missing
  table or column would never have been created again). The failure is retried every 15 minutes, written to the PHP
  error log and, once a day, to the Activity Log (`db_migration_failed`). Behaviour on success is unchanged.
- Change - Migration wizard: the undo dialog lists the modules and tables it restores and states that everything changed
  there after the migration is lost; when a setting or table changed since the run (or that cannot be told) the button
  stays off until the user ticks that they understand it. A fingerprint of the covered options and tables is taken when
  the run finishes.
- Change - Migration wizard: the hint on the Modules screen reuses its scan for an hour (cleared when a plugin is
  activated, deactivated or deleted, or a migration runs) instead of scanning every foreign plugin on each visit, and
  the "has data" checks of the e-mail log and redirect sources use `LIMIT 1` instead of `COUNT(*)`.
- Dev - Release package: the zip no longer contains `tests/`, `bin/`, the internal documents (PLAN, DESIGN, AUDIT,
  PARITY), `languages/.build` and build configuration, and the workflow fails when any of them slips in. Every test
  file exits unless run from the command line or WP-CLI.
- Dev - Tests: `tests/{mcp-core,migration-sources,migration-data-sources,migration-preview,migration-admin-sources,overlap-catalog,csp-logic,wizard-autostart,login-url-notice,update-impact}.php`
  (standalone, `php tests/<name>.php`).

## 0.5.0

- New - Admin UI: the module overview is a list only; grouped modules list their
  features as sub-rows with their own switches. A module's tabs and sections
  show as a tree in the left sidebar (group features, Menu Organizer included),
  settings forms use a label-left layout with dividers, larger type, long
  multi-selects become a searchable dropdown, and saving shows a status toast.
- New - Dashboard widgets: tasks, notes, PageSpeed, recent user activity and
  Elementor form submissions on the wp-admin dashboard (lost in the rewrite).
  Every UX Studio dashboard widget, including other modules' (WooCommerce
  orders/products, service requests, IP bans, forms, bot throttle, DNS, AI
  Panel), is switched in one place.
- New - Security: direct wp-login.php access can redirect to a path or page or
  show a custom message; failed logins with a blocked username lock the IP out;
  admin notice for existing accounts with blocked usernames; CAPTCHA thresholds
  in the form; allowlist a CSP violation source in one click; Upload Guard
  custom patterns and skipped paths.
- New - AI Markdown: /ai-sitemap.md, scheduled regeneration, taxonomies in
  llms.txt, AI-bot-only access log with search and stats.
- New - Cron Control sends the UX1 Network app mode to UX1 Network app and shows
  the result; UX1 Network app can switch the mode back (new node route).
- New - Code snippets "everywhere" for CSS/JS/HTML, opening-hours JSON-LD on
  extra pages, popup cache compatibility and stats retention, review fetch
  interval and deep scan request.
- New - DNS Management module (needs UX1 Network app with DNS support).
- Fix - Migration from UX1 (runs once on update, never overwrites values set in
  UX Studio): social login providers, AI Markdown post types/taxonomies/log
  retention (migrated sites exposed every post type in llms.txt), CSP mode,
  opening-hours JSON-LD, review profile id, review request Place ID, dashboard
  tasks/notes and hidden widgets, Upload Guard notification e-mail.
- Dev - `bin/parity-keys.py` compares every UX1 settings field with UX Studio.

## 0.4.2

- Fix - Redirects: a rule pointing at a custom post type no longer produces two
  chained 301s (`/old` -> `/?p=73` -> pretty URL). The engine now runs on
  `init` priority 99, after custom post types are registered, and
  `Repository::resolve_target()` only trusts `get_permalink()` when the post
  type exists and the result is not a plain `?p=ID` link; otherwise the stored
  (relative) target is used. Rules still follow slug changes of their target.
- Fix - Redirects: a target with an anchor or query (`/#kontakt`, `/shop/?x=1`)
  is no longer bound to a post id, so the `#fragment` / query is kept. Rules
  saved earlier with an anchor get the anchor re-appended to the live
  permalink.
- Tests: `tests/redirects-cpt-target.php` (manual, `wp eval-file`).

## 0.4.1

- Security - Access Control: with *Restrict REST API to logged-in users* on,
  `/complianz/v1/` is now public by default, so the Complianz cookie banner
  loads and consent is stored without a workaround. The built-in list is the
  initial value of the `uxstudio_rest_public_routes` filter; the match is still
  a strict prefix on the resolved route. Core routes (`/wp/v2/users`…) stay
  closed for anonymous visitors.
