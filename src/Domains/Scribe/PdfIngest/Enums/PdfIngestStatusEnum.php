<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Enums;

/**
 * Terminal-ish status of a PDF ingest attempt. `pending` is the initial state before classification
 * finishes; everything else is the outcome of routing.
 *
 *   pending                   → just received, not yet processed (extractor hasn't run)
 *   entity_created            → routed to a Scribe entity (Expense draft, a Bill submitted for approval, or on the
 *                                PO inbox the sales order of a customer PO)
 *   needs_review              → a Bill was created but left DRAFT: vendor or GL could not be resolved
 *                                (the reason is in rejected_reason and on the bill's metadata.ingest). On the PO
 *                                inbox: a customer PO that made no sales order, so nothing is linked
 *                                (PdfIngestLog::scopeWaitingCustomerPo)
 *   awaiting_bill_support     → legacy: a vendor_invoice logged before bills existed; BackfillPdfIngestedBillsAction
 *                                promotes these rows, nothing writes the status any more
 *   quote_inbound_logged      → classified as vendor_quote; informational, no entity
 *   ignored_our_doc           → it's one of OUR docs forwarded back (already in DB)
 *   ignored_duplicate         → PR 9.1 dedup hit — same PDF content (Path 2) or same vendor+bill_number
 *                                (Path 3) already produced an entity. linked_entity_* points at the
 *                                pre-existing one.
 *   routed_to_ar              → a customer document (remittance, PO, credit request) handed to the AR agent
 *   rejected_unknown          → not an accounting doc; ingest rejected with reason
 *   failed                    → extractor errored, classification failed, attach failed, etc.
 *   dismissed                 → a person took a waiting customer PO off the list (spam, a wrong attachment, the
 *                                customer will send it again); the same file sent again is read again
 */
enum PdfIngestStatusEnum: string
{
    case PENDING = 'pending';
    case ENTITY_CREATED = 'entity_created';
    case NEEDS_REVIEW = 'needs_review';
    case AWAITING_BILL_SUPPORT = 'awaiting_bill_support';
    case QUOTE_INBOUND_LOGGED = 'quote_inbound_logged';
    case IGNORED_OUR_DOC = 'ignored_our_doc';
    case IGNORED_DUPLICATE = 'ignored_duplicate';
    case ROUTED_TO_AR = 'routed_to_ar';
    case REJECTED_UNKNOWN = 'rejected_unknown';
    case FAILED = 'failed';
    case DISMISSED = 'dismissed';
}
