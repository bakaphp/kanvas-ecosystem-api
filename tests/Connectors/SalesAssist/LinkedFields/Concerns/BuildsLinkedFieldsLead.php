<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields\Concerns;

use Illuminate\Support\Str;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Actions\Models\Action;
use Kanvas\ActionEngine\Actions\Models\CompanyAction;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\ActionEngine\Pipelines\Models\Pipeline;
use Kanvas\ActionEngine\Pipelines\Models\PipelineStage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\ContactType;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Models\PeopleRelationship;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Social\Messages\Models\Message;

trait BuildsLinkedFieldsLead
{
    protected function makeLead(): Lead
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $people = $this->makePerson('Ana', 'Diaz', '1990-04-15');

        $people->contacts()->create([
            'contacts_types_id' => ContactType::getByName(ContactTypeEnum::CELLPHONE->getName())->getId(),
            'value' => '3055550100',
        ]);
        $people->contacts()->create([
            'contacts_types_id' => ContactType::getByName(ContactTypeEnum::EMAIL->getName())->getId(),
            'value' => 'ana.diaz@example.com',
        ]);
        $people->address()->create([
            'address' => '100 Ocean Dr',
            'address_2' => 'Apt 4',
            'city' => 'Miami',
            'state' => 'FL',
            'zip' => '33139',
            'is_default' => 1,
            'city_id' => 0,
            'state_id' => 0,
            'countries_id' => 0,
        ]);

        $lead = Lead::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create();

        $lead->leads_owner_id = $user->getId();
        $lead->users_id = $user->getId();
        $lead->saveQuietly();

        return $lead->refresh();
    }

    protected function makePerson(string $firstname, string $lastname, ?string $dob = null): People
    {
        return People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->withUserId(auth()->user()->getId())
            ->create([
                'firstname' => $firstname,
                'lastname' => $lastname,
                'name' => $firstname . ' ' . $lastname,
                'dob' => $dob,
            ]);
    }

    protected function addCoBuyer(Lead $lead, People $people): void
    {
        $type = PeopleRelationship::firstOrCreate([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'name' => 'Co-buyer',
        ]);

        LeadParticipant::create([
            'leads_id' => $lead->getId(),
            'peoples_id' => $people->getId(),
            'participants_types_id' => $type->getId(),
        ]);
    }

    /**
     * The action, its company action, a pipeline with a submitted stage, and the customer's submitted
     * message: what `EngagementRepository::findEngagementForLead()` walks.
     */
    protected function submit(Lead $lead, ActionEnum $action, array $form): Engagement
    {
        $user = auth()->user();

        $pipeline = Pipeline::firstOrCreate([
            'slug' => $action->value,
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
        ], [
            'users_id' => $user->getId(),
            'name' => $action->value,
            'weight' => 0,
        ]);

        $actionModel = Action::firstOrCreate([
            'slug' => $action->value,
        ], [
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'users_id' => $user->getId(),
            'pipelines_id' => $pipeline->getId(),
            'name' => $action->value,
        ]);

        $companyAction = CompanyAction::firstOrCreate([
            'actions_id' => $actionModel->getId(),
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
        ], [
            'users_id' => $user->getId(),
            'companies_branches_id' => $lead->company->branch()->firstOrFail()->getId(),
            'pipelines_id' => $pipeline->getId(),
            'name' => $action->value,
        ]);

        if (! $companyAction->pipelines_id) {
            $companyAction->pipelines_id = $pipeline->getId();
            $companyAction->saveQuietly();
        }

        $stage = PipelineStage::firstOrCreate([
            'pipelines_id' => $companyAction->pipelines_id,
            'slug' => ActionStatusEnum::SUBMITTED->value,
        ], [
            'name' => 'Submitted',
            'weight' => 1,
        ]);

        $message = Message::factory()
            ->withAppId($lead->apps_id)
            ->withCompanyId($lead->companies_id)
            ->create(['message' => ['status' => 'submitted', 'data' => ['form' => $form]]]);

        return Engagement::withoutEvents(fn () => Engagement::create([
            'uuid' => (string) Str::uuid(),
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'users_id' => $user->getId(),
            'companies_actions_id' => $companyAction->getId(),
            'message_id' => $message->getId(),
            'leads_id' => $lead->getId(),
            'people_id' => $lead->people_id,
            'pipelines_stages_id' => $stage->getId(),
            'entity_uuid' => $lead->uuid,
            'slug' => $action->value,
        ]));
    }
}
