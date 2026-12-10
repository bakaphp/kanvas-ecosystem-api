<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Services\LeadUserService;
use Kanvas\Connectors\VinSolution\Vehicles\Interest;
use Kanvas\Connectors\VinSolution\Vehicles\TradeIn;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * Copies the vehicle and trade-in staff corrected in the e-sign PDF editor to the lead's VinSolutions
 * record: the first vehicle of interest (created when the lead has none and the form has a VIN) and the
 * first trade-in (only updated; one the CRM never had is not invented). Each is sent whole, the
 * CRM's own record with the form's values on top, so a PUT does not blank what the form leaves out.
 */
class PushLinkedFieldsVehiclesAction
{
    private const string NOTHING_TO_SEND = 'nothing to send';

    public function __construct(
        private readonly Lead $lead,
    ) {
    }

    /**
     * @return array{vehicle_of_interest: string, trade_in: string}
     */
    public function execute(): array
    {
        $fields = $this->lead->get(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value);
        $fields = is_array($fields) ? $fields : [];
        $vehicle = self::vehicleOfInterest($fields);
        $tradeIn = self::tradeIn($fields);

        if ($vehicle === [] && $tradeIn === []) {
            return ['vehicle_of_interest' => self::NOTHING_TO_SEND, 'trade_in' => self::NOTHING_TO_SEND];
        }

        $vinLeadId = (int) $this->lead->get(CustomFieldEnum::LEADS->value);
        $user = LeadUserService::resolve($this->lead);

        if ($vinLeadId === 0) {
            throw new VinSolutionException('The lead is not linked to a VinSolutions lead');
        }

        if (empty($user?->get(ConfigurationEnum::getUserKey($this->lead->company, $user)))) {
            throw new VinSolutionException('User not found in VinSolution');
        }

        $credential = ClientCredential::get($this->lead->company, $user, $this->lead->app);

        return [
            'vehicle_of_interest' => $this->pushVehicleOfInterest($credential, $vinLeadId, $vehicle),
            'trade_in' => $this->pushTradeIn($credential, $vinLeadId, $tradeIn),
        ];
    }

    private function pushVehicleOfInterest(ClientCredential $credential, int $vinLeadId, array $vehicle): string
    {
        if ($vehicle === []) {
            return self::NOTHING_TO_SEND;
        }

        $interest = Interest::getByLeadId($credential->dealer, $credential->user, $vinLeadId);

        if (empty($interest->items)) {
            if (empty($vehicle['vin'])) {
                return 'no vehicle in VinSolutions and no VIN to create one';
            }

            Interest::create(
                $credential->dealer,
                $credential->user,
                $vinLeadId,
                $vehicle
            );

            return 'created';
        }

        $current = $interest->getVehicleByIndex(0);
        Interest::update(
            $credential->dealer,
            $credential->user,
            $current['id'],
            [...$current['vehicle'], ...$vehicle]
        );

        return 'updated';
    }

    private function pushTradeIn(ClientCredential $credential, int $vinLeadId, array $vehicle): string
    {
        if ($vehicle === []) {
            return self::NOTHING_TO_SEND;
        }

        $tradeIn = TradeIn::getByLeadId($credential->dealer, $credential->user, $vinLeadId);

        if (empty($tradeIn->items)) {
            return 'no trade-in in VinSolutions to update';
        }

        $current = $tradeIn->getVehicleByIndex(0);
        TradeIn::update(
            $credential->dealer,
            $credential->user,
            $current['id'],
            [...$current['vehicle'], ...$vehicle]
        );

        return 'updated';
    }

    public static function vehicleOfInterest(array $fields): array
    {
        return self::vehicle($fields, 'lead.vehicle-info.', ['stockNumber' => 'stk_number']);
    }

    public static function tradeIn(array $fields): array
    {
        return self::vehicle($fields, 'lead.trade-in.', ['exteriorColor' => 'color']);
    }

    /**
     * The form's filled values under VinSolutions' names. Mileage arrives formatted ("12,345").
     *
     * @param array<string, string> $extra VinSolutions name => form key, beside the shared ones
     */
    private static function vehicle(array $fields, string $prefix, array $extra): array
    {
        $names = [
            'vin' => 'vin',
            'year' => 'year',
            'make' => 'make',
            'model' => 'model',
            'trim' => 'trim',
            'mileage' => 'odometer',
            ...$extra,
        ];

        $vehicle = [];

        foreach ($names as $vinSolutionName => $formKey) {
            $value = $fields[$prefix . $formKey] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                $vehicle[$vinSolutionName] = trim((string) $value);
            }
        }

        foreach (['year', 'mileage'] as $number) {
            if (isset($vehicle[$number])) {
                $vehicle[$number] = (int) str_replace(',', '', $vehicle[$number]);
            }
        }

        return $vehicle;
    }
}
