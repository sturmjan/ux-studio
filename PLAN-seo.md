# Modul SEO (rozšíření AI Markdown) - plán pro WordPress, Joomlu a EmDash

Datum: 2026-12-26. Stav 27. 12. 2026: **naprogramováno lokálně** (WordPress `feature/seo-module`, Joomla a EmDash `feature/seo`),
nevydáno. Neodškrtnuté body mají mezeru, viz §12.

Vzor funkcí: Rank Math SEO 1.0.285 (free) + Rank Math Pro 3.0.126. Cíl je stejné chování, ne stejný kód:
všechno se píše vlastní, z Rank Math ani Yoastu se nepřebírá kód, texty ani grafika.

Tento plán ruší rozhodnutí z `PLAN.md` §39 („UX1 Studio nemá samostatný SEO modul").

## 1. Cíl a měřítko hotovosti

1. Web s Rank Math (free i Pro) nebo Yoast SEO jde přepnout na UX1 Studio bez ztráty SEO dat, bez změny
   adres a bez rozbitého obsahu.
2. Dopad na rychlost veřejného webu je měřitelně menší než u Rank Math (rozpočet v §3).
3. Jedna sada pravidel (analýza obsahu, proměnné, schema, klíče nastavení) pro všechny tři systémy.
4. **Všechno nativně v pluginu** (rozhodnuto 26. 12. 2026). Modul SEO nepotřebuje UX1 Network app pro
   žádnou funkci. Web mluví přímo s Googlem, Facebookem, IndexNow a zvoleným AI poskytovatelem, klíče
   jsou na webu (šifrovaně).
5. Priority majitele: návrhy titulků, živé náhledy, práce s OG obrázkem a automatická obnova cache sítí.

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
- [x] Všechna data objektu jsou v **jednom meta klíči**, který WordPress už sám načetl do cache.
- [x] Globální šablony se při uložení zkompilují do jedné malé autoload option.
- [x] Sitemapy se generují na pozadí do statických souborů po částech; požadavek jen pošle soubor
      (s `ETag`/`Last-Modified`), PHP se probudí co nejméně.
- [x] Podmínky schema šablon se zkompilují při uložení (Rank Math je čte z DB na každém zobrazení).
- [x] Těžké práce (index odkazů, markdown, sitemapa, kontrola odkazů) jdou frontou s omezenou dávkou a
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
| Overlaye a vodoznaky na sdílených obrázcích | viz §5.2c | F3 |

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

**Dnešní most přes CA se nahradí.** `SeoAiClient` (skóre, návrh klíčových slov, schema, návrhy odkazů)
posílá požadavky do UX1 Network app, kde žijí i prompty. Přepíše se na `ux1-ai-core` přímo v pluginu.
Důsledky: web potřebuje vlastní AI klíč (kdo dnes používá kredity z CA, musí klíč doplnit) a prompty
budou ve veřejném repozitáři. Skóre a pravidlové návrhy fungují i bez klíče.

### 5.2a Návrhy titulků a popisů (priorita, F3)

Dvě vrstvy, obě u pole titulku, meta popisu, OG titulku a popisu:

- **Bez AI, zdarma a okamžitě:** varianty z pravidel (klíčové slovo na začátek, číslo, rok, otázka,
  místo, silná slova CS/SK/EN, zkrácení na šířku). Počítá se v prohlížeči.
- **AI s vlastním klíčem:** 5 až 10 variant podle obsahu, klíčového slova, typu stránky, tónu a jazyka;
  volby „kratší", „prodejní", „informační", „jiné".
- U každé varianty šířka v pixelech, skóre a náhled po najetí; vložení jedním klikem, historie a návrat.
- Hromadně v editoru meta: vygenerovat návrhy pro vybrané stránky, **uloží se až po schválení**.
- Kontrola duplicitních titulků a popisů napříč webem (z `uxstudio_seo_index`).

### 5.2b Živé náhledy (priorita, F3)

Mění se při psaní, bez volání serveru. Sdílený TypeScript balíček `seo-preview` (stejný pro WP, Joomlu
i EmDash).

| Náhled | Co ukazuje |
|---|---|
| Google mobil a počítač | favicon, název webu, cesta z drobečků, titulek, popis, datum, zvýrazněné klíčové slovo |
| Google rozšířený výsledek | hvězdičky, cena a dostupnost, FAQ, recept, akce podle zvoleného schema |
| Seznam, Bing | titulek, popis, adresa |
| Facebook / Messenger, LinkedIn, X (malá i velká karta) | obrázek se skutečným ořezem, titulek, popis, doména |
| WhatsApp, Slack / Discord | čtvercový nebo malý náhled |

- [x] Ořez titulku a popisu se počítá z **šířky v pixelech** (canvas), ne z počtu znaků.
- [x] Proměnné v šablonách se v náhledu rozbalí na skutečné hodnoty.
- [x] Přepínač světlý a tmavý režim.
- [ ] Náhledy jsou i pro homepage, termy, produkty a archivy, nejen pro příspěvky.
- [x] Vedle náhledu upozornění, že vyhledávač si může titulek i popis upravit sám.

### 5.2c OG obrázek (priorita, F3)

Pořadí zdrojů: vlastní OG obrázek stránky, featured image, obrázek termu nebo produktu, šablona,
výchozí obrázek webu, první obrázek v obsahu.

- [x] Panel ukazuje, **který zdroj se použije a proč**, a hned ho zobrazí v náhledech.
- [x] Kontrola rozměru (doporučeno 1200×630, menší varuje), poměru, váhy a dostupnosti bez přihlášení.
- [x] Ořez s ohniskem pro 1,91:1 a 1:1, bez úpravy originálu.
- [x] Varianta 1200×630 v JPG/PNG se vyrobí při uložení (ne při zobrazení), cílově do 300 KB; nesmí ji
      nahradit WebP/AVIF z `ImageOptimizer` (`HtaccessDelivery`).
- [x] Generátor z šablony: fotka, titulek, logo, barvy, písmo s českou diakritikou (GD nebo Imagick);
      hromadně pro stránky bez obrázku.
- [x] Vodoznaky a ikony přehrávání (parita s Rank Math).
- [x] AI generování obrázku s vlastním klíčem přes `ux1-ai-core` (volitelné).
- [x] Název souboru nese otisk obsahu: změna obrázku znamená novou adresu, což pomáhá i u sítí bez API.

### 5.2d Obnova cache sítí a vyhledávačů (priorita, F3)

**Spouštěč:** změna otisku z og:title, og:description, adresy a obsahu OG obrázku a canonical. Tedy i po
výměně featured image, úpravě šablony titulků nebo nahrazení souboru v knihovně médií.

**Pořadí:** vyrobit obrázek, vymazat vlastní cache stránky (LiteSpeed, WP Rocket, Cloudflare a další;
dnešní `IndexingNotice` to nedělá), teprve potom volat sítě. Jinak si stáhnou starou verzi.

| Cíl | Automaticky | Jak |
|---|---|---|
| Facebook, Messenger | ano | Graph API `scrape=true` s vlastním App ID a secretem (`FacebookScraper` už hotový) |
| Instagram, Threads, WhatsApp | nezaručeno | Meta to nedokumentuje; pomáhá nová adresa obrázku |
| LinkedIn | ne | veřejné API jsem nenašel; tlačítko otevře Post Inspector |
| X, Slack, Discord, Pinterest | ne (ověřit) | nová adresa obrázku, jinak vyprší samo; ruční nástroj, kde existuje |
| Bing, Seznam, Yandex | ano | IndexNow (hotové) |
| Google | jen nepřímo | `lastmod` v sitemapě; Indexing API není pro běžné stránky |

- [ ] V panelu stav po sítích: odesláno, co síť vrátila (titulek a obrázek), chyba, čeká.
- [x] Tlačítko „Obnovit teď"; po hromadné změně fronta s omezením rychlosti (dnešní `SocialQueue`).
- [x] Spouštět i pro termy, homepage a archivy, nejen pro příspěvky.
- [ ] Bez Facebook klíčů: průvodce jejich založením a tlačítko na Sharing Debugger.
- [x] Zkontrolovat i dnešní režim obnovy přes CA v `IndexingNotice`: pro SEO modul se nepoužívá; u webů,
      které ho mají zapnutý, nabídnout přepnutí na vlastní klíče.
- [x] Upozornění v UI: staré už sdílené příspěvky si obvykle nechají původní náhled.

### 5.2e Ovládání přes AI asistenta (priorita, F3)

**Výchozí stav:** chat (`ChatTools`) má jen vyhledávací nástroje, nic nezapisuje. Zápisové nástroje má jen
MCP pro externí agenty (`Core/Mcp`, `AiAssistant/Mcp/Tools`). Chat má i omezený počet kol s nástroji a
krátké odpovědi, takže hromadnou práci v jedné odpovědi neudělá.

**Řešení:** SEO operace se napíšou jednou jako schopnosti (abilities) a používá je panel v editoru,
hromadný editor, interní chat i MCP.

| Příkaz uživatele | Co asistent udělá |
|---|---|
| „Navrhni titulek pro tuhle stránku" | varianty se skóre a náhledem, vložení klikem |
| „Projdi všechny stránky a zvol vhodné titulky" | úloha na pozadí, tabulka návrhů ke schválení |
| „Přepiš titulky podle: vždy město na konci, bez vykřičníků, do 55 znaků" | totéž podle zadaných pravidel; pravidla jde uložit a znovu použít |
| „Vygeneruj SEO popisy tam, kde chybí" | vybere stránky bez popisu, navrhne |
| „Uprav OG image" | změní zdroj nebo ohnisko, vyrobí ze šablony, případně vygeneruje AI, obnoví cache |
| „Co je na webu se SEO špatně?" | chybějící a duplicitní titulky a popisy, noindex, slabé OG obrázky, osamocené stránky |
| „Oprav to" | návrh změn po skupinách ke schválení |

Nástroje: `seo-audit`, `seo-list` (filtry: typ, chybí, duplicitní, krátké, skóre), `seo-get`,
`seo-suggest`, `seo-job-create`, `seo-job-status`, `seo-apply`, `seo-revert`, `seo-og-update`,
`seo-social-refresh`, `seo-settings` (šablony titulků).

Hromadná úloha:

1. Asistent upřesní rozsah a pravidla, ukáže počet stránek a odhad ceny u AI poskytovatele.
2. Úloha běží na pozadí po dávkách (tabulka `uxstudio_seo_jobs` a návrhy), jde přerušit a navázat,
   do vyčerpání limitu nákladů.
3. Výsledek je tabulka **staré / nové** s náhledem a skóre; lze upravit, vyřadit řádky, nechat přepsat.
4. Zapíše se až po kliknutí na Schválit. Historie a vrácení celé dávky nebo jednotlivé stránky.
5. Po zápisu se spustí obnova cache (§5.2d) s omezením rychlosti.

Pojistky:

- [x] SEO nástroje má **jen interní chat** přihlášeného s oprávněním; veřejný chat je nikdy nedostane.
- [x] Potvrzení zápisu je tlačítko v rozhraní, ne parametr, který si model může nastavit sám. Obsah
      stránky může obsahovat text, který se snaží modelem manipulovat.
- [x] Ručně napsané titulky a popisy se přepisují jen na výslovné přání; výchozí je doplnit chybějící.
- [x] Vymyšlené údaje (ceny, termíny, hodnocení) v návrzích zakázat a zvýraznit čísla, která v obsahu
      stránky nejsou.
- [x] Změna adresy stránky (slug) není součástí hromadné úlohy.
- [x] Přes MCP stejná pravidla jako u ostatních zápisových schopností (scope `write`, `confirm`).

V Joomle zatím AI modul není, takže asistent se tam musí nejdřív přenést (J5, případně dřív). EmDash má
`ux1-ai` a dostane stejné nástroje v E1.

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
| Připojení Google přes jejich proxy | přímo z webu: servisní účet (nahrání JSON, šifrovaně) nebo vlastní OAuth klient; doporučen **servisní účet zvlášť pro každého klienta**, aby napadený web neotevřel data ostatních | F8 |
| Search Console, URL Inspection, GA4, gtag | přímo Google API, denní dávka | F8 |
| Vítězné a ztrátové stránky, pozice, sledovaná klíčová slova | z dat GSC | F8 |
| PageSpeed na příspěvek | PageSpeed API, na vyžádání a v rotaci | F8 |
| E-mailové reporty | vlastní šablona, grafy bez cizí služby | F8 |
| SEO analyzér webu a konkurence | vlastní testy v pluginu | F8 |
| Content AI (research, generování meta, altů, 40+ nástrojů, chat) | `AiAssistant` + `ux1-ai-core`, vlastní klíč; návrhy titulků už ve F3 | F8 |

**Navrhuji vynechat** (potřebuje potvrzení, viz §11): Google Trends a search intent v editoru, AdSense
příjmy, „AI Visibility" (u Rank Math samostatná placená služba), sběr statistik o použití, upsell.

## 6. Migrace z Rank Math a Yoast (v průvodci)

### 6.1 Nejdřív opravit migrační základ

- [x] `AbstractSource` pro velká data: `COUNT(*)` pro detekci, stránkování podle `meta_id > kurzor`,
      ověření a vrácení po dávkách, bez seznamu všech ID v jedné option.
- [x] Zapisuje se rovnou do nových klíčů při vypnutém výstupu, takže není potřeba staging.
- [ ] Katalog: Rank Math a Yoast patří pod modul SEO; dnešní overlapy llms.txt a IndexNow sloučit.
- [x] Test na 100 000 řádcích meta: paměť na dávku konstantní, běh jde přerušit a navázat.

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

Indexables Yoastu se neimportují (jsou to jen přepočitatelné kopie). Sociální šablony Yoastu se přebírají jen
tam, kde běžel Premium: verze zdarma je ukládá (i přeložené), ale nikdy nevypisuje.

### 6.3b Další pluginy (27. 12. 2026)

Všechny jdou přes `AbstractSeoSource` a `includes/Seo/Compat/Foreign/`. Celý cyklus (sken, import, ověření,
přepnutí, porovnání hlaviček devíti stránek) proběhl se skutečným pluginem zdarma, data byla zkušební.

- [x] All in One SEO 5.0.7
- [x] SEOPress 10.5.2
- [x] The SEO Framework 5.2.3
- [x] Slim SEO 4.11.8 (kód v hlavičce a patičce se nepřenáší, průvodce ho hlásí)
- [x] SmartCrawl 3.17.3
- [x] Squirrly SEO 14.2.20 (analytika, pixely a typy schématu u jednotlivého obsahu se nepřenášejí)
- [ ] Placené verze (AIOSEO Pro, SEOPress PRO, Slim SEO Pro): čtení podle zdrojáků a testů, na webu neověřeno.

### 6.4 Převod proměnných

- [x] Vlastní tokenizer pro `%x%`, `%x(argumenty)%` a `%%x%%`, nikdy obyčejná záměna řetězců
      („Sleva 50 %" musí zůstat). Platí pro šablony, meta, sociální pole i schema.
- [x] Úplná mapa: titulek, rodič, separátor, web, popis, výňatek, termy, kategorie, štítky, vlastní
      taxonomie a pole, data, autor, stránkování, typ obsahu, klíčové slovo, hledaný výraz, WooCommerce.
- [x] Neznámá proměnná zůstane a objeví se ve zprávě.
- [x] Prázdná proměnná nenechá zdvojený separátor.

### 6.5 Aby po deaktivaci nic nezmizelo

- [ ] Bloky `rank-math/faq-block`, `howto-block`, `toc-block`, `rich-snippet`, `local-business`,
      `related-posts`, `yoast/faq-block`, `yoast/how-to-block`, `yoast-seo/breadcrumbs`: převzít vykreslení
      včetně obrázků a JSON-LD; volitelně jednorázový převod na naše bloky se zálohou revizí.
- [ ] Shortcody `rank_math_*`, `wpseo_*`.
- [ ] Funkce pro šablony `rank_math_the_breadcrumbs`, `rank_math_get_breadcrumbs`, `yoast_breadcrumb`,
      deklarované jen když je starý plugin neaktivní; `theme_support` drobečků.
- [x] Nejpoužívanější filtry `rank_math/frontend/*` a `wpseo_*` předat do našich (kvůli úpravám v child
      šablonách). Průvodce projde šablonu a mu-plugins a vypíše použité, které nepřevádíme.
- [x] 301 ze starých sitemap (`sitemap_index.xml`, `{typ}-sitemap{n}.xml`, news, video, local).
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

- [x] J1: repozitář SEO dat (`#__uxstudio_seo_*`), výstup v `onBeforeCompileHead`, pole v editoru článků,
      kategorií a menu (`onContentPrepareForm`). Nativní `metadesc`, robots a page title se **použijí**,
      nezakládá se k nim druhé úložiště.
- [x] J2: sitemapy, IndexNow (port), robots.txt zápisem označeného bloku (soubor je fyzický), drobečky.
- [x] J3: panel analýzy se sdíleným `seo-analyzer`, hromadný editor v SPA.
- [ ] J4: schema (nesmí se zdvojit s `plg_system_schemaorg`), odkazy, obrázky, local.
- [ ] J5: statistiky, AI (edice zatím nemá AI modul), e-shop adaptéry podle skutečné potřeby.
- [ ] Ověřit canonical proti `plg_system_sef` a kořenové adresy na webu bez URL rewrite.

Migrace z joomlových SEO rozšíření (4SEO, sh404SEF apod.) není v zadání, v plánu zatím není.

## 8. EmDash (`ux1-studio-emdash`)

Jádro už umí meta panel, head výstup, sitemapy, robots.txt, hreflang a přesměrování. **Nestavět je znovu.**

- [x] E1: analýza obsahu (`seo-analyzer`) v postranním panelu, šablony titulků, SEO pro taxonomie.
- [x] E2: další typy schema přes `page:metadata`, drobečky jako komponenta.
- [x] E3: rozšířené sitemapy (termy, news, video) přes middleware, hromadný editor jako vlastní stránka.
- [ ] E4: odkazy, kontrola nefunkčních, statistiky, AI.
- [x] E5: exportér WP -> EmDash nese klíčová slova, robots, OG/X, schéma i globální šablony, z dat osmi SEO pluginů
      (větev `feature/seo-emdash-export`, stojí nad `feature/emdash-export`; soubory `seo.ndjson` a `seo.json`).

Omezení EmDash (patří do dokumentace, ne do slibů):

- `<title>` vlastní šablona; bez úpravy šablony nebo middlewaru ho plugin nezmění.
- Head výstup vyžaduje `<EmDashHead>` v šabloně.
- Kořenové adresy a přepis HTML jen v nativní (trusted) instalaci s middlewarem v `astro.config.mjs`.
- Plugin neumí měnit nahrávané obrázky; na Cloudflare Workers není disk ani `sharp`.
- E-shop funkce (WooCommerce) tu nemají protějšek.

## 9. Fáze (WordPress)

Vydat jako náhradu Rank Math/Yoast lze až po **F5**. Dřívější fáze se mohou vydávat s vypnutým výstupem.

### F0 - příprava
- [x] Opravit `/llms.txt` (cache), `regenerate_all` (dávky), `save_post` (fronta, jen veřejné typy).
- [x] Opravit detekci SEOPress a Catalog pro Rank Math/Yoast.
- [x] Kostra částí modulu, přejmenování na SEO, `tests/seo-perf.php`.
- [ ] Testovací weby: čistý web s Rank Math free+Pro a web s Yoast, se stejnými vzorovými daty.

### F1 - data a head
- [x] Repozitář `_uxstudio_seo` + index + sloučení starých klíčů.
- [x] Šablony, proměnné, robots, canonical, OG, X, verifikace, režim soužití.
- [x] Stránky nastavení v SPA.

### F2 - sitemapy a adresy
- [x] Sitemapy (i HTML), robots.txt editor, drobečky, category base, archivy, přílohy, RSS, IndexNow doplnění.

### F3 - editor (priority majitele)
- [x] Balíčky `seo-analyzer` a `seo-preview` s testovacími vzorky, panel (blokový, klasický, Elementor,
      termy, uživatelé).
- [ ] Návrhy titulků a popisů: pravidlové i AI (§5.2a).
- [ ] Živé náhledy vyhledávačů a sítí (§5.2b).
- [x] OG obrázek: výběr, ořez, generátor, vodoznaky (§5.2c).
- [x] Automatická obnova cache po změně (§5.2d).
- [x] Přepsat `SeoAiClient` z CA na `ux1-ai-core` v pluginu.
- [x] SEO schopnosti pro interní chat a MCP, hromadné úlohy se schválením a vrácením (§5.2e).
- [x] Sloupce, filtry, hromadný editor, role.

### F4 - schema a bloky
- [x] Graf, všechny typy, šablony s podmínkami, bloky FAQ/HowTo/TOC/Schema, základ local SEO.

### F5 - migrace (brána k prvnímu ostrému nasazení)
- [ ] Úpravy migračního základu (§6.1).
- [x] `RankMathSource`, `YoastSource`, převod proměnných, přesměrování.
- [ ] Kompatibilita bloků, shortcodů, funkcí a filtrů.
- [x] Zpráva o připravenosti, porovnání před a po, přepnutí a vrácení v průvodci.
- [ ] Zkouška na kopii pobytů (891 adres) a na jednom firemním webu: 0 nevysvětlených rozdílů.

### F6 - přesměrování, odkazy, obrázky, správa
- [ ] §5.5, §5.6, CSV, REST, WP-CLI, MCP.

### F7 - e-shop, local, news, video
- [x] WooCommerce, pobočky a mapy, news a video sitemapa.

### F8 - statistiky, audit, AI
- [x] Google napojení, reporty, rank tracking, analyzér, AI nástroje.

### F9 - zbytek
- [ ] Podcast, AMP, BuddyPress, bbPress, Web Stories, EDD, import schema, `.htaccess` editor, frontend skóre.

Joomla J1-J5 začíná po F3 (ustálená pravidla, analyzér a náhledy), EmDash E1-E3 také po F3. Návrhy
titulků, náhledy, OG obrázek a obnova cache patří do J3 a E1; v Joomle i EmDash se dělají taky nativně
(EmDash už má obnovu Facebooku v modulu indexing-notice).

## 10. Testy, bezpečnost, postup

- [ ] Sdílené vzorky (vstup, očekávaný výstup) pro proměnné, skóre a schema, stejné na všech třech systémech.
- [ ] PHP testy se stuby + e2e v prohlížeči; každá fáze prochází `npm run test:fast` a `seo-perf`.
- [ ] Porovnávací test: stejný obsah na Rank Math a u nás, rozdíl head výstupu.
- [x] Bezpečnost: oprávnění po částech, escapování head a JSON-LD (`JSON_HEX_TAG`), `SafeRegex`,
      `PinnedHttp` pro kontrolu odkazů a import schema, šifrované klíče, zápis do `.htaccess` se zálohou.
- [x] Překlady CS/EN podle `languages/README.md`.
- [ ] Práce ve worktree z `origin/main`, `/code-review` před každým pushem, implementace agenty s revizí.

Hlavní rizika: rozsah (vydávat po fázích), ztráta pozic po přepnutí (porovnání a vrácení), konflikt se
šablonami a builderem (zkoušet na WoodMart, Elementor, Divi), Google ověření OAuth aplikace (trvá, řešit
na začátku F8), veřejný repozitář (žádný cizí kód ani klíče).

## 11. Otevřené otázky

- [ ] Vynechat Google Trends, AdSense, „AI Visibility"? (návrh: ano)
- [ ] AMP, podcast, BuddyPress, bbPress: stavět, nebo až na vyžádání klienta? (návrh: na vyžádání, zůstávají v F9)
- [x] Google a ostatní služby: nativně z webu, ne přes UX1 Network app (rozhodnuto 26. 12.).
- [ ] Jedna Facebook aplikace pro všechny weby, nebo vlastní na klienta? (secret leží na webu)
- [ ] Máme k dispozici web s Yoast Premium kvůli ověření formátu přesměrování?

## 12. Co chybí (kontrola proti kódu 27. 12. 2026)

- [x] Migrace z Rank Math přenese základ adres WooCommerce (produkt i kategorie), jinak se po přepnutí změní adresy.
- [x] Návrhy v editoru: volba kratší / prodejní / informativní, skóre u AI variant, návrhy pro sociální titulek a popis.
- [x] Živé náhledy pro nastavení domovské stránky a archivů.
- [x] Panel sdílení ukáže i obrázek, který síť vrátila; průvodce založením Facebook klíčů.
- [x] Tlačítko pro převod bloků Rank Math a Yoast v rozhraní (dnes jen REST).
- [x] Drobečky přes `theme_support` Rank Math a Yoast.
- [x] Porovnání před přepnutím: typy strukturovaných dat.
- [ ] Základ adresy produktu s `%product_cat%` (Rank Math nechá kategorii, náš modul to neumí; průvodce to hlásí předem).
- [ ] Zopakovat `tests/seo-perf.php` na nezatíženém počítači (28. 12. přes Apache: dotazy v limitu, paměť 350 KB, čas
      celého testu dál neprůkazný). Samotné SEO části, nejrychlejší běh: úvod 0,7 ms, stránka 1,1, rubrika 1,2,
      článek 2,4 ms (limit 2 ms, z toho schéma 1,7 ms se studenou cache). Měřit přes Apache, bez opcache čísla neplatí.
- [x] Uložení v Elementoru 4.0.1 (28. 12. 2026): Publikovat uloží stránku i SEO, automatické uložení SEO nezveřejní,
      neúspěšné uložení se ohlásí a změny zůstanou (opraveno).
- [x] Polylang 3.9.3 (28. 12. 2026): titulky, canonical, og:locale, hreflang a sitemapa v obou jazycích; šablony titulků,
      popisů a texty drobečků jdou přeložit (opraveno). WPML neověřeno, používá stejnou deklaraci.
- [ ] Více zdrojů na jedno pravidlo přesměrování.
- [ ] Přepis titulku u šablony bez `title-tag` (volba).
- [ ] Test výkonu v CI (dnes se pouští ručně, potřebuje běžící WordPress).
- [ ] Joomla: volba typu schématu, index a kontrola odkazů, statistiky, AI, pobočky, ověření na Joomle 6.
- [x] EmDash: přenos SEO z WordPressu ověřen na běžícím webu (27. 12. 2026, data Squirrly): titulky, popisy, OG, robots,
      canonical, sitemapa a 13 přesměrování; opakovaný import nic nemění.
- [ ] EmDash: statistiky, kontrola externích odkazů, AI titulky.
- [x] Zkouška migrace na kopii pobytů (27. 12. 2026, Yoast 29.1, WooCommerce, Elementor, Woodmart): 906 z 906 položek za
      44 s, na 24 stránkách stejný titulek, popis, robots i titulek pro sítě. Zbylé rozdíly: typ OG, úplnější výňatek
      v OG, schéma. Návrat na Yoast: 0 rozdílů proti původnímu stavu. Vrácení smaže všechna naše data, data Yoastu
      zůstanou. Ověřeno i navázání po přerušení (vypršel čas, spadla databáze).
- [ ] Měření TTFB na kopii pobytů v klidu a zkouška na jednom firemním webu (brána k ostrému nasazení).
- Vynecháno, až na požádání: AMP, podcast, Web Stories, bbPress, BuddyPress, Google Trends, AdSense, telemetrie.
