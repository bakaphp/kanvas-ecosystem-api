<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Kanvas\Connectors\SalesAssist\Actions\ApplyCrmChannelOptOutsAction;
use Kanvas\Connectors\SalesAssist\Actions\ApplyCrmCustomerAction;
use Kanvas\Connectors\SalesAssist\Actions\CreateCrmPeopleAction;
use Kanvas\Connectors\SalesAssist\Actions\FindCrmPeopleAction;
use Kanvas\Connectors\SalesAssist\Actions\RecordLeadVehicleNotesAction;
use Kanvas\Connectors\SalesAssist\Contracts\CrmLeadDriver;
use Kanvas\Connectors\SalesAssist\DataTransferObject\Crm\CrmCustomer;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadTradeIn;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use Kanvas\Connectors\SalesAssist\Enums\LeadVehicleNoteEnum;
use Kanvas\Connectors\SalesAssist\Services\VehicleVinService;
use Kanvas\Connectors\VinSolution\DataTransferObject\Lead as VinLead;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Actions\SyncPeopleByThirdPartyCustomFieldAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Shows on the lead at once what its VinSolutions page already has, until the pull brings the full record.
 * Everything is saved where the pull saves it, so the pull updates it instead of adding another. It runs each
 * time a rep opens the lead, so what the pull already wrote is left as it is.
 */
class ApplyPageDetailsAction
{
    /**
     * The request's name => the one VinSolutions' API uses, which is what the readers of the vehicle know.
     */
    private const array VEHICLE_KEYS = [
        'vin' => 'vin',
        'stock_number' => 'dealerStockNum',
        'year' => 'year',
        'make' => 'make',
        'model' => 'model',
        'trim' => 'trim',
        'mileage' => 'mileage',
        'condition' => 'inventoryType',
        'price' => 'price',
        'exterior_color' => 'exteriorColor',
        'interior_color' => 'interiorColor',
        'engine' => 'engineName',
        'transmission' => 'transmission',
        'drivetrain' => 'driveTrain',
        'body_style' => 'bodyStyle',
        'doors' => 'doors',
    ];

    private const array TRADE_IN_KEYS = [
        'year',
        'make',
        'model',
        'trim',
        'mileage',
        'transmission',
        'value',
        'condition',
    ];

    /** @var list<array{code: string, field: string}> */
    private array $warnings = [];

    public function __construct(
        protected readonly Lead $lead,
        protected readonly CrmLeadSync $data,
        protected readonly CrmLeadDriver $driver,
        protected readonly bool $isNewLead
    ) {
    }

    /**
     * @return list<array{code: string, field: string}> warnings
     */
    public function execute(): array
    {
        $info = $this->data->lead;

        $this->save('lead.vehicle', $info?->vehicle, $this->saveVehicle(...));
        $this->save('lead.trade_in', $info?->trade_in, $this->saveTradeIn(...));
        $this->save('lead.bd_agent', $info?->bd_agent, $this->saveBdAgent(...));
        $this->save('lead.manager', $info?->manager, $this->saveManager(...));

        // On a lead the pull already read, its answer stands.
        if ($this->isNewLead) {
            $this->save('lead.contacted_at', $info?->contacted_at, $this->saveContacted(...));
        }

        $this->save('co_buyer', $this->data->coBuyer, $this->saveCoBuyer(...));

        return $this->warnings;
    }

    private function save(string $field, mixed $value, callable $step): void
    {
        if ($value === null) {
            return;
        }

        try {
            $step($value);
        } catch (Throwable $exception) {
            // Incomplete data or a pull saving the same co-buyer is no fault, and would repeat on every opening.
            if (! $exception instanceof InvalidArgumentException && ! $exception instanceof LockTimeoutException) {
                report($exception);
            }

            $this->warnings[] = ['code' => 'detail_not_saved', 'field' => $field];
        }
    }

    private function saveVehicle(array $vehicle): void
    {
        $fields = [];
        foreach (self::VEHICLE_KEYS as $name => $key) {
            $fields[$key] = $vehicle[$name] ?? null;
        }

        $interest = LeadVehicleOfInterest::fromCrm($this->filled($fields));

        if (! $interest->isEmpty()) {
            $this->fillVehicle(LeadVehicleNoteEnum::VEHICLE_OF_INTEREST, $interest->toCustomField());
        }
    }

    private function saveTradeIn(array $tradeIn): void
    {
        $trade = LeadTradeIn::fromCrm($this->filled(array_intersect_key($tradeIn, array_flip(self::TRADE_IN_KEYS))));

        if (! $trade->isEmpty()) {
            $this->fillVehicle(LeadVehicleNoteEnum::TRADE_IN, $trade->toCustomField());
        }
    }

    /**
     * Only a lead with none yet: what the pull stored has more in it than the page. Without a VIN the note is
     * left to the pull, whose record may have one and would be announced as another vehicle.
     */
    private function fillVehicle(LeadVehicleNoteEnum $kind, array $vehicle): void
    {
        if (! empty($this->lead->get($kind->customField()))) {
            return;
        }

        $this->lead->set($kind->customField(), $vehicle);

        if (VehicleVinService::fromVehicle($vehicle) !== null) {
            new RecordLeadVehicleNotesAction($this->lead, $kind)->execute();
        }
    }

    /**
     * The page has the agent's VinSolutions id and no name, so the name the pull saved stays.
     */
    private function saveBdAgent(array $agent): void
    {
        $user = $this->linkedUser($agent);
        $field = CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value;

        if ($user === null || $user->getId() === (int) $this->lead->get($field)) {
            return;
        }

        $this->lead->set($field, $user->getId());

        if ($user->getId() !== (int) $this->lead->leads_owner_id) {
            $user->follow($this->lead);
        }
    }

    /**
     * Saved as the name, since documents print it. The page has only the id; with no user linked to it the
     * pull brings the name, and one already there is VinSolutions' own.
     */
    private function saveManager(array $manager): void
    {
        if (! empty($this->lead->get(CustomFieldEnum::LEAD_MANAGER->value))) {
            return;
        }

        $name = Str::trimToNull($this->linkedUser($manager)?->fullName());

        if ($name !== null) {
            $this->lead->set(CustomFieldEnum::LEAD_MANAGER->value, $name);
        }
    }

    private function linkedUser(array $member): ?Users
    {
        return VinLead::findDealerTeamUser($this->data->companyModel(), $member['id'] ?? null);
    }

    private function saveContacted(string $contactedAt): void
    {
        if (Str::trimToNull($contactedAt) === null) {
            return;
        }

        // Throws on a text that is not a date.
        Carbon::parse($contactedAt, 'UTC');
        $this->lead->setConnectedOnCrm(true);
    }

    /**
     * Found by VinSolutions id alone: a couple often shares one phone or email, and they are two people.
     */
    private function saveCoBuyer(array $coBuyer): void
    {
        $clientId = Str::trimToNull((string) ($coBuyer['client_id'] ?? ''));
        $customer = CrmCustomer::from($coBuyer);

        if ($clientId === null || ! $customer->hasBothNames() || $clientId === $this->data->identity->client_id) {
            throw new InvalidArgumentException('A co-buyer needs its own VinSolutions id, a first and a last name');
        }

        $finder = new FindCrmPeopleAction($this->data, $this->driver);
        $people = $finder->withClientId($clientId) ?? $this->createCoBuyer($finder, $clientId, $customer);

        foreach (new ApplyCrmCustomerAction($people, $customer, $this->data->app)->execute() as $warning) {
            $this->warnings[] = [...$warning, 'field' => Str::replaceStart('customer', 'co_buyer', $warning['field'])];
        }

        new ApplyCrmChannelOptOutsAction($people, $customer->consent)->execute();
        $this->lead->addCoBuyerParticipant($people);
    }

    /**
     * Under the pull's own lock for this id, so a pull at the same moment does not create them too. The wait is
     * short because the lead's lock is held meanwhile; past it the co-buyer is left to that pull.
     */
    private function createCoBuyer(FindCrmPeopleAction $finder, string $clientId, CrmCustomer $customer): People
    {
        $field = CustomFieldEnum::CONTACT->value;
        $lock = SyncPeopleByThirdPartyCustomFieldAction::lockKey(
            $this->data->app,
            $this->data->company,
            $field,
            $clientId
        );

        return Cache::lock($lock, 10)->block(3, function () use ($finder, $clientId, $customer, $field): People {
            $people = $finder->withClientId($clientId);

            if ($people instanceof People) {
                return $people;
            }

            $people = new CreateCrmPeopleAction(
                $this->data->app,
                $this->data->company,
                $this->data->user,
                $customer
            )->execute();

            try {
                $people->set($field, $clientId);
            } catch (Throwable $exception) {
                // Without its id nobody finds it again, and the pull would create another.
                $people->softDelete();

                throw $exception;
            }

            return $people;
        });
    }

    /**
     * VinSolutions writes what it does not have as 0 or blank.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function filled(array $fields): array
    {
        return array_filter(
            $fields,
            fn (mixed $value): bool => is_scalar($value) && ! in_array(trim((string) $value), ['', '0'], true)
        );
    }
}
