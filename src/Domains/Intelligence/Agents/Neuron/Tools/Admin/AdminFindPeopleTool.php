<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Admin\Concerns\FindsPeopleAcrossApp;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ExtractsPersonContacts;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Override;

#[AgentTool(name: 'Admin Find People', category: 'crm', readOnly: true)]
class AdminFindPeopleTool extends AdminSearchTool
{
    use ExtractsPersonContacts;
    use FindsPeopleAcrossApp;
    use LinksRecordsToAdmin;

    protected string $name = 'admin_find_people';

    protected ?string $description = 'Find people (contacts) across the WHOLE app, in every company, by name, email or '
        . 'phone. Only works for an owner of the app. For people of your own company use find_person instead. '
        . 'A name matches partially; an email or a phone must be complete. Returns person_id, name, email, '
        . 'phone, organization and the company each person belongs to (tenant_company), most recently updated '
        . 'first. truncated: true means there are more matches: ask for a more specific search.';

    #[Override]
    protected function resultKey(): string
    {
        return 'people';
    }

    #[Override]
    protected function search(string $query): Builder
    {
        return $this->peopleMatching($query)
            ->with([
                'company',
                'contacts',
                'organizations' => fn ($q) => $q->fromApp($this->app)->select('organizations.id', 'name'),
            ])
            ->orderByDesc('updated_at');
    }

    #[Override]
    protected function present(Collection $records): array
    {
        return $records->map(fn (People $person): array => [
            'person_id' => $person->getId(),
            'admin_url' => $this->adminUrlOf($person),
            'name' => $person->getDisplayName(),
            'email' => $this->primaryEmail($person),
            'phone' => $this->primaryPhone($person),
            'organization' => $person->organizations->first()?->name,
            'last_updated_at' => $person->updated_at?->toIso8601String(),
            ...$this->tenantCompany((int) $person->companies_id, $person->company?->name),
        ])->all();
    }
}
