# Sharing images

Every page can get its own 1200×630 copy of the image it is shared with, in `uploads/uxstudio-seo/og/`. The name
carries a hash of the content, so a changed picture always has a new address. The original file is only read.

## Behaviour

- Source order: image chosen for the page, featured image, term or product image, template, default image of the
  content type, default image of the site, first image of the content. `OgImages::source()` says which one applies
  and why. A layout chosen on the page itself (`og.template`) is drawn over the page's photo too; `off` disables it.
- Made on save and in the queue, never on a page view. Until the file exists, or when the source changed meanwhile,
  the original is shared. Reading it costs no SQL.
- Cropped around the focal point (`og.focal`), JPEG lowered in quality until under 300 KB (a PNG source stays PNG
  when small enough). Transparency becomes white. Optional square copy, used for the small X card.
- Replaced files are deleted 30 days later.
- `HtaccessDelivery` does not swap these files for WebP or AVIF. Sites that already have the rules get the
  exception the next time the image optimizer settings are saved.
- Images on other servers are not downloaded: no derivative is made from them.

## Templates and fonts

Layouts `photo`, `strip`, `split`, `plain`; colours, darkening, logo, site name, play icon, watermark with position.
The plugin ships **no text font** (nothing was downloaded). Order: TTF or OTF chosen in the media library
(administrators may upload them), filter `uxstudio_seo_og_font`, DejaVu / Liberation / Arial installed on the
server. Without any, templates are off and the tab says so. Coverage of Czech characters depends on the font; it is
not checked.

## REST (`uxstudio/v1/seo/social/`)

`GET image?ref=&check=1`, `POST generate`, `POST preview` (unsaved template, returns a data address), `POST ai`
(own image provider key of the AI Assistant, never UX1 Network app). `ref` is `post:12`, `term:3`, `user:4`,
`home:0` or `archive:<type>`.

## Editor panel

`src/modules/seo/SharePanel.tsx`, `<SharePanel shareRef="post:12" />`. The page that mounts it must provide
`window.uxStudioBoot` (`restUrl`, `nonce`).

## Known limits

- Templates need GD with FreeType. Imagick is used to decode what GD cannot or what would not fit in memory, and
  to crop on servers without GD; these paths were not run (no Imagick on the development machine).
- Text is drawn left to right without complex shaping.
- The preview of a page takes the saved title, not one being typed.
