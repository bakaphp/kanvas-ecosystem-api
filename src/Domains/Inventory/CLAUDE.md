# Inventory — Product Search Engine, Indexing, Configuration & Typesense

Loads when work touches anything under `src/Domains/Inventory/`. Reference for how
product search works: the dynamic per-tenant engine, configuring Algolia /
Typesense / Meilisearch, indexing, and how Typesense Natural Language Search powers
the conversational gift-recommendation agent.

> Scope: focused on `Products`, but the engine-resolution model applies to every
> model using `Baka\Traits\DynamicSearchableTrait` (Users, Companies, Messages,
> Leads, Discounts, Agents, …). The recommendation **tools** live under
> `src/Domains/Intelligence/Agents/Laravel/Tools/Inventory/` (§7); that tree's
> CLAUDE.md points back here.

---

## 1. The big picture

```
Model::search($q)
   └─ DynamicSearchableTrait::searchableUsing()
        └─ SearchEngineResolver::resolveEngine($model, $app)   ← picks the engine PER APP / PER MODEL
             ├─ algolia      → AlgoliaEngine
             ├─ typesense    → TypesenseEngine
             ├─ meilisearch  → MeilisearchEngine
             └─ (anything else / unset) → NullEngine  (returns nothing)
```

- `config('scout.driver')` is `dynamic` by default — a custom Scout engine
  (`SearchEngineResolver`) that resolves the **real** engine at query/index time
  from the app's settings.
- In `.env`, `SCOUT_DRIVER` may be set to `null`, which makes Scout a no-op
  globally **unless** a tenant overrides it (see precedence below). This is why
  raw-SQL fallbacks exist in some tools — search isn't guaranteed to be on.

Key files:
| Concern | File |
|---|---|
| Engine resolution | `src/Baka/Search/SearchEngineResolver.php` |
| Dynamic searchable trait | `src/Baka/Traits/DynamicSearchableTrait.php` |
| Product indexable payload | `Products::toSearchableArray()` |
| Product index name | `Products::searchableAs()` |
| Index gating | `Products::shouldBeSearchable()` |
| Tenant-aware reindex command | `app/Console/Commands/Inventory/ScoutProductIndexProcessCommand.php` |
| Scout config | `config/scout.php` |

---

## 2. Engine resolution & precedence

From `SearchEngineResolver::resolveEngine()`:

```php
$defaultEngine       = $app->get('search_engine') ?? config('scout.driver', 'algolia');
$modelSpecificEngine = $app->get($model->getTable() . '_search_engine');  // e.g. products_search_engine
$engine              = $modelSpecificEngine ?? $defaultEngine;
$searchSettings      = $app->get($engine . '_search_settings') ?? [];     // e.g. typesense_search_settings
```

**Precedence (highest first):**
1. **Model-specific** app setting — `<table>_search_engine` (e.g. `products_search_engine`).
2. **App default** app setting — `search_engine`.
3. **Global** — `config('scout.driver')` (env `SCOUT_DRIVER`).

> Use the **model-specific** setting (`products_search_engine = typesense`) to put
> *only products* on Typesense without sending Leads / Messages / Users there too.

The engine is resolved from `$model->app` (falling back to `app(Apps::class)`),
so indexing/searching must run in the correct app context.

⚠️ Any tool that needs to know which engine a tenant is on must mirror this
exact precedence. Use `ProductDiscoveryResolver::engine()` / `engineFor($app)` — never re-derive it.

---

## 3. Credentials (per-tenant or global)

Credentials come from the `<engine>_search_settings` **app setting** (per-tenant),
falling back to `config/scout.php` (env, global).

### Typesense
Per-tenant app setting `typesense_search_settings`:
```json
{
  "typesense_api_key": "xxxxxxxx",
  "typesense_nodes": [
    { "host": "xxxx-1.a1.typesense.net", "port": 443, "path": "/", "protocol": "https" }
  ],
  "typesense_max_items_per_page": 1000,
  "typesense_timeout": 2
}
```
Global env fallback (`config/scout.php` → `typesense`):
```
TYPESENSE_API_KEY=...
TYPESENSE_HOST=...    TYPESENSE_PORT=443    TYPESENSE_PROTOCOL=https    TYPESENSE_PATH=/
```

### Algolia
`algolia_search_settings` → `algolia_app_id`, `algolia_api_key` (else `scout.algolia.id/secret`).

### Meilisearch
`meilisearch_search_settings` → `meilisearch_host`, `meilisearch_key` (else `scout.meilisearch.*`).

---

## 4. The product index

### Index name — `Products::searchableAs()`
```php
return config('scout.prefix') . ($app->get('app_custom_product_index') ?? 'product_index');
```
- Default index/collection name: `<scout.prefix>product_index`.
- **Per-app isolation:** set `app_custom_product_index` on the app to give that
  tenant its own collection. Without it, apps sharing the same engine share one
  `product_index` collection — fine for Algolia/Meili filtering by `apps_id`, but
  for clean Typesense NL search prefer a per-app custom index.

### A second index for some products

Scout writes one index per app. To also put a record in another one (a partner's catalog), use the workflow
action `Baka\Search\Activities\PushEntityToSecondaryIndexActivity` (`index_name`, and `search_engine`:
`algolia` or `typesense`) on a `variant-channel-saved` rule with the condition `channel_id == X`. Give
`index_name` in full: `scout.prefix` is not added. A save that unpublishes the product from the channel
removes the record; a bulk `->update()` on `products_variants_channels` fires no rule and leaves it there.

### What gets indexed — `Products::toSearchableArray()`
Includes (non-exhaustive): `id`, `name`, `description`, `short_description`,
`translations` (multilingual name/description), `categories`, `categories_flat`,
`variants` (via `getVariantsData()`), `status`, `rating`, `weight`,
`is_published`, `apps_id`, `company`, `published_at`.

### What is *eligible* — `Products::shouldBeSearchable()`
```php
// published; AND if the company has index_product_must_have_price → must have a
// default-channel price > 0
```
⚠️ If `company.index_product_must_have_price` is truthy, **unpriced products are
not indexed at all** → they can't be searched/recommended. Turn it off if you
want unpriced products surfaced (e.g. shown as "out of stock" downstream).

---

## 5. Indexing — the tenant-aware command

`kanvas-inventory:scout-product-index-process` (calls `overwriteAppService($app)`
so Bouncer/container app context is correct — never use a bare `scout:import`
loop across apps, it leaks tenant scope).

```
php artisan kanvas-inventory:scout-product-index-process {app_id}
    [--company_id=ID]                 # omit → whole app
    [--action=delete|reindex|unpublished|delete-all]
    [--engine=algolia|typesense|meilisearch]   # temporary override for THIS run only
```

Examples:
```bash
# Reindex an entire app (uses the app's persisted products_search_engine)
php artisan kanvas-inventory:scout-product-index-process 49 --action=reindex

# Reindex one company
php artisan kanvas-inventory:scout-product-index-process 49 --company_id=11569 --action=reindex

# One-off index to Typesense WITHOUT changing the live setting (good for testing)
php artisan kanvas-inventory:scout-product-index-process 49 --action=reindex --engine=typesense
```

Notes:
- `--engine` **temporarily** sets `products_search_engine` for the run and
  restores it after (also on SIGINT/SIGTERM). The **live agent** reads the
  *persisted* setting, so for production you must `$app->set('products_search_engine','typesense')`
  permanently, then reindex.
- `reindex()` calls `$product->searchable()` / `unsearchable()` with a
  **`sleep(1)` per product** — a full app reindex is ~1s/product. Run in
  background/screen for large catalogs.
- Re-run after **any** schema/field change (e.g. adding filterable `price` /
  `in_stock` fields), or the new fields won't populate.

---

## 6. Typesense Natural Language (NL) Search

Typesense Cloud → **Natural Language Models** lets an LLM (e.g. Gemini) translate
a free-form sentence into structured `filter_by` / `sort_by` against the
collection — perfect for conversational queries like
*"un regalo para mi hermano mayor que le gustan las cosas caras"*.

### a) Register the NL model (Typesense Cloud UI or API `POST /nl_search_models`)
```json
{
  "id": "gemini-model",
  "model_name": "google/gemini-2.5-flash",
  "api_key": "YOUR_GOOGLE_AI_STUDIO_API_KEY",
  "max_bytes": 16000,
  "temperature": 0.0,
  "system_prompt": "Map 'caro/expensive/lujo' → sort price desc; 'barato' → price asc; prefer in_stock."
}
```

### b) Query with NL enabled (Scout `->options()`)
```php
Products::search($rawSentence)->options([
    'query_by'    => 'name,description,categories_flat',
    'nl_query'    => true,
    'nl_model_id' => 'gemini-model',
])->keys();
```
Typesense returns `parsed_nl_query.generated_params` with the `filter_by` /
`sort_by` it built. `q` and `query_by` are still required.

### c) Schema requirement — the LLM can only filter/sort on declared fields
For NL to honor budget / availability, the collection must define
**filterable / sortable** scalar fields:
- `price` (float) — filter + sort  ← needed for "caras" / "menos de 50"
- `in_stock` (bool) — filter
- `rating` (float) — sort
- `category` (string[]) — filter

These must be added to `toSearchableArray()` **and** the collection schema, then
reindexed.

### Schema drift — why a field change needs more than a reindex

A collection is created once, from `typesenseCollectionSchema()`, and Scout never
revisits it. Editing the method changes what *new* collections are born with; the
live one keeps the shape it already has, and rejects every document that disagrees
with it. Two ways that bites (both are Sentry KANVAS-ECOSYSTEM-628):

- **A field auto-typed as int.** `json_encode` drops the zero fraction, so a price
  of `100.00` goes over the wire as `100`, the field locks to `int64`, and the next
  `99.99` is rejected forever — *"Field `warehouses.price` must be an array of int64."*
- **A field the collection still requires.** Mark it `optional` in the model after
  the fact and the live one stays required, so every null is rejected —
  *"Field `barcode` must be a string."*

Repair in place — Typesense re-types a field by dropping and re-adding it,
re-indexed from the stored documents:

```bash
php artisan kanvas:search:typesense-sync-schema "Kanvas\\Inventory\\Variants\\Models\\Variants" --dry-run
php artisan kanvas:search:typesense-sync-schema "Kanvas\\Inventory\\Variants\\Models\\Variants"
```

Defaults to widening only (`int -> float`, required -> optional), which is safe on a
live collection because nothing already indexed becomes invalid. `--all` also applies
lossy re-types. `--app=` limits the sweep; without it every app indexing that model
into Typesense is visited, each distinct collection once.

### d) Optional: semantic / hybrid (vector) search
Independent of NL search. Add an auto-embedding field:
```json
{ "name": "embedding", "type": "float[]",
  "embed": { "from": ["name","description","short_description"],
             "model_config": { "model_name": "ts/multilingual-e5-small" } } }
```
Query hybrid (`alpha` = vector weight):
```json
{ "q": "...", "query_by": "name,description,embedding",
  "vector_query": "embedding:([], alpha:0.7)" }
```
Requires collection recreation + reindex (heavier than NL). Use a multilingual
model for ES/EN.

---

## 7. Product discovery

How the storefront and agents use it, how a search and an enrichment run, settings, index fields and
the rules: **[`Recommendations/CLAUDE.md`](Recommendations/CLAUDE.md)** — the canonical guide. In one
line: an engine-agnostic pipeline (`RecommendProductsAction` → `DiscoveryQueryBuilder` → Typesense /
Algolia / SQL adapter) that answers from the engine's documents with no database read, re-checks every
hard limit per variant, and falls back to SQL. Enrichment writes the `search_blurb` it matches on.

---

## 8. Turning discovery on for an app (production)

**The activation sequence for any engine** (prepare → enable → reindex → verify) is in
[`Recommendations/CLAUDE.md`](Recommendations/CLAUDE.md) "Turning it on". The rest of this section is
the Typesense-specific detail.


Everything is per-app settings — no deploy, no code. All of these are editable from the app
settings UI; the `$app->set()` form is what the UI writes.

### Required

| Setting | Value | Why |
|---|---|---|
| `products_search_engine` | `typesense` | Routes indexing AND discovery to Typesense for products only, leaving Leads/Users/Messages on whatever the app already used |
| `typesense_search_settings` | `{"typesense_api_key": "…", "typesense_nodes": [{"host":"…","port":443,"path":"/","protocol":"https"}]}` | Per-tenant credentials; falls back to `config/scout.php` (env) when absent |
| `app_custom_product_index` | e.g. `acme_product_index` | **Strongly recommended.** Without it every app on the same cluster shares one `product_index` collection |

### Enrichment (required for semantic quality)

Discovery matches a shopper's sentence against `search_blurb`; with no blurb it degrades to keyword
matching on the name. No Agent row is needed — enrichment runs on Flash-Lite by default and an Agent
row or `product_enrichment_llm_config_id` only overrides the prompt or model. Setup, model choice and
cost: [`Recommendations/Enrichment/CLAUDE.md`](Recommendations/Enrichment/CLAUDE.md).

### Recipient filtering (`audience`)

Enrichment tags every product with `audience` from a closed vocabulary — `male, female, unisex,
kids, baby, teen, senior` — and `Products::toSearchableArray()` copies it to a flat, facetable
`audience` field so `filter_by` can act on it. A product with no enrichment indexes as `unknown`
rather than empty, because Typesense has no dependable "this array is empty" test.

`ProductIntent` reads the recipient out of the sentence through the same lexicon that handles
budget phrases, and the filter admits `[<recipient>, unisex, unknown]` — neutral products ride
along, or a query for a man loses most of a catalog.

**The shipped lexicon is English only**, and that kills budget parsing too — "de lujo" and "barato"
are as dead as "para mi novia". The fastest fix is `configure_product_discovery(catalog_language: "es")`,
which writes the shipped Spanish set from `intent_lexicon_translations` into `product_intent_lexicon`.
To hand-write it, cover friends and coworkers, not just family — "para un amigo" is one of the most
common gift queries there is:

```json
{
  "audience_female": ["mujer", "novia", "esposa", "mama", "madre", "hermana", "hija", "tia", "prima", "amiga", "jefa", "companera", "para ella"],
  "audience_male":   ["hombre", "novio", "esposo", "papa", "padre", "hermano", "hijo", "tio", "primo", "amigo", "jefe", "companero", "para el"],
  "audience_senior": ["abuela", "abuelo", "suegra", "suegro"],
  "audience_kids":   ["nino", "nina", "chico", "chica"]
}
```

Accents are folded before matching, so `mama` covers `mamá`. Longest match wins, so `grandmother`
is not read as `mother`.

⚠️ **Reindexing does NOT add the field to an existing collection.** Scout's
`getOrCreateCollectionFromModel()` returns early when the collection exists and never applies a
changed schema, so a collection built before `audience` existed will never gain it — the reindex
pushes a value Typesense ignores. Patch it in place (no drop, no re-embedding):

```bash
curl -X PATCH -H "X-TYPESENSE-API-KEY: $KEY" -H 'Content-Type: application/json' \
  "$HOST/collections/<prefix><index>" \
  -d '{"fields":[{"name":"audience","type":"string[]","optional":true,"facet":true}]}'
```

Discovery checks whether the collection declares the field (cached 10 min) and skips the clause when
it does not, so a missing field costs the feature rather than every result. `check_product_discovery_setup`
reports it with this command as the fix.

### Embeddings (required for cross-language and paraphrase matching)

Without an embedding field the search is lexical only — "a luxury SUV" will not match a Spanish
catalog. Two mutually exclusive ways to get one, both read at collection-creation time:

| Setting | Effect |
|---|---|
| `OPEN_AI_EMBEDDING_KEY` | `openai/text-embedding-3-small`, billed per call |
| `product_discovery_embedding_model` | A Typesense built-in, e.g. `ts/multilingual-e5-small` — runs inside the cluster, **no API key**, multilingual |

Then add `embedding` to the query fields:

| Setting | Value |
|---|---|
| `typesense_product_query_by` | `search_blurb,name,description,embedding` |

⚠️ **Order matters.** The embed field is only added when the collection is CREATED. Turning
embeddings on for an app that already has a collection requires deleting the collection and
reindexing — and naming `embedding` in `query_by` when the collection lacks it makes Typesense
reject **every** search with `Field \`embedding\` does not have a vector query index`.

### Optional tuning

| Setting | Default | Effect |
|---|---|---|
| `product_discovery_vector_alpha` | `0.75` | Vector vs keyword weight in the hybrid search |
| `product_discovery_max_results_per_group` | `2` | Max results sharing a group key — stops one model in five colours taking the page |
| `product_discovery_group_by_tokens` | `2` | How many leading name tokens form that group key. The whole name is too fine: "Perfume Premium 31/37/38" are three names and one product. `0` groups on the whole name |
| `product_discovery_unavailable_penalty` | `3` | Places an unpriced / out-of-stock product drops. A penalty, not a partition — sorting all buyable products first lets a weak match leapfrog a strong one. `0` disables; a value past the page size is a hard partition |
| `product_discovery_excluded_categories` | `[]` | Category names dropped from every result, however well they match. Gift wrap is the canonical case: on a gift catalog "Envoltura" scores highly on every gift query and is never the gift. Matched case- and accent-insensitively |
| `product_semantic_profile_strategy` | `generic` | Who the blurbs are written for — `gift` (buying for someone else, describe the recipient) or `generic` (buying for themselves, describe the need). Changing it invalidates every existing blurb; see below |
| `product_discovery_cache_ttl` | `1800` | Seconds a non-empty candidate list is cached |
| `product_intent_lexicon` | — | Tenant-language budget AND recipient phrases, MERGED over the shipped English (§`config/inventory-discovery.php`). **A non-English storefront must set the `audience_*` buckets or the recipient filter never fires** |
| `product_discovery_premium_min_price` / `_cheap_max_price` | config | Price band for vague signals ("de lujo", "barato") |

### Order of operations

```
1. set products_search_engine + typesense_search_settings + app_custom_product_index
2. set the embedding model (if wanted)  ← BEFORE first index
   set product_semantic_profile_strategy ← BEFORE enrichment
3. create + configure the enrichment Agent
4. backfill enrichment                   ← writes search_blurb
5. reindex                               ← creates the collection, builds vectors
6. set typesense_product_query_by to include `embedding`
7. verify: discoverProducts returns results; check impressions are landing
```

Reindex: `php artisan kanvas-inventory:scout-product-index-process {app} --action=reindex`

### Queue workers this depends on

`scout` (indexing), `product-enrichment` (blurbs), `product-discovery` (impression logging). All
three are in the compose files. **`SCOUT_QUEUE=true` with no `scout` worker silently queues every
index operation forever** — the catalog looks indexed in the DB and is empty in Typesense.

### Verifying

```bash
# collection exists, has docs, has an embedding field
curl -H "X-TYPESENSE-API-KEY: $KEY" "$HOST/collections/<prefix><index>" | jq '{num_documents, fields: [.fields[].name]}'

# blurb coverage
SELECT COUNT(*) FROM apps_custom_fields WHERE name='search_blurb' AND value <> '' AND companies_id = ?;

# discovery is being used and what it returns
SELECT query_raw, results_count, engine FROM product_recommendation_impressions ORDER BY id DESC LIMIT 20;

# score a change instead of guessing
php artisan kanvas-inventory:evaluate-product-discovery {app} {company} --file=golden.json
```

A row with `results_count = 0` is the most useful thing in that table: it is either a catalog gap or
a blurb that failed to describe what the shopper asked for.

Drafting the judged set is a command, because pruning a list is much faster than building one:

```bash
php artisan kanvas-inventory:scaffold-golden-set {app} {company} --cases=20 --out=golden.json
# delete the wrong ids, add anything missing, then
php artisan kanvas-inventory:evaluate-product-discovery {app} {company} --file=golden.json
```

Queries come from the impression log, so the set scores what shoppers actually ask. Pass
`--query="..."` to draft from queries you supply instead.

---

## 9. Owner-only product writes (`products_owner_only_writes`)

In most companies every member may change every product of the company: corporate fleets and shared
catalogs depend on it. A company that groups **unrelated** users (MoviPass's company for personal
accounts, where each vehicle belongs to one person) must not work that way, so it turns on the
company setting `products_owner_only_writes` (`Products/Enums/ConfigurationEnum::OWNER_ONLY_WRITES`).

- **The rule** is `Products::isWritableBy($user)`. True when the user owns the product (`users_id`)
  or `isAdmin()` (app owner, Admins, Owner). Otherwise true only when the company has the setting
  off. So every non-admin role (`Users` included) is limited to its own products when it is on.
- **Writes load through the guarded getters**: `ProductsRepository::getByIdForWrite()` and
  `VariantsRepository::getByIdForWrite()` (a variant follows its product's owner). Every product and
  variant write mutation uses them: update, delete, attributes, warehouses, categories, channels,
  translations, media. Reads stay on `getById()`. A new write mutation must use the `ForWrite`
  getter, or the setting does not cover it.
- **`CreateProductAction` never takes over another user's product.** It upserts by
  `(slug, apps_id, companies_id)`, so a client that sends a slug another user's product already has
  (an old mobile app building `Brand_Year_` with an empty plate and no user id) used to overwrite
  that product's name and attributes and move its variant to the caller. With the setting on, the
  caller gets a product of their own instead: the slug and any SKU held by another user's variant
  take a `-{userId}` suffix (`Kia_2023_` -> `Kia_2023_-1234`). The slug stays unique per company
  (`SlugTrait::getBySlug()` relies on it), the first owner's product is untouched, the second user
  is not blocked, and a retry with the same slug finds the caller's own product again.
  `CreateVariantsAction` checks the product the same way, and `UpdateVariantsAction` checks both the
  variant's current product and the target one: `VariantService::createVariantsFromArray()` finds an
  existing variant by SKU across the whole company, so a nested `variants` input on the caller's own
  product could otherwise rewrite another owner's variant.
- **An admin upsert keeps the owner.** `ProductsObserver::updating()` reverts any `users_id` change,
  so an admin reusing a product by slug edits it without taking it over.
- **Turn it on with `$company->set(...)`** (tinker or the settings UI), never an `INSERT`:
  company settings are read through Redis, which would keep serving the old value.

```php
Companies::getById($companyId)->set('products_owner_only_writes', 1);
```

Tests: `tests/Inventory/Integration/OwnerOnlyProductWritesTest.php`.

---

## 10. Gotchas

- **`SCOUT_DRIVER=null`** in an env makes search a no-op unless a tenant sets an
  engine — expect SQL fallbacks to run there.
- **Precedence**: model-specific (`products_search_engine`) beats `search_engine`.
  A tool that checks them in the wrong order will disagree with how `::search()`
  actually routes.
- **`overwriteAppService($app)`** is mandatory when iterating apps in a command;
  the index command already does it.
- **`sleep(1)` per product** in `reindex()` — slow for large catalogs.
- **`shouldBeSearchable()`** can silently exclude unpriced products
  (`index_product_must_have_price`).
- **Index freshness**: search engines are eventually consistent — always hydrate
  stock/price from the DB for display, never trust the indexed copy for truth.
- **NL search cost/latency**: every NL query makes an LLM (Gemini) call (~hundreds
  of ms + token cost). Don't also pre-parse intent in the agent — pick one.
- **`SCOUT_QUEUE=true` with no `scout` worker** queues every index operation and never runs it.
  The DB looks fine, the collection stays empty, and the backlog eventually pressures Redis. The
  worker exists in all three compose files — make sure it is actually up.
- **An agent's `instructions` field OVERRIDES the in-code prompt.** A record saved with something
  generic ("answer directly, ask clarifying questions") replaces the whole designed pipeline, and
  the agent behaves like a plain chatbot. Leave it empty to keep the shipped prompt.
- **Gemini rejects structured output + tools** (`response_mime_type: application/json` with
  function calling). Any `HasStructuredOutput` agent that also declares tools needs OpenAI or
  Anthropic. `KanvasLaravelAgent` therefore does NOT inject `CurrentTimeTool` into a tool-free
  structured agent.
- **The embed field is fixed at collection-creation time.** Enabling embeddings later means
  dropping and recreating the collection; until then, `embedding` in `query_by` breaks every search.
- **Typesense needs a minute after restart** when a local embedding model is configured — it loads
  the ONNX model from disk and answers `Not Ready or Lagging` until it finishes.
- **A required nested field breaks indexing** when it arrives empty. `categories` / `variants` /
  `attributes` are `optional` in `typesenseCollectionSchema()` for exactly this reason.
- **`product_semantic_profile_strategy` is part of the enrichment hash.** Flipping an app from
  `generic` to `gift` reopens the gate on every product, so a plain re-run of the backfill rewrites
  the blurbs — no clearing `search_enrichment_hash` by hand. Setting it *after* a catalog is already
  enriched costs a full re-enrichment, so set it before step 4.
- **An embedding cannot do negation.** "regalo para hombre" and a blurb reading "para mujeres" are
  SIMILAR to a vector — both are about gifting to a person — not opposite. That is why a Victoria's
  Secret gift card ranked on a man's query even though its blurb said who it was for. Recipient is
  enforced as a `filter_by` on the flat `audience` field, never left to ranking. Same reasoning
  applies to any other axis where being approximately right is actually being wrong.
- **Do NOT denylist a product that is wrong only in context.** `product_discovery_excluded_categories`
  is for things that are never the answer — wrap, shipping, warranties. A gift card IS a gift; it was
  wrong for a *man*, not wrong in general, and excluding it would also break "regalo para mi novia".
  Contextual wrongness is a filter problem, not a denylist problem.
- **Formulaic blurb openings poison the keyword half.** Nearly every blurb opened "Diseñado
  para…", so a shopper asking for *diseño* got gaming mice and hair supplements — the stem matched
  the opening, not the meaning. The prompt now bans that opening and asks for varied ones. When one
  phrase appears in every blurb it stops carrying meaning and starts adding noise to every query.
- **A blurb the model invented is worse than no blurb.** Seed rows like "Perfume Premium 38" carry
  no description and no attributes, so the enrichment agent used to invent an audience — "para
  quienes buscan una fragancia sofisticada, ocasiones especiales" — which matches every gift query
  equally and floods the page. The prompt now tells it to state only what the name says when there
  is nothing to differentiate on. Watch for that phrasing in `--explain` output; it is the tell.
- **Gift wrap outranks the gift.** A "regalo para mi suegra" query matches a gift-wrap blurb almost
  perfectly, because the blurb genuinely is about giving. Nothing in the ranking can tell the
  wrapping from the present — put those categories in `product_discovery_excluded_categories`.
## Audit trail for sensitive attribute values

App setting `inventory_sensitive_attribute_slugs` (`Attributes\Enums\ConfigEnum::SENSITIVE_ATTRIBUTE_SLUGS`)
lists the attribute slugs whose product and variant values are audited. Empty or missing (the default)
logs nothing, so catalog imports do not flood `activity_log`.

```php
$app->set(ConfigEnum::SENSITIVE_ATTRIBUTE_SLUGS->value, ['tag-number', 'plate']);
```

Each change is one `activity_log` row:

- `log_name`: `sensitive-attribute-{companies_id}-{apps_id}`
- `subject_type` / `subject_id`: the `Products` or `Variants` model
- `event`: `created`, `updated` or `deleted`
- `causer_id`: the authenticated user, `NULL` from commands and unauthenticated jobs
- `attribute_changes`: `{"attributes": {"value": {"en": "new"}}, "old": {"value": {"en": "previous"}}}`
- `properties`: `attribute_id`, `attribute_slug`

Previous values of a product's TAG (use `Kanvas\Inventory\Variants\Models\Variants` for a variant):

```sql
SELECT created_at, causer_id, event,
       JSON_UNQUOTE(JSON_EXTRACT(attribute_changes, '$.old.value.en')) AS previous_value,
       JSON_UNQUOTE(JSON_EXTRACT(attribute_changes, '$.attributes.value.en')) AS new_value
FROM activity_log
WHERE subject_type = 'Kanvas\\Inventory\\Products\\Models\\Products'
  AND subject_id = 123
  AND log_name LIKE 'sensitive-attribute-%'
  AND JSON_UNQUOTE(JSON_EXTRACT(properties, '$.attribute_slug')) = 'tag-number'
ORDER BY id DESC;
```

`upsert()` and query-builder writes fire no model events, so any new write path to `products_attributes`
or `products_variants_attributes` must run inside
`$productOrVariant->recordSensitiveAttributeChanges(fn () => ..., $attribute)`
(`Attributes\Concerns\RecordsSensitiveAttributeChanges`). Eloquent saves and deletes are covered by the
attribute observers. `DeleteCompaniesAction` is deliberately not audited.
