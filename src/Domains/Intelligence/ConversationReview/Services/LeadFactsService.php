<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Services;

use Illuminate\Support\Arr;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\VehicleInterestTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\VehicleTradeInTool;

/**
 * What the lead says today, for whoever judges its conversation. Not get_lead_ref, which has the same and
 * more: it makes short links, and a review changes nothing.
 */
final class LeadFactsService
{
    private const array VEHICLE_FIELDS = ['condition', 'year', 'make', 'model', 'trim', 'vin', 'stock_number'];

    /**
     * @return array<string, mixed>
     */
    public static function for(Lead $lead): array
    {
        $company = $lead->company;
        $context = [$lead->app, $company, $company->user];
        $vehicle = new VehicleInterestTool()->withContext(...$context)->__invoke($lead->getId());
        $tradeIn = new VehicleTradeInTool()->withContext(...$context)->__invoke($lead->getId());

        if (is_bool($vehicle['condition'] ?? null)) {
            $vehicle['condition'] = $vehicle['condition'] ? 'new' : 'used';
        }

        return array_filter([
            'business' => $company->name,
            'customer' => $lead->people?->getName(),
            'salesperson' => $lead->owner?->fullName(),
            'source' => $lead->source?->name,
            'sub_source' => $lead->get('sub_source'),
            'lead_type' => $lead->type?->name,
            'description' => $lead->description,
            // Not the price or the stock: those are today's, and the agent answered with the ones of that day.
            'vehicle_of_interest' => array_filter(Arr::only($vehicle, self::VEHICLE_FIELDS), filled(...)),
            'trade_in' => array_filter($tradeIn, filled(...)),
            'request_as_it_arrived' => $lead->attempts()->orderBy('id')->first()?->customerRequest(),
        ]);
    }
}
