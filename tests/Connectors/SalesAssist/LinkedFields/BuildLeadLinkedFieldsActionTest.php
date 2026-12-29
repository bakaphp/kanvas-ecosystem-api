<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\BuildLeadLinkedFieldsAction;
use Kanvas\Connectors\SalesAssist\LinkedFields\LinkedFieldsSource;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum as VinSolutionCustomFieldEnum;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Tests\Connectors\SalesAssist\LinkedFields\Concerns\BuildsLinkedFieldsLead;
use Tests\TestCase;

final class BuildLeadLinkedFieldsActionTest extends TestCase
{
    use BuildsLinkedFieldsLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'action_engine', 'social', 'ecosystem'];

    public function testTheContactComesFromTheLeadsPerson(): void
    {
        $lead = $this->makeLead();
        $lead->set(VinSolutionCustomFieldEnum::LEADS->value, '555');

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('Ana Diaz', $fields['contact.name']);
        $this->assertSame('Ana', $fields['contact.firstname']);
        $this->assertSame('04-15-1990', $fields['contact.dob_new_format']);
        $this->assertSame('3055550100', $fields['contact.phone']);
        $this->assertSame('ana.diaz@example.com', $fields['contact.email']);
        $this->assertSame('100 Ocean Dr', $fields['contact.address.address']);
        $this->assertSame('Miami', $fields['contact.address.city']);
        $this->assertSame('Florida', $fields['contact.address.state']);
        $this->assertSame('33139', $fields['contact.address.zip']);
        $this->assertSame('555', $fields['lead.external.id']);
        $this->assertSame(auth()->user()->fullName(), $fields['lead.salesman']);
        $this->assertSame($lead->company->name, $fields['company.name']);
    }

    public function testTheLeadOwnerIsTheCrmsSalesRepOrElseTheOwner(): void
    {
        $lead = $this->makeLead();
        $this->assertSame(
            auth()->user()->fullName(),
            new BuildLeadLinkedFieldsAction($lead)->execute()['lead.owner']
        );

        $lead->set(VinSolutionCustomFieldEnum::LEAD_SALES_REP->value, 'Rita Rep');
        $this->assertSame('Rita Rep', new BuildLeadLinkedFieldsAction($lead)->execute()['lead.owner']);

        $lead->set(VinSolutionCustomFieldEnum::LEAD_SALES_REP->value, '');
        $this->assertSame('', new BuildLeadLinkedFieldsAction($lead)->execute()['lead.owner']);
    }

    public function testTheLeadOwnerIsBlankWithoutAnOwner(): void
    {
        $lead = $this->makeLead();
        $lead->leads_owner_id = 0;
        $lead->saveQuietly();

        $this->assertSame('', new BuildLeadLinkedFieldsAction($lead->refresh())->execute()['lead.owner']);
    }

    public function testTheContactShownIsThePersonsHighestPriorityOne(): void
    {
        $lead = $this->makeLead();
        $lead->people->addEmail('priority@example.com', weight: 5);
        $lead->people->addPhone('3055550188', weight: 9);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('priority@example.com', $fields['contact.email']);
        $this->assertSame('3055550100', $fields['contact.phone'], 'a cell phone still comes before a home phone');
    }

    /**
     * The legacy app saves the editor under the lead's old model name and Kanvas under the current
     * one, so a lead can hold both copies.
     */
    public function testTheNewestCopyOfTheEditorsValuesWinsWhicheverModelNameHoldsIt(): void
    {
        $lead = $this->makeLead();
        $lead->set('actions_pdf_custom_form', ['contact.name' => 'Saved by Kanvas']);

        $this->travel(5)->seconds();
        $this->saveLegacyEditorCopy($lead, ['contact.name' => 'Saved by legacy']);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();
        $this->assertSame('Saved by legacy', $fields['contact.name']);

        $this->travel(5)->seconds();
        $lead->set('actions_pdf_custom_form', ['contact.name' => 'Saved by Kanvas again']);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();
        $this->assertSame('Saved by Kanvas again', $fields['contact.name']);
    }

    public function testTheCoBuyerIsTheCoBuyerParticipant(): void
    {
        $lead = $this->makeLead();
        $coBuyer = $this->makePerson('Carlos', 'Ruiz', '1988-01-02');
        $coBuyer->addCellPhone('3055550177');
        $this->addCoBuyer($lead, $coBuyer);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('3055550177', $fields['lead.participants.phone']);
        $this->assertSame('Carlos Ruiz', $fields['lead.co-buyer.name']);
        $this->assertSame('Carlos', $fields['lead.participants.firstname']);
        $this->assertSame('01/02/1988', $fields['lead.participants.dob']);
    }

    public function testTheVehiclesComeFromWhatTheCrmPullStoredOnTheLead(): void
    {
        $lead = $this->makeLead();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'vin' => '1HGCM82633A004352',
            'year' => 2024,
            'make' => 'Honda',
            'model' => 'Accord',
            'trim' => 'EX',
            'stockNumber' => 'A123',
            'isNew' => true,
            'mileage' => 1200,
            'exteriorColor' => 'Blue',
        ]);
        $lead->set(LeadCustomFieldEnum::TRADE_IN->value, [
            'vin' => '2T1BURHE0JC000001',
            'year' => 2018,
            'make' => 'Toyota',
            'model' => 'Corolla',
            'mileage' => 45000,
            'value' => 12000,
            'payOff' => 4000.5,
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('A123', $fields['lead.vehicle-info.stk_number']);
        $this->assertSame('New', $fields['lead.vehicle-info.condition']);
        $this->assertSame(2024, $fields['lead.vehicle-info.year']);
        $this->assertSame('Accord', $fields['lead.sold-vehicle.model']);
        $this->assertSame('1,200', $fields['lead.vehicle-info.odometer']);
        $this->assertSame('3A004352', $fields['lead.sold-vehicle.vin_last_8']);
        $this->assertSame('Blue', $fields['lead.sold-vehicle.ext_color']);

        $this->assertSame('Corolla', $fields['lead.trade-in.model']);
        $this->assertSame('45,000', $fields['lead.trade-in.odometer']);
        $this->assertSame('12000.00', $fields['lead.trade-in.value']);
        $this->assertSame('4000.50', $fields['lead.trade-in.payoff']);
        $this->assertSame('7999.50', $fields['lead.trade-in.net_allowance']);
    }

    public function testAVinSolutionsVehicleIsReadFromItsInventoryEntry(): void
    {
        $lead = $this->makeLead();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'inventoryType' => 'USED',
            'autoEntity' => [
                'year' => 2021,
                'make' => 'Ford',
                'model' => 'F-150',
                'vin' => '1FTFW1E50MFA00001',
                'mileage' => '23,456',
                'engineName' => 'V8',
            ],
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('Used', $fields['lead.vehicle-info.condition']);
        $this->assertSame(2021, $fields['lead.vehicle-info.year']);
        $this->assertSame('F-150', $fields['lead.vehicle-info.model']);
        $this->assertSame('23,456', $fields['lead.vehicle-info.odometer']);
        $this->assertSame('V8', $fields['lead.sold-vehicle.cylinders']);
    }

    public function testTheSubmittedFormsFillPayoffInsuranceAndTitle(): void
    {
        $lead = $this->makeLead();
        $this->submit($lead, ActionEnum::PAYOFF_FORM, [
            'bank_information' => [
                'name' => 'Ally',
                'good_until' => '2026-12-31',
                'overnight_physical' => ['city' => 'Detroit'],
            ],
            'account_number' => ['value' => 'AC-1'],
        ]);
        $this->submit($lead, ActionEnum::CREDIT_APP, [
            'insurance' => [
                'insurance_company' => 'Acme Mutual',
                'effective_dates' => ['from' => '2026-01-01', 'to' => '2026-07-01'],
            ],
            'personal' => ['first_name' => 'Ana', 'last_name' => 'Diaz', 'dob' => '1990-04-15'],
            'housing' => ['city' => ['name' => 'Miami']],
        ]);
        $this->submit($lead, ActionEnum::ADD_TRADE, [
            'title_number' => 'T-99',
            'title_electronic' => 'yes',
            'trade_value' => '11500',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('Ally', $fields['lead.payoff.bank.name']);
        $this->assertSame('12/31/2026', $fields['lead.payoff.bank.good_until']);
        $this->assertSame('Detroit', $fields['lead.payoff.bank.city']);
        $this->assertSame('AC-1', $fields['lead.payoff.bank.account_number']);
        $this->assertSame('Acme Mutual', $fields['lead.get-docs-insurance-card.insurance_company']);
        $this->assertSame('01/01/2026', $fields['lead.get-docs-insurance-card.effective_dates.from']);
        $this->assertSame('1990-04-15', $fields['lead.get-docs-valid-id.dob']);
        $this->assertSame('Miami', $fields['lead.get-docs-valid-id.address.city']);
        $this->assertSame('T-99', $fields['lead.trade-in.title_number']);
        $this->assertSame('Yes', $fields['lead.trade-in.title_is_electronic']);
        $this->assertSame('11500', $fields['lead.trade-in.value']);
    }

    public function testALeadWithNothingSubmittedStillBuilds(): void
    {
        $lead = $this->makeLead();

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame(now()->addDays(10)->format('m/d/Y'), $fields['lead.payoff.bank.good_until']);
        $this->assertSame('0.00', $fields['lead.trade-in.value']);
        $this->assertSame('0.00', $fields['prefill.total-due']);
        $this->assertSame('0.00', $fields['prefill.selling-price']);
    }

    public function testTheDealTotalsAreWorkedOutFromThePrefill(): void
    {
        $lead = $this->makeLead();
        $lead->company->set('CONVEYANCE_FEE', '899');
        $lead->set(LeadCustomFieldEnum::TRADE_IN->value, ['make' => 'Toyota', 'value' => 12000, 'payOff' => 4000.5]);
        $lead->set('actions_pdf_custom_form', [
            'prefill.selling-price' => '30,000',
            'prefill.sales-tax' => '1800',
            'lead.trade-in.value' => '12000',
            'prefill.deposit' => '500',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('899', $fields['rooftop.conveyance-fee']);
        $this->assertSame('30006.50', $fields['prefill.total-selling-price']);
        // 30006.50 - (12000 - 4000.50) + 899 + 1800 + 2
        $this->assertSame('24708.00', $fields['prefill.total-due']);
        $this->assertSame('24208.00', $fields['prefill.balance-financed']);
        $this->assertSame('32707.50', $fields['prefill.total']);
    }

    public function testThePrefillWinsAndEmptyValuesKeepWhatWasBuilt(): void
    {
        $lead = $this->makeLead();
        $lead->set('actions_pdf_custom_form', [
            'contact.name' => 'Ana M. Diaz',
            'contact.email' => '',
            'prefill.delivery_date' => '12-24-26',
            'lead.vehicle-info.stk_number' => '',
            'lead.sold-vehicle.stk_number' => 'S-9',
            'prefill.we-owe-1' => 'Floor mats',
            'lead.trade-in.tag_number' => 'TAG1',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('Ana M. Diaz', $fields['contact.name']);
        $this->assertSame('ana.diaz@example.com', $fields['contact.email']);
        $this->assertSame('12/24/2026', $fields['prefill.delivery_date']);
        $this->assertSame('S-9', $fields['lead.vehicle-info.stk_number']);
        $this->assertSame('Floor mats', $fields['prefill.we-owe-1']);
        $this->assertSame('TAG1', $fields['lead.trade-in.tag_number']);
    }

    public function testANewerSignDocsFormWinsKeyByKeyOverThePdfEditor(): void
    {
        $lead = $this->makeLead();
        $lead->set('actions_pdf_custom_form', [
            'contact.name' => 'From the editor',
            'prefill.we-owe-1' => 'Floor mats',
        ]);

        $this->travel(5)->seconds();
        $lead->set(LinkedFieldsSource::SIGN_DOCS_FIELD, [
            'contact.name' => 'From sign docs',
            'rooftop-conveyance-fee' => '750',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('From sign docs', $fields['contact.name']);
        $this->assertSame('Floor mats', $fields['prefill.we-owe-1']);
        $this->assertSame('750', $fields['rooftop.conveyance-fee']);
    }

    public function testAnOlderSignDocsFormIsIgnoredWhileThePdfEditorHasOne(): void
    {
        $lead = $this->makeLead();
        $lead->set(LinkedFieldsSource::SIGN_DOCS_FIELD, ['contact.name' => 'From sign docs']);

        $this->travel(5)->seconds();
        $lead->set('actions_pdf_custom_form', ['prefill.we-owe-1' => 'Floor mats']);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('Ana Diaz', $fields['contact.name']);
        $this->assertSame('Floor mats', $fields['prefill.we-owe-1']);
    }

    public function testTheCrmsCarReplacesAVehicleTypedForAnotherCar(): void
    {
        $lead = $this->makeLead();
        $lead->set('actions_pdf_custom_form', [
            'lead.vehicle-info.vin' => '1HGCM82633A000001',
            'lead.vehicle-info.stk_number' => 'OLD-1',
            'lead.vehicle-info.year' => 2025,
            'lead.vehicle-info.odometer' => '5,045',
            'lead.sold-vehicle.stk_number' => 'SOLD-1',
            'prefill.we-owe-1' => 'Floor mats',
        ]);

        $this->travel(5)->seconds();
        $lead->set(LinkedFieldsSource::SIGN_DOCS_FIELD, [
            'lead.vehicle-info.vin' => '1HGCM82633A000001',
            'lead.vehicle-info.stk_number' => 'OLD-1',
        ]);

        $this->travel(5)->seconds();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'vin' => '1HGCM82633A000002',
            'year' => 2026,
            'make' => 'Honda',
            'model' => 'Accord',
            'stockNumber' => 'NEW-2',
            'isNew' => true,
            'mileage' => 11,
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('NEW-2', $fields['lead.vehicle-info.stk_number']);
        $this->assertSame('1HGCM82633A000002', $fields['lead.vehicle-info.vin']);
        $this->assertSame(2026, $fields['lead.vehicle-info.year']);
        $this->assertSame('11', $fields['lead.vehicle-info.odometer']);
        $this->assertSame(
            'SOLD-1',
            $fields['lead.sold-vehicle.stk_number'],
            'the sold vehicle is not tied to the vehicle of interest'
        );
        $this->assertSame('Floor mats', $fields['prefill.we-owe-1']);
    }

    public function testValuesTypedForTheSameCarStillWin(): void
    {
        $lead = $this->makeLead();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'vin' => '1HGCM82633A000002',
            'year' => 2026,
            'stockNumber' => 'NEW-2',
        ]);
        $lead->set('actions_pdf_custom_form', [
            'lead.vehicle-info.vin' => ' 1hgcm82633a000002 ',
            'lead.vehicle-info.stk_number' => 'TYPED-2',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('TYPED-2', $fields['lead.vehicle-info.stk_number']);
    }

    public function testAPlaceholderVinInTheCrmDoesNotReplaceTheTypedVehicle(): void
    {
        $lead = $this->makeLead();
        $lead->set(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value, [
            'vin' => 'Not Available',
            'stockNumber' => 'NEW-2',
        ]);
        $lead->set('actions_pdf_custom_form', [
            'lead.vehicle-info.vin' => '1HGCM82633A000001',
            'lead.vehicle-info.stk_number' => 'TYPED-1',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('TYPED-1', $fields['lead.vehicle-info.stk_number']);
    }

    public function testTheCrmsTradeInReplacesATradeInTypedForAnotherCar(): void
    {
        $lead = $this->makeLead();
        $lead->set('actions_pdf_custom_form', [
            'lead.trade-in.vin' => '2T1BURHE0JC000001',
            'lead.trade-in.model' => 'Corolla',
            'lead.trade-in.tag_number' => 'TAG1',
        ]);
        $lead->set(LeadCustomFieldEnum::TRADE_IN->value, [
            'vin' => '2T1BURHE0JC000002',
            'year' => 2020,
            'make' => 'Toyota',
            'model' => 'Camry',
        ]);

        $fields = new BuildLeadLinkedFieldsAction($lead)->execute();

        $this->assertSame('2T1BURHE0JC000002', $fields['lead.trade-in.vin']);
        $this->assertSame('Camry', $fields['lead.trade-in.model']);
        $this->assertNull($fields['lead.trade-in.tag_number'], 'the old car\'s tag is not carried to the new one');
    }

    private function saveLegacyEditorCopy(Lead $lead, array $fields): void
    {
        AppsCustomFields::create([
            'companies_id' => $lead->companies_id,
            'users_id' => $lead->users_id,
            'model_name' => SystemModules::getLegacyNamespace(Lead::class),
            'entity_id' => $lead->getId(),
            'label' => 'actions_pdf_custom_form',
            'name' => 'actions_pdf_custom_form',
            'value' => $fields,
        ]);
    }
}
