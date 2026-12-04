<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Duplicates\Actions\MarkDuplicateGroupsResolvedAction;
use Kanvas\Guild\Organizations\Models\OrganizationPeople;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as LedgerEventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use RuntimeException;
use Throwable;

class MergePeopleAction
{
    /**
     * Columns the source may fill on the target when the target's are blank.
     */
    private const array FILLABLE_WHEN_EMPTY = [
        'firstname',
        'middlename',
        'lastname',
        'dob',
        'people_types_id',
        'license_number',
        'license_expiration_date',
        'license_state',
        'google_contact_id',
        'apple_contact_id',
        'facebook_contact_id',
        'linkedin_contact_id',
        'twitter_contact_id',
        'instagram_contact_id',
    ];

    public function __construct(
        public readonly People $source,
        public readonly People $target,
        public readonly ?UserInterface $user = null,
    ) {
    }

    public function execute(): People
    {
        if ((int) $this->source->id === (int) $this->target->id) {
            throw new RuntimeException(
                'Cannot merge a people into itself (source and target are the same row).'
            );
        }

        if ((int) $this->source->apps_id !== (int) $this->target->apps_id
            || (int) $this->source->companies_id !== (int) $this->target->companies_id) {
            throw new RuntimeException(
                'Cannot merge people across tenants. '
                . "source apps_id={$this->source->apps_id}/companies_id={$this->source->companies_id} "
                . "vs target apps_id={$this->target->apps_id}/companies_id={$this->target->companies_id}."
            );
        }

        if ((bool) $this->source->is_deleted) {
            throw new RuntimeException(
                "People {$this->source->id} is already soft-deleted — refusing to merge a deleted row."
            );
        }

        $sourceId = (int) $this->source->id;
        $targetId = (int) $this->target->id;
        $crmSchema = DB::connection('crm')->getSchemaBuilder();

        $guildRewrittenCount = 0;

        if ($crmSchema->hasTable('leads') && $crmSchema->hasColumn('leads', 'people_id')) {
            $guildRewrittenCount += DB::connection('crm')->table('leads')
                ->where('people_id', $sourceId)
                ->update(['people_id' => $targetId]);
        }

        if ($crmSchema->hasTable('deals') && $crmSchema->hasColumn('deals', 'people_id')) {
            $guildRewrittenCount += DB::connection('crm')->table('deals')
                ->where('people_id', $sourceId)
                ->update(['people_id' => $targetId]);
        }

        if ($crmSchema->hasTable('leads_participants') && $crmSchema->hasColumn('leads_participants', 'peoples_id')) {
            $guildRewrittenCount += DB::connection('crm')->table('leads_participants')
                ->where('peoples_id', $sourceId)
                ->update(['peoples_id' => $targetId]);
        }

        // Read before anything moves: the companies the survivor works at now, and the job the
        // discarded profile held, so that job is kept as history instead of overwriting them.
        $targetOrganizationIds = $this->currentOrganizationIds($targetId);
        $sourcePosition = $this->positionOf($this->source);
        $sourceEventDates = $this->eventDatesOf($sourceId);

        $employmentHistoryRebound = $this->rebindEmploymentHistory($sourceId, $targetId, $targetOrganizationIds);
        [$organizationsPeoplesRebound, $employmentHistoryCreated] = $this->rebindOrganizationsPeoples(
            $sourceId,
            $targetId,
            $targetOrganizationIds,
            $sourcePosition,
            $sourceEventDates,
        );
        $contactsTransferred = $this->transferContacts($sourceId, $targetId);
        $addressesTransferred = $this->transferAddresses($sourceId, $targetId);
        $customFieldsAdopted = $this->adoptCustomFields();
        $attributesFilled = $this->fillEmptyAttributes();
        $eventRecordsRebound = $this->rebindEventRecords($sourceId, $targetId);

        $this->source->is_deleted = true;
        if ($crmSchema->hasColumn($this->source->getTable(), 'merged_into_people_id')) {
            $this->source->merged_into_people_id = $targetId;
        }
        $this->source->save();

        // Saved even when nothing is dirty: `saved` re-renders every derived row keyed to the
        // survivor, including the registrations it inherited above.
        $this->target->save();

        $this->recordMergeEvent(
            $sourceId,
            $targetId,
            $guildRewrittenCount,
            $employmentHistoryRebound,
            $organizationsPeoplesRebound,
            $contactsTransferred,
            $addressesTransferred,
            $customFieldsAdopted,
            $employmentHistoryCreated,
            $attributesFilled,
            $eventRecordsRebound,
        );

        new MarkDuplicateGroupsResolvedAction(
            entityType: People::class,
            appsId: (int) $this->target->apps_id,
            companiesId: (int) $this->target->companies_id,
            sourceId: $sourceId,
            targetId: $targetId,
            user: $this->user,
        )->execute();

        try {
            $this->target->fireWorkflow(WorkflowEnum::AFTER_MERGE->value, true, [
                'app' => $this->target->app,
                'source_id' => $sourceId,
                'target_id' => $targetId,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return $this->target->refresh();
    }

    /**
     * Move every source employment-history row to the target. When the target already has a row for
     * the same org+position, the source row is deleted. A row the source marked current (status 1)
     * at a company the survivor does not work at becomes a past job: the survivor's job wins.
     *
     * @param array<int, int> $targetOrganizationIds
     */
    private function rebindEmploymentHistory(int $sourceId, int $targetId, array $targetOrganizationIds): int
    {
        $rebound = 0;
        $sourceRows = DB::connection('crm')->table('peoples_employment_history')
            ->where('peoples_id', $sourceId)
            ->get();

        foreach ($sourceRows as $row) {
            if ($this->targetHasEmployment($targetId, (int) $row->organizations_id, (string) $row->position)) {
                DB::connection('crm')->table('peoples_employment_history')->where('id', $row->id)->delete();

                continue;
            }

            $changes = ['peoples_id' => $targetId];
            if ((int) $row->status === 1
                && $targetOrganizationIds !== []
                && ! in_array((int) $row->organizations_id, $targetOrganizationIds, true)) {
                $changes['status'] = 0;
            }

            DB::connection('crm')->table('peoples_employment_history')
                ->where('id', $row->id)
                ->update($changes);
            $rebound++;
        }

        return $rebound;
    }

    /**
     * The source's company links. When the target has no company, the source's become the
     * target's (a blank is filled). Otherwise the target keeps its own: each source company — or
     * the same company under a different position — is recorded as a past job in the target's
     * employment history, and the source's link is dropped.
     *
     * @param array<int, int> $targetOrganizationIds
     * @param array{first: ?string, last: ?string} $sourceEventDates
     *
     * @return array{0: int, 1: int} [links rebound, history rows created]
     */
    private function rebindOrganizationsPeoples(
        int $sourceId,
        int $targetId,
        array $targetOrganizationIds,
        string $sourcePosition,
        array $sourceEventDates,
    ): array {
        $rebound = 0;
        $historyCreated = 0;
        $targetPosition = $this->positionOf($this->target);
        $sourceRows = OrganizationPeople::query()
            ->where('peoples_id', $sourceId)
            ->get();

        foreach ($sourceRows as $row) {
            $organizationId = (int) $row->organizations_id;

            if ($targetOrganizationIds === []) {
                $alreadyLinked = OrganizationPeople::query()
                    ->where('peoples_id', $targetId)
                    ->where('organizations_id', $organizationId)
                    ->exists();

                if ($alreadyLinked) {
                    $row->delete();

                    continue;
                }

                $row->peoples_id = $targetId;
                $row->save();
                $rebound++;

                continue;
            }

            $sameJob = in_array($organizationId, $targetOrganizationIds, true)
                && ($sourcePosition === '' || $this->samePosition($sourcePosition, $targetPosition));

            if (! $sameJob && ! $this->targetHasEmployment($targetId, $organizationId, $sourcePosition)) {
                $this->recordPastEmployment(
                    $targetId,
                    $organizationId,
                    $sourcePosition,
                    $row->created_at,
                    $sourceEventDates,
                );
                $historyCreated++;
            }

            $row->delete();
        }

        return [$rebound, $historyCreated];
    }

    /**
     * Dated by the best evidence of when they were there: the events attended under the discarded
     * profile, else when that profile was linked to the company or created.
     *
     * @param array{first: ?string, last: ?string} $sourceEventDates
     */
    private function recordPastEmployment(
        int $targetId,
        int $organizationId,
        string $position,
        mixed $linkedAt,
        array $sourceEventDates,
    ): void {
        $starts = array_map(
            fn (string $date): string => substr($date, 0, 10),
            array_filter([
                $sourceEventDates['first'],
                $linkedAt !== null ? (string) $linkedAt : null,
                $this->source->created_at !== null ? (string) $this->source->created_at : null,
            ]),
        );
        sort($starts);
        $now = date('Y-m-d H:i:s');

        DB::connection('crm')->table('peoples_employment_history')->insert([
            'apps_id' => (int) $this->target->apps_id,
            'peoples_id' => $targetId,
            'organizations_id' => $organizationId,
            'position' => $position,
            'start_date' => $starts[0] ?? date('Y-m-d'),
            'end_date' => $sourceEventDates['last'] !== null ? substr($sourceEventDates['last'], 0, 10) : null,
            'status' => 0,
            'is_deleted' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function targetHasEmployment(int $targetId, int $organizationId, string $position): bool
    {
        return DB::connection('crm')->table('peoples_employment_history')
            ->where('peoples_id', $targetId)
            ->where('organizations_id', $organizationId)
            ->pluck('position')
            ->contains(fn ($existing): bool => $this->samePosition((string) $existing, $position));
    }

    private function samePosition(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    /**
     * @return array<int, int>
     */
    private function currentOrganizationIds(int $peopleId): array
    {
        return OrganizationPeople::query()
            ->where('peoples_id', $peopleId)
            ->pluck('organizations_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function positionOf(People $people): string
    {
        return trim((string) ($people->get('position') ?? $people->get('title') ?? ''));
    }

    /**
     * First and last date of the events this person registered in, when the app runs Events.
     *
     * @return array{first: ?string, last: ?string}
     */
    private function eventDatesOf(int $peopleId): array
    {
        if (! $this->hasEventTable('participants') || ! $this->hasEventTable('event_version_participants')) {
            return ['first' => null, 'last' => null];
        }

        $range = DB::connection('event')->table('event_version_participants as evp')
            ->join('participants as pt', 'pt.id', '=', 'evp.participant_id')
            ->join('event_versions as ev', 'ev.id', '=', 'evp.event_version_id')
            ->where('pt.people_id', $peopleId)
            ->where('pt.apps_id', (int) $this->source->apps_id)
            ->where('pt.companies_id', (int) $this->source->companies_id)
            ->where('evp.is_deleted', 0)
            ->whereNotNull('ev.start_at')
            ->selectRaw('MIN(ev.start_at) as first_at, MAX(COALESCE(ev.end_at, ev.start_at)) as last_at')
            ->first();

        return [
            'first' => $range?->first_at !== null ? (string) $range->first_at : null,
            'last' => $range?->last_at !== null ? (string) $range->last_at : null,
        ];
    }

    /**
     * The source's event participations and facilitator records move to the survivor, so every
     * registration, attendance, pass and certificate keyed to them follows.
     */
    private function rebindEventRecords(int $sourceId, int $targetId): int
    {
        $rebound = 0;

        foreach (['participants', 'facilitators'] as $table) {
            if (! $this->hasEventTable($table)) {
                continue;
            }

            $rebound += DB::connection('event')->table($table)
                ->where('people_id', $sourceId)
                ->where('apps_id', (int) $this->target->apps_id)
                ->where('companies_id', (int) $this->target->companies_id)
                ->update(['people_id' => $targetId]);
        }

        return $rebound;
    }

    private function hasEventTable(string $table): bool
    {
        try {
            return DB::connection('event')->getSchemaBuilder()->hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Fill the target's blank columns from the source. The survivor's own values always win.
     */
    private function fillEmptyAttributes(): int
    {
        $filled = 0;
        $schema = DB::connection('crm')->getSchemaBuilder();
        $table = $this->target->getTable();

        foreach (self::FILLABLE_WHEN_EMPTY as $column) {
            if (! $schema->hasColumn($table, $column)) {
                continue;
            }

            $current = $this->target->getAttribute($column);
            $incoming = $this->source->getAttribute($column);

            if (! $this->isBlank($current) || $this->isBlank($incoming)) {
                continue;
            }

            $this->target->setAttribute($column, $incoming);
            $filled++;
        }

        return $filled;
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || trim((string) $value) === '' || (string) $value === '0';
    }

    /**
     * Move every source contact to the target. When the target already has an equivalent contact
     * (same normalized value + type), the source's copy is deleted instead.
     */
    private function transferContacts(int $sourceId, int $targetId): int
    {
        $transferred = 0;
        $contactKey = fn (Contact $c): string => Contact::normalizeValue($c->value, $c->contacts_types_id)
            . '_' . $c->contacts_types_id;

        $targetContacts = Contact::query()
            ->where('peoples_id', $targetId)
            ->get()
            ->keyBy($contactKey);

        $sourceContacts = Contact::query()->where('peoples_id', $sourceId)->get();

        foreach ($sourceContacts as $contact) {
            $key = $contactKey($contact);
            $twin = $targetContacts->get($key);

            if ($twin !== null) {
                // Consent outlives the duplicate: an opt-out on the discarded copy binds the survivor's.
                if ($contact->isOptedOut() && ! $twin->isOptedOut()) {
                    $twin->opOut();
                }

                $contact->delete();

                continue;
            }

            $contact->peoples_id = $targetId;
            $contact->save();
            $targetContacts->put($key, $contact);
            $transferred++;
        }

        return $transferred;
    }

    /**
     * Move every source address to the target. When the target already has an identical address,
     * the source's copy is deleted instead.
     */
    private function transferAddresses(int $sourceId, int $targetId): int
    {
        $transferred = 0;

        $addressKey = fn ($a) => implode('_', [
            strtolower(trim((string) $a->address)),
            strtolower(trim((string) $a->address_2)),
            strtolower(trim((string) $a->city)),
            strtolower(trim((string) $a->state)),
            strtolower(trim((string) $a->zip)),
        ]);

        $existingTargetKeys = DB::connection('crm')->table('peoples_address')
            ->where('peoples_id', $targetId)
            ->get()
            ->map($addressKey)
            ->all();

        $sourceAddresses = DB::connection('crm')->table('peoples_address')
            ->where('peoples_id', $sourceId)
            ->get();

        foreach ($sourceAddresses as $address) {
            $key = $addressKey($address);

            if (in_array($key, $existingTargetKeys, true)) {
                DB::connection('crm')->table('peoples_address')->where('id', $address->id)->delete();

                continue;
            }

            DB::connection('crm')->table('peoples_address')
                ->where('id', $address->id)
                ->update(['peoples_id' => $targetId]);
            $existingTargetKeys[] = $key;
            $transferred++;
        }

        // Both people carried their own current address; merging them would otherwise leave the
        // target with two, and readers resolve whichever row happens to sort first.
        $this->collapseDefaultAddresses($targetId);

        return $transferred;
    }

    /**
     * Leave the target with exactly one current address: the newest row already flagged as one,
     * or the newest row overall when the merge left none.
     */
    private function collapseDefaultAddresses(int $targetId): void
    {
        $addresses = DB::connection('crm')->table('peoples_address')
            ->where('peoples_id', $targetId)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->get();

        if ($addresses->isEmpty()) {
            return;
        }

        $keep = $addresses->firstWhere('is_default', 1) ?? $addresses->first();

        DB::connection('crm')->table('peoples_address')
            ->where('peoples_id', $targetId)
            ->where('id', '!=', $keep->id)
            ->update(['is_default' => 0]);

        DB::connection('crm')->table('peoples_address')
            ->where('id', $keep->id)
            ->update(['is_default' => 1]);
    }

    /**
     * Adopt each of the source's custom fields onto the target when the target doesn't already
     * have that field name. A field both rows already carry (e.g. each has its own distinct
     * salesforce_contact_id) is a real conflict — left untouched for a later merge phase.
     */
    private function adoptCustomFields(): int
    {
        $sourceFields = $this->source->getAll();
        $adopted = 0;

        foreach ($sourceFields as $name => $value) {
            if ($this->target->get($name) !== null) {
                continue;
            }

            $this->target->set($name, $value);
            $adopted++;
        }

        return $adopted;
    }

    /**
     * Append the merge to the ledger so there's a durable, queryable audit trail of what merged
     * into what. Best-effort: the FK rewrites + soft-delete already committed, so a ledger outage
     * must not fail an otherwise-successful merge.
     */
    private function recordMergeEvent(
        int $sourceId,
        int $targetId,
        int $guildRewrittenCount,
        int $employmentHistoryRebound,
        int $organizationsPeoplesRebound,
        int $contactsTransferred,
        int $addressesTransferred,
        int $customFieldsAdopted,
        int $employmentHistoryCreated,
        int $attributesFilled,
        int $eventRecordsRebound,
    ): void {
        try {
            new AppendEventAction(
                new LedgerEventData(
                    app: $this->target->app,
                    company: $this->target->company,
                    sourceDomain: 'Guild',
                    eventType: 'guild.people.merged',
                    status: EventStatusEnum::INFO,
                    sourceEntityType: People::class,
                    sourceEntityId: $targetId,
                    actorType: $this->user !== null ? 'User' : 'System',
                    actorId: $this->user?->getId(),
                    payload: [
                        'source_people_id' => $sourceId,
                        'source_name' => $this->source->firstname . ' ' . $this->source->lastname,
                        'target_people_id' => $targetId,
                        'target_name' => $this->target->firstname . ' ' . $this->target->lastname,
                        'guild_rows_rewritten' => $guildRewrittenCount,
                        'employment_history_rebound' => $employmentHistoryRebound,
                        'organizations_peoples_rebound' => $organizationsPeoplesRebound,
                        'contacts_transferred' => $contactsTransferred,
                        'addresses_transferred' => $addressesTransferred,
                        'custom_fields_adopted' => $customFieldsAdopted,
                        'employment_history_created' => $employmentHistoryCreated,
                        'attributes_filled' => $attributesFilled,
                        'event_records_rebound' => $eventRecordsRebound,
                    ],
                ),
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
