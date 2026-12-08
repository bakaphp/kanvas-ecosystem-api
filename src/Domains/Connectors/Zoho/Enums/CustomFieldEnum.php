<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Zoho\Enums;

enum CustomFieldEnum: string
{
    case CLIENT_ID = 'ZOHO_CLIENT_ID';
    case CLIENT_SECRET = 'ZOHO_CLIENT_SECRET';
    case REFRESH_TOKEN = 'ZOHO_REFRESH_TOKEN';
    case ZOHO_LEAD_ID = 'ZOHO_LEAD_ID';
    case ZOHO_LEAD_MODULE = 'ZOHO_LEAD_MODULE';
    case DEFAULT_OWNER = 'ZOHO_DEFAULT_OWNER';
    case ZOHO_DEFAULT_LEAD_SOURCE = 'ZOHO_DEFAULT_LEAD_SOURCE';
    case ZOHO_USE_AGENT_NAME = 'ZOHO_USE_AGENT_NAME';
    case FIELDS_MAP = 'ZOHO_FIELDS_MAP';
    case ZOHO_MEMBER_FIELD = 'ZOHO_MEMBER_FIELD';
    case ZOHO_USER_OWNER_ID = 'ZOHO_USER_OWNER_ID';
    case ZOHO_USER_OWNER_MEMBER_NUMBER = 'ZOHO_USER_OWNER_MEMBER_NUMBER';
    case ZOHO_STATUS_NAME = 'ZOHO_STATUS_NAME';
    case ZOHO_HAS_AGENTS_MODULE = 'ZOHO_HAS_AGENTS_MODULE';
    case ZOHO_AGENT_MODULE = 'ZOHO_AGENT_MODULE';
    case ZOHO_LEAD_SYNC_FILES = 'ZOHO_LEAD_SYNC_FILES';
    case ZOHO_DEFAULT_LANDING_PAGE = 'ZOHO_DEFAULT_LANDING_PAGE';
    case ZOHO_DEAL_ID = 'ZOHO_DEAL_ID';
    case ZOHO_DEAL_FIELDS_MAP = 'ZOHO_DEAL_FIELDS_MAP';
    case ZOHO_DEAL_RAW = 'ZOHO_DEAL_RAW';

    /**
     * The lead's Zoho deal Amount and Closing_Date, so its funded outcome is readable from the lead.
     */
    case ZOHO_DEAL_AMOUNT = 'ZOHO_DEAL_AMOUNT';
    case ZOHO_DEAL_CLOSING_DATE = 'ZOHO_DEAL_CLOSING_DATE';

    /**
     * Lead field => the deal note last appended to it, so a repeated deal webhook appends nothing.
     */
    case ZOHO_DEAL_APPENDED_NOTES = 'ZOHO_DEAL_APPENDED_NOTES';
    case ZOHO_MESSAGE_SYNC_FILES = 'ZOHO_MESSAGE_SYNC_FILES';
    case ZOHO_DEAL_SYNC_FILES = 'ZOHO_DEAL_SYNC_FILES';
    case ZOHO_DEAL_PULLED_ATTACHMENTS = 'ZOHO_DEAL_PULLED_ATTACHMENTS';

    /**
     * Hashes of the values last written to the Zoho record, so an update sends only changed fields.
     */
    case ZOHO_LEAD_SYNCED_FIELDS = 'ZOHO_LEAD_SYNCED_FIELDS';
    case ZOHO_DEAL_SYNCED_FIELDS = 'ZOHO_DEAL_SYNCED_FIELDS';

    /**
     * Company setting: an update to an existing Zoho deal never sends `Stage`, so Zoho alone moves it.
     * The create still sends it, because Zoho requires a stage on a new deal.
     */
    case ZOHO_DEAL_SKIP_STAGE_ON_UPDATE = 'ZOHO_DEAL_SKIP_STAGE_ON_UPDATE';

    /**
     * Company setting: an update to an existing Zoho lead never replaces a Description Zoho already has,
     * for a company whose reps keep their notes there and never get them pulled back to Kanvas. An empty
     * one is still filled, and the create still sends it.
     */
    case ZOHO_LEAD_SKIP_DESCRIPTION_ON_UPDATE = 'ZOHO_LEAD_SKIP_DESCRIPTION_ON_UPDATE';

    /**
     * Company maps of Zoho field => URL template, one per module. Placeholders: {zoho_lead_id},
     * {lead_id}, {lead_uuid} (deal: {zoho_deal_id}, {deal_id}, {deal_uuid}).
     */
    case ZOHO_LEAD_ID_LINK_FIELDS = 'ZOHO_LEAD_ID_LINK_FIELDS';
    case ZOHO_DEAL_ID_LINK_FIELDS = 'ZOHO_DEAL_ID_LINK_FIELDS';

    /**
     * Set by CreateLeadWithZohoDuplicateCheckJob on the existing lead it reassigns. If that lead's first
     * push to Zoho is still queued, the push uses this owner.
     */
    case ZOHO_DUPLICATE_OWNER_ID = 'ZOHO_DUPLICATE_OWNER_ID';

    /**
     * Company setting: the Zoho Lead_Status picklist label (e.g. "Hot") a lead moves to once a Get Docs
     * submission carries at least one file. Unset means the submission changes no status.
     */
    case ZOHO_GET_DOCS_LEAD_STATUS = 'ZOHO_GET_DOCS_LEAD_STATUS';

    /**
     * Company setting: the company's reps type mobile numbers into Zoho's `Phone` field, so the pull
     * stores it as a cellphone, which is the contact type that gets an SMS channel.
     */
    case ZOHO_PHONE_IS_MOBILE = 'ZOHO_PHONE_IS_MOBILE';

    /**
     * Zoho's `$converted_detail` (deal, contact, account ids) stored on the lead once Zoho reports
     * it converted. A converted lead is read-only in Zoho, so anything that would write to it goes to
     * the deal instead, and nothing asks Zoho twice.
     */
    case ZOHO_LEAD_CONVERTED_DETAIL = 'ZOHO_LEAD_CONVERTED_DETAIL';
}
