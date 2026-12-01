<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Stripe\Enums;

enum CustomFieldEnum: string
{
    case STRIPE_ID = 'stripe_id';
    case STRIPE_CUSTOMER_ID = 'STRIPE_CUSTOMER_ID';
    case STRIPE_PAYMENT_METHOD_ID = 'STRIPE_PAYMENT_METHOD_ID';
    case STRIPE_PAYMENT_INTENT_ID = 'STRIPE_PAYMENT_INTENT_ID';
    case STRIPE_CHARGE_ID = 'STRIPE_CHARGE_ID';
    case STRIPE_PAYMENT_LINK_ID = 'stripe_payment_link_id';
    case STRIPE_PAYMENT_LINK_URL = 'stripe_payment_link_url';
    /** On a Scribe invoice's `metadata`: {id, url, balance} of the link built for that balance. */
    case STRIPE_INVOICE_PAYMENT_LINK = 'stripe_invoice_payment_link';
    case STRIPE_PAYMENT_LINK_TAX_REVISION = 'STRIPE_PAYMENT_LINK_TAX_REVISION';
    case STRIPE_CHECKOUT_SESSION_ID = 'stripe_checkout_session_id';
    case STRIPE_CHECKOUT_SESSION_URL = 'stripe_checkout_session_url';
    /** On a get-deposit message: the one submitted engagement its checkout and its receipt both land on. */
    case STRIPE_DEPOSIT_ENGAGEMENT_ID = 'stripe_deposit_engagement_id';
    /** On the record a receipt was filed to: the Stripe invoice ids already attached. */
    case STRIPE_RECEIPT_INVOICE_IDS = 'stripe_receipt_invoice_ids';
}
