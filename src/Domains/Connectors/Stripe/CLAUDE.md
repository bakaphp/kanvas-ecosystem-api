# Stripe — Kanvas Ecosystem API

Loads when work touches `src/Domains/Connectors/Stripe/`.

## Which Stripe account

`StripeAccount::resolve($app, $company)` decides it. A company with its own `STRIPE_SECRET_KEY` is its own
Stripe account. Every other company on the app shares the app's account (the app-level key).

## The webhooks

Three receivers, each a separate Stripe endpoint. Stripe caps an account at 16 endpoints, so each is one per
Stripe account, never one per company.

| Receiver | Events | Registered by | Signing secret lives on |
|---|---|---|---|
| `StripePaymentLinkWebhookJob` | `checkout.session.completed`, `invoice.paid` | Stripe setup, or the command below | the receiver's `configuration` |
| `CashierStripeWebhookJob` (app subscriptions) | Cashier's defaults (`config/cashier.php`) | Stripe setup **for the app's own company only**, or the command with `--cashier` | the app setting `stripe_webhook_secret` |
| `StripeOrderPaymentWebhookJob` (Souk checkout, refunds) | `payment_intent.*`, `charge.refunded`, `refund.*`, `checkout.session.expired` | by hand in the Stripe dashboard | the company setting `stripe_webhook_secret` (setup form field) |

- `RegisterStripeWebhookAction` registers the first two; `StripeWebhookEnum` holds what differs between them
  (job, events, API version, which account).
- A payment-link receiver on the app-level key serves every company on it and is flagged
  `stripe_shared_app_account`; the job then takes the company from the record being paid, not the receiver.
- Cashier bills on the app's key, so only the app's own company (`Apps::getAppCompany()`) registers it from
  setup. An active Cashier receiver made by hand is adopted instead of registering a second endpoint, which
  would deliver every event twice.
- Setup still succeeds when Stripe refuses an endpoint (restricted key, 16-endpoint cap). The error is
  reported; run the command once it is fixed.

```bash
# payment-link endpoint; company_id only when the company has its own Stripe key or the app has no main company
php artisan kanvas:stripe-register-payment-link-webhook {app_id} {company_id?}

# the app's Cashier subscription endpoint
php artisan kanvas:stripe-register-payment-link-webhook {app_id} --cashier
```

**Adding an event to an endpoint:** add it to `StripeWebhookEnum::events()`, then re-run the command for
every Stripe account that already has the endpoint. An endpoint keeps the events it was created with until
then. The update is in place, so the signing secret does not change. A receiver with no
`stripe_webhook_endpoint_id` in its configuration was made by hand and has to be edited in the dashboard.

## Stripe receipts (the invoice PDF)

Off by default: Stripe bills its invoicing fee for every invoice it generates.

With the company setting `stripe_invoice_receipts` on, every payment link built by `StripePaymentLinkService`
asks Stripe for an invoice that carries the link's own metadata. On `invoice.paid`,
`AttachStripeInvoiceReceiptAction` downloads the PDF and files it on the first match:

1. `leads_id` + `message_id`: the lead's get-deposit submission (so it shows in the digital jacket).
2. `order_id`, or `snapshot_uuid` for a tax-engine checkout: a `stripe_receipt` file on the Souk order.
3. `invoice_id`: a `stripe_receipt` file on the Scribe invoice.

Rules that are easy to break:

- **One submitted engagement per paid deposit.** `checkout.session.completed` and `invoice.paid` arrive in
  either order. Whichever is first creates the submission and the second adds to it
  (`SubmitStripeDepositAction`, under a lock). A second submission would notify the lead's stakeholders twice,
  and the jacket folder shows only the newest one.
- **The metadata is the only way back to the record.** A new payment-link builder must create through
  `createPaymentLink()` and put the record's id in `metadata`, or its receipts are skipped as "not linked".
- **Only links created after the setting is on produce a receipt.** Links already sent have no Stripe invoice.
- **A tax-engine receipt can arrive before its order exists.** The webhook answers 409 so Stripe redelivers;
  that only works on a receiver that is not `run_async`.
- The PDF is fetched only from an `https` `stripe.com` host, and a Stripe invoice id is filed once per record
  (`stripe_receipt_invoice_ids`).

## Turning receipts on for a company

1. Deploy and run migrations (the `stripe` integration row gets the `invoice_receipts` setup field).
2. Turn on `stripe_invoice_receipts` for the company: the Stripe setup form, or the company setting.
3. A company that was set up before `invoice.paid` existed: run
   `php artisan kanvas:stripe-register-payment-link-webhook {app_id} {company_id?}` so its endpoint starts
   receiving it. A company set up after gets it from setup.
4. For app subscriptions on an app wired before setup registered Cashier: run the command with `--cashier`.

Skipping step 3 fails silently: payments still complete and deposits are still marked submitted, but no
receipt is ever filed because Stripe never sends the event.
