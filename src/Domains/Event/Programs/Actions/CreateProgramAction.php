<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Event\Programs\DataTransferObject\Program as ProgramData;
use Kanvas\Event\Programs\Jobs\RebuildProgramProgressJob;
use Kanvas\Event\Programs\Models\Program;

class CreateProgramAction
{
    public function __construct(
        protected readonly ProgramData $data,
    ) {
    }

    public function execute(): Program
    {
        $program = DB::connection('event')->transaction(function (): Program {
            $program = new Program();
            $program->apps_id = $this->data->app->getId();
            $program->companies_id = $this->data->company->getId();
            $program->users_id = $this->data->user->getId();
            $program->fillFromData($this->data);
            $program->saveOrFail();
            $program->syncEvents($this->data->events ?? []);
            // Saved again now that it has events: `saved` is what sends their rows to the reports.
            $program->saveOrFail();

            return $program;
        });

        RebuildProgramProgressJob::dispatch($program);

        return $program;
    }
}
