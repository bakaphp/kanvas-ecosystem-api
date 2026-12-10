<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Reynolds;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\Connectors\Reynolds\Actions\PushLeadAction;
use Kanvas\Connectors\Reynolds\Enums\ConfigurationEnum;
use Kanvas\Connectors\Reynolds\Enums\CustomFieldEnum;
use Kanvas\Connectors\Reynolds\Exceptions\LeadPredatesReynoldsException;
use Kanvas\Guild\Leads\Models\Lead;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Serial: it sets and restores a company setting, which is Redis-backed and shared by every parallel process.
 *
 * Only the refusal is tested: a lead newer than the connection goes on to the real SOAP client.
 */
#[Group('serial')]
final class PushLeadPredatesReynoldsTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem'];

    private mixed $previousDealerNumber = null;

    protected function setUp(): void
    {
        parent::setUp();

        $key = ConfigurationEnum::REYNOLDS_DEALER_NUMBER->value;
        $this->previousDealerNumber = $this->company()->get($key);
        $this->company()->set($key, 'TESTDEALER001');

        CompaniesSettings::query()
            ->where('companies_id', $this->company()->getId())
            ->where('name', $key)
            ->update(['created_at' => '2026-01-15 12:00:00']);
    }

    protected function tearDown(): void
    {
        $key = ConfigurationEnum::REYNOLDS_DEALER_NUMBER->value;
        $this->previousDealerNumber === null
            ? $this->company()->del($key)
            : $this->company()->set($key, $this->previousDealerNumber);

        parent::tearDown();
    }

    public function testALeadOlderThanTheConnectionIsNotInsertedAsANewProspect(): void
    {
        $user = auth()->user();
        $lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create();
        DB::connection('crm')
            ->table('leads')
            ->where('id', $lead->getId())
            ->update(['created_at' => '2023-05-18 19:46:30']);
        $lead->refresh();

        try {
            new PushLeadAction($lead)->execute();
            $this->fail('a lead from before Reynolds was connected must not be inserted');
        } catch (LeadPredatesReynoldsException) {
        }

        $this->assertEmpty($lead->refresh()->get(CustomFieldEnum::PROSPECT_ID->value));
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }
}
