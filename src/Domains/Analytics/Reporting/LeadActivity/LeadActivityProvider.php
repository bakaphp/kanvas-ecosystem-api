<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Reporting\LeadActivity;

use Baka\Contracts\AppInterface;
use Kanvas\Analytics\Reporting\Contracts\ReportDefinitionProviderInterface;
use Override;

/**
 * The Sales AI Performance dashboard's table, for the apps that turned the dashboard on.
 */
class LeadActivityProvider implements ReportDefinitionProviderInterface
{
    public const string APP_SETTING = 'ai_operations_dashboard';

    #[Override]
    public function definitionsFor(AppInterface $app): array
    {
        return (bool) $app->get(self::APP_SETTING) ? [new LeadActivityDefinition()] : [];
    }
}
