# Online shop (part `woo`)

Off by default. Without WooCommerce only the settings section and `seo/woo/status` exist.

**Product data.** Computed when a product, variation, stock status or review changes (and by the queue job
`woo_product_data` after a settings change), stored in `_uxstudio_seo_product_data`; a product page only reads that
meta. A product without it is computed live, without reviews and variants. The node replaces the default Product of
the graph (schema part needed) and WooCommerce's own Product, Review, Website and Breadcrumb JSON-LD. A Product
schema entered on the object wins field by field. Variable products become a ProductGroup with `hasVariant` (at most
50), colour, size, material and pattern attributes feed `variesBy`. Rating and reviews come from real approved
reviews only (at most 10). Also `product:price:*`, `product:availability`, `product:brand`,
`product:retailer_item_id` (social part needed). GTIN, MPN, ISBN: custom field named in settings, else the fields
this part adds to products and variations, else WooCommerce's global unique id (GTIN).

**Indexing.** Cart, checkout, account, products hidden from both catalog and search, and requests with `orderby`,
price, rating, `filter_*`, `query_type_*` or `add-to-cart` are noindex. The shop archive uses the SEO data of the
shop page. Gallery images go into the sitemap.

**Addresses.** Product base: no rewrite rules; a one segment request read as a post or page is widened to products.
Category base: rules per category, rewritten on settings and product category changes. Old addresses answer 301.
Pages, posts and categories win; new slugs are made unique; kept collisions are listed in the screen.

**Settings** (`seo/settings/woo`): `schema`, `price_valid_year`, `brand_taxonomy`, `gtin_meta`, `mpn_meta`,
`isbn_meta`, `noindex_hidden`, `noindex_filtered`, `remove_product_base`, `remove_category_base`,
`remove_parent_slugs`. **REST:** `GET seo/woo/status`, `POST seo/woo/rebuild`. **Filters:**
`uxstudio_seo_brand_taxonomies`, `uxstudio_seo_archive_page`, `uxstudio_seo_sitemap_archive`.

**Known limits.** Stored prices follow the tax and currency of the computation; currency switchers are not handled.
Address removal has not been tried with multilingual plugins. A variable product without stored data has an
AggregateOffer only.
