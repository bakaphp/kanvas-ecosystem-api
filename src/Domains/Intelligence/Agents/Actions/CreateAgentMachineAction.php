<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\DataTransferObject\AgentMachine as AgentMachineData;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

class CreateAgentMachineAction
{
    public function __construct(
        protected readonly AgentMachineData $data,
    ) {
    }

    public function execute(): AgentMachine
    {
        try {
            return DB::connection('intelligence')->transaction(function (): AgentMachine {
                /** @var AgentMachine $machine */
                $machine = AgentMachine::firstOrNew([
                    'apps_id' => $this->data->app->getId(),
                    'companies_id' => $this->data->company->getId(),
                    'host' => $this->data->host,
                    'is_deleted' => 0,
                ]);

                $this->data->applyTo($machine);
                $machine->saveOrFail();

                return $machine;
            });
        } catch (UniqueConstraintViolationException) {
            // The slug is unique platform-wide and deleted machines keep theirs, so the clash can be
            // with a machine this company cannot see.
            throw new ValidationException(
                'The machine name "' . $this->data->name . '" is already taken. Choose a different name.'
            );
        }
    }
}
