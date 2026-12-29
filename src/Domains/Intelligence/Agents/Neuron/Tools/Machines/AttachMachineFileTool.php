<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Baka\Support\Str;
use Baka\Support\TempFile;
use Illuminate\Http\UploadedFile;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineFileService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\AgentRuntime\Support\AgentFileTypes;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesTaskForTool;
use Kanvas\Intelligence\Agents\Traits\AttachesFileToEntity;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Models\Task;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Attach Machine File', category: 'machines')]
class AttachMachineFileTool extends Tool implements RequiresSystemAgent
{
    use AttachesFileToEntity;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesTaskForTool;
    use TrackByInputs;

    public const string LEDGER_EVENT = 'machine.file_attached';

    protected string $name = 'attach_machine_file';

    protected ?string $description = 'Send a finished file from your own computer to Kanvas: a video, a picture, a '
        . 'document or a zip, up to 50 MB. Give the task it belongs to and it is attached there. You get its link and '
        . 'filesystem_id, which people and other agents can use. Anyone with the link can open it.';

    public function __construct(
        private readonly Agent $agent,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'path',
                type: PropertyType::STRING,
                description: 'The file on your computer, e.g. "~/campaign/final.mp4".',
                required: true,
            ),
            new ToolProperty(
                name: 'task_id',
                type: PropertyType::INTEGER,
                description: 'The task it was made for. Leave out only when there is no task.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?string $path = null, ?int $task_id = null): array
    {
        $path = Str::trimToNull($path);

        if ($path === null) {
            return $this->invalidArgs('Give the path of the file on your computer.');
        }

        $machine = AgentMachine::ownedBy($this->agent);

        if ($machine === null) {
            return $this->denied('You do not own a computer, so there is no file to send.');
        }

        $this->withContext(
            $this->agent->app,
            $this->agent->company,
            $this->agent->user,
            $this->agent
        );
        $task = $task_id !== null ? $this->resolveTaskOrError($task_id) : null;

        // Before the copy: a wrong task must not leave a stored file nobody asked for.
        if (is_array($task)) {
            return $this->notFound(['success' => false, ...$task]);
        }

        try {
            $file = $this->store($machine, $path);
        } catch (AgentRuntimeUnreachableException $e) {
            return $this->failed($e->getMessage(), guidance: 'Say that your machine did not answer.');
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->failed('The file was not sent: ' . Str::limit($e->getMessage(), 300));
        }

        $this->record($machine, $file, $task);

        return $task !== null ? $this->attachTo($task, $file) : $this->ok($this->describe($file));
    }

    private function store(AgentMachine $machine, string $path): Filesystem
    {
        return TempFile::using(function (string $localPath) use ($machine, $path): Filesystem {
            $name = new MachineFileService($machine, $this->commands)->pull($this->agent, $path, $localPath);

            return new FilesystemServices($this->app, $this->company)->upload(
                new UploadedFile(
                    path: $localPath,
                    originalName: $name,
                    mimeType: AgentFileTypes::MIME_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))],
                    test: true
                ),
                $this->user
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function attachTo(Task $task, Filesystem $file): array
    {
        $attached = $this->attachStoredFile(
            entity: $task,
            entityLabel: 'task',
            file: $file,
            name: (string) $file->name
        );

        return $attached['status'] === 'success'
            ? $this->ok(['task_id' => $task->getId(), ...$this->describe($file)])
            : $this->failed($attached['message'], $this->describe($file));
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Filesystem $file): array
    {
        return [
            'filesystem_id' => $file->getId(),
            'file_name' => $file->name,
            'file_url' => $file->url,
            'bytes' => (int) $file->size,
        ];
    }

    private function record(AgentMachine $machine, Filesystem $file, ?Task $task): void
    {
        try {
            $machine->emitLedgerEvent(
                self::LEDGER_EVENT,
                payload: ['agent_id' => $this->agent->getId(), 'task_id' => $task?->getId(), ...$this->describe($file)],
                actorType: 'Agent',
                actorId: $this->agent->getId(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
