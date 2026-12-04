<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Support;

use Illuminate\Support\Facades\DB;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;

/**
 * SIPGO id => Kanvas id for one model and company, read straight from apps_custom_fields in one
 * query. Importers resolve by this before falling back to a name match, so a record renamed in
 * Kanvas is updated rather than re-created under its old SIPGO name.
 */
class LegacyIdMap
{
    private const int MAX_MERGE_HOPS = 10;

    /**
     * @param class-string $modelClass
     * @param list<int>|null $onlyLegacyIds just these SIPGO ids, or the whole company when null
     *
     * @return array<int, int>
     */
    public static function load(
        string $modelClass,
        CustomFieldEnum $field,
        Companies $company,
        ?array $onlyLegacyIds = null
    ): array {
        return DB::connection('ecosystem')
            ->table('apps_custom_fields')
            ->where('companies_id', $company->getId())
            ->where('model_name', $modelClass)
            ->where('name', $field->value)
            ->when($onlyLegacyIds !== null, fn ($query) => $query->whereIn('value', array_map('strval', $onlyLegacyIds)))
            ->where('is_deleted', 0)
            ->pluck('entity_id', 'value')
            ->mapWithKeys(fn ($kanvasId, $legacyId) => [(int) $legacyId => (int) $kanvasId])
            ->all();
    }

    /**
     * A merged-away People row keeps its SIPGO id, so a map read from custom fields still points at
     * it; the pulls would then write the secondary's data onto the archived row and move its
     * registrations back to it. Each id is replaced by the row it was merged into, following chains.
     *
     * @param array<int, int> $map legacy id => peoples.id
     *
     * @return array<int, int> the same keys, pointing at the surviving row
     */
    public static function followPeopleMerges(array $map): array
    {
        $mergedInto = [];
        $pending = array_values(array_unique($map));

        for ($hop = 0; $pending !== [] && $hop < self::MAX_MERGE_HOPS; $hop++) {
            $found = [];

            foreach (array_chunk($pending, 1000) as $chunk) {
                $found += DB::connection('crm')->table('peoples')
                    ->whereIn('id', $chunk)
                    ->whereNotNull('merged_into_people_id')
                    ->pluck('merged_into_people_id', 'id')
                    ->mapWithKeys(fn ($target, $id) => [(int) $id => (int) $target])
                    ->all();
            }

            $mergedInto += $found;
            $pending = array_values(array_diff(array_unique($found), array_keys($mergedInto)));
        }

        return array_map(static function (int $peopleId) use ($mergedInto): int {
            for ($hop = 0; isset($mergedInto[$peopleId]) && $hop < self::MAX_MERGE_HOPS; $hop++) {
                $peopleId = $mergedInto[$peopleId];
            }

            return $peopleId;
        }, $map);
    }
}
