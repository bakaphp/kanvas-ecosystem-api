# Customer PO intake

Loads when work touches `src/Domains/Scribe/SalesOrders/Intake/`. A customer's purchase order (PDF, photo, CSV,
Excel, or typed in an email) becomes the seller's **sales order** for it. Once confirmed, it becomes the client's
own order and the ERP's quote. Plan and decisions: `docs/accounting/customer-po-intake-plan.md`.

## The record is a Scribe sales order

The document the customer sends is their purchase order. The record we keep is a `SalesOrder` with
`po_source = customer_po`, never a Scribe `PurchaseOrder`: that one is what *we* issue to vendors, and bill
matching reads it. The screen labels it "Customer PO 3848 (SO-000123)".

| | Sales order | Order |
|---|---|---|
| Company | the **seller** (Copic) | the **client's own company** (Art Supply Depo) when it has one, else the **seller's** |
| Made by | `ReceiveCustomerPoAction` | `CreateClientOrderFromSalesOrderAction`, after confirm |
| Holds | per line the variant and the `match` (pack size, price asked vs ours, stock, flags), the review, the source file | lines at the confirmed prices, `poNumber`, `ship_to`, item `warehouses_id` |
| Link | `sales_orders.order_id` | `metadata.customer_po.sales_order_id` + `seller_companies_id` |

**One rule decides what a portal changes, for a PO and for an accepted quote alike** (Max, 2026-11-30):

| The customer's organization | Price | Where the order lives |
|---|---|---|
| Linked to a company (a portal client) | that client's own price list | the client's company |
| Not linked | the seller's catalog price (`price_source = default`) | the seller's company, for the customer's person |

Nothing stops because a customer has no company, and nothing here ever creates one: a client company comes from
the approval process or the ERP customer sync. The sales order, the invoice, the taxes (`tax_id` is on the
organization) and the ERP document are the seller's either way. `CustomerPoClientResolver` tries the portal
clients first, then the seller's other customers by a targeted query (a company can have 40,000 organizations:
never load them to search).

Who the PO is from is read off the email printed on it, then the sender's, then the printed name:
- **An email names a customer** when it is the organization's own, on a domain the organization answers to, a
  user of the linked company, or the email of a person on file for the organization
  (`Organization::findByPersonEmail()`). An organization has several people and a PO carries one of theirs, so a
  customer does not need an email of its own to be found.
- **Only one answer counts.** A person on file for two organizations names neither, and the PO waits.
- **The name is an exact match** (case and outer spaces aside), and failing that the one customer whose name
  is the same once a legal ending, accents, punctuation, letters typed apart ("A B C") and a leading "The" are
  set aside: "Corner Shop, Inc." finds "Corner Shop". Two such customers, or one more or one less word, and the PO
  waits.
  A near name is only listed in the waiting message (`similarNames()`: "Similar customers: …"), never picked.
- A PO sent by one of the customer's people came from the client, so its authorized signer is ticked.

The customer is the client's **Organization** on the seller's books, linked to its company through
`organizations.linked_companies_id`. That link is the platform standard for "this organization is that company":
read it with `Organization::linkedCompany` / `forLinkedCompany()` and write it only with
`LinkOrganizationToCompanyAction`. Never match by name, email or an ERP id. The NetSuite customer syncs write it.
Customer item codes a person taught the intake are remembered on that Organization
(`customer_po_item_references`), never on the client's company: that belongs to another tenant.

## Two doors, one action

- **PO mailbox.** A second receiver on `ScribePdfInboundWebhookJob` (`scribe_po_inbox`, see Setup below), so
  the accounting inbox's pipeline runs on it: stored attachments,
  `ProcessAccountingPdfJob`, the classifier, the ingest log and its dedupe. On this mailbox:
  - A PDF or picture is read by the classifier, and its extraction is the PO. There is no second PDF reader.
  - A spreadsheet or CSV skips the classifier and is read by the column map.
  - A spreadsheet (not CSV) header split over rows is folded into one first (`SplitHeaderRows`: "ORDER QTY"). A row with a "no value" marker (TBD, N/A, #VALUE!), an item code or a "Label:" cell is never a header label, and the row next to the data must label a numeric column, so a doubtful stack is left unfolded. Known limit: a product row with only text (no digits in its codes, no placeholder, quantity written as a word) cannot be told from a header row. The first product row must hold an item code, a decimal or a long number, or it is taken for a header of numeric names and left unfolded.
  - A skip pattern never drops a row that has an item code (UPC, SKU or the client's code) and a quantity.
  - Any other file reaches the document agent only when its format is in
    `CustomerPoParser::TEXT_DOCUMENT_FORMATS`. Intake owns that list: a format `FileTextExtractor` learns
    to read (a slide deck) does not become a way to register an order.
  - A document that is not a `customer_po` is refused, never filed as a bill.
  - An email with nothing attached is the PO text (`ReceiveCustomerPoTextJob`).
- **Agents.**
  - `submit_customer_po` runs the same action for a file or text handed over in Slack, the console or chat.
  - `resolve_customer_po_line` settles a line the catalog could not match or read.
  - `adjust_customer_po_lines` adds a product, changes a quantity or removes a line.
  - `send_customer_po_quote` re-sends a refused quote.

No agent task is made. The mailbox's owner gets a mail (`CustomerPoIntakeNotifier`): a sales order to review,
a PO that needs a person (unreadable, unknown client), or a quote the ERP refused. A PO that needs a person also
lands in the owner's in-app notifications; the sender is never written to, since a rep who forwards a PO is not
the customer.

## A file can hold several POs

Each one is its own sales order (`ParsedCustomerPo::$others`, `CustomerPoIntakeResult::all()`):
- A PDF or picture: the classifier lists the further ones in `other_purchase_orders`; entries sharing a PO number
  and naming no other customer are one PO.
- A spreadsheet or CSV: a column titled "PO#", "PO Number", "P.O. No" or "Purchase Order #" splits the lines by
  its value. A blank cell belongs to the number above it.
- Word files and typed text are still read as one PO.
- Each PO is judged and received on its own: one that fails or cannot be read leaves the others registered.
- A client named by a person is for every PO still to be made. When those print different customers it needs the
  PO number too (`submit_customer_po`'s `po_number`), and with a number it is that PO's only. A number two
  unmade POs share names neither, and a number the file does not hold registers nothing.

The inbox log links one order (a new one first) and keeps the rest in `inbound_metadata.other_sales_orders`, so
the owner gets one mail per PO. While any PO of the file made no order, the file waits.

## A PO that made no sales order waits on the inbox log

Unknown client, unreadable file or a failed intake: no sales order, so the record is the `pdf_ingest_log` row
(`customer_po`, `needs_review` or `failed`, nothing linked). `PdfIngestLog::scopeWaitingCustomerPo()` is the one
definition of "waiting": the screen (`scribeCustomerPosWaiting`) and the agent (`list_customer_pos_waiting`) both
read it, so never rebuild the filter beside it.

- **A PO the model never read waits too.** When the read itself fails (`ProcessAccountingPdfAction::unread()`),
  the PO inbox keeps the row as a `customer_po`, since everything sent there is one until read otherwise.
  `submit_customer_po` on its file, or the same email again, reads it again. A file type nobody can read is
  refused and does not wait.
- **A run that dies does not leave the row "Being read".** The queue's next attempt reads a `pending` row again,
  and when it gives up `ProcessAccountingPdfJob::failed()` closes the row as never read.
- **A person finishes one by telling the agent the client.** `list_customer_pos_waiting` gives the row's file and
  sender, `submit_customer_po` reads that file again with `customer_organization_id`. There is no mutation.
- **The row closes itself.** `ReceiveCustomerPoAction` ends by running `SettleWaitingCustomerPoAction` whenever it
  has a sales order (made, or already there): the company's waiting rows for that file are linked to it and
  become `entity_created`, with what they waited for kept in `inbound_metadata.settled`. It matches by file row
  as well as by content hash, because the inbox and the agent hash a file separately. A new door into the intake
  gets this for free; a write that makes a customer-PO sales order around `ReceiveCustomerPoAction` does not.
- **Who holds the tools.** The AR agent, and only for a company with the PO mailbox
  (`AppliesAccountingReadiness::customerPoIntakeTools()`, `AccountingReadinessService::takesCustomerPos()`): the
  list tool, `submit_customer_po`, `resolve_customer_po_line`, `adjust_customer_po_lines`,
  `send_customer_po_quote`. They load together because each description sends the model to the others.
- **A person can dismiss one** (`DismissWaitingCustomerPoAction`, `dismissScribeCustomerPoWaiting`,
  `dismiss_customer_po_waiting`): it is not a PO, or the customer will send it again. The row becomes
  `dismissed`, keeps what it waited for in `inbound_metadata.dismissed`, and is never a duplicate, so the same
  file sent again is read again.
- **Not covered:** a PO typed in the email with an unknown client writes no log row (the owner's email is its
  only trace).

## Rejecting a PO is cancelling its order

There is no delete. A PO that came in wrong is rejected by cancelling its sales order (`CancelSalesOrderAction`,
with the reason), which keeps the record. A cancelled or deleted order no longer stands for its PO
(`SalesOrder::scopeStanding()`), so the same PO is received again as a new order. Four things have to agree on
that, and all four read the one rule:

- the file's content hash on the order (`receivedWithHash()`): after a cancel and a re-send two orders carry
  the same hash, so it asks for the standing one, never the first match;
- the customer's PO number (`SalesOrder::registeredFor()`);
- the inbox's own memory of the file (`ProcessAccountingPdfAction::findPriorWithSameHash()`);
- the unique key, which is on the generated column `standing_po_number` (null for a cancelled or deleted order),
  never on `customer_po_number` itself. Forgetting this one turns a re-sent PO into a database error.

## The inbox history

`scribeCustomerPoInboxHistory` lists every document the PO inbox received with what became of it
(`PdfIngestLog::scopeFromCustomerPoInbox()`, on the `inbox` column written at ingest; rows from before the
column are null and not listed). `sales_order` on a row is the order it became or duplicates, cancelled ones
included. The reason on a row is read by people, on the screen and in the owner's mail: a duplicate names the
order, and a failure on our side says so in plain words. An exception's own message (SQL, a file URL, a
provider's reply) goes to the report and never into `rejected_reason`; only a `ValidationException`, which is
written for a person, is quoted.

Frontend handoffs: `docs/accounting/customer-po-waiting-frontend-handoff.md`,
`docs/accounting/customer-po-reject-dismiss-history-frontend-handoff.md`.

## Telling the customer what is short

`send_customer_po_stock_notice` shows the order as it would ship with the stock the intake found
(`CustomerPoStockNotice`) and emails it to the customer (`SendCustomerPoStockNoticeAction`) only after the person
confirms it in a later turn (`RequiresTurnConfirmation`; the token covers the addresses, the note and the notice
itself). It loads only while a person is asking and goes only to the email on file of a person linked to the
customer. No notice is given unless the PO is still waiting for review, a line is short, no price is open
(`line_N_unit_price`, `line_N_no_price`, `prices_unverified`) and every line has a product, since nobody checked
the stock of one that has none. Each send is recorded on the person (`PersistOutboundMessageAction`), and the
preview says when one already went out. It never changes the order: that stays with `adjust_customer_po_lines`.
The stock is the line's `match` (`allocated_quantity`), not a fresh read. The email is plain, not a tracked
engagement, as there is no page for it.

## Scribe's confirmation is the approval

The intake writes the review itself (`CustomerPoReviewService`, `review.source = customer_po_intake`), in the
shape `ReviewSalesOrderAction` writes. Each of these is an open difference keyed by the PO's own line number:
- an unmatched line (`line_N_product`). A code two products of the catalog share is one of these: the intake
  never takes the first, it lists the candidates and waits. The line's other code, or the product a person chose
  for this client before, settles it without asking.
- an unreadable line (`line_N_unreadable`): no quantity, or one of zero or less
- a price asked that differs from ours (`line_N_unit_price`)
- a product with no price in the catalog for this client (`line_N_no_price`): a price answer never settles it, so
  no line is billed at zero without a person saying so.
- a quantity that needs a person (`line_N_quantity`): a pack size it had to assume, or a quantity that is not a
  multiple of the product's minimum order quantity. The difference says which.
- a quantity the default warehouse does not hold (`line_N_stock`): the person answers to go on, or changes or
  removes the line. Nothing is sent to the customer. `resolve_po_difference` takes several keys separated by
  commas, one answer for the differences named and no other. A blanket answer with no keys leaves stock
  differences open. An answer holds only for the quantity, stock and warehouse it was given on, and a shortage
  that comes back after stock arrived is asked again. A changed shortage takes a new key (`line_N_stock_2`), so
  an answer sent for the old one is refused.
- a table the model read whole that the file does not confirm (`file_reading`, saying which check failed): a
  person compares the order with the file. Like stock, only an answer that names it settles it. A reading the
  file does confirm opens nothing.

The stored shape is the one a PO checked against its quote uses (`po_value` / `quote_value`), but there is no
quote here: the other side is our catalog and the client's prices. Anything that shows these to a person or an
agent goes through `CustomerPoReviewService::forReader()` (`customer_wrote` / `we_have`), and asks
`SalesOrder::reviewedByIntake()` rather than reading `review.source`.

A list finds the POs waiting for a person with two real columns, since the review is JSON: `intake_source`
(`email` / `chat`, null when the order was registered by hand; it is where the PO came from and outlives a voided
review, unlike `reviewedByIntake()`) and `open_differences_count`, recomputed from `review` in the model's `saving`
hook, so never write it and never update `review` with a query-builder `update()`. GraphQL exposes both as filter
and sort columns, plus `intake`, `order`, `files` and each line's `variant` and `match`.

A screen does what the agent tools do, through the same actions:
- **Settle a line.** `resolveScribeCustomerPoLine` is `ResolveCustomerPoLineAction` with the product's id; the
  products sharing the line's code are in the line's `match.candidates`.
- **Change the lines.** `adjustScribeCustomerPoLines` is `AdjustCustomerPoLinesAction`: a list of add / update /
  remove, applied together or not at all, only while the PO is Received and still reviewed by the intake. It
  follows the shape of Souk's item corrections (`AdjustOrderItemsAction`), not `updateScribeSalesOrder`'s
  replace-all, which is what drops every line's `match` and voids the review:
  - A person gives a product and a quantity, never a price: the matcher prices the line
    (`CustomerPoLineMatcher::match(chosen:)` takes the product as given, with no code lookup).
  - Lines the call does not name keep their product, quantity and price, so their differences keep their
    resolutions. Only what their `match` says about stock is rewritten, for the lines sharing a changed product.
  - A line is named by its position. An added line takes a position no line of the PO ever had, because a
    removed line's differences and its history entries stay under its number.
  - A changed line keeps `match.line` as the customer wrote it and gets the `quantity_changed` flag; an added
    one has an empty `match.line` and `added_by_seller`.
  - The line's quantity difference follows a new quantity (rewritten or closed). Stock is shared by every line of
    a product, so a change, a removal or a settled line checks all of them again, and only a shortage that changed
    is opened or closed. A removed line's open differences close as "Removed by …".
  - Each change is appended to the intake record (`line_changes`, GraphQL `intake.line_changes`) as the last
    step under the row lock, so two people on one PO cannot lose each other's entry. The record is a custom
    field, outside the order's transaction.
  - `ResolveCustomerPoLineAction` and this action share `Actions\Concerns\ChangesCustomerPoLines`.
- **Follow the quote.** `erp_quote` (`SalesOrder::erpQuote()`). Its status is the column `erp_quote_status`, a
  filter column, so "quote failed" is a list: `pending` is written at confirmation when the seller has an ERP
  (`SalesOrder::expectsErpQuote()`), `sent` or `failed` when the push answers (`recordQuote()`), `failed` as well when the run
  fails before the push (`recordFailure()`), null when no quote is expected. The quote's number and the ERP's error stay in the `customer_po_quote` custom field. Never work the
  status out from that field. `resendScribeCustomerPoQuote` sends it again, in the request, so the refusal comes
  back as the error.
- **A list row.** `lines_count` and `first_lines` (the first 3, `SalesOrder::firstLines()`) each cost one query for
  the whole page; `lines` loads every line of every order. The per-order limit lives on the relation because
  Lighthouse's `@limit(builder: true)` limits the page as a whole.
- **Stage totals.** `scribeSalesOrderStages(intake_only)` (`SalesOrderStageSummaryService`): count and sum per
  stage and currency, never added across currencies, always one company even under an app key. `intake_only`
  keeps to the orders of this flow, a PO from the intake or an accepted quote (`SalesOrder::scopeFromIntakeOrQuote()`).
  The grouping itself is `Support\Services\DocumentStatusTotalsService`, shared with `scribeQuoteStatusTotals`.
- **One answer for several differences.** `resolveScribeSalesOrderDifferences`
  (`ResolveSalesOrderDifferencesAction`, which the one-key action now calls): named keys, or every open
  difference an answer can settle, stock aside. On a PO from the intake a line with no product
  (`line_N_product`, `line_N_unreadable`) is refused when named and left open otherwise: an answer would let the
  order be confirmed with a line that cannot be ordered.

`ConfirmSalesOrderAction` is unchanged and refuses while any of them is open. The authorized signer is ticked
when the PO came from the client itself. On confirm it queues `CreateClientOrderFromSalesOrderJob` after the
commit.

Getting to confirm:
- **A line to fix.** `resolve_customer_po_line` sets the product, re-runs the matcher and closes the difference.
- **A line to add, change or remove.** `adjust_customer_po_lines`, never `update_customer_order`.
- **A price or quantity.** Scribe's `resolve_po_difference` records how it was settled; the seller's own
  decision ("billed at our price") is an answer, with no written reply from the customer needed.
- **Which price a line is billed at is an argument, never the answer's text.** `price: CUSTOMER` on
  `resolveScribeSalesOrderDifference(s)` (`DifferencePriceEnum`, the tool's `price`) rewrites each named
  `line_N_unit_price` line at `match.requested_each_price`, recomputes its total and the order's, and keeps ours in
  `match.our_price` (all six decimals of the column); `OURS` puts a line billed at the customer's price back to
  it and changes no other line, so a price answered again the other way never leaves the line and its answer
  disagreeing. Only while the PO is Received. The written answer alone changed nothing:
  SO-6 on beta was confirmed at our prices with every line saying "use customer price". A price of 0 is refused: a
  PO printed with $0.00 (Shopify, no costs filled in) opens a price difference on every line and is not asking for
  free goods. With no keys named, a price answer settles every open price difference and nothing else.
  A quantity change re-prices the line through the matcher (at ours), so `AdjustCustomerPoLinesAction` bills a
  line marked `price_billed = customer` at the customer's price again (`ChangesCustomerPoLines::billAtTheCustomersPrice()`).
  A new way of rewriting a priced line does the same.
- **Missing PO number or date.** The intake takes ours: the SO number, and the day it arrived
  (`RegisterCustomerPoAction(referenceFromSystem: true)`).

## An accepted quote joins the same flow

Goods have a second way in. `ConvertQuoteToSalesOrderAction` (`Scribe/Quotes/Actions`, `convertScribeQuoteToSalesOrder`,
`convert_quote_to_sales_order`) turns an ACCEPTED quote with at least one stocked product into a sales order:
`po_source = accepted_quote`, `quote_id`, the quote's lines (unit price net of discount, the catalog product
kept), reviewed with nothing open and the signer ticked, since it is our own quote and its acceptance is on
record. The quote goes to `converted`; asked twice, it answers with the same sales order (`Quote::salesOrder`).
- **Stocked** is `QuoteLine::catalogVariantId()`: `metadata.variant_id`, else the line's accounting item's
  `inventory_variant_id`. A line typed by hand is a service. One stocked line is enough (`Quote::hasStockedProducts()`).
- A quote of services only is refused here and converts to an invoice as before; a SOW quote is billed by its
  schedule. Nothing routes automatically: a person or the agent asks for the conversion.
- From there it is this flow: `SalesOrder::becomesAnOrder()` (intake or accepted quote) is what
  `ConfirmSalesOrderAction` and `CreateClientOrderFromSalesOrderAction` ask.
- The order carries the lines that name a product; a quote's service lines stay on the sales order and its
  invoice. The quote's number is never passed on as the customer's PO number.

## Confirm → client order → quote, once

The job locks the sales order row, reuses `order_id`, makes the client's order only when there is none, and
pushes the quote through the ERP contract after.
- **Orders span two databases** (`accounting`, `commerce`). An order made by a run that died before the link
  was saved is found by `metadata.customer_po.sales_order_id`, not made twice. That lookup reads every order of
  the company, and `orders.metadata` is a longtext where some rows hold `''`: it goes through
  `Order::scopeWithJsonMetadata()`, or one such row fails the query (MySQL 3141) and no order is ever made.
- **The order is made like a portal checkout** (`CreateOrderAction`, `COMPLETED`/`PENDING`, `manual`):
  - It is placed for the sender when they are a user of the client company, otherwise for the client's owner.
  - Workflows are **off**: the order-created workflow would push a quote for the user's current company.
    `ErpCatalog::pushQuote()` names the client.
- **No ERP: a draft invoice instead.** `CreateInvoiceForSalesOrderAction` makes one draft invoice for the order
  (`invoices.order_id`), once: an accepted quote billed line for line as quoted (services, discounts and taxes),
  a PO at the confirmed prices. No payment link and nothing issued: a person does both. A seller with an ERP is
  invoiced there, so it never runs for it.
- **The ERP quote names the customer organization** (`ErpCatalog::pushQuote(Order, Organization)`): the ERP
  customer is the seller's client, portal or not. NetSuite reads its customer id on the organization, then on
  the portal company (`NetSuiteErpCatalog::customerIdFor()`).
- **The customer's PO number reaches NetSuite in the quote's memo.** Its own PO # field is set only when the
  app setting `NET_SUITE_QUOTE_SEND_PO_NUMBER` is on, off by default: a quote form that hides or locks that
  field refuses the whole quote ("You do not have permissions to set a value for element otherrefnum"). Turn
  it on once the account's preferred quote form shows PO # as an editable field.
- **A refused quote** is recorded in the `customer_po_quote` custom field and retried. When the retries run out
  the owner is told, and `send_customer_po_quote` sends it again. The NetSuite push is safe to repeat: an
  already-quoted order is skipped, and the estimate's `externalId` is the order uuid, looked up before every add.
- **A run that fails before the ERP is asked is `failed` too** (the order could not be made, or the job ran out
  of tries or time): `recordFailure()`, called by the action and by the job's `failed()`. Left as `pending` the
  screen shows "Sending quote…" for good, with no "Send again" (SO-19 on beta). Only a `ValidationException` is
  quoted as the error, on the screen and in the owner's mail (`reasonFor()`); anything else is
  `FAILED_ON_OUR_SIDE` and goes to the report. An order already `sent`, or
  expecting no quote, is never marked. The ERP's own refusal never replaces a `sent` quote either: two runs can
  overlap, and the second is refused for what the first one sent.
- **Editing the sales order's lines afterwards** (`UpdateSalesOrderAction` replaces them) drops their `match`.
  The client order then finds each variant again by SKU, and a line naming no product of the seller stops it.

## The ERP is a contract

Code under Scribe never imports a connector. `Contracts\ErpCatalog` is what the intake needs:
- find and import an item
- check the client is linked and when its prices were synced
- refresh the client's prices
- push a quote

`config/scribe.php` (`customer_po_erp_catalogs`) maps the app setting `customer_po_erp` to the connector's class,
built through `AllowedClass::resolve`. With no ERP the intake still works: it can't import or quote, and confirm
only makes the client order. A NetSuite sales order made from the quote updates the same client order
(`PullNetSuiteSalesOrderToOrderAction`, lookup by `createdFrom`). Nothing pulls them back on its own yet.

## Prices, stock, layouts

- **Prices** are the client's own channel (`souk_company_custom_channel_pricing`), filled by the ERP's customer
  item sync. They are refreshed only when older than `customer_po_price_max_age_hours` (48).
- **Stock** is read and allocated at the default warehouse; the line keeps its `warehouses_id`.
- **Quantities** are eaches. "2 boxes - 6 items" is 6 for the line. A pack size the intake had to assume is a
  difference, never silently used.
- **A line with no product** has no price of ours, so it bills the customer's: in eaches when the PO states the
  count and its line total says what the printed price is for (one each or one pack), as written otherwise. The
  order's total is then the PO's own while the line waits to be settled. With no line total the price cannot
  be told per each from per pack, and the line stays as written rather than guessed.
- **Layouts.** A table goes through `MappedCsvService` with a column map:
  - the saved `FilesystemMapper` for that header (`customer-po:{organization uuid|shared}:{sha1 header}`);
  - else one the model proposes, saved only when the GTINs check and the totals add up.

  Never add a per-customer parser.

  An order form lists the whole catalog and the customer fills in a few rows: when most rows of a PO have an
  empty or zero quantity and some are filled, only the filled ones are the order, and a warning counts the rest.
  A formula error (`#VALUE!`) is never empty, so it still waits for a person.

  In a workbook the PO is the first sheet with item lines (up to five are tried), and what sits on the sheets
  before it is read with its header. Later sheets with the same column titles continue it, and an exact copy is
  ignored; one with other columns is left out, with a warning. The order is made with a doubt for a person when
  a later sheet repeats only some of its products or has products and no quantity at all (an order form left
  blank; its lines are left out), when an earlier sheet looks like a table that could not be read, or when a
  sheet was not read completely (the row budget, or a cell that fails to render).

  A table no column map can read (no titles, titles in one cell) is read whole, every sheet together, by the
  document model
  (`StructuredRead`), the company's or the app's picked PO reader when there is one. The reading is kept only
  when it agrees with the file: every row with a barcode became a line whose quantity, unit price and total are
  printed on that row (the quantity as a whole number, the price with decimals, which is what tells the two
  apart), quantity × price gives the total, a price or a total printed on one line is printed on
  all (a total never without its price), the lines add up to the PO's total, and the PO number and the buyer's
  email and name are in the file. The total counts only on a row with a cell labelled "Total", "PO Total",
  "Grand Total" or "Order Total" (never a subtotal) and no barcode; without one, every line has to be a barcode
  row. A sheet longer than what is read is never confirmed. Otherwise the order is still made, with the
  `file_reading` difference, and a header value or item code that is not in the file is dropped. Only a failed read, or an
  unknown client, leaves no order.
- **Duplicates.** The same file or text twice is the same sales order (`customer_po_sha256`), while that order
  stands: see "Rejecting a PO is cancelling its order". The inbox log's hash is used when there is one, so the
  file is not read twice. A file of several POs records how many it held (`orders_in_file`): with fewer standing
  it is read again, and the orders already made are found before any client is picked, by the number and customer
  the file printed (`po_in_file`), or with no number by what it asks
  for, so a second reading in another order still knows each one.

## Setup: opt-in, never part of the accounting setup

The mailbox is a `receiver_webhooks` row (`scribe_po_inbox`, `inbox_address`, `route_id`), not a setting. It is
a second inbox beside the accounting one, and a PO sent to the accounting inbox only becomes an AR agent task
(the two are compared in `src/Domains/Scribe/CLAUDE.md`, "The two company inboxes"). A
company gets it by picking the **Customer purchase orders** card in onboarding (`global.json`, slug
`customer_purchase_orders`, `config.setup: "customer_po"`). Completing onboarding runs
`CustomerPoOnboardingSetupHook` → `SetupCustomerPoIntakeAction`:
- The completing admin owns the mailbox and gets its mails.
- The address is `orders@…`, chosen by the same rules as the accounting inbox (`ScribeInboxEnum::CUSTOMER_PO`).
- The ERP is written as the company's own `customer_po_erp`, taken from the integration it has active. The app
  setting is only a fallback, so one company's onboarding never chooses for the rest of the app.

There is no setup mutation and nothing at company creation. The card's two steps close on its own readiness keys,
`po_inbox` and `po_erp` (`AccountingReadinessService::customerPoIntake()`, through
`SyncAccountingSetupPlanAction(setup: 'customer_po')`), never through the AP/AR `check()`. A missing Mailgun route
leaves `po_inbox` degraded without failing the setup, as for the accounting inbox.

A company already past onboarding runs the same action by asking for it: `run_accounting_setup` with
`customer_po: true` (the person asking owns the mailbox), or
`kanvas-scribe:setup-accounting {app} {company} --customer-po` for support (the approver owns it). The owner is
set when the mailbox is created and a later run never changes it.

