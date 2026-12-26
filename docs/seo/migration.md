# Migration from Rank Math and Yoast SEO

Sources: `Core\Migration\Sources\RankMathSource` and `YoastSource` (shared code `AbstractSeoSource`), built on the
stream framework described in [migration-framework.md](migration-framework.md). Free and paid editions are handled
by the same source.

## Behaviour

- The old plugin and its data are only read. Serialized values are decoded without creating objects.
- Settings and object data are written while the SEO master switch is **off**.
- A value UX1 Studio already has is kept. The option "Replace values UX1 Studio already has" overwrites it; the
  previous value goes into `_uxstudio_seo_before_<run>` and the undo of the run restores it.
- A second run writes nothing. An interrupted run continues from its cursor.
- Settings sections whose part is not registered wait in the option `uxstudio_seo_deferred` and are saved at the
  switch or on the next admin request (`SwitchState::apply_deferred`).
- Redirects are imported switched off through `Redirects\Importer::import_rows` (existing rules are never
  overwritten, also not with "replace"). Regular expressions starting with `^` get the leading slash our module
  matches with.
- The switch turns on the output and the parts the old plugin used, together with its deactivation; undoing the
  switch turns both back.

## What is moved

| Source | Target |
|---|---|
| Title, description templates, robots per post type / taxonomy / archive / home / author / date / search / 404, separator | section `titles` |
| Sharing image, card type, accounts | `social` |
| Verification codes (Ahrefs as a custom tag) | `verification` |
| Organization or person, address, profiles | `entity` |
| Breadcrumbs: separator, home label, prefixes, 404 label, blog page, parent categories | `breadcrumbs` |
| Items per file, images, authors, excluded ids, content types and taxonomies left out (Rank Math) | `sitemap` |
| Category base, date and author archives, author base, attachment redirect, texts before / after feed items | `urls` |
| Content of robots.txt (Rank Math) | `robots` |
| nofollow and new window of external and image links, domain lists (Rank Math) | `links` |
| Automatic alt and title of images and their formats (Rank Math) | `images` |
| IndexNow key | `uxstudio_indexnow_key` |
| Post, term and user meta incl. focus keywords, primary terms, schema rows | `_uxstudio_seo` |
| Term data of Yoast (`wpseo_taxonomy_meta`) | `_uxstudio_seo` of the term; entries of deleted terms are left out |
| Rank Math schema templates | `uxstudio_seo_schema_templates`, switched off, without display conditions |
| Locations (Rank Math Pro, Yoast Local) | post meta `_uxstudio_seo_location`, stored for the local part, not used yet |
| Redirects (Rank Math table, Yoast Premium options, old per post Yoast redirect) | Redirects module |
| 404 log of Rank Math | Redirects 404 log, only with the option |

Special cases: Yoast `meta-robots-noindex` 2 means "index although the type says otherwise"; Rank Math
`twitter_use_facebook` decides whether own X values are used; when the image id and the image address disagree,
the address wins; the robots of a type count only when its own robots are switched on.

## What is not moved

Search Console / Analytics history, Content AI, role permissions, indexables and link counts (calculated again),
planned dates of redirects, post types submitted by instant indexing, breadcrumb prefix and home link, product and category base removal of WooCommerce,
featured image and HTML sitemap switches, the head and feed cleanup switches of Yoast, custom display conditions of
schema templates. The readiness report lists those that are in use.

## Variables

`Seo\Compat\VariableConverter` turns `%x%`, `%x(args)%` (Rank Math) and `%%x%%` (Yoast) into our variables.
A literal percent sign stays. Unknown variables are kept and reported.

## Not verified

**The format of Yoast Premium redirects is not verified against a real installation** (the premium plugin was not
available). The source reads `wpseo-premium-redirects-base` (`origin`, `url`, `type`, `format`), else
`wpseo-premium-redirects-export-plain` / `-regex`. Check the imported rules on a real site before relying on it.
Likewise the JSON attribute names of the Yoast How-to steps used for structured data.

## Page comparison

Before the switch the new output is computed from the settings (without schema types), after the switch the real
HTML is read. Title, description, canonical, robots, Open Graph and schema types are compared.

## Tests

`php tests/seo-variable-converter.php`, `seo-migration-rankmath.php`, `seo-migration-yoast.php` (no WordPress, no
database, own fixtures). They do not replace a run on a site with the real plugins.

## Undo of the switch, readiness, verification

- The undo reactivates the old plugins first. If one of them fails to activate, the error `uxstudio_switch_activation` is returned, plugins already brought back are deactivated again and nothing else changes: the SEO output stays on.
- The readiness report counts objects that keep their UX1 Studio value (up to 2000 per object type) and lists settings that are saved only at the switch.
- Verification fails for a redirect that is not stored.
- The page comparison ignores the order of robots directives, the implicit `index, follow` and the default `max-*` limits.
- The website name and its alternative name move to `entity.site_name` and `entity.site_alternate_name` (empty: the site title). `%sitename%` stays the site title.
