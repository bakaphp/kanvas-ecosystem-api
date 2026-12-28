<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Harness;

use Baka\Support\Str;
use Kanvas\Connectors\OpenCode\Concerns\ResolvesCodingRepositoryForTool;
use Kanvas\Connectors\OpenCode\DataTransferObject\ResolvedCodingRepository;
use Kanvas\Connectors\OpenCode\Services\CodingRecipe;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CodingJobAlreadyRunningException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\Concerns\ReportsInternalDispatchFailure;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\Concerns\ReportsRunningJob;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

/**
 * Gets a repository running on the machine the way a new developer does on day one, and leaves the
 * recipe behind (`.kanvas-setup/`) as a pull request, so every later job starts from it.
 */
#[AgentTool(name: 'Set Up Coding Repository', category: 'coding')]
class SetUpHarnessCodingRepositoryTool extends Tool implements RequiresSystemAgent
{
    use ReportsInternalDispatchFailure;
    use ReportsRunningJob;
    use ReportsToolOutcome;
    use ResolvesCodingRepositoryForTool;

    protected string $name = 'set_up_coding_repository';

    protected ?string $description = 'Get a repository running on the coding machine the way a new developer would: '
        . 'install its dependencies, start the services it needs (database, cache), and run one test suite '
        . 'until it passes. The result is a pull request adding `.kanvas-setup/` (setup.sh, test.sh, NOTES.md, '
        . 'allow.txt) that every later job on the repository uses. Once per repository, not once per agent or '
        . 'machine: when `.kanvas-setup/` is already there, start the work itself and its job runs it. Secret files '
        . '(the .env) are set by an admin, never by you.';

    public function __construct(
        private readonly Agent $agent,
        private readonly ?Session $session = null,
        private readonly ?Users $requestedBy = null,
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
                name: 'repository',
                type: PropertyType::STRING,
                description: 'The repository to set up: its slug, clone URL or owner/name, as the person gave it.',
                required: true,
            ),
            new ToolProperty(
                name: 'notes',
                type: PropertyType::STRING,
                description: 'Anything the person told you about running it: which suite to start with, a service '
                    . 'it needs, a known problem.',
                required: false,
            ),
            new ToolProperty(
                name: 'broken',
                type: PropertyType::STRING,
                description: 'Only for a repository that already has `.kanvas-setup/`: what a job reported is broken '
                    . 'in it, so it gets repaired.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $repository, ?string $notes = null, ?string $broken = null): array
    {
        $broken = Str::trimToNull($broken);

        if ($broken === null && $this->hasRecipe($repository)) {
            return $this->noop(
                ['message' => $repository . ' is already set up: its base branch has `.kanvas-setup/`.'],
                guidance: 'No setup job was started. Start the work now with dispatch_self_hosted_coding_task; its '
                    . 'job runs `.kanvas-setup/setup.sh` by itself, on any machine.'
            );
        }

        try {
            $record = new DispatchHarnessTaskAction(
                agent: $this->agent,
                task: self::brief(
                    $this->agent->getId(),
                    $repository,
                    $notes,
                    $broken
                ),
                repoSlug: $repository,
                requestedBy: $this->requestedBy,
                session: $this->session,
                setup: true,
            )->execute();
        } catch (CodingJobAlreadyRunningException $e) {
            return $this->alreadyRunning($e);
        } catch (HarnessTransportException $e) {
            return $this->internalFailure($e);
        } catch (ValidationException $e) {
            return $this->failed(
                $e->getMessage(),
                guidance: 'Nothing was started. Report the reason as given.'
            );
        } catch (Throwable $e) {
            return $this->internalFailure($e);
        }

        return $this->ok(
            ['job_id' => $record->getId()],
            guidance: 'Setting the repository up runs in the background and can take a while; it may ask before '
                . 'running a command outside its recipe. It ends with a pull request adding the recipe.'
        );
    }

    /**
     * Without an answer from GitHub (no token, another host) the setup goes ahead, as for a new repository.
     */
    private function hasRecipe(string $repository): bool
    {
        $resolved = $this->resolveCodingRepository($this->agent, $repository);

        return $resolved instanceof ResolvedCodingRepository
            && $resolved->github->readFile(
                CodingRecipe::DIRECTORY . '/setup.sh',
                $resolved->repository->baseBranch
            ) !== null;
    }

    public static function brief(
        int $agentId,
        string $repository,
        ?string $notes,
        ?string $broken = null
    ): string {
        $project = CodingRecipe::composeProject($agentId, $repository);
        $repair = $broken === null
            ? ''
            : "\n\nThe repository already has `.kanvas-setup/`. Repair it instead of starting over. What is broken: "
                . $broken;

        return trim(<<<BRIEF
            Set this repository up so it runs on this machine and its tests pass, the way a new developer would
            on day one, and write down how in `.kanvas-setup/` so every later job can do it in one step.

            1. Read the README, any CLAUDE.md or CONTRIBUTING, and the compose / Docker files.
            2. Install the dependencies (composer, npm, ...). Secret files such as `.env` are already in the
               checkout when an admin set them; if one is missing, ask for it rather than inventing values.
            3. Start the services the tests need with Docker Compose under the project name `{$project}`
               (always `docker compose -p {$project} ...`). Do not publish fixed host ports (3306, 6379, ...):
               a person's own stack may be using them on this machine. Use an override file if needed.
               If the repository's compose file names its containers (`container_name:`), do not use it:
               write a small compose file of your own for only the services the tests need. Never stop,
               remove or recreate a container that is not in `{$project}`; ask the person if one is in the way.
            4. Run ONE test suite until it passes. If something fails, fix the setup, not the tests.
            5. Write, and commit as your change:
               - `.kanvas-setup/setup.sh`: brings the project and its services up from a fresh checkout, safe
                 to run twice;
               - `.kanvas-setup/test.sh`: runs the tests (arguments pass through to the runner), exits non-zero
                 when they fail;
               - `.kanvas-setup/NOTES.md`: what you learned, what is slow, what to watch out for;
               - `.kanvas-setup/allow.txt`: the extra shell command patterns jobs here need, one per line
                 (for example `vendor/bin/phpunit *`);
               - `.kanvas-setup/review.md`, only when the repository documents its own review: how a job reviews
                 its change before it is pushed.
               Other agents run these files too, each with its own containers and database: never write `{$project}`
               or the id {$agentId} into them. Read the id from the checkout's path
               (`.../agents/<agent id>/worktrees/<job>`), and keep generated files under `\$HOME`.
            6. Change nothing else in the repository.
            BRIEF . $repair . ($notes !== null && trim($notes) !== '' ? "\n\nFrom the person: " . trim($notes) : ''));
    }
}
