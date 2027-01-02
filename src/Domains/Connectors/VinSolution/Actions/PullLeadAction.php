<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Carbon\Carbon;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kanvas\ActionEngine\Tasks\Models\TaskList;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\RecordLeadVehicleNotesAction;
use Kanvas\Connectors\SalesAssist\Actions\SyncSignDocsVehicleAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadTradeIn;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadVehicleNoteEnum;
use Kanvas\Connectors\VinSolution\DataTransferObject\Lead as DataTransferObjectLead;
use Kanvas\Connectors\VinSolution\DataTransferObject\People;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ContactNotFoundException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Leads\Lead;
use Kanvas\Connectors\VinSolution\Services\ContactRejectionService;
use Kanvas\Connectors\VinSolution\Services\SessionLeadReader;
use Kanvas\Connectors\VinSolution\Support\PayloadVehicles;
use Kanvas\Connectors\VinSolution\Vehicles\Interest;
use Kanvas\Connectors\VinSolution\Vehicles\TradeIn;
use Kanvas\Guild\Customers\Actions\SyncPeopleByThirdPartyCustomFieldAction;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Actions\SyncLeadByThirdPartyCustomFieldAction;
use Kanvas\Guild\Leads\DataTransferObject\LeadCandidate;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadsEnumsConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;
use Kanvas\Guild\Leads\Models\Lead as ModelsLead;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class PullLeadAction
{
    public function __construct(
        protected AppInterface $app,
        protected Companies $company,
        protected UserInterface $user,
    ) {
    }

    public function execute(
        ?ModelsLead $lead = null,
        ?int $leadId = null,
        bool $triggerFirstMessage = false,
        bool $skipUnimportedServiceLeads = false
    ): array {
        if (ConfigurationEnum::isApiPausedFor($this->app, $this->company)) {
            return $this->pullFromSession(
                $lead,
                $leadId ?? (int) $lead?->get(CustomFieldEnum::LEADS->value),
                $triggerFirstMessage,
                $skipUnimportedServiceLeads
            );
        }

        return DB::transaction(function () use ($lead, $leadId, $triggerFirstMessage, $skipUnimportedServiceLeads) {
            $vinCompany = Dealer::getById($this->company->get(ConfigurationEnum::COMPANY->value), $this->app);

            $vinUserId = $this->user->get(ConfigurationEnum::getUserKey($this->company, $this->user));
            $vinUserId = $this->user->get(ConfigurationEnum::getUserKey($this->company, $this->user));
            $vinLeadUserId = $lead !== null ? $lead->user->get(ConfigurationEnum::getUserKey($this->company, $lead->user)) : null;
            $vinLeadOwnerUserId = $lead !== null ? $lead->owner?->get(ConfigurationEnum::getUserKey($this->company, $lead->owner)) : null;

            if (empty($vinUserId) && empty($vinLeadUserId) && empty($vinLeadOwnerUserId)) {
                throw new VinSolutionException(
                    'User not found in VinSolution',
                );
            }

            $user = Dealer::getUser(
                $vinCompany,
                $vinUserId ?? $vinLeadUserId ?? $vinLeadOwnerUserId,
                $this->app,
            );

            $vinLead = Lead::getAll(
                $vinCompany,
                $user,
                [
                    'leadId' => $leadId === null ? $lead->get(CustomFieldEnum::LEADS->value) : $leadId,
                    'app' => $this->app,
                ]
            );

            if (! empty($vinLead['Leads'])) {
                $currentLead = $vinLead['Leads'][0];
                $vinLead = DataTransferObjectLead::fromVinLeadArray(
                    $currentLead,
                    $vinCompany,
                    $user,
                    $this->app,
                    $this->company,
                    $this->user
                );

                $lead = $this->saveLead($vinLead, $currentLead, $skipUnimportedServiceLeads && $lead === null);

                if ($lead === null) {
                    return [];
                }

                $this->readDetailsThenStartConversation(
                    $vinCompany,
                    $user,
                    $lead,
                    $currentLead,
                    $triggerFirstMessage
                );

                $lead->refresh();

                return [
                    new LeadCandidate($lead)->toArray(),
                ];
            }

            return [];
        });
    }

    /**
     * The lead and its customer are read before the transaction opens. Co-buyers are not read: the
     * session has no call for them that is known to work.
     */
    private function pullFromSession(
        ?ModelsLead $lead,
        int $vinLeadId,
        bool $triggerFirstMessage,
        bool $skipUnimportedServiceLeads
    ): array {
        $read = $vinLeadId > 0 ? $this->sessionReader()->read($vinLeadId) : null;

        if ($read === null) {
            return [];
        }

        return DB::transaction(function () use ($lead, $read, $triggerFirstMessage, $skipUnimportedServiceLeads) {
            $lead = $this->saveLead(
                DataTransferObjectLead::fromSessionLead(
                    $read,
                    $this->app,
                    $this->company,
                    $this->user
                ),
                $read->lead,
                $skipUnimportedServiceLeads && $lead === null
            );

            if ($lead === null) {
                return [];
            }

            $pulledAt = $this->pulledAt($lead);
            $this->bestEffort(function () use ($lead): void {
                $this->readPayload($lead);
                $this->setVehiclesFromPayload($lead);
            });
            $this->startConversation(
                $lead,
                $read->lead,
                $triggerFirstMessage,
                $pulledAt
            );

            $lead->refresh();

            return [
                new LeadCandidate($lead)->toArray(),
            ];
        });
    }

    protected function sessionReader(): SessionLeadReader
    {
        return new SessionLeadReader($this->app, $this->company);
    }

    /**
     * @return ModelsLead|null null for a service lead the company does not download
     */
    private function saveLead(
        DataTransferObjectLead $vinLead,
        array $currentLead,
        bool $skipUnimportedServiceLead
    ): ?ModelsLead {
        if ($skipUnimportedServiceLead
            && $this->isUnimportedServiceLead($vinLead->type_id, $currentLead['LeadId'])
        ) {
            return null;
        }

        $lead = new SyncLeadByThirdPartyCustomFieldAction($vinLead)->execute();

        // The CRM's own answer, for every company: starting the conversation only runs with AI on. Both
        // spellings of the key are read in this file; whichever the payload carries wins. Only
        // the two categories we know are an answer; any other leaves what was said before.
        $groupStatus = LeadGroupStatusEnum::tryFrom(
            strtolower(trim((string) ($currentLead['GroupCategory'] ?? $currentLead['LeadGroupCategory'] ?? '')))
        );
        if ($groupStatus !== null) {
            $lead->setConnectedOnCrm($groupStatus === LeadGroupStatusEnum::CONTACTED);
        }

        return $lead;
    }

    /**
     * The payload is the lead as it came in, so a vehicle already on the lead is newer and stays.
     */
    private function setVehiclesFromPayload(ModelsLead $lead): void
    {
        $payload = $lead->attempts()->whereNotNull('format')->latest('id')->first()?->customerRequest();
        $vehicles = new PayloadVehicles(is_array($payload) ? $payload : []);

        if (($wanted = $vehicles->wanted()) !== null && empty($lead->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value))) {
            $this->saveVehicleOfInterest($lead, $wanted);
        }

        if (($tradeIn = $vehicles->tradeIn()) !== null && empty($lead->get(LeadCustomFieldEnum::TRADE_IN->value))) {
            $this->saveTradeIn($lead, $tradeIn);
        }
    }

    // A lead created from the page was new when the rep opened it, however late this pull runs.
    private function pulledAt(ModelsLead $lead): Carbon
    {
        return $lead->get(LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value) ? $lead->created_at : Carbon::now();
    }

    /**
     * The first message is written from what is on the lead, so it starts once everything is read. How
     * new the lead is counts from before the reads: a slow CRM does not cost it its first message.
     */
    protected function readDetailsThenStartConversation(
        Dealer $vinCompany,
        User $user,
        ModelsLead $lead,
        array $currentLead,
        bool $triggerFirstMessage
    ): void {
        $pulledAt = $this->pulledAt($lead);

        $this->addCoBuyerParticipant(
            $vinCompany,
            $user,
            $lead,
            $currentLead
        );

        $this->setVehicleOfInterest(
            $vinCompany,
            $user,
            $lead,
            $currentLead
        );

        $this->setTradeInVehicle(
            $vinCompany,
            $user,
            $lead,
            $currentLead
        );

        $this->bestEffort(fn () => $this->readPayload($lead));
        $this->startConversation(
            $lead,
            $currentLead,
            $triggerFirstMessage,
            $pulledAt
        );
    }

    private function startConversation(
        ModelsLead $lead,
        array $currentLead,
        bool $triggerFirstMessage,
        Carbon $pulledAt
    ): void {
        $this->bestEffort(fn () => $this->readAppointments($lead));

        // After commit: a pull rolled back leaves the lead for the next one to announce.
        DB::afterCommit(fn () => $this->announceLeadCreatedFromPage($lead));

        if ($lead->company->get('ai', false) || $triggerFirstMessage) {
            $this->setCommunicationChannel($lead, $currentLead, $pulledAt);
        }
    }

    /**
     * A lead created from the VinSolutions page is told to the rules here, once, with its vehicle read,
     * as a lead this pull creates itself is. The creation webhook and the panel can pull it at the same
     * time, hence the lock. One we already wrote to is not announced: the first message would reach the
     * customer after ours.
     */
    protected function announceLeadCreatedFromPage(ModelsLead $lead): void
    {
        $mark = LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value;

        if (! $lead->get($mark)) {
            return;
        }

        try {
            $lock = Cache::lock('vinsolution:announce-lead-' . $lead->getId(), 10);
            $lock->block(5, function () use ($lead, $mark): void {
                if (! $lead->get($mark)) {
                    return;
                }

                if ($lead->get(LeadsEnumsConfigurationEnum::FIRST_ANSWER->value)) {
                    $lead->del($mark);

                    return;
                }

                $lead->withWorkflows(fn () => $lead->fireWorkflow(
                    WorkflowEnum::CREATED->value,
                    true,
                    ['app' => $lead->app, 'company' => $lead->company]
                ));
                // Between the two: a failed `created` is tried again by the next pull, and a failed trigger
                // does not repeat `created`, which a company's own rules may write to the customer from.
                $lead->del($mark);
                $lead->announceAiTrigger(TriggersEnum::NEW_LEAD->value, reachOutAppliesMode: true);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function readPayload(ModelsLead $lead): void
    {
        new PullLeadPayloadAction($lead)->execute();
    }

    protected function readAppointments(ModelsLead $lead): void
    {
        new PullAppointmentsAction($lead)->execute();
    }

    /**
     * For the CarDashboard reads (appointments, the original payload): their failure must not abort the
     * lead pull.
     */
    protected function bestEffort(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Decided on the type the lead would be filed under, not the raw VinSolutions type: a lead
     * source can carry its own Kanvas type, and that one wins when the lead is saved.
     */
    protected function isUnimportedServiceLead(int $leadTypeId, int $vinLeadId): bool
    {
        $leadTypeName = LeadType::fromApp($this->app)
            ->fromCompany($this->company)
            ->where('id', $leadTypeId)
            ->value('name');

        return LeadsEnumsConfigurationEnum::skipsCrmServiceLead($this->company, $leadTypeName)
            && ModelsLead::getByCustomFieldTransactionSafe(CustomFieldEnum::LEADS->value, $vinLeadId, $this->company) === null;
    }

    private function isWithin10Minutes(string $dateString, Carbon $pulledAt): bool
    {
        $diffTime = $this->company->get(ConfigurationEnum::LEAD_TIME_DIFF_MINUTES->value, 5) ?? 5;
        $leadTimezone = $this->company->get('timezone', 'America/New_York') ?? $this->company->timezone ?? 'America/New_York';

        $leadDate = Carbon::parse($dateString)->setTimezone($leadTimezone);
        $now = $pulledAt->copy()->setTimezone($leadTimezone);

        return $leadDate->diffInMinutes($now) <= $diffTime && $leadDate->isPast();
    }

    protected function setCommunicationChannel(ModelsLead $lead, array $currentLead, Carbon $pulledAt): void
    {
        //get a new fresh lead instance to avoid any issues with workflow state (disabled)
        $lead = ModelsLead::getById($lead->id);
        $createdAt = $currentLead['CreatedUtc'] ?? null;
        $showIsShowRoom = (bool) ($currentLead['IsOnShowroom'] ?? false);
        $leadStatus = $currentLead['LeadStatusType'] ?? null;
        $leadGroupCategory = $currentLead['GroupCategory'] ?? null; //Waiting , Contacted

        if ($leadGroupCategory !== null && ! $lead->hasBeenContacted()) {
            $lead->setContactStatus(LeadGroupStatusEnum::get($leadGroupCategory));
        }
        $leadTypeName = (string) $lead->type?->name;

        if (empty($createdAt)
            || empty($lead->firstname)
            || strtolower($lead->firstname) === 'name'
            || $lead->get(LeadsEnumsConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value)
            || $showIsShowRoom === true
            || ! in_array(strtolower($leadTypeName), ['internet'])
            || ! $this->isWithin10Minutes($createdAt, $pulledAt)
            || ! $lead->isActive()) {
            return;
        }

        $lead->set('process_via_pull', true);
        $lead->set('downloaded_from_vin_solution', true);
        $lead->set('vin_solution_date_in', $createdAt);

        $hasEmail = $lead->people?->getEmails()->count() > 0;
        $hasCellPhone = $lead->people?->getCellPhones()->count() > 0;

        $agentNotificationChannel = match (true) {
            $hasEmail && $hasCellPhone => 'sms',
            $hasEmail => 'email',
            $hasCellPhone => 'sms',
            default => null,
        };

        if ($agentNotificationChannel === null) {
            return;
        }

        new ChannelPreferenceService($lead)->suggestMedium($agentNotificationChannel);

        $lead->fireWorkflow(
            WorkflowEnum::FAKE_CONTEXT->value,
            true,
            [
                'app' => $lead->app,
                'company' => $lead->company,
            ]
        );

        $lead->set('lead_first_contacted_at', Carbon::now()->toDateTimeString());
    }

    protected function addCoBuyerParticipant(
        Dealer $vinCompany,
        User $user,
        ModelsLead $lead,
        array $currentLead
    ): void {
        try {
            $vinCoBuyer = Lead::getCoBuyer(
                $vinCompany,
                $user,
                $currentLead['LeadId']
            );
            if ($vinCoBuyer && (int) $vinCoBuyer > 0) {
                //$coBuyerPeople = new Customers($this, (int) $vinCoBuyer);
                //$coBuyerPeople = $coBuyerPeople->transform();
                $customer = Contact::getById($vinCompany, $user, (int) $vinCoBuyer);
                $people = People::fromContact($customer, $lead->app, $lead->company, $lead->user);
                $peopleSync = new SyncPeopleByThirdPartyCustomFieldAction($people);
                $coBuyerPeople = $peopleSync->execute();

                $lead->addCoBuyerParticipant($coBuyerPeople);
            }
            //$lead->co_buyer_id = $coBuyerPeople->getId();
        } catch (ContactNotFoundException) {
            // The co-buyer VinSolutions points at is gone or belongs to another dealer;
            // the lead itself is still valid, so there is nothing to report.
        } catch (ClientException $e) {
            if (! ContactRejectionService::isUnreachableContact($e)) {
                report($e);

                return;
            }

            Log::warning('VinSolutions co-buyer contact unreachable, skipped', [
                'lead_id' => $lead->getId(),
                'vin_lead_id' => $currentLead['LeadId'] ?? null,
                'dealer_id' => $vinCompany->id,
                'user_id' => $user->id,
                'status' => $e->getResponse()?->getStatusCode(),
                'reason' => ContactRejectionService::reason($e),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function setVehicleOfInterest(
        Dealer $vinCompany,
        User $user,
        ModelsLead $lead,
        array $currentLead
    ): void {
        try {
            $vehicleOfInterest = current(Interest::getByLeadId(
                $vinCompany,
                $user,
                $currentLead['LeadId']
            )->items);

            $this->saveVehicleOfInterest($lead, is_array($vehicleOfInterest) ? $vehicleOfInterest : []);
        } catch (Throwable $e) {
            $this->reportUnlessVinSolutionIsDown(
                $e,
                $lead,
                '/vehicles/interest',
                $currentLead
            );
        }
    }

    private function saveVehicleOfInterest(ModelsLead $lead, array $vehicleOfInterest): void
    {
        $vehicle = LeadVehicleOfInterest::fromCrm($vehicleOfInterest);

        if (! $vehicle->isEmpty()) {
            $inventoryType = strtolower($vehicleOfInterest['inventoryType'] ?? '');
            $isUnknown = $inventoryType === 'unknown';

            if (! $isUnknown) {
                $vehicleOfInterest['isNew'] = $inventoryType === 'new';

                if (! empty($vehicleOfInterest['autoEntity']['inventoryType'])) {
                    $vehicleOfInterest['isNew'] = strtolower($vehicleOfInterest['autoEntity']['inventoryType']) === 'n';
                }
            }

            $lead->set(
                CustomFieldEnum::VEHICLE_OF_INTEREST->value,
                LeadVehicleOfInterest::fromCrm($vehicleOfInterest)->toCustomField()
            );
            new RecordLeadVehicleNotesAction($lead, LeadVehicleNoteEnum::VEHICLE_OF_INTEREST)->execute();
        }

        if (
            ! empty($vehicleOfInterest) &&
            $lead->company->get('enable_vehicle_checklist') &&
            isset($vehicleOfInterest['year']) &&
            $vehicleOfInterest['year'] > 0 &&
            isset($vehicleOfInterest['inventoryType']) &&
            strtolower($vehicleOfInterest['inventoryType']) !== 'unknown'
        ) {
            $isNew = strtolower($vehicleOfInterest['inventoryType']) === 'new' ? 1 : 0;
            $taskListNames = [
                0 => 'Used Vehicle Checklist',
                1 => 'New Vehicle Checklist',
            ];

            $taskList = TaskList::fromCompany($lead->companies)
                ->fromApp($this->app)
                ->where('name', $taskListNames[$isNew])
                ->first();

            $checkListStatus = $lead->get('check_list_status');
            $canChangeStatus = empty($checkListStatus) || ($checkListStatus['mode'] ?? '') === 'automatic';

            $activeTaskListId = $taskList && $canChangeStatus
                ? $taskList->getId()
                : $lead->company->get('default_checklist_id');

            $lead->set('check_list_status', [
                'mode' => 'automatic',
                'activeTaskListId' => $activeTaskListId,
            ]);
        }

        new SyncSignDocsVehicleAction($lead)->execute();
    }

    protected function setTradeInVehicle(
        Dealer $vinCompany,
        User $user,
        ModelsLead $lead,
        array $currentLead
    ): void {
        try {
            $items = TradeIn::getByLeadId(
                $vinCompany,
                $user,
                $currentLead['LeadId']
            )->items;

            $vehicleTradeIn = $this->findLatestNonEmptyTradeIn($items);

            if ($vehicleTradeIn !== null) {
                $this->saveTradeIn($lead, $vehicleTradeIn);
            }
        } catch (Throwable $e) {
            $message = $e->getMessage();

            $isIgnoredTradeInNotFound = $e instanceof ClientException
                && str_starts_with($message, 'Client error: `GET https://api.vinsolutions.com/vehicles/trade?leadId=')
                && str_contains($message, '`404 Not Found` response');

            if (! $isIgnoredTradeInNotFound) {
                $this->reportUnlessVinSolutionIsDown(
                    $e,
                    $lead,
                    '/vehicles/trade',
                    $currentLead
                );
            }
        }
    }

    private function saveTradeIn(ModelsLead $lead, array $tradeIn): void
    {
        $lead->set(
            LeadCustomFieldEnum::TRADE_IN->value,
            LeadTradeIn::fromCrm($tradeIn)->toCustomField()
        );
        new RecordLeadVehicleNotesAction($lead, LeadVehicleNoteEnum::TRADE_IN)->execute();
    }

    /**
     * VinSolutions' vehicle endpoints answer 500 for hours at a time whenever their cache
     * tier drops ("No connection is available to service this operation: EVAL" is a Redis
     * connection error from their side, not a response about this lead). This pull hits
     * both endpoints once per lead across thousands of leads, so reporting each failure
     * cost ~4k Sentry events per outage (KANVAS-ECOSYSTEM-6FF/6FG/6FH/4QE) for something
     * we cannot fix from here.
     *
     * So: local log only, once per lead per day — the repeat attempts for a lead we already
     * know about add nothing. Kept below the sentry_logs threshold (warning) so an outage
     * costs no Sentry quota.
     *
     * Temporary, pending a VinSolutions fix. While it stands, a genuinely new fault on these
     * two endpoints is invisible in Sentry — check laravel.log for this message before
     * concluding the endpoints are healthy.
     */
    private function reportUnlessVinSolutionIsDown(
        Throwable $e,
        ModelsLead $lead,
        string $endpoint,
        array $currentLead
    ): void {
        if (! $e instanceof ServerException && ! $e instanceof ConnectException) {
            report($e);

            return;
        }

        $vinLeadId = isset($currentLead['LeadId']) ? (int) $currentLead['LeadId'] : null;

        if (! Cache::add('vinsolution:vehicle-unavailable:' . ($vinLeadId ?? 'lead-' . $lead->getId()), true, 86400)) {
            return;
        }

        Log::info('VinSolutions vehicle endpoint unavailable, skipped', [
            'endpoint' => $endpoint,
            'lead_id' => $lead->getId(),
            'vin_lead_id' => $vinLeadId,
            'status' => $e instanceof ServerException ? $e->getResponse()?->getStatusCode() : null,
            'error' => $e->getMessage(),
        ]);
    }

    private function findLatestNonEmptyTradeIn(array $items): ?array
    {
        for ($i = count($items) - 1; $i >= 0; $i--) {
            $candidate = $items[$i];

            if (! is_array($candidate) || empty($candidate)) {
                continue;
            }

            if (! LeadTradeIn::fromCrm($candidate)->isEmpty()) {
                return $candidate;
            }
        }

        return null;
    }
}
