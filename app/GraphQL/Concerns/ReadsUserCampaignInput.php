<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;

/**
 * Requires ResolvesActingContext.
 */
trait ReadsUserCampaignInput
{
    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    protected function userCampaignInput(array $input): array
    {
        // On an edit an empty object means every user, so a null left by a form must not mean the same.
        if (! isset($input['filters'])) {
            unset($input['filters']);

            return $input;
        }

        return [...$input, 'filters' => $this->userCampaignFilters($input['filters'])];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    protected function userCampaignFilters(array $filters): array
    {
        foreach (AudienceCriteria::DATE_FILTERS as $name) {
            if (isset($filters[$name])) {
                $filters[$name] = $this->normalizeDate($filters[$name]);
            }
        }

        return $filters;
    }
}
