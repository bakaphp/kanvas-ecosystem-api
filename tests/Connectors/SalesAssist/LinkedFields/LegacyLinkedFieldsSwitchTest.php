<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields;

use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\FetchLegacyLinkedFieldsAction;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\SaveLeadLinkedFieldsAction;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\SalesAssist\LinkedFields\Concerns\BuildsLinkedFieldsLead;
use Tests\TestCase;

/**
 * Serial: the switch is an app setting, which every parallel test process reads.
 */
#[Group('serial')]
final class LegacyLinkedFieldsSwitchTest extends TestCase
{
    use BuildsLinkedFieldsLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem'];

    public function testTurningTheSwitchOnGoesBackToTheLegacyApi(): void
    {
        $lead = $this->makeLead();
        $app = $lead->app;
        $apiUrl = $app->get(FetchLegacyLinkedFieldsAction::API_URL_SETTING);

        $app->set(SaveLeadLinkedFieldsAction::FROM_LEGACY_SETTING, 1);
        $app->set(FetchLegacyLinkedFieldsAction::API_URL_SETTING, '');

        try {
            new SaveLeadLinkedFieldsAction($lead)->execute();
            $this->fail('The legacy API was not called');
        } catch (Exception $e) {
            $this->assertStringContainsString(FetchLegacyLinkedFieldsAction::API_URL_SETTING, $e->getMessage());
        } finally {
            $app->del(SaveLeadLinkedFieldsAction::FROM_LEGACY_SETTING);
            $this->restoreSetting($app, FetchLegacyLinkedFieldsAction::API_URL_SETTING, $apiUrl);
        }
    }

    /**
     * Redis keeps app settings across tests and never rolls back, so the original value goes back by hand.
     */
    private function restoreSetting(Apps $app, string $key, mixed $value): void
    {
        if ($value === null) {
            $app->del($key);

            return;
        }

        $app->set($key, $value);
    }
}
