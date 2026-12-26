<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Admin\Concerns\FindsPeopleAcrossApp;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ExtractsPersonContacts;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Override;

#[AgentTool(name: 'Admin Find Leads', category: 'crm', readOnly: true)]
class AdminFindLeadsTool extends AdminSearchTool
{
    use ExtractsPersonContacts;
    use FindsPeopleAcrossApp;
    use LinksRecordsToAdmin;

    protected string $name = 'admin_find_leads';

    protected ?string $description = 'Find leads across the WHOLE app, in every company and in any status, by the '
        . 'contact\'s name, email or phone, or by the lead title. Only works for an owner of the app. For leads '
        . 'of your own company use search_leads instead. A name or title matches partially; an email or a phone '
        . 'must be complete. Returns lead_id, title, contact, owner, stage, status, is_open and the company each '
        . 'lead belongs to (tenant_company), most recent activity first. truncated: true means there are more '
        . 'matches: ask for a more specific search.';

    #[Override]
    protected function resultKey(): string
    {
        return 'leads';
    }

    #[Override]
    protected function search(string $query): Builder
    {
        $byName = PeopleMatchByEnum::detect($query) === PeopleMatchByEnum::NAME;

        return Lead::query()
            ->fromApp($this->app)
            ->notDeleted()
            ->where(
                fn (Builder $match): Builder => $match
                    ->whereIn('people_id', $this->peopleMatching($query)->select('id'))
                    ->when($byName, fn (Builder $q): Builder => $q->orWhere(
                        fn (Builder $title): Builder => $this->scopeToNameMatch($title, ['title'], $query),
                    ))
            )
            ->with(['company', 'owner', 'people.contacts', 'stage', 'status'])
            ->orderByLastActivity();
    }

    #[Override]
    protected function present(Collection $records): array
    {
        return $records->map(function (Lead $lead): array {
            $person = $lead->people;

            return [
                'lead_id' => $lead->getId(),
                'person_id' => $person?->getId(),
                'admin_url' => $this->adminUrlOf($lead),
                'title' => $lead->title,
                'contact' => $person?->getDisplayName(),
                'email' => $person !== null ? $this->primaryEmail($person) : null,
                'phone' => $person !== null ? $this->primaryPhone($person) : null,
                'owner' => $lead->owner?->fullName(),
                'stage' => $lead->stage?->name,
                'status' => $lead->statusName(),
                'is_open' => $lead->hasOpenLeadStatus(),
                'last_updated_at' => $lead->updated_at?->toIso8601String(),
                'last_activity_at' => $lead->last_activity_at?->toIso8601String(),
                ...$this->tenantCompany((int) $lead->companies_id, $lead->company?->name),
            ];
        })->all();
    }
}
