<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FiltersByOwnerName;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesUpdatedWindow;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * One call for "what moved": a record moved when its row was edited (`updated_at`) or a note or
 * message was attached to it (`last_activity_at`). Before the second column a rep who only left notes
 * looked idle, and an agent asked for the day's movement answered "nothing" while walking a fixed list
 * of accounts. Company-wide, so an internal-teammate capability only.
 */
#[AgentTool(name: 'List Recent Activity', category: 'crm', readOnly: true)]
class ListRecentActivityTool extends Tool
{
    use FiltersByOwnerName;
    use HasKanvasContext;
    use LinksRecordsToAdmin;
    use ResolvesUpdatedWindow;
    use TrackByInputs;

    private const array TYPES = ['lead', 'deal', 'person', 'organization'];

    protected string $name = 'list_recent_activity';

    protected ?string $description = 'What moved in the CRM: leads, deals, people and organizations whose record was edited OR '
        . 'that got a note or message in a time window. THE tool for "what moved today", "what did the team '
        . 'touch this week", "any news on my accounts", or a daily recap: it covers every record of the '
        . 'company, not a list you keep. Each row says whether it moved by a note/message, by an edit, or '
        . 'both; read the notes with read_lead_activity, read_person_activity or '
        . 'read_organization_activity. Day boundaries are resolved in the company timezone.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'since',
                type: PropertyType::STRING,
                description: '"today", "yesterday", "this_week", "last_7_days", "this_month", "last_30_days", '
                    . 'or a YYYY-MM-DD date.',
                required: true,
            ),
            new ToolProperty(
                name: 'until',
                type: PropertyType::STRING,
                description: 'Optional YYYY-MM-DD end date (inclusive). Omit for "up to now".',
                required: false,
            ),
            new ArrayProperty(
                name: 'types',
                description: 'Record types to include. Omit for all four.',
                required: false,
                items: new ToolProperty(
                    name: 'type',
                    type: PropertyType::STRING,
                    description: 'One of: lead, deal, person, organization.',
                    enum: self::TYPES,
                ),
            ),
            new ToolProperty(
                name: 'owner',
                type: PropertyType::STRING,
                description: 'Narrow leads and deals to an owner by partial name or email. People and '
                    . 'organizations have no owner and are always listed in full; a teammate\'s notes '
                    . 'often sit on another rep\'s lead, so leave this out for a recap.',
                required: false,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max rows per type, most recently moved first. Defaults to 25, max 100. Each '
                    . 'type also reports total_matching, which ignores the limit.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @param list<string>|null $types
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        ?string $since = null,
        ?string $until = null,
        ?array $types = null,
        ?string $owner = null,
        ?int $limit = null,
        ?int $tenant_company_id = null,
    ): array {
        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        $window = $this->resolveUpdatedWindow($since ?? 'today', $until);

        if ($window['error'] !== null) {
            return ['error' => $window['error']];
        }

        $types = array_values(array_intersect(self::TYPES, $types ?: self::TYPES));

        if ($types === []) {
            return ['error' => 'types must be any of: ' . implode(', ', self::TYPES) . '.'];
        }

        $owner = trim((string) $owner);
        $limit = max(1, min(100, $limit ?? 25));

        $sections = [];

        foreach ($types as $type) {
            $sections[$type] = $this->section($type, $window['from'], $window['to'], $owner, $limit);
        }

        return [
            'window' => $window['label'],
            'timezone' => $window['timezone'],
            ...$sections,
            ...$this->tenantScopeSummary(),
        ];
    }

    /**
     * @return array{total_matching: int, truncated: bool, records: list<array<string, mixed>>}
     */
    private function section(
        string $type,
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        string $owner,
        int $limit
    ): array {
        $query = $this->baseQuery($type, $owner)->movedWithin($from, $to);
        $total = (clone $query)->count();
        $records = $query->orderByLastMoved()->limit($limit)->get();

        return [
            'total_matching' => $total,
            'truncated' => $total > $records->count(),
            'records' => $records->map(fn (Model $record): array => $this->present($type, $record, $from, $to))->all(),
        ];
    }

    private function baseQuery(string $type, string $owner): Builder
    {
        $query = match ($type) {
            'lead' => Lead::query()->with(['owner', 'people', 'status']),
            'deal' => Deal::query()->with(['owner', 'people', 'leadStatus']),
            'person' => People::query(),
            'organization' => Organization::query(),
        };

        $ownerColumn = match ($type) {
            'lead' => 'leads_owner_id',
            'deal' => 'owner_id',
            default => null,
        };

        return $query
            ->fromApp($this->app)
            ->fromCompany($this->auditedReadScope())
            ->notDeleted()
            ->when(
                $owner !== '' && $ownerColumn !== null,
                fn (Builder $q): Builder => $this->whereOwnerNamed($q, $ownerColumn, $owner)
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(
        string $type,
        Model $record,
        ?CarbonInterface $from,
        ?CarbonInterface $to
    ): array {
        $timezone = $this->companyTimezone();

        $identity = match ($type) {
            'lead' => [
                'lead_id' => $record->getId(),
                'title' => $record->title,
                'contact' => $record->people?->getName(),
                'owner' => $record->owner?->fullName(),
                'status' => $record->statusName(),
            ],
            'deal' => [
                'deal_id' => $record->getId(),
                'title' => $record->title,
                'contact' => $record->people?->getName(),
                'owner' => $record->owner?->fullName(),
                'status' => $record->statusName(),
            ],
            'person' => ['person_id' => $record->getId(), 'name' => $record->getName()],
            'organization' => ['organization_id' => $record->getId(), 'name' => $record->name],
        };

        return [
            ...$identity,
            'moved_by' => $this->movedBy($record, $from, $to),
            'last_activity_at' => $record->last_activity_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'record_updated_at' => $record->updated_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'admin_url' => $this->adminUrlOf($record),
            ...$this->tenantLabel($record),
        ];
    }

    /**
     * @return list<string>
     */
    private function movedBy(Model $record, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $inWindow = fn (?CarbonInterface $at): bool => $at !== null
            && ($from === null || $at->gte($from))
            && ($to === null || $at->lt($to));

        return array_values(array_filter([
            $inWindow($record->last_activity_at) ? 'note_or_message' : null,
            $inWindow($record->updated_at) ? 'record_edit' : null,
        ]));
    }
}
