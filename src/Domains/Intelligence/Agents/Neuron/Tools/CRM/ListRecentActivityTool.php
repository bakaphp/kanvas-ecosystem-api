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
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Social\Messages\Models\AppModuleMessage;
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
    use ReportsToolOutcome;
    use ResolvesUpdatedWindow;
    use TrackByInputs;

    private const array MODELS = [
        'lead' => Lead::class,
        'deal' => Deal::class,
        'person' => People::class,
        'organization' => Organization::class,
    ];

    protected string $name = 'list_recent_activity';

    protected ?string $description = 'What moved in the CRM: leads, deals, people and organizations whose record was edited OR '
        . 'that got a note or message in a time window. THE tool for "what moved today", "what did the team '
        . 'touch this week", "any news on my accounts", or a daily recap: it covers every record of the '
        . 'company, not a list you keep. Each row says whether it moved by a note/message, by an edit, or '
        . 'both; read the notes with read_lead_activity, read_person_activity or '
        . 'read_organization_activity. Notes are found for any window; for a window that ended in the past, '
        . 'an edit only shows if the record was not edited again since. Day boundaries are resolved in the '
        . 'company timezone.';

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
                    enum: array_keys(self::MODELS),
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
            return $this->invalidArgs($window['error']);
        }

        $allTypes = array_keys(self::MODELS);
        $types = array_values(array_intersect($allTypes, $types ?: $allTypes));

        if ($types === []) {
            return $this->invalidArgs('types must be any of: ' . implode(', ', $allTypes) . '.');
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
        $noted = $to !== null ? $this->notedWithin(self::MODELS[$type], $from, $to) : [];

        $query = $this->baseQuery($type, $owner)->where(function (Builder $q) use ($from, $to, $noted): void {
            $q->movedWithin($from, $to);

            foreach ($noted as $companyId => $ids) {
                $q->orWhere(
                    fn (Builder $w): Builder => $w
                        ->where($q->qualifyColumn('companies_id'), $companyId)
                        ->whereIn($q->qualifyColumn('id'), $ids)
                );
            }
        });
        $total = (clone $query)->count();
        $records = $query->orderByLastMoved()->limit($limit)->get();

        return [
            'total_matching' => $total,
            'truncated' => $total > $records->count(),
            'records' => $records->map(fn (Model $record): array => [
                ...$this->present($type, $record),
                'moved_by' => $this->movedBy(
                    $record,
                    $from,
                    $to,
                    in_array($record->getId(), $noted[$record->companies_id] ?? [], true)
                ),
            ])->all(),
        ];
    }

    /**
     * A window that ends in the past can't trust `last_activity_at` alone: a note after the window
     * replaces the stamp of one inside it, so the window's notes are read from the message history.
     * Keyed by the message's company, and matched to the record's own: the same rule as the stamp.
     *
     * @param class-string<Model> $class
     *
     * @return array<int, list<int>>
     */
    private function notedWithin(string $class, ?CarbonInterface $from, CarbonInterface $to): array
    {
        return AppModuleMessage::query()
            ->toBase()
            ->where('apps_id', $this->app->getId())
            ->whereIn('companies_id', $this->auditedReadScope()->companyIds)
            ->whereIn('system_modules', $class::activityModuleNames())
            ->where('is_deleted', 0)
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->where('created_at', '<', $to)
            ->distinct()
            ->get(['companies_id', 'entity_id'])
            ->groupBy('companies_id')
            ->map(fn ($rows): array => $rows->pluck('entity_id')->map(fn ($id): int => (int) $id)->all())
            ->all();
    }

    private function baseQuery(string $type, string $owner): Builder
    {
        $query = self::MODELS[$type]::query()->with(match ($type) {
            'lead' => ['owner', 'people', 'status'],
            'deal' => ['owner', 'people', 'leadStatus'],
            default => [],
        });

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
    private function present(string $type, Model $record): array
    {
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
            'last_activity_at' => $record->last_activity_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'record_updated_at' => $record->updated_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'admin_url' => $this->adminUrlOf($record),
            ...$this->tenantLabel($record),
        ];
    }

    /**
     * @return list<string>
     */
    private function movedBy(
        Model $record,
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        bool $notedInWindow
    ): array {
        $inWindow = fn (?CarbonInterface $at): bool => $at !== null
            && ($from === null || $at->gte($from))
            && ($to === null || $at->lt($to));

        return array_values(array_filter([
            $notedInWindow || $inWindow($record->last_activity_at) ? 'note_or_message' : null,
            $inWindow($record->updated_at) ? 'record_edit' : null,
        ]));
    }
}
