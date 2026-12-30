# Souk — commerce

Loads when work touches `src/Domains/Souk/`.

## Regular ecommerce vs B2B ecommerce: order and invoice

The **order** (`Souk\Orders\Models\Order`) records what the customer asked for: lines, quantities,
shipping, fulfillment. The **invoice** (`Scribe\Invoices\Models\Invoice`) records what the customer owes
for it: amount, due date, balance, paid or not. Whether the invoice exists as its own record depends on
when the money moves.

| | Regular ecommerce (a person buys a computer) | B2B ecommerce (a store buys from its supplier) |
|---|---|---|
| Payment | By card at checkout, same minute as the order | On terms, days or weeks after shipping, by transfer, check or a payment link |
| Invoice | A receipt. Not modelled; the paid order is the whole story | A real document. One order can have several: one per partial shipment, deposit + balance, or a credit note after damaged goods |
| What gets paid | The order | The invoice |
| Who reads what | Customer and warehouse read the order | Buyer, rep and warehouse read the order; both companies' accounting read the invoice |

So a Souk order never carries a balance due, and a Scribe invoice never carries fulfillment. An order
cancelled before shipping has no invoice; a partially shipped order has more than one.

- The link is `invoices.order_id` (`Invoice::order()`, `Order::invoices()`). The two tables live on
  different connections (`accounting` vs `commerce`): no DB-level FK, and `whereHas` across them is
  silently empty — query by id.
- A **payment link for a B2B sale is built from the invoice balance**, not the order
  (`StripePaymentLinkService::generatePaymentLinkFromInvoice`); `generatePaymentLink(Order)` is the
  checkout-style case. After a partial payment or a credit note the invoice balance is what is still owed.
- An invoice issued in an external ERP (NetSuite, Acumatica) is imported through
  `Scribe\Invoices\Actions\ImportInvoiceFromExternalAction` with no journal entry: the ERP is the books.
  A native Kanvas sale goes `CreateInvoiceAction → IssueInvoiceAction`, which posts the JE. Never route
  an imported invoice through the native path (it double-counts revenue).

## Checkout prices and open-amount variants

`createOrderFromCart` sells at the catalog price and ignores the `price` a client sends. The exception is a
variant the buyer prices (a Paso Rápido top-up, a donation): give it the variant attribute **Open Amount**
(slug `open-amount`) with the value `1`, and checkout takes the sent price, which must be above zero. Never
decide this from the request (`order_type`, metadata): that lets a client pick the price of any product.
Without the attribute such a variant totals 0, and `isPaid()` is true for an order that owes 0, so its first
payment fails with "Order already paid".

## B2B company group

Under `USE_B2B_COMPANY_GROUP` an order is created on the app's global company (`B2B_GLOBAL_COMPANY`)
and only later moved to the buyer by `B2BUpdateCompanyOrderActivity`; `Order::buyerCompany()` is the
accessor that knows both states. Anything company-specific at order creation must ask the user, not
`$order->company`. An order imported from an ERP stays on the global company.

## A B2B client is an organization and a company

A client that orders on the portal is a **company** of its own (users, prices, orders) and an **Organization**
on the seller's books (invoices, sales orders, customer POs). `organizations.linked_companies_id` says they are
the same client. Read it with `Organization::linkedCompany` / `Organization::forLinkedCompany()`; write it only
with `LinkOrganizationToCompanyAction`. Never join them by name, email or an ERP customer id. The NetSuite
customer syncs write it; the customer PO intake (`Scribe/SalesOrders/Intake`) reads it to reach the client's
prices and place its order.

## Delivery orders

The `delivery` order type is carrier-neutral: Cabinet ships some orders with DHL and others with INPOSDOM rate cards, and both walk the same statuses. It is set up per app by `SetupDeliveryOrderTypeAction` (`kanvas:souk-setup-delivery-order-type {app_id?} {--company=}`, also run by `DhlHandler::setup()`), never by a connector.

`verifying` (default, card hold) -> `confirmed` (staff change the status; the held payment is captured first) -> `ready-for-dispatch` (staff, packed) -> `dispatched` -> `delivered` or `returned`. Exits: `out-of-stock`, `cancelled`.

- **Capture on confirm.** Setup writes `capture_on_status: ["confirmed"]` into the `delivery` order type config (`OrderTypes::capturesOnStatus()`). `TransitionOrderStateAction` runs `CaptureOrderPaymentsOnTransitionAction` before its transaction for any such status: every `authorized` payment is captured through `ProcessorFactory`; a failed capture refuses the transition with the processor message and leaves the order in `verifying`; an order with only `paid` payments goes ahead without a processor call; an order with no authorized or paid payment is refused. If a later payment fails, earlier ones stay captured (the message lists them). Rerunning setup renames a legacy `paid` status to `confirmed` in place.

- **Who moves it.** For a DHL order the booking moves it to `dispatched` and the hourly poller to `delivered`/`returned`; a booking DHL refuses reverts it to its previous status (`Order::revertToStatus()`, `TransitionOrderStateAction(revert: true)`: forced, no capture, no workflow). For any other carrier staff move it by hand with the normal status mutation; set `tracking_client_id` and the `tracking_url` custom field first if the shipped email should show them.
- **Customer and owner emails** come from `NotifyDeliveryOrderStatusActivity`, a `STATUS_TRANSITION` rule named `Delivery order status notice`. The customer gets `user-order-<status>` at every status, the owner `owner-order-<status>` at placed, delivered, returned and cancelled. `dispatched` carries `tracking_number` and `tracking_url` (either may be null). The `ready-for-dispatch` notice is skipped when the order is no longer in that status.
- **The rule is not created by the setup action.** `EnsureDeliveryOrderNoticeRuleAction` creates it: `DhlHandler::setup()` calls it when a company connects DHL, and `kanvas:souk-setup-delivery-order-type --company=<id>` calls it for every other company (needs `kanvas:workflow-sync-actions` run first). It is not one of DHL's default rules, so disconnecting DHL leaves it alive; running both paths leaves one rule.
- **Unverified alert.** `kanvas:souk-alert-unverified-delivery-orders` (hourly) emails the owner `owner-order-unverified` once for each order still in `verifying` after 24 hours, marked by the `unverified_alerted_at` custom field. It runs for every app with a `delivery` order type, with or without a connector.

## Free shipping

Off unless a company has an active rule or a coupon. Two triggers, one rewrite: `ApplyFreeShippingRuleAction`. Everything
free-shipping lives under `Shipping\FreeShipping\` (Actions, Services, Repositories, DataTransferObject, Enums, Models).

- **Service catalog for the rule form.** `shippingServices` (`@can view` on `FreeShippingRule`) lists the
  `provider:service_code` pairs a rule's `services` can name: `ListShippingServicesAction` asks every provider
  `ShippingProviderFactory::forCompany()` returns that implements `ShippingServiceCatalogInterface` (rate cards
  from their rows, DHL from `DhlProductEnum`), keeping only pairs the rule validator accepts (`ShippingService::isValidCode()`, the one format check both use). It never quotes.
- **The rules are rows**, not a setting: `free_shipping_rules` (name, `is_active`, `mixed_cart`, `services`,
  `starts_at`/`ends_at`) and `free_shipping_rule_conditions` (`type`, `operator`, `value`, `amount`, `currency`),
  both on the `commerce` connection, models under `Shipping\FreeShipping\Models`. Admins manage them with
  `freeShippingRules` / `createFreeShippingRule` / `updateFreeShippingRule` / `deleteFreeShippingRule`
  (`@can` view/create/edit/delete on `FreeShippingRule`, registered under COMMERCE in
  `ModulesRepositories::getAbilitiesByModule()`, so the module gate applies too: a role needs
  `view-module-commerce` plus the abilities. `kanvas:update-abilities` adds them to each app's catalog; it
  grants nothing, so a role that already exists still has to be given them, and Owner has everything);
  every write goes through `ValidateFreeShippingRuleAction`
  and throws a `ValidationException`, nothing is silently ignored. The old `shipping_free_rule` setting is gone.
  `starts_at`/`ends_at` are wall time in the company's timezone (`getTimezoneOrUtc()`): the DTO converts them to
  UTC for storage and the type returns them converted back, so the admin never handles an offset.
- **Conditions.** Types: `product`, `category`, `collection` (a tag id), `region` (a Kanvas sales `Regions` id,
  the region of the cart, not a country), `country` (ISO-2 destination), `min_subtotal`, `max_subtotal`
  and `min_item_price` (each `amount` + `currency`, one per currency per type, looked up by the region currency; they
  share one parser and one per-currency lookup in the DTO). Rows of the same type OR together, different types AND;
  a rule with no conditions applies to every cart. There is no state filter (free-text states fail silently).
  `operator` is `in` only: GraphQL exposes just `IN`; `not_in` exists in the column and the PHP enum but is
  refused on save and never evaluated. Entity ids are validated against the rule's company and app. Update replaces the condition set it
  is sent (rows not sent are soft-deleted; a row sent again is restored by
  `SyncFreeShippingConditionsAction`, which matches on type + value + currency across soft-deleted rows; no
  unique key backs this, every row has a NULL `value` or `currency`); omitting `conditions` keeps them. Validation of the amount types: valid currency, amount of zero
  or more, no `value`, one row per currency per type, and `min_subtotal` <= `max_subtotal` for a currency that has
  both. `type` and `operator` are `string(32)` columns, validated by the PHP enums
  (`FreeShippingConditionTypeEnum`, `FreeShippingConditionOperatorEnum`): a new type is an enum case plus its
  validation, never a migration. `amount` is `DECIMAL(15,3)` (three-decimal currencies such as KWD); the
  validator refuses an amount above 999999999999 or with more than three decimals, a name over 255 characters
  and an id that is not a plain positive integer. Entity ids are stored without leading zeros
  (`FreeShippingCondition::fromInput` normalises them), so `007` and `7` are one condition.
- **Evaluation stays in the DTO.** `FreeShippingRulesRepository::forCompany($app, $company)` hydrates
  `FreeShippingRuleEvaluator` objects (the write DTO is `FreeShippingRule`) from the active, non-deleted rows and
  filters the date window at read time (so an expiry needs no invalidation). The row snapshot is cached per
  (app, company) and dropped by `FreeShippingRulesCacheObserver` on any rule/condition save or delete (the
  observer is `afterCommit`); the CRUD actions rely on it and do not call `forget()` themselves. Dropping is a
  generation bump, not a `forget`: the snapshot key carries a per-(app, company) generation token, a reader reads the token before it queries,
  and a late store lands on a key nobody reads any more, so a reader that started before a write can never
  republish the old rows. Never put it inside the `shipping-quotes:` cache.
- **Update locks the row.** `UpdateFreeShippingRuleAction` locks the rule row inside its transaction, merges
  the fields the request sent (`FreeShippingRule::$sent`, a date sent as `null` counts as sent) onto the locked
  values, and only then validates, so two overlapping updates cannot combine into a reversed window.
- **Scope.** An item is in scope for a rule when it is attribute-eligible AND matches every item condition type
  the rule has (`product`, `category`, `collection`) AND its cart unit price (`price` of the cart item, before
  discounts and quantity) is at least the `min_item_price` of the region currency. A rule with `min_item_price`
  rows but none for the region currency has no item in scope. The minimum and the maximum count only in-scope items; out-of-scope items
  are the "non-eligible" items of `mixed_cart`. A rule with no item in scope does not apply. When several rules
  match, each quote takes the lowest customer price among the matching rules whose `services` cover it; the
  comparison is on `customerAmountFor()` for that quote, a rule replaces the current winner only when strictly
  lower, so a tie keeps the first match (a coupon, then the lowest rule id). The customer price is one DTO method,
  `FreeShippingRuleEvaluator::customerAmountFor()`, so a flat-rate or capped rule has one place to land. The prorated
  share weighs items with `BuildShipmentRequestAction::shippableWeight()`, the same missing-weight fallback the
  carrier request uses.
- **Eligibility** is the product attribute `free-shipping-eligible`; missing = eligible, an explicit false value
  (`0`, `false`, `no`, `off`) = not, and that beats a `product` condition. The minimum counts eligible items after
  `discount` conditions, never the Shipping or tax condition (`CalculateFreeShippingSubtotalAction`; `getSubTotal()` includes
  Shipping).
- **The coupon** is a discount whose type is `Free Shipping`, with an optional `discounts.free_shipping_rule_id`.
  It takes no `value`: `DiscountData::forType()` stores 0, no percentage and no max for that type.
  `cartDiscountCodesUpdate` adds a `-0` marker condition (attributes `free_shipping`, `free_shipping_rule_id` and
  `free_shipping_company_id`, the issuing company) instead of an amount, keeps every coupon check, and re-quotes
  shipping itself (`RequoteCartShippingForShopperAction`, the same action the cart listener runs), since cart
  conditions fire no event. If that re-quote fails, the mutation restores the previous discount and
  Shipping conditions and fails, whatever the coupon: a discount moves the cart across a rule's subtotal bound,
  so the old shipping price cannot be kept, and removing it leaves a cart that can be paid with no shipping
  (the payment-intent path does not re-quote; only `CreateBaseOrderAction` does). The cart listener still
  removes an unconfirmed Shipping condition (`executeOrDropShipping()`), as it did before free shipping.
  A coupon that names a rule applies THAT rule with its minimum dropped (its other conditions, `services`,
  `mixed_cart`, `is_active` and date window still apply; an inactive or expired rule frees nothing). Only
  `min_subtotal` is dropped: `max_subtotal` and `min_item_price` still apply, because a coupon waives the spend
  threshold, not the rule's ceiling or its item filter. A coupon naming none frees the cheapest service anywhere
  (`FreeShippingRuleEvaluator::forCoupon()`). Threshold rules keep evaluating next to a coupon. A rule can only be named
  by a Free Shipping discount of its own company and app (`AssertDiscountFreeShippingRuleAction`); deleting the
  rule leaves the coupon naming nothing that applies, and an unrelated edit of that coupon still saves (only a
  newly assigned rule id is validated).
- **The marker is a claim, never an authority.** Every evaluation re-resolves the discount
  (`ResolveFreeShippingCouponAction`): the marker's issuing company must be the company being evaluated, the
  code must still exist for that company and app, be active, in date, under its usage limit, still a Free
  Shipping type, still name the same rule, and the cart's items subtotal (no conditions) must still reach its own
  `min_order_value`; at checkout the one-per-customer limit is checked too. A marker that fails any of these
  frees nothing. Under `USE_B2B_COMPANY_GROUP` quotes and orders are evaluated for the global company, so a
  coupon issued by the buyer's company is not honoured there.
- **Checkout destination.** The re-quote uses the shipping address sent with the checkout call
  (`ShippingDestination::forAddress`, the quoted country when the address names none), and the quoted
  destination only when no address is sent. A paid payment intent is not re-quoted.
- **Checkout.** `CreateBaseOrderAction` drops a marker that no longer resolves and re-quotes, so an expired,
  disabled, exhausted, reassigned or foreign coupon yields the carrier price on the order (the same outcome an
  invalid amount coupon gets: no effect, order still created). The redemption (`applyDiscountCode`, usage
  count, `order_discounts` row) is recorded only when the Shipping condition says `free_shipping_reason` =
  `coupon` and `free_shipping_coupon_code` equals the code: a coupon whose named rule did not apply, or whose
  rule was beaten by a better threshold rule, is never counted.
- **It rewrites, it never adds a provider.** The qualifying quote keeps provider, service and `bookingMeta`
  (DHL books the same product), its `amount` becomes the customer price, and `meta.carrier_amount` keeps the
  carrier price. The Shipping condition and the order's `metadata.shipping` carry `free_shipping_reason`
  (`threshold` | `coupon`), `carrier_amount`, `free_shipping_rule_id`, `free_shipping_rule_name` (both null for
  a coupon without a rule) and `free_shipping_coupon_code` (null for a threshold); `quoted_amount` stays the
  carrier price.
- **It runs after `GetShippingQuotesAction`, never inside it.** That action caches quotes by `ShipmentRequest`,
  which has no cart: a rewrite inside the cache would serve one cart's free quote to another. The one caller is
  `GetCartShippingQuotesAction` (build the request, quote, apply the rules); `ShippingQuery@quotes` and
  `ApplyShippingQuoteToCartAction` both go through it, so `RequoteCartShippingAction` and order creation
  re-evaluate it too. Quote a cart through that action, never `GetShippingQuotesAction` directly. A shipment
  request that is `null` (empty cart, unknown destination country) is never evaluated: the action returns `[]`
  and callers keep the pre-feature `[]` or "service not available".

## Shipping tiers

Standard / Express as the storefront sees them, under `Shipping\Tiers\`. A tier is a company row (`shipping_tiers`); an offer (`shipping_tier_offers`) says which `provider:service` keys back it for a destination (`country` ISO-2 or `region` id rows in `shipping_tier_offer_destinations`, or the one default offer) and how the shopper price is set (`carrier`, `carrier_plus` percent and/or amount, `fixed` per currency in `shipping_tier_offer_prices`).
- **Quoting.** `GetShippingTierQuotesAction` resolves one offer per tier (country > region > default, `ResolveShippingTierOffersAction`), quotes the providers those offers name once through `GetShippingQuotesAction(onlyProviders:)`, and per tier takes the cheapest carrier quote that yields a price. A tier with no answering quote is hidden. Free shipping is applied after, per cart, by `GetCartShippingTierQuotesAction` through `ApplyFreeShippingToTierQuotesAction`.
- **A company with tiers ships only by tier.** Once it has an active tier with an offer (`ShippingTier::companyShipsByTier()`), `GetCartShippingQuotesAction` refuses, so `shippingQuotes`, `applyShippingQuote` and the checkout re-quote of a carrier selection all fail with `TIERS_ONLY_MESSAGE`: the merchant's tier price can never be skipped by picking the carrier directly. A company without tier offers keeps the carrier quotes. Its storefront must move to `shippingTierQuotes` / `applyShippingTier` before its tiers are seeded.
- **Cart.** `applyShippingTier` writes the Shipping condition with `shipping_tier`, the chosen `provider`/`service` (booking keeps working), `carrier_amount` and `quoted_amount` = carrier cost; the value is the shopper price. `CartService::getCart()` drops those two keys from a tier cart it returns, so `cart.shipping` never shows the carrier cost (a cart without a tier keeps them: there the carrier price is the shopper's own price, crossed out when shipping is free). `RequoteCartShippingAction` re-applies the tier when the condition carries one.
- **Preview.** `shippingTierOfferPreview` quotes a `reference_weight` parcel for unsaved input and returns carrier cost per service, the chosen one, the shopper price and the margin (it never blocks a loss).
- **Service keys** are normalized only by `Shipping\Support\ShippingServiceKey`, shared with free shipping.
- **Free shipping speaks tiers.** A rule's `services` accepts `tier:{code}` (`ShippingServiceKey::forTier()`), validated against the company's non-deleted tiers by `ValidateFreeShippingRuleAction` when the rule starts naming them (a rule whose tier was deleted can still be edited); renaming a tier code renames it in the company's rules. The tier quotes go through the same `ApplyFreeShippingRuleAction` as priced quotes (amount = shopper price, `meta.shipping_tier` = the code), so `cheapest`, `provider:service`, coupons, conditions and `mixed_cart` all work; `FreeShippingRuleEvaluator::coversService()` takes the tier as a third argument. A freed tier shows 0 to the shopper, keeps its transit window, and the cart condition keeps `carrier_amount` and the free shipping keys. `shippingServices` lists the active tiers as `tier:{code}` so the rule picker needs no second query.

## Order shipping details

`order_shipping_details` (`Shipping\Details\Models\OrderShippingDetail`, `Order::shippingDetails()`) is one row per shipment (one per order today): tier, `shipping_service` (`provider:service`), `customer_amount` (what the shopper paid), `carrier_amount` (the quoted carrier price), `currency`, free shipping rule and reason, plus tracking number, URL, common `status` and `carrier_charge` (what the carrier billed at booking). `orders` is untouched and margin is computed (customer minus carrier), never stored.
- **Written at checkout** by `RecordOrderShippingDetailsAction` from the cart Shipping condition, for tier and non-tier carts alike; a failure is reported and never blocks the order. `metadata.shipping` stays, but for a tier order it carries neither `carrier_amount` nor `quoted_amount`: `Order.metadata` is readable by the shopper, so the tier cost lives only in this table. If that row is lost, one rebuilt from metadata has `carrier_amount` null (cost unknown) and is left out of the margin report. The row is idempotent per (order, service). `kanvas:souk-backfill-order-shipping-details {app_id?}` builds rows from `metadata.shipping` for older orders (only when it has the `quoted_at` checkout writes; checkout drops a `shipping` key the shopper sends without a quote) and keeps the order's creation date, so the report buckets them in the right month.
- **Report.** `shippingMarginReport(from, to)` (`@guardByAdmin`, company scoped) groups by month, carrier, tier, free shipping rule and currency, computing the margin in SQL. Currencies are never summed together. A cancelled order is left out unless its shipment has a `carrier_charge` (the carrier already billed it).
- **One tracking model for every carrier.** `RecordShippingBookingAction` stores the tracking and charge and moves `pending` to `booked`; `RecordShippingEventAction` appends to `order_shipping_events` (append-only) and moves the status only when the carrier code maps to a `ShippingStatusEnum` case. An unmapped code keeps `raw_code` and the current status; a duplicate (same raw code and time) is skipped, so a poller can replay the whole history; an event older than the last mapped one (`order_shipping_events.is_mapped`) is kept with its own status without moving the detail back, and once delivered or returned only another final status moves it. Detail and event writes lock the order or detail row, so overlapping callers cannot duplicate them. If the last DHL event fails to save after the order was closed, the next poll replays it from the stored tracking. An order moved to `delivered` or `returned` by any path closes its shipments (`CloseOrderShipmentsAction`, called by `TransitionOrderStateAction`): that event has `is_mapped` false, so the carrier's own final scan can still correct the date, and it is skipped when the carrier already set that status. The DHL poll therefore records the scans before it moves the order. `ResolveOrderShippingDetailAction` finds the row of a provider or creates it: from `metadata.shipping` when the order was quoted with that provider (so the carrier amount is kept), else a `{provider}:default` row with carrier amount 0. When another carrier was quoted at checkout, its row is written first and the extra row has customer amount 0, so the report counts the shopper's price once. Tookan callbacks with a `job_type` other than delivery (`1`) are ignored: an order has a pickup and a delivery task; an event is dated when its webhook arrived, not when the job ran, so a retried or reordered job never moves the status back. Connectors map their own codes: `DhlTrackingEventEnum::shippingStatus()`, `TookanJobStatusEnum::shippingStatus()`. The DHL custom fields stay until the emails read the row.
- **Booking is one skeleton for every carrier.** `Shipping\Booking\Actions\BookShipmentAction` owns the per-order lock (`{provider}-booking:{uuid}`), the `ready-for-dispatch` re-check, the reservation (the carrier's `bookingStateField()` custom field set to `pending`, the row moved to `booking`), release on a rejection, keep-pending on anything else, the dispatch move and documents that never block it. `Shipping\Booking\Activities\BookShipmentActivity` adds the revert to `from_status` and the owner email; it reverts only while the order is still in the same `ready-for-dispatch` cycle, under the booking lock and with no booking state, so a cancel or another run's reservation is never undone. A carrier implements `Shipping\Booking\Contracts\ShippingCarrier`: `prepare()` validates without calling out, `book()` throws its `exceptionClass()::rejected()` only when nothing was created, and `lookup()` finds a shipment a timed-out booking may have created (null when the carrier cannot), which a pending reservation without a tracking number adopts instead of failing. DHL is `Connectors\Dhl\Booking\DhlShippingCarrier` and Domex `Connectors\Domex\Booking\DomexShippingCarrier`; both read the recipient through `Shipping\DataTransferObject\ShippingRecipient` and store documents through `Shipping\Booking\Actions\AttachShipmentDocumentAction`; the reservation field stays per carrier (`dhl_booking_state`) so in-flight orders keep their state.
- **Tracking polls share one loop.** A carrier's poller extends `App\Console\Commands\Connectors\PollShippingTrackingCommand` (active connections, `overwriteAppService` per app), finds its orders with `Shipping\Tracking\Actions\FindTrackableOrdersAction` (dispatched, quoted with **that** provider in `metadata.shipping.provider`, with a tracking number, shipped in the last 30 days, not in manual review) and hands its mapped events to `ApplyTrackingEventsAction`, which appends the timeline to `order_shipping_events` (`RecordTrackingEventsAction`, which also fills a missing tracking number) and then moves the order on the latest event's order status. Filtering by provider is what lets two carriers poll one company; only DHL also takes orders with no quoted provider (`includeUnquoted`). DHL and Domex use it.
- **GraphQL.** `Order.shipping_details { carrier service tracking_number tracking_url status events }` for admin and storefront; `carrier_amount`, `carrier_charge` and `free_shipping_rule` are `@adminOnlyField`, the cost is never shown to a shopper. `ShippingTier.offers` carries the same `@can` view check as `shippingTierOffers`.
