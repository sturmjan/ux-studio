# Local SEO (part `local`)

Besides the business type and `[uxstudio_contact]` (see schema.md): **branches** are the locations of the Opening
Hours module. Name, address line, phone, coordinates and hours stay there; street, city, ZIP, region, country,
email, type, price range, image and an optional page (the public address of the branch) are meta
`_uxstudio_seo_branch`. Compiled into `uxstudio_seo_branches` (autoloaded up to 2 KB); the runtime only holds which
pages show which branch.

**Schema.** LocalBusiness (or the chosen subtype) with `parentOrganization` on the branch page and, unless
switched off, all branches on the front page. A node of the Opening Hours module with the same `@id` is completed,
not repeated. Needs the schema part.

**Blocks and shortcodes:** `uxstudio/branch-address|map|hours|finder`, `[uxstudio_branch_address id]`,
`[uxstudio_branch_map id]`, `[uxstudio_branch_hours id]` (renders `[opening_hours]`), `[uxstudio_branch_finder]`.
A map loads nothing from outside before the button is clicked (OpenStreetMap or Google frame; Mapy.com and "link
only" are plain links). The finder lists all branches without a script; with it, sorts by the visitor's position or
matches the typed text. With `geocoder = nominatim` the typed place is looked up by the server
(`GET seo/local/geocode`, public, 10 a minute per address, one a second in total, cached 30 days).

**Also:** `/locations.kml` and a `geo` sitemap (needs the sitemap part).

**Settings** (`seo/settings/local`): `map_provider`, `geocoder`, `schema_home`, `kml`. **REST:**
`GET seo/local/branches`, `POST seo/local/branches/<id>` (manage_options).

**Known limits.** 200 branches at most. Public holidays and date exceptions are not in the schema.
