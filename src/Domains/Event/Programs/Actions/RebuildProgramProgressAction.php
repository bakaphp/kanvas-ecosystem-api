<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Reporting\Concerns\RefreshesReportRows;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Models\ProgramProgress;
use Kanvas\Event\Programs\Repositories\ProgramProgressRepository;

/**
 * Recompute everyone's progress in one program from its registrations.
 *
 * Always the whole program, never one person's increment: a rebuild cannot drift, and it is the
 * same code whether one registration changed or the program gained an event.
 */
class RebuildProgramProgressAction
{
    use RefreshesReportRows;

    public const int LOCK_SECONDS = 600;
    public const int LOCK_WAIT_SECONDS = 120;

    private const int CHUNK = 500;

    public function __construct(
        protected readonly Program $program,
    ) {
    }

    /**
     * One rebuild of a program at a time, whoever asks (the job, the command, an import): two
     * that overlap each read a snapshot, and the older one written last would stand.
     *
     * A queued job restores its program without the soft-delete scope, so one that outlived a
     * delete arrives here with a deleted program and must not revive its rows.
     *
     * @return int rows written or flagged
     */
    public function execute(): int
    {
        if ($this->program->trashed()) {
            return 0;
        }

        return Cache::lock('event-program-progress:' . $this->program->getId(), self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, fn (): int => $this->rebuild());
    }

    /**
     * A person who no longer has any of the program's events keeps their row, flagged deleted:
     * the reports carry that flag, where a row that vanished would leave its report row behind.
     */
    protected function rebuild(): int
    {
        $wanted = $this->wantedRows();
        $current = ProgramProgress::withTrashed()
            ->where('program_id', $this->program->getId())
            ->get()
            ->keyBy('people_id');

        $changed = $wanted->filter(function (array $row, int $peopleId) use ($current): bool {
            /** @var ProgramProgress|null $existing */
            $existing = $current->get($peopleId);

            return $existing === null
                || $existing->trashed()
                || (int) $existing->registered_count !== $row['registered_count']
                || $existing->completes_on?->toDateString() !== $row['completes_on'];
        });
        $gone = $current->reject(
            fn (ProgramProgress $row, int $peopleId): bool => $row->trashed() || $wanted->has($peopleId)
        );

        if ($changed->isEmpty() && $gone->isEmpty()) {
            return 0;
        }

        $connection = DB::connection('event');
        $table = new ProgramProgress()->getTable();

        foreach ($changed->chunk(self::CHUNK) as $rows) {
            $connection->table($table)->upsert(
                $rows->values()->all(),
                [
                    'program_id',
                    'people_id',
                ],
                [
                    'registered_count',
                    'completes_on',
                    'is_deleted',
                    'updated_at',
                ]
            );
        }

        foreach ($gone->pluck('id')->chunk(self::CHUNK) as $ids) {
            $connection->table($table)
                ->whereIn('id', $ids->all())
                ->update([
                    'registered_count' => 0,
                    'completes_on' => null,
                    'is_deleted' => 1,
                    'updated_at' => Carbon::now(),
                ]);
        }

        $this->dispatchReportRefreshForMany(
            ProgramProgress::withTrashed()
                ->where('program_id', $this->program->getId())
                ->whereIn('people_id', [...$changed->keys()->all(), ...$gone->keys()->all()])
                ->get()
                ->all()
        );

        return $changed->count() + $gone->count();
    }

    /**
     * @return Collection<int, array<string, mixed>> keyed by people id
     */
    protected function wantedRows(): Collection
    {
        $required = $this->program->requiredCount();
        $now = Carbon::now()->toDateTimeString();

        return new ProgramProgressRepository()
            ->registeredEvents($this->program)
            ->groupBy('people_id')
            ->map(function (Collection $events, int $peopleId) use ($required, $now): array {
                $lastRequired = $required > 0
                    ? $events->sortBy('ends_at')->values()->get($required - 1)
                    : null;

                return [
                    'apps_id' => $this->program->apps_id,
                    'companies_id' => $this->program->companies_id,
                    'program_id' => $this->program->getId(),
                    'people_id' => $peopleId,
                    'registered_count' => $events->count(),
                    'completes_on' => $lastRequired === null
                        ? null
                        : Carbon::parse($lastRequired->ends_at)->toDateString(),
                    'is_deleted' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            });
    }
}
