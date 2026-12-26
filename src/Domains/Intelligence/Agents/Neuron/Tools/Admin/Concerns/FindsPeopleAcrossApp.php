<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Admin\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\MatchesNameTerms;

trait FindsPeopleAcrossApp
{
    use MatchesNameTerms;

    /**
     * The holders of an email or phone are read first, in their own query: as a subquery MySQL turns it
     * into a probe per person.
     *
     * @return Builder<People>
     */
    protected function peopleMatching(string $query): Builder
    {
        $people = People::query()->fromApp($this->app)->notDeleted();
        $matchBy = PeopleMatchByEnum::detect($query);

        if ($matchBy === PeopleMatchByEnum::NAME) {
            return $this->scopeToNameMatch($people, ['name', 'firstname', 'lastname'], $query);
        }

        $holders = Contact::query()
            ->notDeleted()
            ->whereIn('contacts_types_id', $matchBy->contactTypes())
            ->where(DB::raw($matchBy->storedValueSql('value')), $matchBy->normalize($query))
            ->pluck('peoples_id');

        return $people->whereIntegerInRaw('id', $holders);
    }
}
