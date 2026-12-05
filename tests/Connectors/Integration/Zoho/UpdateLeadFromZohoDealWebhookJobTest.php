<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Zoho;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Zoho\Enums\CustomFieldEnum;
use Kanvas\Connectors\Zoho\Jobs\UpdateLeadFromZohoDealWebhookJob;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use Tests\TestCase;

final class UpdateLeadFromZohoDealWebhookJobTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'workflow'];

    private Apps $testApp;
    private Companies $company;
    private Users $user;
    private Lead $lead;
    private string $zohoLeadId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = Companies::getById($this->user->getCurrentCompany()->getId());
        $this->zohoLeadId = (string) fake()->unique()->numerify('2896936############');

        $this->lead = Lead::factory()
            ->withAppAndCompany($this->testApp->getId(), $this->company->getId())
            ->create();
        $this->lead->set(CustomFieldEnum::ZOHO_LEAD_ID->value, $this->zohoLeadId);
    }

    public function testAFundedDealKeepsItsAmountAndClosingDateOnTheLead(): void
    {
        $result = $this->runWebhook([
            'Stage' => 'Paid - Won',
            'Amount' => 28000,
            'Closing_Date' => '2026-12-04',
        ]);

        $lead = $this->lead->fresh();
        $this->assertSame('Zoho Lead updated from Deal webhook successfully', $result['message']);
        $this->assertSame('Paid - Won', $lead->statusName());
        $this->assertEquals(28000, $lead->get(CustomFieldEnum::ZOHO_DEAL_AMOUNT->value));
        $this->assertSame('2026-12-04', $lead->get(CustomFieldEnum::ZOHO_DEAL_CLOSING_DATE->value));
    }

    public function testADealWithNoAmountWritesNothing(): void
    {
        $this->runWebhook(['Stage' => 'In Underwriting']);

        $lead = $this->lead->fresh();
        $this->assertNull($lead->get(CustomFieldEnum::ZOHO_DEAL_AMOUNT->value));
        $this->assertNull($lead->get(CustomFieldEnum::ZOHO_DEAL_CLOSING_DATE->value));
    }

    public function testAnAmountClearedInZohoIsClearedOnTheLead(): void
    {
        $this->lead->set(CustomFieldEnum::ZOHO_DEAL_AMOUNT->value, 28000);

        $this->runWebhook([
            'Stage' => 'Contract Sent - Lost',
            'Closing_Date' => '2026-12-04',
        ]);

        $lead = $this->lead->fresh();
        $this->assertNull($lead->get(CustomFieldEnum::ZOHO_DEAL_AMOUNT->value));
        $this->assertSame('2026-12-04', $lead->get(CustomFieldEnum::ZOHO_DEAL_CLOSING_DATE->value));
    }

    private function runWebhook(array $deal): array
    {
        $receiver = ReceiverWebhook::factory()->create([
            'apps_id' => $this->testApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            'configuration' => [],
        ]);

        $call = ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $receiver->getId(),
            'url' => 'https://graphapi.kanvas.dev/v1/receiver/' . $receiver->uuid,
            'headers' => [],
            'payload' => ['DealID' => '2896936000578004345'],
            'raw_payload' => '{}',
            'status' => 'pending',
            'results' => [],
        ]);

        $zohoDeal = ['ZCRM_Lead_ID' => $this->zohoLeadId, ...$deal];

        $job = new class ($call, $zohoDeal) extends UpdateLeadFromZohoDealWebhookJob {
            public function __construct(ReceiverWebhookCall $call, private readonly array $zohoDeal)
            {
                parent::__construct($call);
            }

            protected function fetchDeal(string $zohoDealId): array
            {
                return $this->zohoDeal;
            }
        };

        $result = $job->handle();

        $this->assertSame('success', $call->fresh()->status, json_encode($call->fresh()->exception));

        return $result;
    }
}
