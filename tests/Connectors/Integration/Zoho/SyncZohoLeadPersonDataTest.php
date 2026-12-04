<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Zoho;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Zoho\Actions\SyncZohoLeadAction;
use Kanvas\Connectors\Zoho\DataTransferObject\ZohoLead;
use Kanvas\Connectors\Zoho\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Leads\Actions\CreateLeadReceiverAction;
use Kanvas\Guild\Leads\DataTransferObject\LeadReceiver as LeadReceiverData;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadReceiver;
use Kanvas\Guild\Leads\Models\LeadSource;
use Kanvas\Guild\Support\Setup;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Kanvas\Workflow\Rules\Actions\WireRuleAction;
use Kanvas\Workflow\Rules\DynamicRuleWorkflow;
use Kanvas\Workflow\Rules\Enums\ActionKindEnum;
use Kanvas\Workflow\Rules\Models\Action;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Zoho\Concerns\StubsZohoLeadModule;
use Tests\TestCase;
use Webleit\ZohoCrmApi\Models\Record;
use Webleit\ZohoCrmApi\Modules\Module;
use Webleit\ZohoCrmApi\Modules\Records as ZohoRecordsModule;

#[Group('serial')]
final class SyncZohoLeadPersonDataTest extends TestCase
{
    use StubsZohoLeadModule;

    private const array FIELDS_MAP = [
        'street' => ['name' => 'Street', 'type' => 'string'],
        'city' => ['name' => 'City', 'type' => 'string'],
        'state' => ['name' => 'State', 'type' => 'string'],
        'zip' => ['name' => 'Zip_Code', 'type' => 'string'],
        'Date_of_Birth' => ['name' => 'Date_of_Birth', 'type' => 'string'],
    ];

    public function testNewLeadStoresAddressAndDobOnPersonAndLead(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));

        $this->assertInstanceOf(Lead::class, $lead);
        $this->assertSame('1985-04-12', $lead->people->dob->format('Y-m-d'));

        $address = $lead->people->getDefaultAddress();
        $this->assertSame('742 Evergreen Terrace', $address->address);
        $this->assertSame('Springfield', $address->city);
        $this->assertSame('IL', $address->state);
        $this->assertSame('62704', $address->zip);

        $this->assertSame('742 Evergreen Terrace', $lead->get('street'));
        $this->assertEquals('62704', $lead->get('zip'));
        $this->assertSame('1985-04-12', $lead->get('Date_of_Birth'));
    }

    public function testAPulledLeadIsInSyncSoPushingItBackSendsNothing(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));
        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '1 Infinite Loop'));

        $module = $this->createMock(ZohoRecordsModule::class);
        $module->method('get')->willReturn(new Record(['id' => $zohoLeadId], $module));
        $module->expects($this->never())->method('update');

        $this->assertSame([], $this->action($lead, $module)->execute());
    }

    /**
     * SyncZohoLeadFromReceiverJob opens channels only when this holds, so an existing lead is not set up twice.
     */
    public function testOnlyTheSyncThatCreatesTheLeadReportsItAsRecentlyCreated(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $first = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));
        $second = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
    }

    public function testExistingLeadUpdatesPersonAddressAndDob(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $first = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));
        $originalAddressId = $first->people->getDefaultAddress()->getKey();

        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '1 Infinite Loop'));

        $people = $lead->people->fresh();
        $this->assertSame('1 Infinite Loop', $people->getDefaultAddress()->address);
        $this->assertSame($originalAddressId, $people->getDefaultAddress()->getKey());
        $this->assertSame(1, $people->address()->count());
        $this->assertSame('1985-04-12', $people->dob->format('Y-m-d'));
        $this->assertSame('1 Infinite Loop', $lead->get('street'));
    }

    public function testExistingLeadMergesNewContactsWithoutDroppingTheOldOnes(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $first = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));
        $originalEmail = $first->people->getEmails()->first()->value;

        $lead = $this->syncAction($zohoLeadId)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Phone' => '(939) 555-0113'])
        );

        $people = $lead->people->fresh();
        $this->assertCount(2, $people->getEmails(), 'the first sync email stays, the second one is added');
        $this->assertContains($originalEmail, $people->getEmails()->pluck('value')->all());
        $this->assertSame('9395550113', $people->getPhones()->first()->value);
    }

    public function testZohoPhoneIsStoredAsAPhoneByDefault(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $lead = $this->syncAction($zohoLeadId)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Phone' => '(939) 555-0113'])
        );

        $people = $lead->people->fresh();
        $this->assertSame('9395550113', $people->getPhones()->first()->value);
        $this->assertCount(0, $people->getCellPhones());
    }

    public function testZohoPhoneIsStoredAsACellphoneWhenTheCompanySaysItIsMobile(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $lead = $this->syncAction($zohoLeadId, phoneIsMobile: true)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Phone' => '(939) 555-0113'])
        );

        $people = $lead->people->fresh();
        $this->assertSame('9395550113', $people->getCellPhones()->first()->value);
        $this->assertCount(0, $people->getPhones());
        $this->assertSame('9395550113', ZohoLead::fromLead($lead)->toArray()['Phone'], 'the push still fills Zoho Phone');
    }

    public function testWithoutTheSettingAZohoMobileIsNotPushedBackAsPhone(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $lead = $this->syncAction($zohoLeadId)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Mobile' => '(939) 555-0199'])
        );

        $this->assertSame('9395550199', $lead->people->fresh()->getCellPhones()->first()->value);
        $this->assertArrayNotHasKey('Phone', ZohoLead::fromLead($lead)->toArray());
    }

    public function testZohoMobileIsStoredAsTheFirstCellphone(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $lead = $this->syncAction($zohoLeadId, phoneIsMobile: true)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', [
                'Phone' => '(939) 555-0113',
                'Mobile' => '(939) 555-0199',
            ])
        );

        $cellphones = $lead->people->fresh()->getCellPhones()->sortBy('weight')->pluck('value')->all();
        $this->assertSame(['9395550199', '9395550113'], array_values($cellphones));
    }

    public function testExistingLeadKeepsThePersonNameWhenZohoSendsNone(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));

        $record = $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace')->getData();
        unset($record['First_Name'], $record['Last_Name'], $record['Full_Name']);
        $lead = $this->syncAction($zohoLeadId)->execute(new Record($record, Mockery::mock(Module::class)));

        $people = $lead->people->fresh();
        $this->assertSame('Homer', $people->firstname);
        $this->assertSame('Simpson', $people->lastname);
    }

    public function testMirrorsThePersonsAddressOntoTheLeadsCustomFields(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));

        $this->assertSame('742 Evergreen Terrace', $lead->get('address'));
        $this->assertSame('Springfield', $lead->get('city'));
        $this->assertSame('IL', $lead->get('state'));
        $this->assertEquals('62704', $lead->get('zip'));
    }

    public function testANewLeadKeepsNoPlaceholderStreetFromZoho(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();

        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, 'Not Provided'));

        $this->assertNull($lead->people->getDefaultAddress());
        $this->assertNull($lead->get('street'));
        $this->assertNull($lead->get('address'));
        $this->assertEquals('62704', $lead->get('zip'));
    }

    /**
     * An apply form saves the real street, then pulls from Zoho before the queued
     * push has run, so Zoho still holds LendingTree's "Not Provided". That pull must neither write the
     * stand-in back nor mark Street as synced, or the push never sends the real street.
     */
    public function testAPlaceholderStreetInZohoKeepsTheKanvasStreetAndThePushSendsIt(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $street = '12 Maple Avenue';
        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, 'Not Provided'));
        $lead->set('street', $street);
        $lead->people->replaceDefaultAddress(Address::fromArray([
            'address' => $street,
            'city' => 'Springfield',
            'state' => 'IL',
            'zip' => '62704',
            'is_default' => true,
        ]));

        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, 'Not Provided'));

        $this->assertSame($street, $lead->people->fresh()->getDefaultAddress()->address);
        $this->assertSame($street, $lead->get('street'));
        $this->assertSame($street, $lead->get('address'));

        $module = $this->createMock(ZohoRecordsModule::class);
        $module->method('get')->willReturn(new Record(['id' => $zohoLeadId], $module));
        $module->expects($this->once())->method('update')->with($zohoLeadId, ['Street' => $street]);

        $this->action($lead->fresh(), $module)->execute();
    }

    /**
     * Zoho fires the webhook on every edit, so a pull that reached a rule pushing the lead back
     * would overwrite what was just changed in Zoho (a reassigned owner) with Kanvas's old value.
     */
    public function testUpdatingAnExistingLeadFiresNoWorkflows(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $zohoLeadId = 'zoho-' . uniqid();
        $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));

        $action = Action::factory()->create(['kind' => ActionKindEnum::WORKFLOW->value]);
        $rule = new WireRuleAction(
            $app,
            $company->getId(),
            Lead::class,
            WorkflowEnum::CREATE_CUSTOM_FIELD->value,
            $action->model_name,
            'Zoho pull silence test',
            'test',
        )->execute();
        $this->assertNotNull($rule);

        try {
            $before = StoredWorkflow::query()->where('class', DynamicRuleWorkflow::class)->count();

            $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '1 Infinite Loop'));

            $this->assertSame('1 Infinite Loop', $lead->get('street'));
            $this->assertSame($before, StoredWorkflow::query()->where('class', DynamicRuleWorkflow::class)->count());
        } finally {
            // Only the rule: the factory hands back the catalogued `actions` row when the activity
            // is already there, and that row is every tenant's, never this test's to delete.
            $rule->delete();
        }
    }

    public function testNewLeadGetsTheZohoLeadSourceCreatingItWhenMissing(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $sourceName = 'AgentPlatform ' . uniqid();

        $lead = $this->syncAction($zohoLeadId)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Lead_Source' => $sourceName])
        );

        $source = $lead->source;
        $this->assertSame($sourceName, $source->name);
        $this->assertSame($lead->companies_id, $source->companies_id);
        $this->assertSame($lead->apps_id, $source->apps_id);
    }

    public function testExistingLeadMatchesTheCompanysSourceWithoutOverwritingIt(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $sourceName = 'Referral ' . uniqid();
        $company = auth()->user()->getCurrentCompany();
        $existing = LeadSource::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'name' => $sourceName,
            'description' => 'set by an admin',
            'is_active' => 1,
            'leads_types_id' => 0,
        ]);

        $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));
        $lead = $this->syncAction($zohoLeadId)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Lead_Source' => $sourceName])
        );

        $this->assertSame($existing->getId(), $lead->fresh()->leads_sources_id);
        $this->assertSame('set by an admin', $existing->fresh()->description);
        $this->assertSame(1, LeadSource::query()->fromCompany($company)->where('name', $sourceName)->count());
    }

    public function testExistingLeadKeepsItsSourceWhenZohoSendsNone(): void
    {
        $zohoLeadId = 'zoho-' . uniqid();
        $first = $this->syncAction($zohoLeadId)->execute(
            $this->zohoRecord($zohoLeadId, '742 Evergreen Terrace', ['Lead_Source' => 'Web ' . uniqid()])
        );

        $lead = $this->syncAction($zohoLeadId)->execute($this->zohoRecord($zohoLeadId, '742 Evergreen Terrace'));

        $this->assertSame($first->leads_sources_id, $lead->fresh()->leads_sources_id);
    }

    private function syncAction(string $zohoLeadId, bool $phoneIsMobile = false): SyncZohoLeadAction
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $company->set(CustomFieldEnum::FIELDS_MAP->value, self::FIELDS_MAP);

        if ($phoneIsMobile) {
            $company->set(CustomFieldEnum::ZOHO_PHONE_IS_MOBILE->value, true);
        } else {
            $company->del(CustomFieldEnum::ZOHO_PHONE_IS_MOBILE->value);
        }

        new Setup($app, $user, $company)->run();

        return new SyncZohoLeadAction(
            $app,
            $company,
            $this->receiver(),
            $zohoLeadId
        );
    }

    private function receiver(): LeadReceiver
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        return new CreateLeadReceiverAction(
            new LeadReceiverData(
                app: $app,
                branch: $company->defaultBranch,
                user: $user,
                agent: $user,
                name: 'zoho-test',
                source: 'zoho',
                isDefault: true
            )
        )->execute();
    }

    private function zohoRecord(string $zohoLeadId, string $street, array $extra = []): Record
    {
        return new Record($extra + [
            'id' => $zohoLeadId,
            'First_Name' => 'Homer',
            'Last_Name' => 'Simpson',
            'Full_Name' => 'Homer Simpson',
            'Email' => 'homer-' . uniqid() . '@example.com',
            'Lead_Status' => 'New',
            'Street' => $street,
            'City' => 'Springfield',
            'State' => 'IL',
            'Zip_Code' => '62704',
            'Date_of_Birth' => '1985-04-12',
        ], Mockery::mock(Module::class));
    }
}
