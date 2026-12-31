# DealerAppCenter: vehicle import

Vehicles come from dealer-api's own database (`mydealer`), read directly, into Kanvas products and the
search index. It replaces the old dealer-api task that pushed vehicles here one by one: fix feed problems
in this import, not in dealer-api.

```bash
php artisan kanvas-connectors:dealer-app-center-import-vehicles {app_id} --company=ID [--all-inventory] [--dry-run]
```

| Piece | Where |
|---|---|
| Which vehicles qualify | `Services/PublisherVehicleFeedService` |
| Vehicle row → `importProduct` row, and why one is skipped | `Actions/MapVehicleToProductAction` |
| One company's run: import, weight, index, cleanup | `Actions/ImportPublisherVehiclesAction` |

## Setup

- **App:** `dealer_app_center_vehicle_media_url`, the photo host only (`https://host`). `vehicle_media.dir`
  already holds the path, so a longer base URL repeats it and every photo breaks.
- **Company:** `DEALER_LEGACY_ROOFTOP` = the dealer-api rooftop id. The company also needs an owner, a
  default channel and a default warehouse. Rooftops in the feed with no company are listed and skipped;
  that table prints even with `--company`, and is not an error.
- The importer publishes the default channel when the feed has vehicles: the index reads the price from it.

## Which vehicles are listed

Always required: not archived or deleted, a valid VIN, a make and model, a believable price
(`MAX_PRICE`, `MAX_PRICE_OVER_MSRP`).

| Rule | Default | `--all-inventory` |
|---|---|---|
| Active at the publisher, minimum year, minimum mileage for used | required | dropped |
| Active selling price above 0 | required | required |
| At least one real photo (not stock, not a retake) | required | required |

Two company settings, off by default, drop the last two rows for that company in either mode:
`dealer_app_center_list_vehicles_without_price` (listed at price 0) and
`dealer_app_center_list_vehicles_without_photos` (weight 0). `index_product_must_have_price` is a separate
gate that only decides what reaches the index. Stock photos are never imported.

**Pick one mode per company and keep it.** A run without `--all-inventory` unpublishes every vehicle an
earlier `--all-inventory` run added.

## Cleanup

A run unpublishes, and removes from the index, what the company had published and the feed no longer carries.

- `Run = skipped` with "looks truncated or keyed on the wrong SKU" means the import itself worked, but the
  feed matched under half of what was published, so nothing was removed. That is normal on a dealer's first
  run, when years of archived vehicles are still published.
- `--force` turns that check off. Before using it, confirm that the vehicles about to go are archived in
  `mydealer`. Use it with `--company`, one dealer at a time, never on a full run.
- `--dry-run` does not say how many vehicles would be unpublished.

## Traps

- **Weight is the number of real photos, set after the import.** The product and variant observers rewrite
  `weight` on every save, so setting it in the mapper does not last.
- **The search record is written directly (`searchableSync()`) after the photos are saved.** Records written
  only through the queue reached the index without photos that Kanvas had. The likely cause is a worker
  reading a replica too early.
- **`milleage` is written next to `mileage` on purpose**: sites still read the misspelled name.
- **The dealer's address is on the vehicle** (`dealer_address`, `dealer_city`, `dealer_zip`, `dealer_phone`),
  not in the index's shared `company` block, which every app uses.
- **The run is silent until it ends**, then prints one row per company. It waits on one index write per vehicle.
- **A site showing far more vehicles than the import** usually has old records left in the index. Look the
  VIN up in `mydealer` first: `vehicles.archived = 1` means it should not be listed.

## A publisher's own index

The import writes the app's index only. A second index goes through `PushEntityToSecondaryIndexActivity`
(see [`Inventory/CLAUDE.md`](../../Inventory/CLAUDE.md) §4) with a rule on the publisher's channel, and
`--channel` publishes into that channel. Two gaps to close before relying on it here:

- `--channel` receives every imported vehicle, so with `--all-inventory` it also gets those the publisher
  does not accept.
- The cleanup updates channel rows in bulk, which fires no rule, so dropped vehicles stay in the second index.
