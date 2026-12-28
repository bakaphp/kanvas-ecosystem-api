<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Illuminate\Support\Facades\Auth;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PushLeadAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;
use ReflectionClass;
use Tests\Connectors\SalesAssist\LinkedFields\Concerns\BuildsLinkedFieldsLead;
use Tests\TestCase;

final class PushLeadCoBuyerScopeTest extends TestCase
{
    use BuildsLinkedFieldsLead;

    public function testACoBuyerFromAnotherCompanyIsNeverSentToTheLeadsDealership(): void
    {
        $lead = $this->makeLead();
        $otherCompany = Companies::factory()->create([
            'users_id' => Auth::id(),
            'is_active' => 1,
        ]);
        $coBuyer = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($otherCompany->getId())
            ->withUserId(Auth::id())
            ->create();
        $this->addCoBuyer($lead, $coBuyer);

        // Built without its constructor so no VinSolutions credential exists: any push would fail loudly.
        $reflection = new ReflectionClass(PushLeadAction::class);
        $action = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('lead')->setValue($action, $lead);

        $this->assertNull($reflection->getMethod('addCoBuyer')->invoke($action));
        $this->assertEmpty($lead->get(CustomFieldEnum::LEAD_CO_BUYER_PROCESSED->value));
    }
}
