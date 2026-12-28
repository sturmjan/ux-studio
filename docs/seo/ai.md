# SEO: AI layer

Part `ai` of the SEO module (`includes/Seo/Ai`, `includes/Seo/Rest/AiController.php`). Everything runs on the site
with the site's own provider key from AI Assistant; nothing is sent to UX1 Network app.

## Behaviour

- `Suggester` writes titles, descriptions, sharing texts, keywords, image alts, a schema proposal, internal link
  proposals and page advice, in the language of the content. Answers must be strict JSON and are validated.
  Numbers, prices, dates, percentages and ratings that are not in the source are flagged. Page content is sent as
  delimited data with an instruction to ignore instructions inside it. Password protected content is not sent.
- `Abilities` (audit, list, get, suggest, job-create, job-status, apply, revert, og-update, social-refresh,
  settings) is the one implementation behind REST, the internal chat and MCP (tools `seo-*`). Reading needs the
  read scope; suggest and every write need the write scope, writes also `confirm`.
- The internal chat offers these tools only to a logged in administrator; the public chat never. A write asked for
  by the model is stored as a proposal. It is saved only when the user clicks Approve on the card (REST call with
  the page nonce, owner of the chat only).
- Bulk jobs (SEO page, tab "AI & bulk edit"): filter, fields, rule set, limits, estimate, background processing in
  small batches, review, approve or reject, put back. Nothing is saved before approval. Texts written by hand
  (source `manual` or unknown) are skipped unless included. A value changed meanwhile is neither overwritten nor
  put back. Slugs are never changed. Provider, key or usage errors and the cost limit pause the job.
- Suggestions take an optional style (`tone`): `shorter`, `sales`, `informative` or `other`. Anything else is refused
  (`invalid_tone`) before the paid request. The editor panel offers the first three.
- In the review table rows with a warning start unticked. The score next to a title or description counts its
  pixel width and the focus keyword.

## Options, hooks

- Settings section `ai`: `price_input`, `price_output` (USD per million tokens, used for estimate and cost limit;
  defaults 3 and 15 are an assumption, set them to your model).
- Option `uxstudio_seo_ai_rules`: saved rule sets.
- Tables `uxstudio_seo_jobs`, `uxstudio_seo_job_items`.
- Action `uxstudio_seo_ai_applied` ( $type, $object_id, $field ) after a value is saved or put back.
- REST base `uxstudio/v1/seo/ai/` (route list in `AiController`).

## Known limits

- Image alt texts are written from context, the picture itself is not sent.
- Fact flags do not catch month names, superlatives or claims without a number.
- Bulk jobs, list and audit need the SEO master switch (index and queue).
- The internal chat does not stream its answer while the SEO tools are offered; the `claude_code` provider gets no
  SEO tools.
- MCP abilities are registered in UX1 Studio's own server only.
- Content Creator's older bulk SEO still writes missing titles without approval.
- Sharing image templates and social refresh work once the sharing image classes are present.
- A row left in `applying` by a fatal error is not recovered automatically.
