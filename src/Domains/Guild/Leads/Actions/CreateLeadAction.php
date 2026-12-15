<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Actions;

use Baka\Contracts\CompanyInterface;
use Baka\Enums\StateEnums;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Enums\FlagEnum;
use Kanvas\Guild\Leads\DataTransferObject\Lead as LeadDataInput;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\SingleActiveLead\SingleActiveLead;
use Kanvas\Guild\Organizations\Actions\CreateOrganizationAction;
use Kanvas\Guild\Organizations\DataTransferObject\Organization;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;

class CreateLeadAction
{
    protected CompanyInterface $company;

    public function __construct(
        protected readonly LeadDataInput $leadData,
        protected ?LeadAttempt $leadAttempt = null
    ) {
        $this->company = $this->leadData->branch->company()->firstOrFail();
    }

    public function execute(): Lead
    {
        return DB::transaction(function () {
            $newLead = new Lead();
            $newLead->leads_owner_id = $this->leadData->leads_owner_id;
            $organization = null;

            if (! $this->leadData->leads_owner_id) {
                try {
                    $newLead->leads_owner_id = LeadsRepository::getDefaultReceiver($this->leadData->branch)->agents_id;
                } catch (ModelNotFoundException $e) {
                }
            }

            $newLead->apps_id = $this->leadData->app->getId();
            $newLead->users_id = $this->leadData->user->getId();
            $newLead->companies_id = $this->company->getId();
            $newLead->companies_branches_id = $this->leadData->branch->getId();
            $newLead->leads_receivers_id = $this->leadData->receiver_id;
            $newLead->leads_types_id = $this->leadData->type_id;
            $newLead->leads_sources_id = $this->leadData->source_id;
            $newLead->leads_sub_sources_id = $this->leadData->sub_source_id;
            $newLead->title = $this->leadData->title ?? $this->leadData->people->firstname . ' ' . $this->leadData->people->lastname;
            $newLead->firstname = $this->leadData->people->firstname;
            $newLead->lastname = $this->leadData->people->lastname;
            $newLead->description = $this->leadData->description;
            $newLead->leads_status_id = $this->leadData->status_id;
            $newLead->reason_lost = $this->leadData->reason_lost;
            $newLead->pipeline_stage_id = $this->leadData->pipeline_stage_id;

            if ($newLead->pipeline_stage_id !== 0) {
                $pipelineStage = PipelineStage::getById($newLead->pipeline_stage_id);
                $newLead->pipeline_id = $pipelineStage->pipelines_id;
            }

            $people = new CreatePeopleAction($this->leadData->people)->execute();
            $newLead->people_id = $people->getId();
            $newLead->email = $people->getEmails()->isNotEmpty() ? $people->getEmails()->first()?->value : null;
            $newLead->phone = $people->getPhones()->isNotEmpty() ? $people->getPhones()->first()?->value : null;

            if (! $this->leadData->runWorkflow) {
                $newLead->disableWorkflows();
            }

            if ($this->company->get(FlagEnum::COMPANY_CANT_HAVE_MULTIPLE_OPEN_LEADS->value)) {
                $this->checkIfLeadExist($newLead, $people);
            } elseif (SingleActiveLead::isEnabledFor($newLead)) {
                $this->holdBehindActiveLead($newLead, $people);
            }

            if ($this->leadData->organization instanceof Organization) {
                $organization = new CreateOrganizationAction($this->leadData->organization)->execute();
                $newLead->organization_id = $organization->getId();
            }
            $newLead->saveOrFail();

            $newLead->setCustomFields($this->leadData->custom_fields);
            $newLead->saveCustomFields();

            if ($this->leadData->files) {
                $newLead->addMultipleFilesFromUrl($this->leadData->files);
            }

            if ($organization) {
                $organization->addPeople($people);
            }

            if ($this->leadAttempt instanceof LeadAttempt) {
                $this->leadAttempt->leads_id = $newLead->getId();
                $this->leadAttempt->processed = 1;
                $this->leadAttempt->saveOrFail();
            }

            // A lead brought in by an import is not announced: nothing reaches out to it and the AI
            // is not told it is new. Its contacts are still saved, so its channels open.
            if ($this->leadData->runWorkflow) {
                $newLead->fireWorkflow(
                    WorkflowEnum::CREATED->value,
                    true,
                    ['app' => $newLead->app, 'company' => $newLead->company]
                );
            }

            $newLead->people->contacts->each(function (Contact $contact) use ($newLead) {
                $contact->fireWorkflow(
                    WorkflowEnum::CONTACT_SAVED->value,
                    true,
                    [
                        'company' => $this->company,
                        'app' => $newLead->app,
                    ]
                );
            });

            if ($this->leadData->runWorkflow) {
                $newLead->announceAiTrigger(TriggersEnum::NEW_LEAD->value, reachOutAppliesMode: true);
            }

            return $newLead;
        }, 5);
    }

    /**
     * A person has one current lead: a second submission waits as Duplicate until it closes. A lead
     * from a CRM is held only for a moment: the sync that created it writes the CRM's status over this.
     */
    protected function holdBehindActiveLead(Lead $lead, People $people): void
    {
        if (LeadsRepository::getPeopleOpenLeads($people)->lockForUpdate()->exists()) {
            $lead->setDuplicate();
        }
    }

    protected function checkIfLeadExist(Lead $lead, People $people): void
    {
        $duplicate = Lead::query()->fromApp($this->leadData->app)
            ->fromCompany($this->company)
            ->notDeleted(StateEnums::NO->getValue())
            ->where([
                ['people_id', $people->getId()],
                ['leads_status_id', $this->leadData->status_id ?: LeadStatus::getDefault($this->leadData->app, $this->company)->getId()],
            ])
            ->lockForUpdate()
            ->exists();

        if ($duplicate) {
            $lead->setDuplicate();
        }
    }
}
