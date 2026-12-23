<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Event\Programs\DataTransferObject\Program as ProgramData;
use Kanvas\Event\Programs\Jobs\RebuildProgramProgressJob;
use Kanvas\Event\Programs\Models\Program;

class UpdateProgramAction
{
    public function __construct(
        protected readonly Program $program,
        protected readonly ProgramData $data,
    ) {
    }

    public function execute(): Program
    {
        DB::connection('event')->transaction(function (): void {
            // Saved on both sides of the event change: each `saved` sends the reports the rows of
            // the events the program has at that moment, and the ones it lost are as stale as the
            // ones it gained.
            $this->program->fillFromData($this->data);
            $this->program->saveOrFail();

            if ($this->data->events !== null) {
                $this->program->syncEvents($this->data->events);
                $this->program->saveOrFail();
            }
        });

        RebuildProgramProgressJob::dispatch($this->program);

        return $this->program;
    }
}
