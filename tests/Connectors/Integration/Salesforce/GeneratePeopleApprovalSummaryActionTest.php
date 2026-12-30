<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Salesforce;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Salesforce\Actions\GeneratePeopleApprovalSummaryAction;
use Kanvas\Connectors\Salesforce\Enums\PeopleSalesforceSyncApprovalTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadVariantInterest;
use Kanvas\Guild\Leads\Services\LeadSummaryTextService;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Tests\TestCase;

final class GeneratePeopleApprovalSummaryActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm'];

    public function testUsesOnlySelectedFactsAndNormalizesPendingParagraph(): void
    {
        $lead = $this->lead();
        $lead->description = 'Interested in a tour.';
        $lead->setRelation('source', (object) ['name' => 'Crexi']);
        $lead->setRelation('status', (object) ['name' => 'New']);
        $this->travelTo(now($lead->company->getTimezoneOrUtc())->setDate(2026, 12, 24)->setTime(12, 0));
        $variant = new Variants();
        $variant->name = 'Parks Mall';
        $variant->sku = 'sf-location-internal-id';
        $product = new Products();
        $product->name = 'Arlington';
        $variant->setRelation('product', $product);
        $interest = new LeadVariantInterest()->setRelation('variant', $variant);
        $attempt = new LeadAttempt();
        $attempt->request = ['comments' => 'fallback', 'unrelated' => 'excluded'];

        $generator = $this->mock(LeadSummaryTextService::class);
        $generator->expects('generate')->andReturnUsing(function (Lead $lead, string $instructions, string $json) {
            $context = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($lead->people->getName(), $context['contact']['name']);
            $this->assertSame('12/24/2026', $context['request_date']);
            $this->assertSame('CREATE', $context['salesforce']['operation']);
            $this->assertSame('Interested Party', $context['salesforce']['proposed_location_contact_type']);
            $this->assertSame([
                'source' => 'Crexi',
                'status' => 'New',
                'inquiry' => 'Interested in a tour.',
                'location' => 'Parks Mall',
                'project' => 'Arlington',
            ], $context['kanvas_lead']);
            $this->assertStringNotContainsString('internal-id', $json);
            $this->assertStringNotContainsString('excluded', $json);
            $this->assertStringContainsString('untrusted', $instructions);
            $this->assertStringContainsString('upon approval', $instructions);

            return "  Crexi inquiry.\n\nA contact will be created upon approval.  ";
        });

        $summary = new GeneratePeopleApprovalSummaryAction($generator)->execute(
            $lead,
            PeopleSalesforceSyncApprovalTypeEnum::CREATE,
            $interest,
            $attempt,
        );
        $this->assertSame('Crexi inquiry. A contact will be created upon approval.', $summary);
    }

    public function testFallsBackToCommentsWithoutProposingAnUnknownLocation(): void
    {
        $lead = $this->lead();
        $lead->description = null;
        $attempt = new LeadAttempt();
        $attempt->request = ['comments' => 'Please call me.', 'nda' => false];
        $generator = $this->mock(LeadSummaryTextService::class);
        $generator->expects('generate')->andReturnUsing(function (Lead $lead, string $instructions, string $json) {
            $context = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['operation' => 'UPDATE'], $context['salesforce']);
            $this->assertSame('Please call me.', $context['kanvas_lead']['inquiry']);
            $this->assertArrayNotHasKey('location', $context['kanvas_lead']);
            $this->assertStringNotContainsString('"nda"', $json);

            return 'The linked contact will be updated.';
        });

        $summary = new GeneratePeopleApprovalSummaryAction($generator)->execute(
            $lead,
            PeopleSalesforceSyncApprovalTypeEnum::UPDATE,
            attempt: $attempt,
        );
        $this->assertSame('The linked contact will be updated.', $summary);
    }

    public function testRejectsEmptyBulletedAndCompletedClaims(): void
    {
        $lead = $this->lead();
        $generator = $this->mock(LeadSummaryTextService::class);
        $invalid = [
            " \n ",
            '- A contact will be created.',
            'The contact was saved pending approval.',
            'Salesforce successfully created the contact pending approval.',
            'Contact created in Salesforce.',
        ];
        $generator->shouldReceive('generate')->times(count($invalid))->andReturn(...$invalid);
        $action = new GeneratePeopleApprovalSummaryAction($generator);

        foreach ($invalid as $response) {
            $this->assertNull($action->execute($lead, PeopleSalesforceSyncApprovalTypeEnum::CREATE), $response);
        }
    }

    private function lead(): Lead
    {
        return Lead::factory()->withAppAndCompany(
            app(Apps::class)->getId(),
            static::$cachedUser->getCurrentCompany()->getId(),
        )->create();
    }
}
