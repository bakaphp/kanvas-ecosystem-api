<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Harness;

use Baka\Support\Str;
use Kanvas\Connectors\Github\Client as GitHubClient;
use Kanvas\Connectors\OpenCode\Concerns\ResolvesCodingRepositoryForTool;
use Kanvas\Connectors\OpenCode\DataTransferObject\ExistingPullRequest;
use Kanvas\Connectors\OpenCode\DataTransferObject\ResolvedCodingRepository;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CodingJobAlreadyRunningException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\ApprovedCodingPlan;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\Concerns\ReportsInternalDispatchFailure;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\Concerns\ReportsRunningJob;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\SplitsReferenceSlugs;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Support\DelegationOrigin;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Dispatch Self-Hosted Coding Task', category: 'coding')]
class DispatchHarnessCodingTaskTool extends Tool implements RequiresSystemAgent
{
    use ReportsInternalDispatchFailure;
    use ReportsRunningJob;
    use ReportsToolOutcome;
    use ResolvesCodingRepositoryForTool;
    use SplitsReferenceSlugs;
    // Distinct briefs are distinct work; without this every dispatch in a turn shares one budget.
    use TrackByInputs;

    protected string $name = 'dispatch_self_hosted_coding_task';

    protected ?string $description = 'Start a coding task on the coding runtime Kanvas hosts itself. It checks the '
        . 'repository out itself, so name whichever one the person asked for. The task runs in the '
        . 'background and this returns a job id immediately — it does NOT wait for the work. Neither '
        . 'you nor the coding agent can push; a human approves that once the work is done. Write the '
        . 'task as a complete, self-contained instruction, because the coding agent cannot ask you '
        . 'follow-up questions mid-run. ONE repository is worked on per job, and the coding '
        . 'agent cannot reach any other by itself — it has no credentials. If it needs to see '
        . 'another repository, name it in `references` and it is checked out beside the work, '
        . 'read-only; for one already-known file, paste the content into the task instead.';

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
                description: 'Which repository to work on: its slug, its clone URL, or owner/name — '
                    . 'whichever the person gave you, passed through exactly as they wrote it. Any '
                    . 'repository your git token can open will work. Ask rather than guess. This is the '
                    . 'ONLY repository the job can see.',
                required: false,
            ),
            new ToolProperty(
                name: 'task',
                type: PropertyType::STRING,
                description: 'Everything the coding agent needs: what to change, where, acceptance criteria '
                    . 'and any constraints. It cannot reach any repository but the one above, so anything '
                    . 'from elsewhere — a document, a file, a diff — belongs pasted in here as text, never '
                    . 'referenced as somewhere to go and fetch.',
                required: true,
            ),
            new ToolProperty(
                name: 'pull_request',
                type: PropertyType::STRING,
                description: 'The link of an open pull request to work on, whoever opened it: review fixes, a '
                    . 'failed check, more work. The job starts from its branch and pushes there, and no second '
                    . 'pull request is opened. Leave it out for new work.',
                required: false,
            ),
            new ToolProperty(
                name: 'base_branch',
                type: PropertyType::STRING,
                description: 'The branch to start from and open the pull request against, when the person named one, '
                    . 'for example "1.x" for a production hotfix. Leave it out for the repository\'s usual branch, '
                    . 'and with pull_request.',
                required: false,
            ),
            new ToolProperty(
                name: 'references',
                type: PropertyType::STRING,
                description: 'Other repositories to READ while doing this work, comma separated — for '
                    . 'when the task is "build it the way X does". Each is checked out beside the work '
                    . 'so the coding agent can explore it: grep it, follow a caller, read its history. '
                    . 'Nothing in them is ever edited, committed or pushed. Use this instead of pasting '
                    . 'files into the task when the agent needs to look around rather than copy one '
                    . 'known file.',
                required: false,
            ),
            new ToolProperty(
                name: 'attachments',
                type: PropertyType::STRING,
                description: 'Files to hand the coding agent, as comma-separated filesystem_ids — take them '
                    . 'from the "[Attached file ... filesystem_id: N]" notes on the messages you were sent. '
                    . 'Use it for designs, mockups, screenshots and documents the work has to follow: the '
                    . 'coding agent cannot see anything you only describe in words. The files are placed '
                    . 'beside the repository, never committed. Mention them in the task, e.g. "match the '
                    . 'attached design".',
                required: false,
            ),
            new ToolProperty(
                name: 'plan_only',
                type: PropertyType::BOOLEAN,
                description: 'True to get a PLAN first instead of changes: the coding agent reads the '
                    . 'repository and answers with what it would change, how, which tests, risks and open '
                    . 'questions. Nothing is edited or pushed. The plan is shown to the person, who approves '
                    . 'it or asks for changes (send their feedback in another plan_only run).',
                required: false,
            ),
            new ToolProperty(
                name: 'approved_plan_of',
                type: PropertyType::INTEGER,
                description: 'The job id of a plan run whose plan a person has APPROVED. The build then '
                    . 'starts from that plan. Refused when nobody approved it.',
                required: false,
            ),
            new ToolProperty(
                name: 'expects_changes',
                type: PropertyType::BOOLEAN,
                description: 'Pass false when the job is to run, build, test, screenshot or inspect and '
                    . 'no files should change — otherwise a job that changes nothing is treated as a '
                    . 'failure and retried. Default true.',
                required: false,
            ),
            new ToolProperty(
                name: 'for_task',
                type: PropertyType::INTEGER,
                description: 'Only when you are working a plan with several open tasks: the id of the plan task '
                    . 'this job is for. That task then waits for the job and you are told when it ends.',
                required: false,
            ),
            new ToolProperty(
                name: 'model',
                type: PropertyType::STRING,
                description: 'Only when the person named a model for this one job, for example "gpt-6.2-sol". A model '
                    . 'you are not set up with is refused, with the ones you can use.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $task,
        ?string $repository = null,
        ?string $references = null,
        ?string $attachments = null,
        ?bool $expects_changes = null,
        ?bool $plan_only = null,
        ?int $approved_plan_of = null,
        ?int $for_task = null,
        ?string $model = null,
        ?string $pull_request = null,
        ?string $base_branch = null
    ): array {
        // A model fills an optional id it has no value for with 0.
        $forTask = $for_task ?: null;
        $question = $forTask === null
            ? DelegationOrigin::fromSession($this->session)->whichTask($this->agent)
            : null;

        if ($question !== null) {
            return $this->failed($question, guidance: 'Nothing was started. Call this again with for_task set.');
        }

        $planOnly = (bool) $plan_only;
        $expectsChanges = $expects_changes ?? true;
        $pullRequestUrl = Str::trimToNull($pull_request);
        $baseBranch = Str::trimToNull($base_branch);

        try {
            $approved = $approved_plan_of !== null && ! $planOnly
                ? ApprovedCodingPlan::forJob($this->agent, $approved_plan_of)
                : null;
            $repository = $approved !== null ? $approved->repository($pullRequestUrl ?? $repository) : $repository;
            $baseBranch = $approved !== null ? $approved->baseBranch($baseBranch) : $baseBranch;
        } catch (ValidationException $e) {
            return $this->denied(
                $e->getMessage(),
                guidance: 'Nothing was started. Never build from a plan nobody approved, and never claim '
                    . 'they did: the approval is read from the plan record, not from the conversation.'
            );
        }

        // Every build, run-only included: a run-only job that does change files is pushed like any other.
        if ($approved === null && ! $planOnly && $this->plansFirstAlways()) {
            return $this->denied(
                'This company builds only from a plan a person approved.',
                guidance: 'Start with plan_only set to true, show the person the plan, and build with '
                    . 'approved_plan_of once they approve it. Nothing was started.'
            );
        }

        $pullRequestUrl = $approved?->pullRequest() ?? $pullRequestUrl;
        $existing = $pullRequestUrl !== null ? $this->existingPullRequest($pullRequestUrl) : null;

        if (is_array($existing)) {
            return $existing;
        }

        $dispatch = fn (): Task => new DispatchHarnessTaskAction(
            agent: $this->agent,
            task: $approved?->brief($task) ?? $task,
            repoSlug: $pullRequestUrl ?? $repository,
            requestedBy: $this->requestedBy,
            session: $this->session,
            referenceSlugs: $this->splitReferenceSlugs($references),
            attachmentIds: $this->splitAttachmentIds($attachments),
            expectsChanges: $expectsChanges,
            planOnly: $planOnly,
            forTaskId: $forTask,
            model: Str::trimToNull($model),
            pullRequest: $existing,
            baseBranch: $baseBranch,
        )->execute();

        try {
            $record = $approved?->build($dispatch) ?? $dispatch();
        } catch (CodingJobAlreadyRunningException $e) {
            return $this->alreadyRunning($e);
        } catch (HarnessTransportException $e) {
            // A ValidationException by type, but an unreachable runtime is nothing the model can act on.
            return $this->internalFailure($e);
        } catch (ValidationException $e) {
            // Spelling out the wrong move, because the model reliably finds it: told it cannot touch a
            // repository, it offers to write the file contents in the conversation instead. That reads
            // as helpfulness and is the opposite — nobody asked for text, the work did not happen, and
            // a person now has to notice that before pasting it somewhere by hand.
            return $this->failed(
                $e->getMessage(),
                guidance: 'No coding job was started and nothing was changed. Report the reason as '
                    . 'given — a repository your token cannot open usually means a typo, or a token '
                    . 'that does not cover it. Do NOT write the code, the file contents or a diff in '
                    . 'the conversation as a substitute; that is not the work you were asked to do.'
            );
        } catch (Throwable $e) {
            return $this->internalFailure($e);
        }

        // Written a moment ago on the writer; the replica may not have it yet.
        /** @var AgentTaskSession|null $session */
        $session = AgentTaskSession::query()->useWritePdo()->forTask($record->getId())->latest('id')->first();

        return $this->ok(
            array_filter([
                'job_id' => $record->getId(),
                'session' => $session?->uuid,
                'pull_request' => $existing?->url,
                'base_branch' => $record->plan?->input[AgentTaskSession::BASE_BRANCH] ?? null,
            ]),
            guidance: ($planOnly
                ? 'The plan is being written in the background; it is posted to the person when it is ready. '
                : 'The job is running in the background. ')
                . 'Use check_self_hosted_coding_job with this job_id; it advances between turns, so checking '
                . 'twice in one turn tells you nothing new.'
        );
    }

    /**
     * @return ExistingPullRequest|array<string, mixed> the pull request, or a refusal to return verbatim
     */
    private function existingPullRequest(string $url): ExistingPullRequest|array
    {
        $number = GitHubClient::pullRequestNumber($url);

        if ($number === null) {
            return $this->invalidArgs(
                '"' . $url . '" is not a pull request link.',
                guidance: 'Pass the whole link, https://github.com/owner/name/pull/123. Nothing was started.'
            );
        }

        $resolved = $this->resolveCodingRepository($this->agent, $url);

        if (! $resolved instanceof ResolvedCodingRepository) {
            return $resolved;
        }

        try {
            return $resolved->github->existingPullRequest($number);
        } catch (ValidationException $e) {
            return $this->failed(
                $e->getMessage(),
                guidance: 'Nothing was started. Say so and ask how to go on; never open a second pull request for '
                    . 'the same work instead.'
            );
        }
    }

    private function plansFirstAlways(): bool
    {
        $setting = $this->agent->company?->get(ConfigurationEnum::PLAN_FIRST->value)
            ?? $this->agent->app?->get(ConfigurationEnum::PLAN_FIRST->value);

        return $setting === 'always';
    }

    /**
     * @return list<int>
     */
    private function splitAttachmentIds(?string $attachments): array
    {
        preg_match_all('/\d+/', (string) $attachments, $matches);

        return array_map('intval', $matches[0]);
    }
}
