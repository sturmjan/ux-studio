# ux1-bundle, schema version 1

Data of a WordPress site with UX1 Studio for UX1 Studio on EmDash. Content (posts, media, menus,
users) is not part of it: EmDash has its own WordPress importer.

```sh
UXSTUDIO_BUNDLE_KEY="$(openssl rand -hex 24)" \
  wp uxstudio bundle export --output=/outside/webroot/site.zip --include-secrets
```

The export only reads the site. The file holds personal data (recipients, e-mail subjects, user
e-mails, addresses): delete it after the import.

## Over HTTP, from UX1 Network app

With content-sync in node mode, two routes signed like the other node routes (HMAC with nonce) under
`uxstudio/v1/content-sync/node`:

| Route | Answer |
|---|---|
| `GET migration/scan` | `schema_version`, `plugin_version`, `readiness` |
| `POST migration/export` | `bundle` (the ZIP, base64), `bytes`, `sha256` |

Secrets are included only with the header `X-Ux1-Bundle-Key` (HTTPS only, at least 24 characters);
the key is not stored or logged. The export writes one temporary file outside the web root and removes
it before answering. A bundle over 8 MiB is refused (413).

## EmDash readiness

`wp uxstudio bundle readiness [--format=json]` reads the site and lists what would not survive the move:
shop, page builders, sliders, membership, booking, events, courses, multilingual and community plugins,
forms plugins, and shortcodes and plugin blocks in content. `blocker` means decide before moving,
`warning` means manual work or a check. The same list is in `report.json` (`readiness`, and as
`not_transferred` entries of the module `site`). It also names what the WordPress importer of EmDash drops: comment types other than plain comments, hidden product meta,
custom post types without addresses, and redirect rules not yet migrated into UX1 Studio. Features that live only in the theme are not detected.

Forms and their submissions are not part of the bundle: the EmDash importer cannot receive them. Redirects
of other plugins (Redirection, Rank Math and others) are part of it only after the migration wizard moved
them into the Redirects module.

## Files

| File | Content |
|---|---|
| `manifest.json` | `format`, `schema_version`, `created_at`, `source` (`id`, `cms`, `cms_version`, `url`, `plugin_version`), `modules` (`id`, `records`), `files` (name to `sha256`, `bytes`, `records`) |
| `modules/<id>/settings.json` | Source settings under their source keys |
| `modules/<id>/data.ndjson` | One record per line, each with a `key` unique in its module |
| `report.json` | `not_transferred`: `module`, `item`, `reason`, optional `count`. `readiness`: `id`, `severity` (`blocker` or `warning`), `reason`, optional `count` |
| `secrets.enc.json` | Optional: `cipher`, `kdf`, `iterations`, `salt`, `iv`, `data` (ciphertext and GCM tag) |

Every file except the manifest is listed in `files`. `source.id` is the first 32 hex characters of
the SHA-256 of the lowercased home URL without a trailing slash.

Secrets: AES-256-GCM, key from PBKDF2-SHA256 (100 000 rounds) of the one-time key (at least 24
characters), associated data `ux1-bundle:1:secrets:<source.id>`. The plain text is
`{"<module>": {"<key>": "<value>"}}`.

## Modules

| Module | Settings | Records |
|---|---|---|
| `redirects` | none | `source`, `destination`, `type`, `enabled`, `match`, `query_mode`, `case_sensitive`, `conditions` |
| `email-log` | `retention_days` | `created_at` (UTC), `to`, `subject`, `source`, `status`, `error` |
| `activity-log` | none | `created_at`, `actor`, `action`, `target`, `ip` |
| `security-optimization` | `security_headers`, `enable_hsts`, `csp_mode`, `csp_custom_allowlist`, `ip_firewall_allowlist` | none |
| `bot-throttle` | `enabled`, `requests_per_minute`, `blacklist_ua`, `whitelist_ip` | none |
| `content-sync` | `central_app_url` | none |
| `reviews` | none | product reviews, see below |

Secrets: `content-sync.node_api_key`, `bot-throttle.central_report_secret`.

## Module `reviews`

Product reviews of WooCommerce (comment type `review` on existing products), also when the shop plugin is
switched off. One line per review:

| Field | Content |
|---|---|
| `key` | comment id |
| `product` | `id`, `slug` (`post_name`), `title` of the source product |
| `author` | name as the site shows it; empty when it contains an e-mail address |
| `rating` | 0.5 to 5 in halves, 0 for none |
| `criteria` | sub-ratings of Customer Reviews for WooCommerce: `name`, `rating` |
| `text` | plain text, at most 8000 characters |
| `date` | UTC time |
| `status` | `approved` or `pending` |
| `verified` | verified buyer |
| `replies` | approved replies: `author`, `text`, `date` (at most 10) |

E-mail, IP address, browser and user id are not read. Left out and counted in `report.json`: reviews with
no rating, text and reply; spam and trash; reviews of anything but an existing product. At most 20 000 and at most 15 MiB unpacked or 6 MiB
compressed (the importer takes files to 16 MiB and bundles to 8 MiB); the oldest are left out and counted.
A review without a usable date has `date` "".

The WordPress importer of EmDash does not move reviews. It does move replies to them, as plain comments of
the product. The connector's importer skips this module; the `ux1-marketing` plugin imports it.

## Compatibility

A reader refuses another `schema_version` and skips (and reports) modules it does not know. Adding a
module keeps the version; changing the meaning of a field or adding a kind of file raises it.
