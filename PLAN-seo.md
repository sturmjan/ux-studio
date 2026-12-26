# Modul SEO (rozšíření AI Markdown) - plán pro WordPress, Joomlu a EmDash

Datum: 2026-12-26. Stav: **NÁVRH, nic z toho není naprogramováno.**

Vzor funkcí: Rank Math SEO 1.0.285 (free) + Rank Math Pro 3.0.126. Cíl je stejné chování, ne stejný kód:
všechno se píše vlastní, z Rank Math ani Yoastu se nepřebírá kód, texty ani grafika.

Tento plán ruší rozhodnutí z `PLAN.md` §39 („UX1 Studio nemá samostatný SEO modul").

## 1. Cíl a měřítko hotovosti

1. Web s Rank Math (free i Pro) nebo Yoast SEO jde přepnout na UX1 Studio bez ztráty SEO dat, bez změny
   adres a bez rozbitého obsahu.
2. Dopad na rychlost veřejného webu je měřitelně menší než u Rank Math (rozpočet v §3).
3. Jedna sada pravidel (analýza obsahu, proměnné, schema, klíče nastavení) pro všechny tři systémy.

## 2. Výchozí stav (ověřeno v kódu 26. 12. 2026, `origin/main` 0.37.2)

| Oblast | WordPress | Joomla | EmDash |
|---|---|---|---|
| llms.txt, markdown pro AI, log botů | hotové (`AiMarkdown`) | hotové | hotové (bez kategorií) |
| title, description, canonical, robots, OG | **nic se nevypisuje** | chybí (jen nativní pole Joomly) | jádro umí |
| XML sitemapa | jen jádro WP | chybí | jádro umí |
| robots.txt | jen jádro WP | jen analýza a návrh | jádro umí |
| Schema | jen LocalBusiness (`OpeningHours`) | jen LocalBusiness | jádro: BlogPosting, WebSite |
| Přesměrování + 404 | hotové (`Redirects`) | hotové | jádro umí |
| IndexNow | hotové (`IndexingNotice`) | **chybí** | hotové |
| AI texty a skóre | `AiAssistant` (skóre přes CA) | chybí | AI popisy |

Důležité nálezy, které plán musí řešit:

- `_uxstudio_ai_seo_title/_description/_keywords` se ukládají, ale na webu se **nikde nevypisují**.
- Migrační základ `AbstractMetaSource` načítá všechny položky do paměti v každé dávce. Na desítky tisíc
  řádků SEO meta nestačí.
- `Catalog::entry_for_slug()` vrací první záznam, takže zdroj Rank Math/Yoast by spadl pod `ai-markdown`
  overlap místo pod SEO.
- `SeoManager` pozná SEOPress podle `FLAVOR_SEO_VERSION`; správná konstanta je nejspíš `SEOPRESS_VERSION`.
- `AiMarkdown`: `/llms.txt` se skládá při každém požadavku, `regenerate_all()` bere všechny příspěvky
  najednou a `save_post` generuje markdown synchronně i pro neveřejné typy.
- `Redirects` už má indexované přesné shody, regex, 410 a zápis hitů až na konci požadavku. Chybí 451,
  porovnání „obsahuje / začíná / končí", kategorie, plánování a import z Rank Math a Yoast.

## 3. Výkon (závazný rozpočet, hlídaný testem)

| Metrika na veřejné stránce | Limit |
|---|---|
| SQL dotazy navíc na detailu příspěvku/produktu | 0 |
| SQL dotazy navíc na archivu | max. 1 |
| Čas složení `<head>` | do 2 ms |
| Paměť navíc | do 1 MB |
| Autoload options modulu | do 10 KB celkem |
| JS na webu | 0 bajtů (výjimka: volitelná mapa poboček, načtená až na stránce s blokem) |
| CSS na webu | 0; u bloků FAQ/HowTo/TOC jen inline do 1 KB na stránce, kde blok je |
| Zápisy do DB při anonymním GET | 0 (hity a 404 dávkově na konci požadavku) |
| Volání ven (HTTP) při zobrazení stránky | nikdy |

Pravidla, jak toho dosáhnout:

- [ ] Modul je rozdělený na části (meta, sitemapa, schema, odkazy, local, woo, news, video, analytics...).
      Vypnutá část nenačte jediný PHP soubor a nezaregistruje hook.
- [ ] Na webu se nahrávají jen třídy pro výstup. Administrace, REST, analytika a migrace se načítají jen
      tam, kde běží.
- [ ] Všechna data objektu jsou v **jednom meta klíči**, který WordPress už sám načetl do cache.
- [ ] Globální šablony se při uložení zkompilují do jedné malé autoload option.
- [ ] Sitemapy se generují na pozadí do statických souborů po částech; požadavek jen pošle soubor
      (s `ETag`/`Last-Modified`), PHP se probudí co nejméně.
- [ ] Podmínky schema šablon se zkompilují při uložení (Rank Math je čte z DB na každém zobrazení).
- [ ] Těžké práce (index odkazů, markdown, sitemapa, kontrola odkazů) jdou frontou s omezenou dávkou a
      stránkováním podle ID, nikdy `posts_per_page=-1`.
- [ ] Žádný output buffer celé hlavičky. Přepis titulku šablony bez `title-tag` je volba, výchozí vypnutá.
- [ ] `tests/seo-perf.php`: porovná počet dotazů, paměť a čas s modulem vypnutým a zapnutým; překročení
      rozpočtu shodí CI.
- [ ] Měření před a po na kopii pobytů (TTFB bez page cache) proti Rank Math, výsledek zapsat sem.

## 4. Architektura (WordPress)

### 4.1 Jeden modul, navenek „SEO"

- ID modulu zůstává `ai-markdown` (nastavení, tabulky a zapnutí na stávajících webech se nemění), název v
  UI se mění na **SEO**.
- Kód: `includes/Modules/AiMarkdown/` zůstane pro AI výstupy, nové části v `includes/Seo/<Část>/` a zavádí
  je modul podle přepínačů.
- `Redirects`, `IndexingNotice` a `ImageOptimizer` zůstávají samostatné moduly. Stránka SEO je ukazuje jako
  své části a umí je zapnout. Nic se neduplikuje.
- Stránka v SPA: Přehled, Titulky a meta, Sociální sítě, Schema, Sitemapy, Indexace, Odkazy a obrázky,
  Local SEO, E-shop, AI a markdown, Statistiky, Nástroje.

> **Pojistka pro aktualizace:** weby se aktualizují samy. Kdo má dnes zapnuté jen AI Markdown, nesmí po
> aktualizaci dostat nové meta tagy. Výstup SEO má vlastní hlavní přepínač, **výchozí vypnutý**; zapíná ho
> průvodce nebo uživatel.

### 4.2 Režim soužití

Když je aktivní Rank Math, Yoast, AIOSEO nebo SEOPress, modul na web nevypisuje meta, schema ani sitemapu.
Administrace a migrace fungují, AI výstupy běží dál. Po přepnutí průvodcem se výstup zapne.

### 4.3 Datový model

| Úložiště | Obsah |
|---|---|
| post/term/user meta `_uxstudio_seo` | jedno pole: title, desc, canonical, robots (null = dědit), pokročilé robots, klíčová slova, OG, X, primární termy, breadcrumb titulek, pillar, schema, news/video údaje |
| `uxstudio_seo_index` | objekt, noindex, canonical, skóre, hash klíčového slova, počty odkazů, lastmod, v sitemapě; pro sitemapu, hromadný editor a filtry |
| `uxstudio_seo_links` | zdroj, cíl, URL, typ, anchor, stav HTTP |
| `uxstudio_seo_stats_*` | GSC/GA4 data po dnech s retencí a předpočítanými souhrny |
| autoload `uxstudio_seo_runtime` | zkompilované šablony a přepínače, do 10 KB |

Staré klíče `_uxstudio_ai_seo_*` čte repozitář jako zálohu a dávka na pozadí je sloučí. `SeoManager`,
`ContentSync` a MCP nástroje přejdou na stejný repozitář.

### 4.4 Výstup

`wp_robots`, `pre_get_document_title` / `document_title_parts`, vlastní canonical místo `rel_canonical`,
jeden `wp_head` blok pro description, OG, X a verifikace, jeden JSON-LD graf (LocalBusiness z
`OpeningHours` se do něj sloučí), vypnutí `wp-sitemaps` při vlastní sitemapě. Veřejné filtry
`uxstudio_seo_*` pro každou hodnotu.

## 5. Parita funkcí s Rank Math

Sloupec **Fáze** odkazuje na §9. „Náhrada" = Rank Math to dělá přes svůj cloud, my jinak.

### 5.1 Meta a indexace

| Funkce | Pozn. | Fáze |
|---|---|---|
| Šablony title/description: homepage, post typy, taxonomie, autor, datum, hledání, 404, stránkování | | F1 |
| Všechny proměnné Rank Math (viz §6.4) + registrace vlastních | | F1 |
| Separátor, kapitalizace titulků, volitelný přepis titulku šablony | | F1 |
| Robots globálně i na objekt, max-snippet / max-video-preview / max-image-preview | | F1 |
| Noindex prázdných taxonomií, hledání, stránkování, podstránek archivů, heslovaných | | F1 |
| Canonical, rel prev/next | | F1 |
| Open Graph, X cards, výchozí obrázek, sdílení na Slacku, FB app ID, sociální profily | | F1 |
| Ověření Google, Bing, Yandex, Baidu, Pinterest, Norton, vlastní tagy | | F1 |
| Vypnutí datumových a autorských archivů, author base, redirect příloh, `replytocom` | | F2 |
| Odstranění category base | | F2 |
| Obsah před a za položkou RSS, shortcody v popisech termů | | F2 |
| Zámek data úpravy | | F3 |
| Overlaye a vodoznaky na sdílených obrázcích | generuje se při uložení, ne při zobrazení | F7 |

### 5.2 Editor a analýza obsahu

| Funkce | Pozn. | Fáze |
|---|---|---|
| Panel: náhled ve vyhledávači, obecné, pokročilé, schema, sociální | blokový i klasický editor, termy, uživatelé | F3 |
| Elementor | panel v editoru; Divi a další builder až podle potřeby | F3 |
| 5 a více klíčových slov, skóre 0-100 | | F3 |
| Testy: klíčové slovo v titulku, popisu, adrese, prvních 10 %, obsahu, mezititulcích, altu; hustota; nepoužité jinde | | F3 |
| Testy: délka obsahu a adresy, interní a externí odkazy, nejen nofollow | | F3 |
| Testy: slovo na začátku titulku, sentiment, silná slova, číslo v titulku, TOC, krátké odstavce, média | slovníky CS, SK, EN | F3 |
| Testy pro produkty: product schema, zapnuté recenze | | F7 |
| Volby nofollow/sponsored u odkazu | | F3 |
| ACF obsah do analýzy | | F3 |
| Sloupce, filtry, quick edit, hromadný editor meta, widget nástěnky, lišta | | F3 |
| Frontend SEO skóre (shortcode) | načítá se jen na stránce se shortcodem | F9 |

**Analýza běží v prohlížeči**, ne na serveru ani v cloudu: samostatný TypeScript balíček `seo-analyzer`
(stejný vzor jako `ux1-ai-core`: vlastní repo, synchronizační skript, kontrola úprav) pro všechny tři
systémy. Umí českou a slovenskou diakritiku a skloňování (porovnání kmenů), což Rank Math neumí dobře.
Dnešní skóre přes CA zůstane jako volitelné AI doporučení.

### 5.3 Schema

| Funkce | Fáze |
|---|---|
| Graf WebSite (SearchAction), Organization/Person, WebPage, Author, obrázek, BreadcrumbList, menu | F4 |
| Article, Product, Recipe, Event, Course, Book, JobPosting (i s expirací), Music, Video, Person, Service, SoftwareApplication, Restaurant, Review | F4 |
| Dataset, ClaimReview, Movie, PodcastEpisode, ProfilePage, pros/cons | F4 |
| Výchozí schema podle typu obsahu, více schémat na stránce, vlastní vlastnosti | F4 |
| Šablony schémat s podmínkami zobrazení | F4 |
| Bloky FAQ, HowTo, TOC, Schema; shortcode s viditelným výpisem | F4 |
| Import schema z URL, HTML, JSON-LD (přes `PinnedHttp`, ochrana proti SSRF) | F9 |
| Náhled a validace | F4 |

### 5.4 Sitemapy, robots, llms.txt, drobečky

| Funkce | Fáze |
|---|---|
| Index, typy obsahu, taxonomie, autoři, obrázky, XSL, vyloučení, hreflang (WPML, Polylang) | F2 |
| HTML sitemapa (shortcode, blok) | F2 |
| Editor virtuálního robots.txt s testerem a volbou pro AI crawlery | F2 |
| Editor `.htaccess` se zálohou a kontrolou | F9 |
| llms.txt: typy, taxonomie, limit, vlastní text; + dnešní markdown endpointy, cache do souboru | F0 |
| Drobečky: funkce, shortcode, blok, Elementor widget, všechna nastavení | F2 |
| News sitemapa | F7 |
| Video sitemapa s detekcí videí (YouTube, Vimeo, Dailymotion, VideoPress, WP) a VideoObject | F7 |
| KML a geo sitemapa | F7 |

### 5.5 Přesměrování, 404, indexace

| Funkce | Pozn. | Fáze |
|---|---|---|
| 301/302/307/410, regex, hity, automatika při změně slugu, CSV | hotovo | - |
| 451, porovnání obsahuje/začíná/končí, více zdrojů na pravidlo | nepřesné shody se drží v malé zkompilované sadě | F6 |
| Kategorie, plánovaná aktivace a vypnutí, koš, export do .htaccess/nginx | | F6 |
| Přesměrování z panelu příspěvku, nabídka při smazání obsahu | | F6 |
| 404 monitor: režimy, limit, výjimky, ignorování parametrů, export | zápisy dávkově, limit proti botům | F6 |
| IndexNow včetně historie a ručního odeslání | hotovo; doplnit smazání a koš | F2 |

### 5.6 Odkazy a obrázky

| Funkce | Pozn. | Fáze |
|---|---|---|
| nofollow a nové okno pro externí a obrázkové odkazy, seznamy domén | zpracuje se při vykreslení obsahu, bez dotazů | F6 |
| Automatický alt a title podle šablony, velikost písmen, popisky, avatary | `wp_content_img_tag`; AI alt z `AiAssistant` | F6 |
| Počítadlo odkazů a osamocené stránky | počítá se na pozadí po uložení | F6 |
| Přehled všech odkazů, hromadná úprava anchorů s historií a vrácením | obdoba Link Genius | F6 |
| Kontrola nefunkčních odkazů | dávkově, s limity | F6 |
| Automatické prolinkování podle mapy klíčových slov | | F6 |
| Návrhy interních odkazů v editoru, související články | | F6 |

### 5.7 Local SEO, e-shop, ostatní

| Funkce | Fáze |
|---|---|
| Organizace/osoba, logo, adresa, typ podniku, otevírací doba, shortcode kontaktů | F4 |
| Více poboček, bloky adresa / mapa / hodiny / vyhledávač poboček | F7 (napojit na `OpeningHours`) |
| WooCommerce: odstranění product base a category base, OG, brand, produkty a galerie v sitemapě, GTIN/MPN/ISBN i u variant, noindex skrytých | F7 |
| EDD product schema | F9 |
| Podcast feed a PodcastEpisode | F9 |
| AMP meta a přesměrování | F9 |
| BuddyPress, bbPress (QAPage), Web Stories | F9 |
| Role a oprávnění po částech modulu | F3 |
| Import/export nastavení, záloha, CSV import/export SEO meta | F6 |
| Nástroje: přepočet skóre, reindexace, čištění, obnova tabulek | F2 a průběžně |
| REST (i headless výpis head pro URL), WP-CLI, Abilities/MCP | F6 |

### 5.8 Statistiky, audit, AI (náhrady za cloud Rank Math)

| Funkce Rank Math | Naše řešení | Fáze |
|---|---|---|
| Připojení Google přes jejich proxy | OAuth broker v UX1 Network app; záložně servisní účet na webu (šifrovaně) | F8 |
| Search Console, URL Inspection, GA4, gtag | přímo Google API, denní dávka | F8 |
| Vítězné a ztrátové stránky, pozice, sledovaná klíčová slova | z dat GSC | F8 |
| PageSpeed na příspěvek | PageSpeed API, na vyžádání a v rotaci | F8 |
| E-mailové reporty | vlastní šablona, grafy bez cizí služby | F8 |
| SEO analyzér webu a konkurence | lokální testy + audit z UX1 Network app | F8 |
| Content AI (research, generování meta, altů, 40+ nástrojů, chat) | `AiAssistant` + `ux1-ai-core`, vlastní klíč nebo kredity | F8 |

**Navrhuji vynechat** (potřebuje potvrzení, viz §11): Google Trends a search intent v editoru, AdSense
příjmy, „AI Visibility" (u Rank Math samostatná placená služba), sběr statistik o použití, upsell.

## 6. Migrace z Rank Math a Yoast (v průvodci)

### 6.1 Nejdřív opravit migrační základ

- [ ] `AbstractSource` pro velká data: `COUNT(*)` pro detekci, stránkování podle `meta_id > kurzor`,
      ověření a vrácení po dávkách, bez seznamu všech ID v jedné option.
- [ ] Zapisuje se rovnou do nových klíčů při vypnutém výstupu, takže není potřeba staging.
- [ ] Katalog: Rank Math a Yoast patří pod modul SEO; dnešní overlapy llms.txt a IndexNow sloučit.
- [ ] Test na 100 000 řádcích meta: paměť na dávku konstantní, běh jde přerušit a navázat.

### 6.2 Průběh v průvodci

1. **Zjištění:** který plugin a verze, zapnuté části, kolik objektů, které funkce web opravdu používá.
2. **Zpráva o připravenosti:** co se přenese, co se chová jinak, co přenést nejde. Nic potichu.
3. **Výběr zdroje**, když jsou na webu data obou (starší zůstatky po přechodu Yoast na Rank Math).
4. **Snímek „před":** vzorek adres (homepage, typy obsahu, termy, produkty, archivy + nejnavštěvovanější)
   a jejich title, description, canonical, robots, OG, typy schema, sitemapa.
5. **Import** po dávkách, zdrojová data se nikdy nemění ani nemažou.
6. **Náhled a porovnání:** stejné adresy v režimu náhledu s naším výstupem, rozdíly v tabulce.
7. **Přepnutí:** zapnout moduly, deaktivovat starý plugin, zopakovat porovnání, poslat sitemapu.
8. **Vrácení:** jedním tlačítkem zpět na starý plugin.

### 6.3 Co se přenáší

| Data | Rank Math | Yoast |
|---|---|---|
| Globální nastavení a šablony | `rank-math-options-titles/general/sitemap/instant-indexing`, `rank_math_modules` | `wpseo`, `wpseo_titles`, `wpseo_social` |
| Meta příspěvků | `rank_math_*` | `_yoast_wpseo_*` |
| Meta termů a autorů | term/user meta `rank_math_*` | option `wpseo_taxonomy_meta`, user meta `wpseo_*` |
| Primární termy | `rank_math_primary_*` | `_yoast_wpseo_primary_*` |
| Schema | `rank_math_schema_*`, šablony CPT `rank_math_schema` | typy stránky a článku |
| Přesměrování | tabulka `rank_math_redirections` (+ kategorie, plány) | Premium options `wpseo-premium-redirects*` (**formát ověřit na skutečné instalaci**) |
| 404 log, odkazy | volitelně 404; odkazy se přepočítají | odkazy se přepočítají |
| Statistiky GSC | volitelně z `rank_math_analytics_*` | nejsou |
| Pobočky | CPT `rank_math_locations` | CPT `wpseo_locations` |
| Ověřovací kódy, IndexNow klíč, robots.txt, RSS | ano | ano |

Indexables Yoastu se neimportují (jsou to jen přepočitatelné kopie).

### 6.4 Převod proměnných

- [ ] Vlastní tokenizer pro `%x%`, `%x(argumenty)%` a `%%x%%`, nikdy obyčejná záměna řetězců
      („Sleva 50 %" musí zůstat). Platí pro šablony, meta, sociální pole i schema.
- [ ] Úplná mapa: titulek, rodič, separátor, web, popis, výňatek, termy, kategorie, štítky, vlastní
      taxonomie a pole, data, autor, stránkování, typ obsahu, klíčové slovo, hledaný výraz, WooCommerce.
- [ ] Neznámá proměnná zůstane a objeví se ve zprávě.
- [ ] Prázdná proměnná nenechá zdvojený separátor.

### 6.5 Aby po deaktivaci nic nezmizelo

- [ ] Bloky `rank-math/faq-block`, `howto-block`, `toc-block`, `rich-snippet`, `local-business`,
      `related-posts`, `yoast/faq-block`, `yoast/how-to-block`, `yoast-seo/breadcrumbs`: převzít vykreslení
      včetně obrázků a JSON-LD; volitelně jednorázový převod na naše bloky se zálohou revizí.
- [ ] Shortcody `rank_math_*`, `wpseo_*`.
- [ ] Funkce pro šablony `rank_math_the_breadcrumbs`, `rank_math_get_breadcrumbs`, `yoast_breadcrumb`,
      deklarované jen když je starý plugin neaktivní; `theme_support` drobečků.
- [ ] Nejpoužívanější filtry `rank_math/frontend/*` a `wpseo_*` předat do našich (kvůli úpravám v child
      šablonách). Průvodce projde šablonu a mu-plugins a vypíše použité, které nepřevádíme.
- [ ] 301 ze starých sitemap (`sitemap_index.xml`, `{typ}-sitemap{n}.xml`, news, video, local).
- [ ] Category base, product base a redirect příloh reprodukovat **před** přepnutím, jinak se změní adresy.

### 6.6 Pasti

- Chybějící hodnota = dědit z šablony. Výchozí hodnoty se do objektů nezapisují.
- Yoast `noindex = 2` je vynucený index, ne totéž co prázdno.
- Term meta Yoastu je jedna velká option a může obsahovat smazaná ID.
- Statická titulní stránka čte meta stránky, výpis článků čte globální nastavení.
- Importovat serializovaná data jen jako pole (`allowed_classes => false`).
- Data mohou existovat i pro vypnutou část Rank Math; chování podle `rank_math_modules`.
- U Yoast Premium mohou být přesměrování zapsaná i v `.htaccess` nebo nginx include.
- WPML a Polylang musí kopírovat naše klíče (`wpml-config.xml`).

## 7. Joomla 5/6 (`ux-studio-joomla`)

Skoro celá klasická SEO vrstva chybí; hotové jsou AI markdown, přesměrování a obrázky.

- [ ] J1: repozitář SEO dat (`#__uxstudio_seo_*`), výstup v `onBeforeCompileHead`, pole v editoru článků,
      kategorií a menu (`onContentPrepareForm`). Nativní `metadesc`, robots a page title se **použijí**,
      nezakládá se k nim druhé úložiště.
- [ ] J2: sitemapy, IndexNow (port), robots.txt zápisem označeného bloku (soubor je fyzický), drobečky.
- [ ] J3: panel analýzy se sdíleným `seo-analyzer`, hromadný editor v SPA.
- [ ] J4: schema (nesmí se zdvojit s `plg_system_schemaorg`), odkazy, obrázky, local.
- [ ] J5: statistiky, AI (edice zatím nemá AI modul), e-shop adaptéry podle skutečné potřeby.
- [ ] Ověřit canonical proti `plg_system_sef` a kořenové adresy na webu bez URL rewrite.

Migrace z joomlových SEO rozšíření (4SEO, sh404SEF apod.) není v zadání, v plánu zatím není.

## 8. EmDash (`ux1-studio-emdash`)

Jádro už umí meta panel, head výstup, sitemapy, robots.txt, hreflang a přesměrování. **Nestavět je znovu.**

- [ ] E1: analýza obsahu (`seo-analyzer`) v postranním panelu, šablony titulků, SEO pro taxonomie.
- [ ] E2: další typy schema přes `page:metadata`, drobečky jako komponenta.
- [ ] E3: rozšířené sitemapy (termy, news, video) přes middleware, hromadný editor jako vlastní stránka.
- [ ] E4: odkazy, kontrola nefunkčních, statistiky, AI.
- [ ] E5: doplnit exportér WP to EmDash o klíčová slova, robots, OG/X, schema a globální šablony.

Omezení EmDash (patří do dokumentace, ne do slibů):

- `<title>` vlastní šablona; bez úpravy šablony nebo middlewaru ho plugin nezmění.
- Head výstup vyžaduje `<EmDashHead>` v šabloně.
- Kořenové adresy a přepis HTML jen v nativní (trusted) instalaci s middlewarem v `astro.config.mjs`.
- Plugin neumí měnit nahrávané obrázky; na Cloudflare Workers není disk ani `sharp`.
- E-shop funkce (WooCommerce) tu nemají protějšek.

## 9. Fáze (WordPress)

Vydat jako náhradu Rank Math/Yoast lze až po **F5**. Dřívější fáze se mohou vydávat s vypnutým výstupem.

### F0 - příprava
- [ ] Opravit `/llms.txt` (cache), `regenerate_all` (dávky), `save_post` (fronta, jen veřejné typy).
- [ ] Opravit detekci SEOPress a Catalog pro Rank Math/Yoast.
- [ ] Kostra částí modulu, přejmenování na SEO, `tests/seo-perf.php`.
- [ ] Testovací weby: čistý web s Rank Math free+Pro a web s Yoast, se stejnými vzorovými daty.

### F1 - data a head
- [ ] Repozitář `_uxstudio_seo` + index + sloučení starých klíčů.
- [ ] Šablony, proměnné, robots, canonical, OG, X, verifikace, režim soužití.
- [ ] Stránky nastavení v SPA.

### F2 - sitemapy a adresy
- [ ] Sitemapy (i HTML), robots.txt editor, drobečky, category base, archivy, přílohy, RSS, IndexNow doplnění.

### F3 - editor
- [ ] Balíček `seo-analyzer` s testovacími vzorky, panel (blokový, klasický, Elementor, termy, uživatelé).
- [ ] Sloupce, filtry, hromadný editor, role.

### F4 - schema a bloky
- [ ] Graf, všechny typy, šablony s podmínkami, bloky FAQ/HowTo/TOC/Schema, základ local SEO.

### F5 - migrace (brána k prvnímu ostrému nasazení)
- [ ] Úpravy migračního základu (§6.1).
- [ ] `RankMathSource`, `YoastSource`, převod proměnných, přesměrování.
- [ ] Kompatibilita bloků, shortcodů, funkcí a filtrů.
- [ ] Zpráva o připravenosti, porovnání před a po, přepnutí a vrácení v průvodci.
- [ ] Zkouška na kopii pobytů (891 adres) a na jednom firemním webu: 0 nevysvětlených rozdílů.

### F6 - přesměrování, odkazy, obrázky, správa
- [ ] §5.5, §5.6, CSV, REST, WP-CLI, MCP.

### F7 - e-shop, local, news, video
- [ ] WooCommerce, pobočky a mapy, news a video sitemapa, vodoznaky.

### F8 - statistiky, audit, AI
- [ ] Google napojení, reporty, rank tracking, analyzér, AI nástroje.

### F9 - zbytek
- [ ] Podcast, AMP, BuddyPress, bbPress, Web Stories, EDD, import schema, `.htaccess` editor, frontend skóre.

Joomla J1-J5 začíná po F3 (ustálená pravidla a analyzér), EmDash E1-E3 také po F3.

## 10. Testy, bezpečnost, postup

- [ ] Sdílené vzorky (vstup, očekávaný výstup) pro proměnné, skóre a schema, stejné na všech třech systémech.
- [ ] PHP testy se stuby + e2e v prohlížeči; každá fáze prochází `npm run test:fast` a `seo-perf`.
- [ ] Porovnávací test: stejný obsah na Rank Math a u nás, rozdíl head výstupu.
- [ ] Bezpečnost: oprávnění po částech, escapování head a JSON-LD (`JSON_HEX_TAG`), `SafeRegex`,
      `PinnedHttp` pro kontrolu odkazů a import schema, šifrované klíče, zápis do `.htaccess` se zálohou.
- [ ] Překlady CS/EN podle `languages/README.md`.
- [ ] Práce ve worktree z `origin/main`, `/code-review` před každým pushem, implementace agenty s revizí.

Hlavní rizika: rozsah (vydávat po fázích), ztráta pozic po přepnutí (porovnání a vrácení), konflikt se
šablonami a builderem (zkoušet na WoodMart, Elementor, Divi), Google ověření OAuth aplikace (trvá, řešit
na začátku F8), veřejný repozitář (žádný cizí kód ani klíče).

## 11. Otevřené otázky

- [ ] Vynechat Google Trends, AdSense, „AI Visibility"? (návrh: ano)
- [ ] AMP, podcast, BuddyPress, bbPress: stavět, nebo až na vyžádání klienta? (návrh: na vyžádání, zůstávají v F9)
- [ ] Google napojení přes UX1 Network app, nebo servisní účet na každém webu? (návrh: přes CA)
- [ ] Máme k dispozici web s Yoast Premium kvůli ověření formátu přesměrování?
