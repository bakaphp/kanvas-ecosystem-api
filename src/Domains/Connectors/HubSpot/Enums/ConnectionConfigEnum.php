<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Keys HubSpot keeps on its integration row's config, besides the consent receiver's uuid
 * (IntegrationsCompany::OAUTH_RECEIVER). All of them are learned after consent, so a save carries
 * them over (HubSpotHandler::persistedConfig()).
 */
enum ConnectionConfigEnum: string
{
    /**
     * The HubSpot account the company connected; inbound events are routed by it.
     */
    case HUB_ID = 'hub_id';

    case SYNC_STATE = IntegrationsCompany::SYNC_STATE;

    /**
     * Where the reconciler resumes from (ISO-8601).
     */
    case WATERMARK = 'watermark';

    /**
     * The Kanvas pipeline linked to HubSpot's default deal pipeline: where a lead with no stage starts.
     */
    case DEFAULT_PIPELINE = 'default_pipeline';

    /**
     * Kanvas pipeline id => why HubSpot refused to create it. Its leads stay in Kanvas.
     */
    case UNLINKED_PIPELINES = 'unlinked_pipelines';

    /**
     * The refused pipelines as sentences for the customer, shown beside `synced` (`sync_issues`).
     */
    case SYNC_ISSUES = IntegrationsCompany::SYNC_ISSUES;

    /**
     * Objects whose queued sync ran out of tries, for the next reconciler run (HubSpotRetries).
     */
    case RETRIES = 'retries';
}
