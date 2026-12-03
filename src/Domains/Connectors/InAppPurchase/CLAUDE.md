# In-App Purchase — App Store, Google Play and RevenueCat subscriptions

Loads when work touches `src/Domains/Connectors/InAppPurchase/`. A subscription row
(`subscriptions`, Cashier) is written from five entry points: the purchase mutation for Apple
(`CreateOrderFromAppleReceiptAction`, receipt or StoreKit 2 signed transaction) and Google
(`CreateOrderFromGoogleReceiptAction`), the two store webhooks (`Jobs/Process*SubscriptionWebhookJob`),
and the RevenueCat webhook (`Jobs/ProcessRevenueCatWebhookJob`) for apps that buy through RevenueCat,
which validates the receipt itself. A RevenueCat row has `provider = revenuecat`,
`stripe_id = rc:<app id>:<original_transaction_id>`, `type = revenuecat:<product>`, so `me.currentSubscription`
reads it like any store row. Receivers are created by `kanvas:iap-webhook:setup {app} {company} {user}
[--provider=revenuecat] [--rotate-revenuecat-secret]`.
Earlier fixes landed in one entry point and not the others, which reopened the same bugs. Every rule
below has **one** implementation; a new entry point calls it rather than restating it.

## Invariants

| Rule | Why | Where |
|---|---|---|
| **Apple: a stale transaction writes nothing.** Stale = expires before the stored `ends_at`, or — once a canceled row's access has ended — purchased on or before that `ends_at` (no purchase date counts as stale). | Apple delivers a lineage late and out of order to both the mutation and the webhook. A refund cuts `ends_at` below the period's expiry, so expiry alone would let a retried `DID_RENEW` reopen it. A purchase after the refund still reactivates. | `Services/StaleTransactionGuard` |
| **Who moves `ends_at`.** Apple: a non-stale transaction sets it to its expiry (forward only, by the rule above); a refund/revoke sets it back to the revocation date. Google: always Play's reported expiry, either direction. | Play is the source of truth per token; Apple's notification is not, so it is filtered. | Apple action + job, `GooglePlayBillingService::applyPurchaseState` |
| **Apple preference changes never move `ends_at` and never change status**, except `DID_CHANGE_RENEWAL_STATUS` (off → `canceled`, on → `active`), and only while access has not ended. | A price increase or a declined refund says nothing about the paid period. | `AppleNotificationTypeEnum::toSubscriptionStatus` (null = no change) |
| **Google: the notification is never trusted when Play is reachable**, neither its type nor its product id. The job reads the token's state from Play and picks the line item by the stored `stripe_price`. | RTDN is unauthenticated. | `ProcessGoogleSubscriptionWebhookJob` |
| **Google: status is Play's `subscriptionState`** (`purchases.subscriptionsv2`). Grace period stays `active`, account hold is `past_due`, and a revoked or refunded purchase comes back `expired` with the expiry moved to the revocation. | Play reports the state itself, so nothing is inferred from cancellation fields, which Play also fills when a user only turns off auto-renew. In grace Play is still retrying the payment and has already extended the expiry. | `GooglePlayBillingService::statusOf` |
| **Google: the token must be for the product.** A purchase is accepted only when Play's line items include the requested product. | v2 looks a purchase up by token alone, so Play does not reject a mismatch: a cheaper plan's token would otherwise buy a dearer one. | `GooglePlayBillingService::lineItemOf` |
| **No expiry, no subscription.** A Play state without expiry is refused; an Apple signed transaction without `expiresDate` or of another type is refused; a RevenueCat event or API entry without expiry (e.g. `NON_RENEWING_PURCHASE`) writes nothing. | A null `ends_at` is a subscription that never ends. | `GooglePlayBillingService::expiryOf`, signed flow, `RevenueCatSubscriptionState` |
| **Ownership.** A store id already owned by another user or app is refused, never re-pointed. An orphaned row may be adopted. | `subscriptions.stripe_id` is unique across every app, so the row cannot be shared, and a scoped query would only turn the refusal into a unique-index 500. | `Concerns/FindsStoreSubscription::isOwnedByUserInApp` (called by `findOwnedCashierSubscription` and the RevenueCat job) |
| **Apple bundle check, fail closed** on signed transactions and server notifications: the payload's `bundleId` must equal `APPLE_BUNDLE_ID`; unset means reject. Sandbox is accepted (TestFlight, App Review). | Apple signs every app's payloads with the same chain. | `AppleSignedTransactionVerifier::assertBundle` |
| **Legacy receipts: bundle check when configured.** With `APPLE_BUNDLE_ID` set, the receipt's `bundle_id` must match; unset is accepted and `report()`ed. Switch to `assertBundle` once Sentry stops reporting it. | `verifyReceipt` answers valid for any genuine receipt, and a primary shared secret covers every app on the account. Failing closed would stop every live app's purchases on deploy. | `AppleSignedTransactionVerifier::assertReceiptBundle` |
| **RevenueCat: the event is never trusted when the API is reachable.** With `REVENUECAT_SECRET_KEY` (a **v2** secret key) and `REVENUECAT_PROJECT_ID`, the job reads REST API v2 `GET /v2/projects/{project}/customers/{uuid}/subscriptions` and the event type only says that something changed; a failed call (including the 403 `code 7723` a v1 key gets) throws and writes nothing for that lineage (a transfer writes row by row, so rows already moved stay moved). Without both settings the event's fields are trusted, and an event older than (or the same id as) the last one applied to the lineage is ignored (`config.events[stripe_id]` on the customer row). | RevenueCat retries deliveries and does not order them, but only after a non-2xx answer. The receiver runs synchronously (`run_async = false`, set by the setup command), so a failed call leaves `ProcessWebhookJob::handle` returning null and `ReceiverController` answers `getFailedReturnHttpCode()` (500) and RevenueCat redelivers. An async receiver would ack 200 before the job runs and lose the event. | `ProcessRevenueCatWebhookJob`, `Services/RevenueCatService` |
| **RevenueCat: fail-closed Authorization.** The request's `Authorization` header must equal the app's private `REVENUECAT_WEBHOOK_AUTHORIZATION` setting (`hash_equals`); with the setting unset every request is refused. The secret is `rc_…`, never a `Bearer …` value: the global `RefreshTokenMiddleware` 401s any Bearer header that is not a Kanvas JWT before the receiver runs. | It is the only proof the request came from RevenueCat. It is app-level because a receiver's `configuration` is chosen by any company admin through `createReceiverWebhook`: a secret read from there would let that admin forge events (and subscriptions) for any user of the app. For the same reason the stored call keeps `Authorization` as `[redacted]`: any user of the company reads it through `workflowReceiverHistory`. | `ProcessRevenueCatWebhookJob::authenticateRequest`, `RevenueCatService::webhookAuthorization`, `ProcessWebhookAttemptAction::storedHeaders` |
| **RevenueCat: a lineage belongs to one app.** Every `stripe_id` is `rc:<app id>:…` (`ProcessRevenueCatWebhookJob::lineagePrefix`). | `subscriptions.stripe_id` is unique across every app and a user keeps one uuid in all of them, while RevenueCat projects name things alike (`rc_promo_pro_…` grants, Test Store and sandbox transaction ids). Without the app id the second app's event would hit the first app's row and be refused as another account's purchase. | `ProcessRevenueCatWebhookJob::lineageId` |
| **RevenueCat: the customer is a Kanvas user uuid.** `app_user_id`, `original_app_user_id` and `aliases` are matched by `users.uuid` among the app's users; `$RCAnonymousID…` ids never match. No user → skipped, nothing written. | The app logs RevenueCat in with the user's uuid. | `ProcessRevenueCatWebhookJob::findAppUsers` |
| **RevenueCat status.** Event mode: refund (`CANCELLATION` + `CUSTOMER_SUPPORT`) → `expired`, `ends_at` = refund; billing issue → `active` until the grace period's end, then `past_due`; auto-renew off → `canceled` until expiry; paused → `paused`; otherwise `active`, or `expired` past `ends_at`. API mode (v2, which has no refund date): `gives_access` decides access — one that no longer gives access ends now at the latest (refund, revocation, billing retry); `in_grace_period` stays `active` with `ends_at` extended to the customer's latest active-entitlement expiry; `in_billing_retry` → `past_due`; `paused`/`will_pause` → `paused` (no end date = ends now); `will_not_renew`/`requires_price_increase_consent` → `canceled` until the period end; `trialing` sets `trial_ends_at`. | Same meaning as the Google path (grace keeps access, past_due is the only status Cashier treats as inactive). | `DataTransferObject/RevenueCatSubscriptionState` |
| **RevenueCat v2: matching the lineage.** v2 lists subscriptions by RevenueCat's own `product_id` (`prod…`), so each one's product is read (`GET /v2/projects/{project}/products/{id}` → `store_identifier`, `productId:basePlanId` on Play) and must equal the event's store `product_id`, in the event's `store` and `environment`. Among several, the one whose `store_subscription_identifier` equals the event's `transaction_id`/`original_transaction_id` wins, else the one that gives access with the latest end. `store_subscription_identifier` alone is not the key: it is the *latest* transaction / renewal order and changes on every renewal. | A wrong match would write another lineage's state onto the row. | `RevenueCatService::getSubscriptionState` |
| **RevenueCat promotional grants** (`store = PROMOTIONAL`) have no product in v2 (`product_id: null`): the `promotional` subscription is used, else the customer's latest active-entitlement expiry. A grant with no transaction id gets the lineage `rc:<app id>:promotional:<uuid>:<product>`. | A grant must still produce an active row with its expiry. | `RevenueCatService::promotionalGrantState`, `ProcessRevenueCatWebhookJob::lineageId` |
| **RevenueCat transfer** (the one exception to the ownership rule): every RevenueCat row the `transferred_from` users hold in the app moves to the `transferred_to` user; with the API, only if it lists the product on the new owner. A row ends (`expired`, `ends_at` capped at the transfer time: an earlier end is kept) when the new owner is not a user of the app or the API does not list it. | RevenueCat moves the purchases with the store account and the event names no lineage. | `ProcessRevenueCatWebhookJob::processTransfer` |
| **One purchase at a time.** Find-or-create for a store purchase id runs under `Cache::lock`; the loser gets the winner's order. The RevenueCat job takes the same lock per lineage. | StoreKit 2 delivers one transaction to `purchase()` and `Transaction.updates` at once; RevenueCat retries a delivery it did not see answered. | `CreateOrderFromReceiptActionBase::storePurchaseLock` (used by `withStorePurchaseLock` and the RevenueCat job) |
| **One row shape.** The customer row is keyed by app, company 0, user and provider; a subscription's `type` (`<provider>:<product>`), `stripe_id` and `stripe_price` are set in one place. Status, dates and quantity stay with each store's own rules. | The Apple, Google and RevenueCat paths each wrote it by hand, so a change to it would have landed in one of three. | `Concerns/WritesStoreSubscription` |

Subscriptions use the library's v2 client (`Domain\Purchase\SubscriptionService`). One-time products still go
through the `laravel-purchases` `Product` facade, which sits on the library's deprecated product client;
`Domain\Purchase\ProductService` is its replacement.

Statuses are `Enums/SubscriptionStatusEnum`; providers are `Enums/StoreProviderEnum`. Cashier only treats
`past_due` as inactive — every other status keeps access until `ends_at`, so `ends_at` is the real gate.

## Connecting an app to RevenueCat

Nothing here is specific to one app: every app gets its own receiver, secret and settings.

1. Receiver and secret: `kanvas:iap-webhook:setup {app} {company} {user} --provider=revenuecat` creates the
   receiver with `run_async = false` (and turns an existing async one synchronous), prints the webhook URL and
   stores the `rc_…` secret as the app's private `REVENUECAT_WEBHOOK_AUTHORIZATION` setting, printing it once.
   Without shell access, `setAppSetting` (app key; never `public`, `secret: true` works too) sets
   `REVENUECAT_WEBHOOK_AUTHORIZATION` to an `rc_…` value, and `createReceiverWebhook` needs
   `configuration: { provider: "revenuecat" }`, `run_async: false` (it defaults to true) and the `action_id` of
   `ProcessRevenueCatWebhookJob` (the action row exists once the command has run in that environment).
2. Settings (`setAppSetting`): `REVENUECAT_SECRET_KEY` (v2, `secret: true`) and `REVENUECAT_PROJECT_ID`.
3. RevenueCat dashboard › Integrations › Webhooks: the URL, and the secret as the Authorization header.
   One RevenueCat project feeds one Kanvas app; filter the webhook by environment to keep sandbox out.
4. The mobile app logs RevenueCat in with the Kanvas `user.uuid` before it sells anything: a purchase
   made under an anonymous id is skipped until RevenueCat sends an event that names the uuid.

Only purchases that expire are stored (subscriptions and timed grants). A lifetime or consumable
purchase writes nothing, by the "No expiry, no subscription" rule.

## App settings

| Setting | Needed for |
|---|---|
| `APPLE_BUNDLE_ID` | every Apple path; without it signed transactions and notifications are rejected, and legacy receipts pass unchecked with a Sentry report |
| `APPLE_PAYMENT_SHARED_SECRET` | Apple receipt (StoreKit 1) verification |
| `google-payment-client-config` | Play Developer API service account; without it the Google webhook falls back to trusting the notification |
| `GOOGLE_PLAY_PACKAGE_NAME` | every Play API call |
| `REVENUECAT_SECRET_KEY` | RevenueCat **API v2** secret key (`sk_…`, private setting; v1 keys are refused by v2). Without it, or without `REVENUECAT_PROJECT_ID`, the RevenueCat webhook falls back to trusting the event |
| `REVENUECAT_PROJECT_ID` | RevenueCat project id (`proj…`) for the v2 paths |
| `REVENUECAT_WEBHOOK_AUTHORIZATION` | the `Authorization` value RevenueCat sends (`rc_…`, private setting, written by the setup command or `setAppSetting` with the app key); unset refuses every RevenueCat webhook |
| `IAP_ALLOW_XCODE_STOREKIT_TESTING` | local and factory test apps only: accepts Xcode-signed StoreKit transactions. Never on a production app |
