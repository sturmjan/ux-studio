# Migration framework for large data

For sources that move 100,000 rows and more (Rank Math, Yoast). Code: `includes/Core/Migration`, test:
`php tests/migration-stream.php`. Existing sources (`AbstractSource`, `AbstractMetaSource`) work as before.

## Writing a stream source

Extend `AbstractStreamSource` and add the slugs to `SourceRegistry::classes()`.

| Method | Contract |
|---|---|
| `map( bool $active ): Mapping` | global settings, as in every source; must stay cheap, it runs on scan and plan |
| `module_id(): string` | target module, independent of the order of the overlap catalog (`ai-markdown`) |
| `streams( array $options ): array` | `id => label`, in run order |
| `count_stream( $stream, $options ): int` | COUNT only |
| `read_stream( $stream, int $after, int $limit, $options ): array` | items with `cursor > after`, ascending; fewer than `limit` ends the stream; throw on a failed query |
| `inspect_item( $stream, $item ): array` | `status`: `create` (with `maps`), `same`, `conflict`, `skip` (with `message`); reads only |
| `write_item( $stream, $item ): void` | store a `create` item, throw on failure |

Optional: `revert_row( $type, $id )`, `verify_stream_item()`, `prepare_data()`, `batch_size()` (200),
`changes_behavior()` (false), `SYNC_VERIFY` (500).

Readers: `count_meta_objects()` / `read_meta_objects( 'post'|'term'|'user', prefix, after, limit )` (one item per
object with all its meta of the prefix, objects in serialized values dropped), `count_rows()` / `read_rows()` for
plugin tables (table name without the WordPress prefix).

Mapping row types the rollback knows: `postmeta`, `termmeta`, `usermeta` (`object id|meta key`), `tablerow`
(`uxstudio_table|row id`, the table needs an `id` column). Anything else needs `revert_row()`.

## Rules

- Write only keys that nothing on the live site reads yet. There is no staging per id. Settings are written
  directly too; return `true` from `changes_behavior()` if they must wait for the switch.
- Never map an object that already existed. The mapping row is written in bulk before the data.
- `key` must be stable between runs and unique within its stream; `stream:key` is at most 191 characters.

## Behaviour

- **Run:** one request runs batches until the time budget (8 s, less with a short `max_execution_time`) is spent.
  The cursor in the run state is small; a reload or a killed request carries on. The dry run works the same way.
- **History:** such a run is listed from its start (`unfinished`), so it can be undone even if it never ends. It
  cannot be switched until it finishes.
- **Verify:** `POST migration/verify` returns `done` and `progress`; repeat with `continue: true`. Up to
  `SYNC_VERIFY` objects `verify()` checks immediately; above that it answers from the stored chunked check, and
  until there is one the switch keeps the old plugin active.
- **Undo:** `POST migration/rollback` removes created objects in chunks of 500 and returns
  `result.done = false` until finished; snapshot options and tables are restored in the last call. While it is
  in progress no new real run starts.

## Readiness report

Implement `ReportsReadiness::readiness()`: rows `id, status (moved | differs | cannot), label, detail, count,
examples`. Shown in the selection and check steps (at most 5 examples; an unknown status is shown as `cannot`).

## Page comparison

Implement `ComparesPages`: `compare_urls()` (at most 50 addresses of this site) and
`capture_page( $url, 'before'|'after' )` returning `title, description, canonical, robots, og (name => value),
schema (types)`. The source decides how to read the old and the new output (for `after` before the switch: the
safe preview or the SEO resolver). Stored per run in `uxstudio_migration_compare_<run>`, deleted with the
snapshot. REST: `GET migration/compare?run_id=`, `POST migration/compare {run_id, phase, restart}`. The table is
in the verify step and after the switch.

## Catalog

Rank Math and Yoast have one `ai-markdown` entry each (`group: seo`): partial while SEO output is off, full once
`uxstudio_seo.enabled` is on (`full_when`) or while the plugin serves its own llms.txt. The IndexNow entries under
`indexing-notice` are unchanged.

## Known limits

- Memory is constant in the number of rows; `target_tables()` are still copied by the snapshot in one request, so
  a stream source should use `tablerow` mappings instead of declaring its target tables.
- `map()`, the settings part and `readiness()` run in one request.
- A conflict (another value already in UX1 Studio) fails verification and keeps the old plugin active, as with
  the other meta sources.
- An item interrupted between the write and the next save of the state is counted as "already there" on resume;
  the rollback still removes it.
- The check of a run picked from the history uses the source options of the current run.
