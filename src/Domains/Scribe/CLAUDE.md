# Scribe — Kanvas Accounting Domain

**Scribe = the bookkeeping / accounting domain.** Namespace `Kanvas\Scribe\`, DB connection `accounting`.

The name follows the Kanvas convention of evocative one-word domain names that capture the essence of what the domain does:
- **Guild** (CRM — band of allies / trade association)
- **Souk** (commerce — marketplace)
- **NervousSystem** (agent runtime — body's signaling network)
- **Scribe** (accounting — ancient record-keeper of value and obligation)

A scribe historically recorded debts owed, grain stored, taxes due. That's exactly what this domain does: GL spine + sub-ledgers + master data + per-tenant Chart of Accounts, mirrored from the canonical accounting model used by QBO / NetSuite / Xero.

**The CFO agent is NOT named Scribe.** Scribe holds the books; the CFO agent reads from them and advises. The split between data layer (Scribe) and intelligence layer (NervousSystem CFO agent) is intentional — same pattern as Guild data vs Intelligence agents.

## Canonical reference

Full architecture + schema + phase plan + worked examples lives at:

- [`docs/accounting/cfo-agent-plan.md`](../../../docs/accounting/cfo-agent-plan.md) — the single load-bearing doc. **Always read this before touching anything in `src/Domains/Scribe/`.** Covers domain model (GL spine + sub-ledgers + master data), cross-domain integration (Guild for Customer/Vendor, Souk for Payment morph, Stripe via Connectors), table schemas, JE composer pattern, every state machine, every invariant, and the Cut B execution slice.

Key sections you'll touch most:
- **§3 + §3.5** — folder layout + canonical accounting model + sub-ledger → GL auto-posting rule
- **§4.1–4.7** — cross-domain integration (Guild Billable/Payee interfaces in `Baka\Contracts\`, Souk.Payments polymorphic reuse, Stripe lives ONLY in `Connectors/Stripe/`)
- **§5** — every table schema with column-level detail
- **§6.0** — Cut B PR sequence (PR -1 through PR 8)
- **§7** — GL invariants (JE balance, account-currency match, period-close gate, etc.) — these are non-negotiable
- **§10 + §11** — worked examples for every sub-ledger flow

## Naming conventions specific to this tree

- **Models** all extend `Kanvas\Scribe\Models\BaseModel` which sets `protected $connection = 'accounting'`.
- **DB tables** all live in the `accounting` schema and follow `accounting.{plural_entity_name}` naming (e.g., `accounting.invoices`, `accounting.journal_entries`, `accounting.invoice_payment_allocations`).
- **Migrations** land in `database/migrations/Scribe/` (the folder name follows the domain namespace, not the DB name).
- **GraphQL schemas** land in `graphql/schemas/Scribe/` per the convention enforced by `graphql/schemas/CLAUDE.md`.
- **JE composer services** are per-sub-ledger: `InvoiceJournalEntryComposer`, `BillJournalEntryComposer`, `ExpenseJournalEntryComposer`, etc. They live in their sub-ledger folder (`Scribe/Invoices/Services/`, `Scribe/Bills/Services/`, etc.). Every sub-ledger Action that creates/issues/voids/refunds a transaction calls `PostJournalEntryAction($composer->compose($entity))` at the end. No exceptions — enforced by coverage test.
- **Shared pieces a new document reuses, never copies:** search is `Concerns\IsSearchableDocument` with two
  hooks, `searchIndexSlug()` (the index name) and `searchQueryBy()`; the tenant scope itself is the platform's
  `Kanvas\Search\Concerns\SearchesWithinTenant`, location-aware like the list queries; a priced line DTO
  uses `Support\Concerns\HasLineAmounts` and its header totals are `DocumentTotals::ofLines()`; a PDF service
  prints and files its document through `Documents\Concerns\AttachesRenderedPdf` (`render()`, `fileName()`,
  `pdfDocument()`, a `FIELD_NAME` constant); a bill's vendor snapshot is `Bills\Actions\Concerns\FreezesVendorSnapshot`
  and an invoice's is `FreezesBillableSnapshot`; a report row is `ReportLineItem::forAccount()`. A resolver gets
  app, user and company from `ResolvesActingContext`, never from `app(Apps::class)` / `auth()->user()`, and a
  payment input's method, day, bank account and proof file from `App\GraphQL\Scribe\Concerns\ReadsPaymentInput`
  (the bank account and the file are looked up in the caller's company, never passed on as a bare id). An amount
  is checked against a balance or a credit with `Money::exceeds()`, the one place the stored-scale tolerance lives.
- **State machines** are per-entity (`InvoiceStateMachine`, `BillStateMachine`, `ExpenseStateMachine`) and gate every status transition. Direct `$invoice->document_status = 'paid'; save()` is banned via observer.
- **Two-axis status**: every transaction has a `document_status` (the document state — draft/issued/sent/paid/voided) AND a `collection_state` (the collections lens — current/overdue/disputed/uncollectible) for AR/AP entities. Computed separately, refreshed by the daily aging job.

## Conventions specific to GL invariants

These are the rules that keep the books coherent. Read §7 of the plan doc for the full list — the headline ones:

1. **Every sub-ledger Action posts a balanced JE** via `PostJournalEntryAction`. `SUM(debit_base) == SUM(credit_base)` per JE — validator + observer enforce.
2. **System accounts are undeletable.** AR, AP, Cash, Sales Tax Payable, Retained Earnings, Due to Employees — marked `is_system=true` on `accounts`. Delete attempts throw.
3. **Period close gates posting.** `PostJournalEntryAction` checks `fiscal_period.status='open'` for the posted_at date. Soft-closed requires `accounting.post_to_closed_period` Bouncer ability. Hard-closed rejects.
4. **Externally-imported JEs are authoritative.** When QBO/NetSuite/Xero ship their own JournalEntry rows, the connector uses `CreateOrUpdateJournalEntryFromExternalAction` directly — never re-derives from sub-ledger Actions. The source's GL is the truth.
5. **Every JE line posts to an account of its own company, in a currency the account takes.** `PostJournalEntryAction` checks both for every sub-ledger. An account kept in the ledger's currency (`AccountResolverService::ledgerCurrency()`, the currency the chart was seeded with) takes a document in any currency, since the base amounts carry its value; an account kept in another currency (a foreign-currency bank account) only takes lines in that currency.
6. **Billable + Vendor snapshots are immutable post-issue.** Customer renames/address changes don't propagate to historical invoices — the snapshot fields freeze at Issue. `AmendInvoiceAction` is the only post-issue mutator and emits an `accounting.invoice.amended` diff event.
7. **Reversals preserve history.** Payment reversals flip `invoice_payment_allocations.status='reversed'` — never row-delete. JE reversals are mirror JEs (`is_reversal_of` set), never row-edit.
8. **Money precision: `DECIMAL(18,4)`. FX precision: `DECIMAL(20,10)`.** Half-up rounding at display only — stored values keep full 4-decimal precision.
9. **A document is posted, received or paid on its locked row.** Issue and receive post nothing when the copy in hand is older than the row (`lockedStatusIsUnchanged()`), and a payment is checked against the balance under the document's row lock (`LocksDocumentRow`), so a retry, a double click or two requests never post twice or pay past the balance. Recomputing what a document has paid (`PayableMarkAsPaidExecutorService`) takes the same lock before it sums: the sum and the save are two statements, and a payment committed between them would be overwritten. Editing a draft follows the same rule: `UpdateInvoiceAction` and `UpdateBillAction` refuse a copy whose row was issued or received meanwhile.
10. **A payment never pays more than it is worth.** One recorded elsewhere (a bank match, a provider webhook) and allocated to several documents is capped at its own amount, in the ledger currency, across invoices and bills together, only pays documents of its company, and settles nothing once reversed or failed (`GuardsPaymentAllocation`). A payment only settles documents of its direction: money received settles invoices, money paid out settles bills. Its entry debits or credits the ledger account of the bank it names; the cash sub-type is only the fallback.
11. **The `accounting` connection runs at READ COMMITTED** (`config/database.php`, `DB_ACCOUNTING_ISOLATION_LEVEL`). Every guard here is a row lock followed by reads, and under MySQL's default a read inside a caller's transaction answers from the snapshot that transaction took at its first read: the lock is held and the data is still stale. Reading committed rows on every statement is what makes a lock enough, and gap locks are left to foreign-key and duplicate-key checks. It does not make two statements one: a read followed by a write still needs the row lock. Do not rely on a repeatable snapshot inside a Scribe transaction, and never guard with a locking read over an index range.
12. **Money is computed and printed through `Baka\Support\Money`** (`of()`, `sum()`, `stored()`, `toBase()`, `format()`); and every other number through `Baka\Support\Number` (Laravel's `Number` plus ours: `format()` for one shown to a person, `withoutTrailingZeros()` for a quantity with no separators). No `round()`, float sums or bare `number_format()` on an amount in new code. The exception is `number_format($x, 2, '.', '')` in `Banking/` and `SowConsistencyService`: those strings are compared or hashed (a statement line's dedup key), so their bytes must not change.
13. **An imported invoice's paid amount is dated.** Its payments stay in the source system, so `ImportInvoiceFromExternalAction` notes each amount that system reports with its day (`Invoice::recordExternalPaid()`, `metadata.external_paid_history`); what the invoice already had paid before its first note is kept undated and counts as paid on every day. A past-day aging reads that history, not today's paid amount, and a refund that reopens the invoice clears `paid_at`.
14. **No amount is booked at an assumed rate.** A document in another currency than the ledger needs the published rate (`FxRateService::conversionRate()`, the pair or its inverse); without one the action refuses. Recurring invoices follow it too.

## Cross-domain rules (the easiest ones to violate)

- **Customers + Vendors live in Guild** (`Guild.Organizations.Organization` + `Guild.Customers.People`). Both implement `Baka\Contracts\BillableInterface` + `Baka\Contracts\PayeeInterface`. Scribe consumes only the interfaces — no Scribe-naming inside Guild.
- **An organization's tax id is the `organizations.tax_id` column** (+ `tax_id_type`, `TaxIdTypeEnum`, Stripe-style
  codes, inferred on save from the company's country when not given), one country-neutral id: RNC, NIT, RUC, RFC, EIN.
  Never read or write the old `tax_id` / `rnc` / `ein` custom fields; `guild:backfill-organization-tax-id` copied them once.
- **Payments live in Souk** (`Souk.Payments` polymorphic via `payable_type`/`payable_id`). Scribe's `Invoice` and `Bill` implement `Baka\Contracts\PayableInterface` (extracted in PR -1). `accounting.invoice_payment_allocations` maps one Souk payment to N invoices/bills.
- **Stripe lives in `Connectors/Stripe/`, ALWAYS.** No in-Scribe Stripe handlers, period. When Scribe needs Stripe (tenant AR via Stripe Billing), the work goes in `Connectors/Stripe/` and calls Scribe's public `*FromExternal` Actions.
- **Items (`accounting.items`) live in Scribe** with a nullable `inventory_variant_id` FK to `inventory.variants.id`. Variant — not Product, because you sell the variant. Pure-service items have `inventory_variant_id=NULL`. Each domain owns its own fields; no auto-sync in either direction except one-time creation observers.
- **Document PDFs live in `Scribe/Documents/`.** `DocumentPdfService` renders an Invoice **or** a Quote
  from the `scribe-invoice` / `scribe-quote` Twig row (company, then app, then platform; same lookup as
  `scribe-ecf-invoice` and `scribe-sow`), falling back to the one packaged layout
  (`resources/views/pdf/scribe-document.twig`), and attaches the file to the document (`invoice_pdf` /
  `quote_pdf` field names). `ScribeDocumentTemplateSeeder::forApp($appsId)` writes both rows for an app so
  the tenant edits them in the template UI; the two names share one file so an invoice restyle never
  touches quotes. `Scribe\Documents\Enums\ConfigurationEnum::{INVOICE,QUOTE}_PDF_TEMPLATE` naming any
  other stored template wins over the rows.
  Both layouts take the company block (logo, address, contact) from `DocumentIssuerBlock`, which the payment
  receipt layout shares too.
  One service, not two: the documents differ only in title, number field, due-vs-valid-until and
  amount-paid, and two layouts would drift. **Rendering is not sending.** Sending lives in
  `Scribe/Delivery/`: a document reaches a customer only as an ActionEngine engagement on the document
  itself (`view-invoice`, `view-quote`, `sign-sow`; aliases `scribe_invoice` / `scribe_quote`), through
  `SendInvoiceAction` / `SendQuoteAction(deliverTo:)` → `SendDocumentEngagementAction`, whose engagement
  step is `OpenDocumentEngagementAction` — the same one `get_document_link` uses, so a hand-shared link and
  a later send are one engagement. A draft quote has no engagement and no customer page: `get_document_link`
  answers one with its quote and SOW PDFs (`DocumentFilesService::forDraftReview`), for the person who approves
  it before it is sent. Recipients come from `BillingContactResolverService` (named person →
  quote contact → every person linked to the customer with the `billing-contact` people tag → billing
  email); naming a person tags and links them. Never the old `billing_contact_people_id` custom field
  (`scribe:migrate-billing-contacts` moved it once). An agent reaches a customer with an invoice, quote or SOW only
  through `send_invoice` / `send_quote` (a tracked engagement: opens, signatures, payments on record). The AP and AR
  agents hold `send_person_email` for plain correspondence (a vendor statement request, a customer's question) only
  while a real person is asking (`personAsking()`, both read inbound email); it cannot attach a file, and the only
  document reference it can carry is the `get_document_link` engagement link, so a document never leaves untracked.
  Never grant them a WhatsApp or attachment-capable send. A customer-facing agent (Sales on WhatsApp) quotes only
  through `create_customer_quote` (`CreatePersonQuoteAction`): the customer is the person the conversation is with,
  billed through their organization or one created under their name (`EnsurePersonOrganizationAction`, never a
  namesake's), every price is the catalog's default-channel price, and what comes back is the tracked quote link
  for the agent to pass on, never a PDF. It is granted per agent from the catalog, never added to a baseline; don't
  grant a customer-facing agent `create_quote` (a customer name and a free price) or `find_quote` (any quote in the
  company by its number).
  A person may still generate the PDF and send it by hand. Never use an e-CF or bank provider's own email (untracked). An e-CF invoice is not sent before
  DGII accepted it. The public page renders `Engagement.document_page` (`toTemplateData()`), never the
  row; the engagement's `message.data` also carries `document_number`, `name` and `html` (`DocumentHtmlService`:
  the string the PDF is printed from, the SOW layout for `sign-sow`, the legal e-CF representation once DGII
  accepted and no `html` before), rewritten on every open so a reused link shows the document as it is now;
  `html` is for display, the actions (accept, sign, pay, QR) stay on `document_page`; customer answers come back through `respondToDocumentEngagement` → `RecordDocumentResponseAction`
  (accept = `AcceptQuoteAction`, decline = `RejectQuoteAction`), and paid closes the thread from
  `MarkInvoicePaidAction`. Dunning is the follow-up engine's Invoice executor
  (`Intelligence/FollowUp/Actions/FollowUpInvoiceAction`, company setting `scribe_dunning_schedule`).
  Per tenant: `scribe:setup-document-actions {app_id} {company_id?}`. Links shorten through the
  company's short.io integration, else the app's; the page base URL is the company's
  `link_page_base_url`, else the app's `NEW_ACTION_PAGE_V4` (`ShortIoConfigurationService`).
- **A payment receipt is the document for money received, one per confirmed customer payment.**
  `CreatePaymentReceiptAction` (`Scribe/PaymentReceipts/`) numbers it from the company's own `payment_receipt`
  sequence (7 digits by default) and freezes the invoices the payment covered; asking again for the same payment
  returns the same receipt. Only a `cleared` inbound payment applied to invoices gets one. The one-page Spanish
  PDF is the `scribe-payment-receipt` Twig row (packaged fallback `resources/views/pdf/scribe-payment-receipt.twig`),
  labelled `RD$` / `US$` by currency, and the amount in words names it (`pesos` / `dólares`). The breakdown starts
  with the receiving bank (`receiving_bank`, required: the input, else the payment's bank account institution,
  else the issue is refused so the agent asks; BHD is the usual one), then the form of payment, then the number
  labelled by form (`Número de referencia` for a transfer or card, `Cheque No.` for a cheque, none for cash).
  A bank transfer (wire or ACH) also needs `transfer_scope` (`national` / `international`, else the issue is
  refused so the agent asks) and prints as `Transferencia nacional` / `Transferencia internacional`; the date
  line is always there, the cheque or transfer date when given, else the payment's date.
  Per company: the name under "Recibido por" is the setting `payment-receipt-received-by`, overridden per receipt
  by `received_by` (the agent asks who is receiving); the signature and seal are company files named
  `payment_receipt_signature` and `payment_receipt_seal`; the admin mutation `configureScribePaymentReceipt` sets all three in one call (a field
  left out stays, an empty name clears it) and `scribePaymentReceiptSettings` reads them. The AR agent's `generate_payment_receipt` issues it right after
  `apply_ar_payment`; a person issues it with `issueScribePaymentReceipt(payment_id)`. Both go through
  `CreatePaymentReceiptAction` + `PaymentReceiptPdfService::existingOrGenerate()`, so a second ask returns the same
  receipt and PDF. GraphQL reads it as `ScribePaymentReceipt` (`scribePaymentReceipts`, `ScribePayment.receipt`, the
  PDF in `files` as `payment_receipt_pdf`). Not the same file as the payer's proof (transfer slip, cheque photo),
  which is attached to the payment as `Payment::PROOF_FILE` (`receipt`) by `proof_filesystem_id` on
  `ScribeAllocatePaymentInput`, for invoices and bills alike. A receipt reaches the customer as a plain emailed
  PDF (`SendPaymentReceiptAction`: `sendScribePaymentReceipt`, or the AR agent's `send_payment_receipt` while a
  person is asking and only to addresses on file for the customer), never automatically; it defaults to the
  customer's billing contacts and records `sent_at` / `sent_to`. That is a deliberate, temporary exception to the
  engagement-only rule (Max, 2026-12-01). `DocumentPdfMailerService` is the one PDF mailer, shared with
  `SendPurchaseOrderAction`. A receipt of a payment with withholdings keeps `withheld` / `written_off` per
  invoice and prints the withheld total, since the sum received is the net.
- **One customer payment settles an invoice with money and with what is not money, in one journal entry.**
  `AllocateInvoicePaymentAction` takes `adjustments` (`PaymentAdjustment::writeOff()` / `::withholding()`): each
  becomes its own allocation row with the payment's id and `source_type` `write_off` / `withholding`, which
  never counts against what the payment is worth (`AllocationSourceTypeEnum::isNonCash()`,
  `GuardsPaymentAllocation`). A write-off is capped by the company setting `scribe-payment-write-off-limit`
  (ledger currency, 1.00 when unset) and posts to bank fees, discounts or bad debt by its reason. Tax a customer
  withheld posts to `Sales Tax Withheld by Customers` (1620) / `Income Tax Withheld by Customers` (1630), assets
  seeded in every chart (`kanvas-scribe:backfill-chart-accounts` for companies set up before them); the payment
  is the net and the invoice closes on the gross. The types are country-neutral: in the DR they are the ITBIS
  and ISR retentions.
- **Money beyond an invoice, or before one, is the customer's credit, and the payment row is the credit.**
  `keepExcessAsCredit` books the excess to `Customer Overpayments`; `RecordCustomerPrepaymentAction` books money
  with no invoice to `Customer Prepayments`. The payment's `metadata.customer_credit` names the customer and the
  account (`CustomerCreditService`, which also answers what is left: worth minus cash allocations minus
  refunds, 0 unless the payment is cleared). `ApplyCustomerCreditAction` pays a later invoice of the same
  customer and currency with it (Dr the liability, Cr AR, an `overpayment` / `prepayment` allocation under the
  credit's payment id); `RefundCustomerCreditAction` returns it as an outbound payment. Without the flag an
  overpayment is still refused. Two guards: `metadata.customer_credit` and `metadata.refund_of_payment_id` are
  written only by these actions, and a payment's metadata can arrive from a caller, so every action that takes
  caller metadata passes it through `CustomerCreditService::withoutReservedKeys()` (a forged key would invent a
  credit, or have a reversal hand credit to another company's payment); and an imported invoice (`origin`
  external) takes neither an overpayment nor a credit, because it posts no entry here and the liability would
  move with nothing booked behind it.
- **A foreign invoice's exchange difference is booked when it is paid.** AR clears at the invoice's rate, the
  money is valued at the payment day's rate (given, else published, else the invoice's own and no difference),
  and the gap goes to `Realized FX Gain/Loss` as a line in the ledger's currency. Only for money recorded by the
  allocation itself; a payment recorded elsewhere keeps its own rate.
- **A payment is taken back only through `ReversePaymentAction`** (`reverseScribePayment`, the agents'
  `reverse_payment` while a person is asking). It mirrors every entry posted under the payment's id and flips
  every active allocation carrying it, write-off, withholding and credit applications included (credit notes
  stay), reopens the documents through `ReopensPaidInvoice`, and voids the receipt (`voided_at`, `void_reason`;
  the number is never reused, a void receipt is not sent). A credit with a refund is refused until the refund is
  reversed. Lock order there is payment, then documents by id.
- **The AR agent records all of it too.** `apply_ar_payment` takes `sales_tax_withheld`, `income_tax_withheld`,
  `write_off_amount` (+ `write_off_reason`) and `keep_excess_as_credit`; `amount` is always the money that
  arrived. Money on account has its own tools, named so the model does not confuse it with the credit LIMIT
  (`check_customer_credit`): `list_customer_money_on_account`, `apply_customer_money_on_account`,
  `record_customer_prepayment`, and `refund_customer_money_on_account`, which loads only while a person is
  asking because it records money going out. A refusal with a reason (`ValidationException`) reaches the model as
  a failed result with the message, never as an exception.
- **A company's SOW layouts are named versions with a switchable default.** Company-level template rows
  `scribe-sow-{version}` (`CompanySowTemplateService`), the default a pointer in the company setting
  `scribe_sow_default_template` (none = the app's stock `scribe-sow`), so switching never overwrites a layout. The AR
  agent edits them (`get_sow_template`, `save_sow_template`, `set_default_sow_template`; the writes only while a person
  is asking). `RecordQuoteSowAction` freezes the version into the SOW payload (`template`), so a SOW renders the layout
  it was written with on the PDF and the `sign-sow` page whatever the default becomes, and the signature hash covers
  it. `SaveCompanySowTemplateAction` test-renders before saving and refuses scripts and remote assets, which the
  signing page's sandboxed iframe would block.
- **Every primary document exposes `files`.** Bill, Invoice, Quote, Expense, SalesReceipt and Payment all
  carry Kanvas Filesystem attachments (the source invoice PDF an AP/AR agent was handed, a rendered
  `invoice_pdf` / `quote_pdf`, a receipt, a remittance) and all expose them as `files: [Filesystem!]!
  @cacheRedis @paginate(builder: FilesystemQuery@getFileByGraphType)`. Third-party files are **never**
  stashed as a custom-field URL — that was the pre-2026-09 shape and only `ApprovalCustomFieldEnum`'s
  two legacy cases still read it. Wiring a new document for files means all four of: `HasLightHouseCache`
  on the model, `getGraphTypeName()` returning the GraphQL type name, `#[ObservedBy([ClearsLightHouseCacheObserver::class])]`
  (one shared observer for the whole domain — do not add a per-model copy), and the schema field. Miss the
  trait and `@cacheRedis` serves the pre-upload payload forever. Guarded by
  `ScribeGraphQLSurfaceTest::test_every_scribe_document_exposing_files_is_wired_for_cache_invalidation`.
  `JournalEntry` is deliberately out — it extends `EloquentModel` directly, not the Scribe `BaseModel`,
  so it has no `HasFilesystemTrait`; `BankTransaction` has no GraphQL type at all yet.
- **A purchase order is either mirrored from an ERP or issued by the company.** The mirror (`source` not `kanvas`,
  `document_status` null) stays read-only reference data for bill matching. An order the company issues has
  `source = kanvas`, a `document_status` (`PurchaseOrderStatusEnum`, gated by `PurchaseOrderStateMachineService`:
  draft → pending_approval/approved → sent → partially_received → received, cancelled only before goods arrive) and a
  number from its own `purchase_order` sequence (`PO-` prefix). `Create/Update/CancelPurchaseOrderAction` only touch
  orders where `isIssuedByCompany()`; editing is draft-only and writes only the fields it was sent (the DTO's
  `changed`), so a notes-only edit never rewrites lines; lines, when sent, replace the lines as a whole. An order can
  be bought for a customer sale: `sales_order_id` on create, or on an edit while the draft has no sale yet; once set
  it is never changed or cleared. Only an open sale is bought for (`SalesOrderStatusEnum::canBeBoughtFor()`:
  received, confirmed or accepted; a returned one waits for Commercial), on create, when a sale is attached and
  whenever an edit replaces the lines of an order that has a sale. Per line, `sales_order_line_id` must be a line of
  that sale. One sale can have several orders, for example one per vendor (`SalesOrder::purchaseOrders()`). Known
  gap: nothing adds up what the orders together buy against what a sale line asks for, so they can order more than
  the sale. The AP agent drives them with `create_purchase_order`, `update_purchase_order` and `cancel_purchase_order`; GraphQL is
  `createScribePurchaseOrder`, `updateScribePurchaseOrder` and `cancelScribePurchaseOrder`. Approval runs on the
  generic approvals engine: `SubmitPurchaseOrderForApprovalAction` opens an `approve_purchase_order` request with the
  vendor's approvers (it refuses when the company has no policy, which `SeedScribeApprovalPoliciesAction` now seeds
  with `ApprovePurchaseOrderHandler`: approving moves the order to approved, rejecting back to draft, and an expired
  request returns it to draft; the reason goes to `internal_notes` (`PurchaseOrder::returnToDraft()`), never to
  `notes`, which prints on the vendor's PDF). These actions lock the order row like the others. `SendPurchaseOrderAction` renders the PDF (`PurchaseOrderPdfService`, the
  `scribe-purchase-order` Twig row with a packaged fallback), emails it to the given addresses through the company's
  SMTP settings, and only then marks the order sent; a sent order can be sent again. The AP agent holds
  `send_purchase_order` only while a person is asking, like its other tools that act on an inbound email's word,
  and the tool sends only to the email on file of a person linked to the order's vendor (or an admin-allowed
  domain): one address outside that refuses the whole send. The GraphQL mutation takes the addresses a user types. Tools
  `submit_purchase_order_for_approval`, `send_purchase_order` and `generate_purchase_order_pdf` (approving is the
  existing `approve_pending_item`); GraphQL `submitScribePurchaseOrderForApproval`, `approveScribePurchaseOrder`,
  `rejectScribePurchaseOrder`, `sendScribePurchaseOrder` and `generateScribePurchaseOrderPdf`. Receiving:
  `ReceivePurchaseOrderAction` records what arrived per order line on a `GR-` receipt (its own `goods_receipt`
  sequence), keeps each line's received and open quantities, and moves a sent order to partially received and then
  received; more than the open quantity is refused, within the company's
  over-receipt tolerance. A receipt also keeps who took the goods in
  (`received_by`, a name, not a user: `users_id` is whoever recorded it) and, per line, what was open before
  (`expected_qty`, so `difference_qty` is negative for a short delivery and positive for an over-receipt), how much
  arrived damaged (`damaged_qty`, never above the quantity) and a note. The signed receipt is a Filesystem file on the
  receipt, listed by `scribePurchaseOrderReceipts`. `PurchaseOrderMatchService` is the three-way match of a
  vendor bill with the order and what was received: same vendor and currency, every bill line on the order (paired by
  SKU, else description), none billing more than was received, and unit prices within
  the company's price tolerance. Both tolerances live on the company's purchase order policy (`PurchaseOrderPolicy`, setting `scribe_purchase_order_policy`, 0 = none; a company that never set the policy falls back to the old `scribe-po-over-receipt-tolerance-percent` / `scribe-po-price-tolerance-percent` settings), read with `PurchaseOrderPolicy::forCompany()` and changed by `configureScribePurchaseOrderPolicy` (admin only; a field left out keeps its value); `scribePurchaseOrderPolicy` reads it. The policy also holds the approval levels: each is one approval step after the vendor's approver, asked of orders whose total reaches `from_amount` in `approval_currency` (the role named, else the company owner). `ConfigurePurchaseOrderPolicyAction` validates them and `SyncPurchaseOrderApprovalStepsAction` rewrites the `approve_purchase_order` policy's steps after the first, each with `when payload.approval_tier >= n`; `SubmitPurchaseOrderForApprovalAction` freezes `approval_tier` in the request payload (an order in another currency gets every level, the strict side, until currencies are converted). `creator_cannot_approve` makes the shared `ApproveAction` refuse the order's own creator (through `RestrictsApproversInterface`, so the mutation, the agent tool and `approve()` all obey it). Level amounts are kept as exact four-decimal strings and compared with `Money`; saving the levels and submitting an order run under one lock (`PurchaseOrderPolicy::whileLevelsAreStable`), so an order never pairs a tier with steps from another version. New purchasing rules join this policy section by section. It lists every discrepancy; `LinkBillToPurchaseOrderAction` links the bill
  (`bills.purchase_order_id`) only on a clean match, and a bill created or edited with `purchase_order_id` keeps the link only while it still matches (`KeepsPurchaseOrderLinkMatched`: a link that does not match is dropped with a staff note, an ERP-mirrored order keeps its link). One product on several order lines is matched as one quantity, grouped by the order line's own SKU (else description) so a bill naming it both ways draws on the same receipts, and units are billed at a price only as far as units arrived at that price, each received unit counted once even when the price tolerance lets two billed prices agree with it (billed units are placed cheapest first on the cheapest receipts their price agrees with). Quantities and prices are compared as exact decimals (`Baka\Support\Money::of()`), never as floats with an epsilon. What the other bills linked to the order already bill counts against what was received, so
  the same goods are not billed twice. Receiving and linking run under the order's row lock. The AP agent holds
  `receive_purchase_order` only while a person is asking: a receipt is what a bill is matched against, so a vendor's
  own email saying the goods arrived must not record one.
  Tools `receive_purchase_order` and `match_bill_to_purchase_order` (`find_purchase_order` now lists the receipts);
  GraphQL `receiveScribePurchaseOrder`, `matchScribeBillToPurchaseOrder` and `linkScribeBillToPurchaseOrder`.
- **A sales order is what a customer committed to buy, and it passes two gates before anything ships.** It is the
  customer's own purchase order (`customer_po`) or our proforma returned signed and stamped (`signed_proforma`, which
  takes its lines, currency and number from the quote). `RegisterCustomerPoAction` numbers it from its own `sales_order`
  sequence (`SO-`) as `received`; `ReviewSalesOrderAction` compares it with its quote (lines matched by position: the product by SKU, else by
  description, then quantity and price) and the agreed terms, and every difference stays open until `ResolveSalesOrderDifferenceAction` records how it was clarified.
  Gate 1, `ConfirmSalesOrderAction`: a review with no open difference, a valid commitment
  (`SalesOrderValidityService`: an authorized signer, plus stamp and date, matching legal identity and initialed pages
  for a signed proforma) and Operations' word that it is feasible. Gate 2: `AcceptSalesOrderAction` with firm etd and
  eta, or `ReturnSalesOrderAction` with a reason, which goes back to Commercial (editing a returned order puts it back
  to `received` and voids the review; an edit can also attach the quote, which has to be the customer's own). An
  action is refused on an order already in its target state (`SalesOrderStateMachineService::assertTransition`), so
  nothing is accepted, shipped or delivered twice. Every order action re-reads the order under its row lock first
  (`LocksDocumentRow`), so a copy loaded before another request moved the order is judged on what the order is now,
  and an edit writes only the fields it was sent. The re-read is the locking read itself (a plain `refresh()` answers
  from the transaction's snapshot, which can be older than the lock), and an action that depends on a second row
  locks it too, order first and then invoice, before it reads anything else. Never guard with a locking read over an
  index range instead: it gap-locks and deadlocks parallel writers. Cancel works until it ships. Shipping:
  `CheckShippingDocumentsAction` cross-checks the order, the commercial invoice, the packing list and the draft bill of
  lading (`ShippingDocumentsCheckService`, lines by position and by product; the invoice has to be a commercial invoice no
  other order uses, and a different currency is a difference) and stores its differences in `documents_check` with
  the invoice's fingerprint (customer, document type, currency, total and lines), resolved
  with `ResolveSalesOrderDifferenceAction` and `DifferenceSourceEnum::DOCUMENTS`; `RecordShipmentAction` needs that
  check with nothing open, the invoice unchanged since it (an edited invoice is checked again), the invoice issued
  and the order's `payment_terms_days`. Goods ship against a final invoice: the check may run on a draft while it is
  being corrected, but a draft is refused at the bill of lading, and from then on the invoice is frozen like any
  issued invoice (`UpdateInvoiceAction` refuses it; a correction is a credit or debit note). The shipment locks the
  invoice row before it reads it, ships the order, and moves the chosen invoice's due
  date to the BL date plus the term (`SetInvoiceDueFromBlAction`, always an `AmendInvoiceAction` so the change is on the ledger with the BL as its
  reason; an invoice paid before departure keeps its date, a voided one refuses the shipment). The documents package is due the earlier of 3 business days after the BL and 5 days before
  the arrival. `ConfirmDeliveryAction` takes the proof-of-delivery reference and a date not before the bill
  of lading, and `CloseSalesOrderAction` needs the
  invoice paid. `SalesOrderCollectionPlanService` lists the follow-up days from the BL date (30, 40, 45, the due step,
  55, 65, 80). The AR agent drives it with `register_customer_po`, `update_customer_order`, `review_customer_po`,
  `resolve_po_difference`,
  `confirm_customer_order`, `answer_customer_order`, `cancel_customer_order`, `find_customer_order`,
  `list_customer_orders`, `check_shipping_documents`, `record_shipment`, `mark_documents_package_sent`,
  `confirm_delivery`, `close_customer_order` and `get_collection_plan`; GraphQL is `registerScribeCustomerPo` and the
  matching update, review, resolve, confirm, accept, return, cancel, check-documents, record-shipment, package-sent,
  delivery and close mutations. Credit: a customer's limit is two organization settings
  (`scribe-credit-limit-amount` and `-currency`, `CreditConfigurationEnum`; none means no limit is checked) and the
  company setting `scribe-credit-hold-days` (80 by default). The hold counts from day 0 of the payment term (the bill
  of lading date, or the invoice date without one) and only for an invoice already overdue (`firstHoldDay`: the hold days, never before the term plus one, so a
  120-day term holds from day 121); the collection plan reads the same rule, so the day it names is the day the
  gates start refusing. `CustomerCreditService` adds the open
  invoices and the confirmed, accepted, shipped or delivered orders whose amount no invoice carries yet (none, a
  draft or a voided one), converted to the limit's currency with the published FX rates; a missing rate refuses the
  decision instead of guessing. Gate 1 (`ConfirmSalesOrderAction`) refuses a
  customer on hold or an order that does not fit what is left, and the confirmations of one customer run one at a
  time (`oneDecisionAtATime`), so two orders never both take the same remaining credit; gate 3 (`ReleaseDocumentsAction`, the original BL or
  telex release) refuses overdue invoices, a limit exceeded or a hold. Releasing is recorded but does not block the
  delivery. Margin checks are not in. `OrderKpiService` computes the order-to-cash indicators from the order
  timestamps (acceptance in 72 hours, where an order still unanswered past them counts against it, returns, right first time, shipping, documents package, perfect delivery,
  collection in the term and average days); the 4-hour hand-off is not measured because it has no event of its own.
  Tools `set_customer_credit_limit`, `check_customer_credit`, `release_shipping_documents` and `order_kpis`; GraphQL
  `setScribeCustomerCreditLimit` (admin), `scribeCustomerCredit`, `releaseScribeDocuments`, `scribeOrderKpis` and
  `scribeSalesOrderStages` (count and total per stage and currency, for the tiles above a list).
  A customer PO can also arrive by email or be handed to an agent: the **intake** reads it, matches it to the
  catalog and registers the sales order with its review already written, and confirming it makes the client's
  own Souk order and the ERP quote (`SalesOrders/Intake/CLAUDE.md`). An ACCEPTED quote with a stocked product
  converts to a sales order (`ConvertQuoteToSalesOrderAction`, `po_source = accepted_quote`) and joins the same
  flow; a quote of services still converts to an invoice.
- **A person changes lines one at a time through one shared piece.** `Support\Services\DocumentLineChangeService`
  applies a list of add / update / remove (`DocumentLineChange`, `LineOperationEnum`, GraphQL
  `ScribeDocumentLineChangeInput`) to the lines of a quote or a draft invoice, whose line data are the same shape:
  all or nothing, a product priced for the customer unless a price is given, a changed line's discount and tax
  keeping their share, the history in `metadata.line_changes`. What is done with the result stays per document:
  `AdjustQuoteLinesAction` never rewrites a quote, it builds the next revision (`CreateQuoteRevisionAction`,
  `QuoteData::forRevision()`); `AdjustInvoiceLinesAction` rewrites a draft in place (`InvoiceData::forUpdate()`).
  The AR agent's `revise_quote` runs the same two quote actions (lines, then notes) and reports what the SOW the
  revision carried over no longer covers (`SowConsistencyService`), since nothing checks it again before a send.
  A customer PO's lines follow other rules (the price list decides) and keep `AdjustCustomerPoLinesAction`. A draft's
  notes are set alone with `UpdateQuoteNotesAction` / `UpdateInvoiceNotesAction` (`Concerns\SetsDocumentNotes`): the
  invoice one rewrites no line and leaves a pending approval alone, since a note is not what an approver signs off. A tax rate is read as it is stored: 18 and 0.18 both mean 18%.
- **A draft invoice's content changes only through `EditDraftInvoiceAction`.** `UpdateInvoiceAction` only knows a
  draft may be rewritten; this adds what makes it safe: a draft holding a fiscal number or already approved keeps
  its content, one made by a billing schedule keeps its total, and an approval it waits on is withdrawn before the
  edit and asked again after it (also when the edit fails). `updateScribeInvoice`, `adjustScribeInvoiceLines` and the
  agent's `update_draft_invoice` all call it; never call `UpdateInvoiceAction` on a draft from a new entry point.
  The one exception is an issued e-CF, which `updateScribeInvoice` still hands to `UpdateInvoiceAction` to be
  corrected with notes.
- **Regional compliance** (NCF for DR, CFDI for MX, NFE for BR, …) lives in a single `regional_compliance` JSON column on invoices/bills/quotes/sales_receipts, validated by per-country validator services in `Scribe/Regional/Validators/{Country}/{Code}Validator`. NOT custom fields (those are tenant-choice extensions); NOT dedicated DR-only columns (schema bloat).
- **Electronic invoicing state is NOT in that JSON.** `regional_compliance.do_ecf` holds only the pre-issuance
  choices (`EcfCompliance::draftSettings()`: type, export, purchase order, withholding, foreign payment). From
  the moment a number is allocated, the e-CF is a row in `fiscal_documents` (country-neutral; plan:
  `docs/accounting/fiscal-documents-table-plan.md`), with `fiscal_document_submissions` (one per send, inserted
  before the call, wire payload + raw response stored as files with sha256), `fiscal_document_events` (every
  inbound answer, deduped, applied under the row lock), `fiscal_document_relations` (notes → modified document)
  and `fiscal_number_ranges` (+ ANECF annulments). Write only through `CreateFiscalDocumentAction`,
  `RecordFiscalSubmissionAction` and `ApplyFiscalAnswerAction`; read through `EcfCompliance::read()/current()`
  or `ReceivedEcfCompliance`. The provider `systemRef` is the send attempt's `system_ref` (16 uppercase
  alphanumerics, never the invoice's uuid: WebPOS answers a repeated systemRef with the status it already holds,
  so a resend after a reusable rejection needs its own, and it forwards the value as DGII's 20-character
  `NumeroFacturaInterna`, which is why a 36-character uuid earned observation 1323 on every e-CF; attempts from
  before the column still answer to their `uuid`), jobs take the fiscal row and build the provider for the row's frozen
  provider and environment, and callbacks resolve to that exact row — an answer about a superseded number never
  touches the document. Rows are never deleted and freeze once they may have reached the authority. A DGII
  rejection burns the number unless `secuenciaUtilizada` is explicitly false. Deploy: `scribe:dr-fiscal-preflight`
  → migrate → `scribe:dr-fiscal-backfill` (test data only); `scribe:fiscal-resolve-stuck-submissions` runs every
  10 minutes.
- **A screen reads an invoice's fiscal document through `ScribeInvoice.fiscal_document`** (`Invoice::fiscalDocument()`,
  a `morphOne` on the current issued row, so a page of invoices costs one query; the same row
  `EcfCompliance::current()` reads). The type is country-neutral (`ScribeFiscalDocument`: number, status, security
  code, verification link, messages, environment), read-only, and its three derived values live on the model
  (`qrUrl()`, `authorityMessages()`, `signedAt()`), which `EcfCompliance::project()` reads too. `regional_compliance`
  on the invoice stays the pre-issuance choices only. The legal PDF is one of the invoice's `files`: `ecf_pdf` (the
  provider's) or `ecf_invoice_pdf` (ours); `generateScribeInvoicePdf` renders the ordinary layout.
- **WebPOS mapping facts learned on the test host (2026-11-10), each pinned by a mapper test.** `fedo.totales.totalIsrRetenido`
  must be sent or DGII observes 11174 (WebPOS sums item ITBIS withholding into the header, not ISR). An `OtraMoneda`
  `addInfo` group makes WebPOS drop the document with `received: false` and no message; it builds that block itself
  from `currency` + `currencyRate`, so only the IdDoc payment lines go. DGII's `TipoCuentaPago` is CT/AH/OT
  (`DrEcfValidator::PAYMENT_ACCOUNT_TYPES`, observation 1144 otherwise). A provider refusal keeps the raw answer as
  the attempt's response artifact; read it before guessing.
- **A country's rules live in `ElectronicInvoicing/Regimes/{Country}/`, never in shared code or a table.** Shared
  code (`EcfIssuanceService`, the jobs, `ConfigureEcfRangeAction`, readiness, the agent tools) resolves a
  `FiscalRegimeInterface` and asks it; it never names a country's types, payload, authority or currency. A
  company's regime is its provider's `country()`, else its own country (`FiscalRegimes::forCompany()`); a fiscal
  row's is its `country` column (`$fiscal->regime()`). The regime owns: document types (an enum implementing
  `FiscalDocumentTypeInterface`, DR: `EcfTypeEnum`, because a type carries rules, so a new one ships with code),
  which type a sale or note becomes, its purchase types (empty where there are none), pre-number checks
  (`assertMayIssue`, DR: issuer RNC + DGII registration for E31), numbering (`FiscalNumberingInterface`;
  `AuthorizedRangeNumbering` is shared for range countries, DR and Colombia), the wire payload
  (`FiscalPayloadInterface`, DR: `EcfDocument`) and its validation, the fiscal row's attributes, the seal in the
  authority's stamp URL, and its legal invoice PDF. DR builders, DTOs, the ITBIS enum and the QR helper live in
  `Regimes/Dr/` too. A provider receives the payload its regime built and narrows it (`EcfDocument::narrow()`).
- **Adding a country:** `Regimes/{Country}/` with the regime, its type enum, its payload and its received-document
  DTO (implementing `ReceivedFiscalDocumentInterface` / `ReceivedFiscalLineInterface`); register it in
  `config/scribe.php` `fiscal_regimes`; add its `DocumentTypeEnum` `ecf_{code}` cases for range numbering; ship a
  provider whose `country()` names it. A provider serving several countries (Alanube) gets one class and config key
  per country, sharing its client. Nothing else changes: issuing, vendor invoices received into bills
  (`CreateBillFromReceivedEcfAction`, source `e_invoice` in every country), the draft block
  (`regional_compliance.{cc}_ecf`, `do_ecf` in the DR, from `EcfCompliance::key()`), the GL tax accounts
  (`salesTaxAccountSubType()` / `inputTaxAccountSubType()`), the official exchange rate, readiness, setup and the
  agent tools all ask the regime. Onboarding requirements stay per country in `global.json` (`countries`).
  `SecondCountryRegimeTest` runs issuing, notes, receiving and the draft key on a fake country and must stay green.
  A company's country for setup is its regime first, so one connected to a DR provider with no country set is still
  Dominican. DR by nature: the legacy data commands `scribe:dr-fiscal-preflight` / `scribe:dr-fiscal-backfill`, the
  DR chart of accounts (a per-country `match` in `ChartOfAccountsSeederService`) and paper NCFs on PDF bills
  (`Regional/Validators/Dr`). Support loads a range with `kanvas-scribe:ecf-sequence … --country=XX` when the
  company has no provider or country yet. A row stores only the type code; read it through its own `country`
  (`fiscalDocumentType()` / `documentTypeLabel()` from `HasFiscalDocumentType`). Our lifecycle
  (`FiscalDocumentStatusEnum`) is one enum for every country; the authority's own status is the raw
  `authority_status` string. Pure reference catalogs with no rules attached (Mexico's SAT `c_UsoCFDI`, product
  codes) are the exception: seeded tables per country.
- **Loading a range asks the provider first.** Numbers of a DGII range can be used outside Kanvas (a manual test,
  another POS), so `ConfigureEcfRangeAction` asks a provider implementing `ChecksIssuedNumbersInterface` which
  numbers it already holds and starts issuing after them; the range itself is stored as authorized. A lookup by
  number is only ours when it carries our attempt's `systemRef`.

## Setting up a tenant (AP/AR agents + DR e-CF)

All setup goes through company onboarding and the agent tools; there is no setup API and nothing the end user
runs. Picking AP/AR in onboarding (`database/seeders/data/onboarding/global.json`, `setup: "accounting"`) runs
`SetUpAccountingAgentAction` (ledger, periods, approval + e-CF policies, inbox, agent mailboxes, document pages,
dunning, SOW) and `completeOnboarding` opens a setup plan on Ginny whose tasks close as their readiness key turns
ready (`SyncAccountingSetupPlanAction`). Ginny (`CompanyBrainAgent`, once the company has an AP/AR agent) finishes
the rest in conversation: `check_accounting_setup` (the `AccountingReadinessService` answer the agents' prompt line
also reads), `run_accounting_setup` (re-run, change the approver), `configure_ecf_range` / `list_ecf_ranges` (DGII
ranges, Dominican companies) and `set_reminder_cadence`; the AP/AR agents hold the check and range tools for
renewals (`AppliesAccountingReadiness::accountingSetupTools()`). The e-CF provider is the onboarding `ecf_provider`
requirement (connect `webpos` with its `rnc`, or `alanube`); an agent never takes provider credentials in chat. A new
setup thing is a readiness key + an onboarding step + an agent tool, never a command or a separate screen; the
`kanvas-scribe:setup-accounting` / `kanvas-scribe:ecf-sequence` commands are for support only.

The customer PO intake has its own card (`customer_purchase_orders`, `setup: "customer_po"`): it makes the
`orders@` PO mailbox and records the company's ERP, with its own readiness keys (`po_inbox`, `po_erp`); see
`SalesOrders/Intake/CLAUDE.md`. The accounting setup never creates it by itself. A company already past
onboarding gets it by asking for it: `run_accounting_setup` with `customer_po: true` (the person asking owns the
mailbox) or `kanvas-scribe:setup-accounting {app} {company} --customer-po` (the approver owns it; with `--check`
it only prints the PO readiness).

### The two company inboxes

Both are `receiver_webhooks` rows on one job (`ScribePdfInboundWebhookJob`), told apart by a flag in the
receiver's configuration (`ScribeInboxEnum`). Each has its own address and its own Mailgun route. They are not
interchangeable: which one a document is sent to decides what it becomes.

| | Accounting inbox | Customer PO inbox |
|---|---|---|
| Address | `accounting@…` / `accounting-<company>@…` | `orders@…` / `orders-<company>@…` |
| Receiver flag | `scribe_pdf_inbox` | `scribe_po_inbox` |
| Created by | the accounting setup, always | the customer purchase orders card, or the setup when asked (above) |
| Reads | PDF attachments only; the email body and every other file type are ignored (`no_pdf_attachments`) | PDF, photo, CSV, Excel, or a PO typed in the email with nothing attached |
| Supplier invoice | a bill submitted for approval | refused |
| Expense receipt | a draft expense | refused |
| Bank statement | imported | refused |
| Customer PO | a task for the AR agent, **no sales order** | a sales order to review, matched to the catalog and priced |
| A document the model never read (file not fetched, every provider failed or timed out) | `failed`, reported to Sentry, the approver gets a mail (`InboxUnreadDocumentNotification`) | `failed`, reported to Sentry, kept as a `customer_po` so it waits in "Needs attention"; the owner's mail as for any PO |
| A file type nobody can read | `failed`, the approver gets the mail, **not** reported | `failed`, not reported, does not wait |
| A reason shown to a person (`rejected_reason`) | plain words; an exception's own message never goes in it | the same, and a duplicate names the order |
| Who hears about it | the approver, through the approval | the mailbox owner, one email per PO; no agent task |
| Readiness key | `inbox`, part of `check()` | `po_inbox` + `po_erp`, `customerPoIntake()` only |

The document is read by one model call on the document reader, then on the app's fallback
(`GeminiPdfClassifierService`, `AgentProviderService::documentReadLlm()`, `KanvasLlm::providers()`), with 180
seconds to answer. The bank statement reader uses the same one. The reader is Claude Sonnet on Bedrock whatever
the app runs on, because the cheaper models stop early on a long list with no error and nothing flags it: on a
126-line PO Haiku returned 12 lines on dev and then 0, Gemini 3.8 Flash 17 and 29, Nova 2 Lite 124;
Sonnet read all 126 on three runs, then every code and quantity of three more layouts (35, 80 and 163 lines).
The app setting `kanvas-intelligence-document-read-provider` names another provider (`gemini`, `bedrock`) or
`default` for the app's own, and `kanvas-intelligence-document-read-model` the model on it. With the setting
unset and no Bedrock key (the app's or the platform's), the app's own provider reads.
Nothing retries by itself; sending the document again reads it again, because a `failed` row is never a duplicate.

That call is a `StructuredRead` (`Intelligence/Agents/Support`): it always names an output limit and refuses an
answer cut off at it. Without a limit Bedrock stops Claude at 4,096 tokens and returns only the fields that were
complete, so a long PO reads as a PO with no lines ("No item lines were found in the PO") and nothing fails.
The bank statement reader goes through it too, and so does any new long extraction (a price list), never a
bare `agent()->prompt()`.
The limit is 32,000 tokens, about 300 PO lines; an app with longer documents sets its own in the app setting
`kanvas-intelligence-structured-read-max-output-tokens`, which is not the agents' output limit.

The routing per document type is the matrix on `ProcessAccountingPdfAction`. An agent's own mailbox is a third
thing: a conversation the agent answers through Communication, never this pipeline
(`Connectors/Mailgun/CLAUDE.md`).

An inbox address is stored on its receiver the first time and never recomputed, because vendors and the Mailgun
route already use it. So an address made while `MAILGUN_DOMAIN` held something that is not a domain stays wrong
after the setting is fixed, and the readiness still says `ready`: remove `inbox_address` from the receiver's
configuration, keep `route_id`, and run the setup again, which repoints the same route.

Rules: the accounting inbox needs a verified Mailgun domain on the company (the setup reports `inbox: failed`
otherwise; everything else still runs). DR issuance refuses without the issuer RNC (`scribe-ecf-issuer-rnc`, written
when the provider is connected). A range is a company/DGII fact, not a provider setting: switching WebPOS → Alanube keeps it. Changing
`global.json` reaches the database through `kanvas:onboarding:seed-sections` (run it on deploy).

## What's NOT in Scribe (and why)

- **Inventory accounting** (COGS valuation, FIFO/LIFO/avg, stock movements) — deferred. Items still exist (as a name list with GL account mapping) but inventory valuation is its own multi-PR module added when a real customer asks.
- **Dimensions** (Classes / Departments / Locations / Projects) — schema-reserved on `journal_entry_lines` as nullable columns, no management UI in v1.
- **Multi-entity consolidation** (intercompany eliminations, parent-currency conversion at consolidation rate) — Phase 4. Per-entity views ship in v1 because `companies_id` already partitions everything.
- **Fixed assets + depreciation**, **time tracking**, **payroll**, **1099/W2 prep**, **budgets**, **projects/jobs** — all deferred until a real customer asks.

## When to touch this tree

- ✅ Adding a sub-ledger Action / state transition → goes in the matching sub-ledger folder
- ✅ Adding a JE composer for a new transaction type → goes alongside the sub-ledger
- ✅ Adding a new region's regulatory compliance shape → `Scribe/Regional/Validators/{Country}/`
- ✅ Adding a new report → `Scribe/Reports/Services/`
- ✅ Adding a Capability skill for the CFO agent → lives in NervousSystem, NOT Scribe (Scribe is the data layer; agent skills are the consumer)
- ❌ Adding Stripe-anything → goes in `Connectors/Stripe/`
- ❌ Adding Customer or Vendor identity fields → goes in Guild
- ❌ Storing payment transactions → reuse `Souk.Payments` (polymorphic)
- ❌ Tenant-choice extensions to invoices → Kanvas custom fields, NOT `regional_compliance`

## PR sequence in flight

Per §6.0 of the plan doc. Cut B is what we're executing now:

- **PR -1** Souk prerequisite refactor (extract `PayableInterface` to `Baka\Contracts`, rename `Payments::order()` → `payable()`, refactor `PayableTrait` off Order-specific column). MUST merge before Phase 1.
- **PR 0** Scribe domain bootstrap (PSR-4 register, `accounting` DB connection, `Scribe/Models/BaseModel.php`, empty migration + GraphQL folders).
- **PR 1** Master data + GL spine (Accounts, JournalEntries, FiscalPeriods, Items, TaxCodes, PaymentTerms, DocumentSequences, FxRates).
- **PR 2** Invoices sub-ledger.
- **PR 3** Quotes.
- **PR 4** Sales Receipts.
- **PR 5** Expenses + Approval Queue + Bank Accounts stub.
- **PR 6** ADM Cloud connector (poll-only per Swagger).
- **PR 7** Send invoice flow.
- **PR 8** Read agent + reports + dashboard surface.

Full detail: `docs/accounting/cfo-agent-plan.md` §6.0.
