<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

/**
 * Custom fields that link Kanvas records to HubSpot ones. Link values are portal-qualified
 * (`{hub_id}:{object_id}`, see HubSpotLink), so a link made with one HubSpot account never matches
 * under another.
 */
enum CustomFieldEnum: string
{
    case DEAL_ID = 'hubspot_deal_id';
    case DEAL_DELETED_AT = 'hubspot_deal_deleted_at';
    case DEAL_PUSHED = 'hubspot_deal_pushed';

    case CONTACT_ID = 'hubspot_contact_id';
    case CONTACT_DELETED_AT = 'hubspot_contact_deleted_at';
    case CONTACT_PUSHED = 'hubspot_contact_pushed';

    case COMPANY_ID = 'hubspot_company_id';
    case COMPANY_DELETED_AT = 'hubspot_company_deleted_at';
    case COMPANY_PUSHED = 'hubspot_company_pushed';

    case ENGAGEMENT_ID = 'hubspot_engagement_id';

    case PIPELINE_ID = 'hubspot_pipeline_id';

    /**
     * The marker kept next to a link when HubSpot deleted the record; null for links that have none.
     */
    public function deletedMarker(): ?self
    {
        return match ($this) {
            self::DEAL_ID => self::DEAL_DELETED_AT,
            self::CONTACT_ID => self::CONTACT_DELETED_AT,
            self::COMPANY_ID => self::COMPANY_DELETED_AT,
            default => null,
        };
    }
}
