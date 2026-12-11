# Scheduled Remote Imports — `Kanvas\Imports`

Loads when work touches `src/Kanvas/Imports/**`. Also read it before changing
`Kanvas\Filesystem\Services\FilesystemRowMapper`, `CsvReaderService`, or anything under
`resources/import-templates/` — they are this domain's shared surface.

A cron pulls files off FTP/SFTP, merges them, and hands the result to the **existing** manual-upload
import pipeline. Nothing after the `FilesystemImports` row is new:

```
RunImportSourcesCommand (every 15 min)
  → ImportSource::isDue()  → queueRun() → RunImportSourceJob (queue: imports)
      → RunImportSourceAction
          download → repair → filter → merge + dedupe by handler   (MergeImportFilesAction)
          → stamp the feed's SKUs on a product import run, finish it   (opt-in: unpublish_missing)
              = unpublish what the feed no longer sends
          → FilesystemImports row
              → FilesystemImportObserver → {model}::getImportHandler() → the normal importer
```

`ImportConnection` is the login (app-wide when `companies_id = 0`, else one company's).
`ImportSource` is one company's schedule + file list against that connection.

## All mapping lives in the mapper. Never in PHP.

Column → input mapping belongs in the `FilesystemMapper.mapping` JSON, expressed in the value
language `FilesystemRowMapper` implements (`_const`, `date_col`, `extra.x`, `$concat`, `$coalesce`,
`$map`). A per-company or per-feed difference is an **option on the template**, not a branch in an
Action. If you find yourself adding `if ($company->getId() === 11245)` anywhere in this tree, the
answer is a template option.

`resources/import-templates/*.json` are the shipped starting points. Applying one **copies** its
mapping into a company's own `FilesystemMapper` — the template is never live.

## Which system module a template mapper points at

A new template mapper points at the app-wide importable module (`use_import = 1`, the row the admin's
mapper screens list), so UI-made and template-made mappers share one entity id. A model with no such
row keeps the app's own module (`SystemModulesRepository::getForImport`). The reuse lookup matches
**any** module of the model, so a mapper made on the app's own row before this still gets reused
instead of duplicated. `kanvas:imports:repoint-template-mappers` (dry run unless `--apply`) moves those
older mappers onto the app-wide row.

## Editing a template does not update the mappers already made from it

`CreateMapperFromTemplateAction` reuses an existing mapper by matching
`configuration.template.signature` = `key@version?options`. Change the mapping of
`dealer-vehicle-csv.json` without touching `version` and every company that already onboarded keeps
the old mapping forever, silently — the setup command reports "Reused mapper" and looks successful.

**Bump `version` in the JSON whenever you change `mapping`.** The next setup run then creates a new
mapper; existing sources keep pointing at the old one until they are re-pointed, which is the
intended migration story.

The bump works only because `mapperName()` puts the version in the name from v2 on.
`CreateFilesystemMapperAction` ends in a `firstOrCreate` keyed on
`(apps_id, companies_branches_id, companies_id, users_id, system_modules_id, name)` — **not** on the
template signature. So when two versions share a name, the signature lookup correctly misses, the
firstOrCreate then matches the old row by name and returns it untouched, and the command cheerfully
reports `Reused mapper #21` with the previous version's mapping still in it. Don't make the name
version-independent again.

Re-pointing an existing source is two steps, and the second is not optional:

```bash
php artisan kanvas:imports:setup-from-template <template> <app> <company>   # no --connection: mapper only
# then set filesystem_mapper_id on the source to the new mapper
```

Re-running the full setup *with* `--connection` does not re-point anything: `existingSource()` filters
by the new mapper's id, so it won't match the source still on the old one and you get a second source
for the same company — two feeds into one channel, each unpublishing the other's rows every night.

## A mapped value must satisfy the target model's PHP types, not just look right

`VariantsWarehouses::$is_new` is typed `bool`. The template originally mapped it to `1`/`0`, which
reads fine in the JSONL and fails every single row with a `TypeError` once the importer hydrates the
model. The `new` *attribute* on the same row is a plain attribute value and stays `1`/`0` — the two
look identical in the mapping and are not.

Tests that stop at the JSONL payload cannot catch this.
[`DealerTemplateEndToEndTest`](../../../tests/Inventory/Integration/Imports/DealerTemplateEndToEndTest.php)
runs the template through the real importer into the database; anything a template maps has to
survive that test.

## Delimiter detection reads the header row first — on purpose

`CsvReaderService::detectDelimiterFromHeader()` runs before League's `Info::getDelimiterStats()`.
League scores a sample of *data* rows, and a dealer feed's `Photo Url List` cell holds pipe-separated
URLs — enough pipes to outvote the real commas, after which every column parses into one and the whole
import maps to null. The header row is the only line guaranteed to be column names.

Don't "simplify" this back to `getDelimiterStats()` alone. It also fixes manual CSV uploads, so the
blast radius of a regression is wider than this domain.

## Nothing is unpublished on a partial feed

`unpublish_missing` unpublishes channel variants whose SKU is absent from today's merged feed. That
is only safe when the feed is complete, so `RunImportSourceAction` skips the run — without
unpublishing anything — when a required file is missing or empty, or when the merge produced zero
rows. A missing file must never read as "every car was sold". Keep that invariant ahead of any
refactor of the download/skip logic.

The sweep itself is the shared product-import run (`RecordProductImportBatchAction` →
`FinishProductImportAction`, also used by `importProduct`/`finishProductImport` and SuperCarros), so
it adds a second guard: a feed that matches under half of what the channel has published unpublishes
nothing and says so in the run message. Runs are one per company — an FTP source and a dealer script
importing the same company at the same time would close each other's run.

The same reasoning is why `FtpRemoteFileClient::downloadTo()` checks `stream_copy_to_stream`'s return:
a copy that dies mid-transfer would otherwise report success and merge a truncated feed.

## Run history, origin and retry

- **Every real run is an `import_source_runs` row**, skipped and failed included. `queueRun()` opens
  it at QUEUED (with the user for Run now) and the action closes it. The source's `last_*` columns are
  only a cache of the newest run. A worker killed mid-run is caught by `RunImportSourceJob::failed()`.
  Dry runs record nothing.
- **`filesystem_imports.origin`** (`upload` / `scheduled` / `api` / `inline`) and `import_sources_id`
  are stamped where each row is created: `CreateFileSystemImportAction` (via the DTO),
  `WriteImporterArrayToJsonlFileAction`, `ProductFileImportMutation`. A new creation point must set
  them too. Rows older than the column are `NULL`.
- **The observer and `retryFilesystemImport` start an import through one path**,
  `DispatchFilesystemImportAction`, which marks the row failed when the handler throws before its job
  is queued. `AbstractImporterJob::failed()` covers a job that dies later. An API spool (no mapper, no
  inline config) cannot be retried: its resolver dispatched the job, so the caller resends it.

## Adding a second entity type

Everything up to `FilesystemImports` is entity-agnostic — the entity comes from the mapper's
`system_modules.model_name`, and the observer calls `{model}::getImportHandler()`. To import Leads,
People, Orders:

1. Implement `Kanvas\Filesystem\Contracts\EntityImportFilesystemInterface` on that model. Today only
   `Products` does, so a source pointed at anything else builds its row and then fatals in the
   observer.
2. Ship a template JSON whose `system_module` names it.

The inventory-specific parts of `RunImportSourceAction` are already guarded and degrade to nothing:
the dry-run `sample()` returns `[]` for a non-`Products` mapper, and `unpublish_missing` needs both
the flag and a channel. `ImportSource.warehouses_id` / `channels_id` are nullable and only feed
`runExtra()`.

## Credentials

Connection passwords are an `encrypted` cast on `import_connections` and `$hidden` on the model.
They are never read from `.env` or config — there is no `*_FTP_PASSWORD` env var in this flow, and
adding one is not a shortcut worth taking even for a local test.

The host is user-entered (a company admin can create a connection), so `RemoteFileClientFactory` is
the only place a connection may be opened: it enforces the port allow-list, resolves the host through
`Baka\Http\SafeUrl::resolvePublicHost()`, and hands the **resolved IP** to the client so a DNS rebind
after the check can't swap in a private address. FTP additionally sets `ignorePassiveAddress` so a
hostile server can't redirect the data connection.

## Testing

`tests/Ecosystem/Integration/Imports/Fakes/` has a `RemoteFileClient` + factory pair, and
`Concerns/CreatesImportSources` builds a connection/source/mapper set — no network in tests.
`tests/Unit/Imports/` covers the mapper language, schedule maths, merge/dedupe and the SSRF guard.

Suites: `phpunit tests/Unit/Imports tests/Ecosystem/Integration/Imports tests/Inventory/Integration/Imports`.
