<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Harness;

use Baka\Support\Str;
use Kanvas\Connectors\Github\Client as GitHubClient;
use Kanvas\Connectors\OpenCode\Concerns\ResolvesCodingRepositoryForTool;
use Kanvas\Connectors\OpenCode\DataTransferObject\ResolvedCodingRepository;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * Include CI alongside review feedback so the agent cannot mistake addressed comments for passing checks.
 */
#[AgentTool(name: 'Read Coding Pull Request Feedback', category: 'coding', readOnly: true)]
class ReadHarnessPullRequestFeedbackTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;
    use ResolvesCodingRepositoryForTool;
    use TrackByInputs;

    protected string $name = 'read_coding_pull_request_feedback';

    protected ?string $description = 'Read a pull request, from your own coding job or anyone else\'s: whether '
        . 'it is open, merged or closed, whether its checks passed, review summaries and comments. Use it when asked '
        . 'how a job landed, or before continuing one.';

    public function __construct(
        private readonly Agent $agent,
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
                name: 'job_id',
                type: PropertyType::INTEGER,
                description: 'The coding job whose pull request to read.',
                required: false,
            ),
            new ToolProperty(
                name: 'pull_request',
                type: PropertyType::STRING,
                description: 'Or the link of the pull request, when no job of yours is on it.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $job_id = null, ?string $pull_request = null): array
    {
        // A model fills an optional id it has no value for with 0.
        $jobId = $job_id ?: null;
        $url = Str::trimToNull($pull_request);

        if ($jobId !== null) {
            $session = AgentTaskSession::forAgentJob($this->agent, $jobId);

            if ($session === null) {
                return $this->notFound(
                    ['job_id' => $jobId],
                    'No coding job ' . $jobId . ' for this agent. Use list_self_hosted_coding_jobs to find '
                        . 'the right id.'
                );
            }

            $url = Str::trimToNull((string) $session->pull_request_url);

            if ($url === null) {
                return $this->noop(
                    ['job_id' => $jobId],
                    'Job ' . $jobId . ' has no pull request. Either it changed nothing, or the push '
                        . 'failed. Check the job itself before assuming there is feedback to read.'
                );
            }
        }

        $number = GitHubClient::pullRequestNumber($url);

        if ($url === null || $number === null) {
            return $this->invalidArgs('Pass the job_id, or the whole link of the pull request.');
        }

        $resolved = $this->resolveCodingRepository($this->agent, $url);

        if (! $resolved instanceof ResolvedCodingRepository) {
            return $resolved;
        }

        try {
            $feedback = $resolved->github->feedbackFor($number);
        } catch (Throwable $e) {
            report($e);

            return $this->failed($e->getMessage());
        }

        if ($feedback === null) {
            return $this->failed('GitHub did not return that pull request.');
        }

        return $this->ok(
            [...array_filter(['job_id' => $jobId]), 'url' => $url, ...$feedback],
            guidance: $feedback['notice'] . ' Attribute feedback and report any limits. If asked to act, pass only '
                . 'verified changes to ' . ($jobId !== null
                    ? 'continue_self_hosted_coding_job on this job id.'
                    : 'dispatch_self_hosted_coding_task with this link as pull_request.')
        );
    }
}
