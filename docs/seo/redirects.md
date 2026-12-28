# Redirects and 404 monitor

Module `redirects` (`includes/Modules/Redirects`).

## Matching

- Codes 301, 302, 307, 308 (with target), 410 and 451 (status only, theme 404 template, `noindex`).
- Match types: `exact`, `contains`, `starts`, `ends`, `regex`. Exact rules always win and are one indexed query per
  request. All others are read from the compiled state and tried by `position`, then age.
- Text types compare the path; they compare path and query only when the pattern itself contains `?`, `=` or `&`
  (query normalised: parameters sorted). `regex` sees `/path?sorted=query` as before. Text rules never touch
  `/wp-admin`, `/wp-login.php`, `/wp-json`, `/wp-cron.php`, `/xmlrpc.php`. Patterns shorter than two characters
  are refused. At most 1000 active non-exact rules.
- Compiled state `uxstudio_redirects_state`: exact count plus compact non-exact rules, autoloaded below 10 KB.
- Loops are refused across all types; chains are not flattened through pattern or temporary rules. At run time a
  non-exact rule that would catch its own target is not applied (or the visitor's query is left off).

## Groups, schedule, trash

- `group_name`: one free-text group per rule; filter, bulk "set group".
- `starts_at` / `ends_at` (site time) set the `live` flag. A single cron event `uxstudio_redirects_schedule` is
  planned for the next boundary; the daily cleanup re-applies. No date is compared on a visitor's request, so a
  site without working cron does not switch rules.
- Delete moves a rule to table `uxstudio_redirects_trash` (30 days). Restore keeps the id and hits and switches the
  rule on again only if it still validates. Migration rollback, transfer and the slug monitor delete for good.

## Export

CSV (with `match_type`, `group`, `starts_at`, `ends_at`), Apache `.htaccess` and nginx snippets. Text to copy or
download only, never written to the server. Only active, live rules without conditions; the rest is listed as a
comment. Server configuration cannot express everything: query parameters are compared in the exported order, a
regex that looks at the query is skipped, hits are not counted.

## From outside the module

PHP (`UxStudio\Modules\Redirects\Api`, the caller checks permissions, module must be enabled):

```php
Api::can_manage(): bool
Api::post_path( int $post_id ): string
Api::rules_for_post( int $post_id ): array // [ post_id, path, from: rule[], to: rule[] ]
Api::create( array $rule, string $conflict = 'error' ): array // save() input + from_post | to_post
Api::delete( int $rule_id, bool $permanent = false ): bool
```

REST (`uxstudio/v1`, capability `manage_options`, filter `uxstudio_redirects_capability`, plus `edit_post`):
`GET redirects/post/{id}`, `POST redirects/post/{id}` `{direction: from|to, url, code, note, group}`,
`DELETE redirects/post/{id}/{rule}`.

Trashing or deleting a published post only records an offer (admin notice and a panel on the Redirects tab):
create a redirect, answer 410, or dismiss. Nothing is redirected automatically.

## Import

`Importer::import_rows( array $rows, string $origin, array $opts = [] )`

- Row: `sources[]`, `match`, `case_sensitive`, `target`, `code`, `enabled`, `hits`, `group`, `starts_at`,
  `ends_at`, `updated`. Origin: `rank-math`, `yoast` or `import`.
- Options: `dry_run`, `on_conflict` (`skip` default, `update`, `error`, `newer`), `flatten` (default false),
  `enabled => false` (create everything off, `activate_ids` lists what should be on).
- Returns `summary`, `results` (rows with errors or warnings), `created_ids`, `activate_ids`, `truncated`
  (rows above 5000 sources per call).
- A regex must be written against the path with the leading slash. Rank Math matches without it, so its converter
  has to adapt `^` anchored patterns.

## 404 monitor

- `log_404_mode` simple (one row per address) or advanced (per address, referrer and browser),
  `log_404_limit` (20000), `log_404_per_minute` (60), `log_404_ignore_query`, `log_404_exclude`
  (`exact:`, `contains:`, `starts:`, `ends:`, `regex:`, one per line), CSV export.
- Written only at `shutdown`; above the per-minute cap nothing is written.
- `fallback_404` theme (default), home or custom with 301/302. Does nothing while the module
  "Redirect 404 to Homepage" is enabled.

## Known limits

- The site transfer (`Core\Transfer\Providers\RedirectsProvider`) does not carry group and schedule yet.
- One source per stored rule; `sources[]` in the import makes one rule each.
