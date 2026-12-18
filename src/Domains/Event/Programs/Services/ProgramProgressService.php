<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Reporting\Support\ReportRefreshSuppressor;
use Kanvas\Event\Programs\Actions\RebuildProgramProgressAction;
use Kanvas\Event\Programs\Jobs\RebuildProgramProgressJob;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Models\ProgramProgress;

/**
 * Who has to be recomputed when something a program's progress is built from changes.
 *
 * Queueing follows the report-refresh switch: a bulk path that turned per-row refresh off is
 * rewriting registrations by the thousand, and owes one `rebuildCompany()` at its end instead.
 */
class ProgramProgressService
{
    public function queueForEvent(int $eventId): void
    {
        // Read from the link table, not through `events()`: a deleted event is hidden by its own
        // scope, and deleting an event is one of the changes that has to reach here.
        $this->queue(
            Program::query()->whereIn(
                'id',
                DB::connection('event')
                    ->table(Program::EVENTS_TABLE)
                    ->where('event_id', $eventId)
                    ->select('program_id')
            )
        );
    }

    /**
     * @param array<int, int> $versionIds
     */
    public function queueForVersions(array $versionIds): void
    {
        $this->queue(
            Program::query()->whereIn(
                'id',
                DB::connection('event')
                    ->table(Program::EVENTS_TABLE . ' as link')
                    ->join('event_versions as version', 'version.event_id', '=', 'link.event_id')
                    ->whereIn('version.id', $versionIds)
                    ->select('link.program_id')
            )
        );
    }

    public function queueForParticipant(int $participantId): void
    {
        $this->queue(
            Program::query()->whereIn(
                'id',
                DB::connection('event')
                    ->table(Program::EVENTS_TABLE . ' as link')
                    ->join('event_versions as version', 'version.event_id', '=', 'link.event_id')
                    ->join(
                        'event_version_participants as registration',
                        'registration.event_version_id',
                        '=',
                        'version.id'
                    )
                    ->where('registration.participant_id', $participantId)
                    ->select('link.program_id')
            )
        );
    }

    public function queueForCompany(int $appId, int $companyId): void
    {
        $this->queue(Program::query()->fromApp($appId)->fromCompany($companyId));
    }

    /**
     * @param array<int, int> $peopleIds
     */
    public function queueForPeople(array $peopleIds): void
    {
        $this->queue(
            Program::query()->whereIn(
                'id',
                ProgramProgress::query()->whereIn('people_id', $peopleIds)->select('program_id')
            )
        );
    }

    /**
     * Inline, for a bulk path that has just rewritten a company's registrations.
     *
     * @return int progress rows changed
     */
    public function rebuildCompany(AppInterface $app, CompanyInterface $company): int
    {
        $changed = 0;

        $programs = Program::query()->fromApp($app->getId())->fromCompany($company->getId());

        foreach ($programs->cursor() as $program) {
            $changed += new RebuildProgramProgressAction($program)->execute();
        }

        return $changed;
    }

    /**
     * @param Builder<Program> $programs
     */
    protected function queue(Builder $programs): void
    {
        if (ReportRefreshSuppressor::isSuppressed()) {
            return;
        }

        // After the commit, not inside the transaction: the unique lock is checked at dispatch,
        // so a job already pending would swallow this one and then run before the rows it is
        // about are committed.
        foreach ($programs->cursor() as $program) {
            DB::connection('event')->afterCommit(
                fn () => RebuildProgramProgressJob::dispatch($program)
            );
        }
    }
}
