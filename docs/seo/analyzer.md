# SEO analyzer and previews

The content analysis runs in the browser (`packages/seo-analyzer`), the previews are React components
(`packages/seo-preview`). Neither uses WordPress, so the Joomla and EmDash editions can share them. API: the README in
each package. Czech texts for both: `docs/i18n/cs-pkg-seo-analyzer.json`.

Behaviour: keyword matching ignores diacritics and handles Czech and Slovak inflection through a small own stemmer
that compares several candidate stems; stop words inside a phrase are skipped, so "pobyt v Krkonoších" matches
"pobyty na Krkonoších". The primary keyword drives most tests; subheading, image alt and density count any keyword.
Without a keyword the keyword tests fail; tests that cannot be judged are `na` and leave the score.

Known limits:

- The stemmer is light. Irregular forms (přítel/přátelé, člověk/lidé, good/better) do not match, and rarely two
  unrelated short words share a stem.
- A keyword must appear as a continuous phrase; reordered words do not count.
- ACF and builder content is analysed only if the caller puts it into `content`.
- Pixel widths without a canvas and all network layouts are estimates.
- Links are judged by their address only; dead links are not checked.
- Suggestions are rules, not writing: with a keyword in another case than the title the result may read stiffly.
