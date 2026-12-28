<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Github\Webhooks;

use Baka\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use Override;
use Symfony\Component\HttpFoundation\HeaderBag;
use Throwable;

/**
 * GitHub tells Kanvas what happened on a pull request a coding job opened — a review, a comment, a
 * failed check, a merge — and the agent that owns the job's plan gets a turn to act on it, instead of
 * learning only when someone asks it to look.
 *
 * Anything the pull request's own author writes is skipped: that is the agent's git user, and its
 * replies would otherwise wake it to answer itself. Inline review comments are skipped too, because
 * the review that carries them arrives as its own event.
 */
#[WorkflowAction(name: 'GitHub Pull Request Webhook')]
class ProcessGithubPullRequestWebhookJob extends ProcessWebhookJob
{
    public const string SECRET_KEY = 'webhook_secret';

    private const int DELIVERY_TTL_SECONDS = 86400;
    private const int MAX_BODY = 1500;
    private const array FAILED_CHECKS = ['failure', 'timed_out', 'action_required'];

    public function __construct(ReceiverWebhookCall $webhookRequest)
    {
        parent::__construct($webhookRequest);

        $this->onQueue('agent-wakes');
    }

    /**
     * `X-Hub-Signature-256` is `sha256=` + the HMAC-SHA256 of the raw body with the webhook's secret.
     */
    #[Override]
    public static function authenticateRequest(Request $request, ReceiverWebhook $receiver): bool
    {
        $secret = (string) (($receiver->configuration ?? [])[self::SECRET_KEY] ?? '');
        $signature = (string) $request->headers->get('X-Hub-Signature-256', '');

        if ($secret === '' || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent(), $secret), substr($signature, 7));
    }

    #[Override]
    public static function handshakeResponse(Request $request, ReceiverWebhook $receiver): ?array
    {
        return $request->headers->get('X-GitHub-Event') === 'ping' ? ['pong' => true] : null;
    }

    #[Override]
    public function execute(): array
    {
        $headers = new HeaderBag((array) ($this->webhookRequest->headers ?? []));
        $delivery = (string) $headers->get('x-github-delivery', '');

        if ($delivery !== '' && ! Cache::add('github-delivery:' . $delivery, true, self::DELIVERY_TTL_SECONDS)) {
            return $this->skipped('delivery already handled');
        }

        try {
            return $this->handleEvent($headers);
        } catch (Throwable $e) {
            // Not handled after all: a retry, or a redelivery from GitHub, has to be able to run it.
            Cache::forget('github-delivery:' . $delivery);

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function handleEvent(HeaderBag $headers): array
    {
        $payload = (array) ($this->webhookRequest->payload ?? []);
        $event = $this->describe((string) $headers->get('x-github-event', ''), $payload);

        if ($event === null) {
            return $this->skipped('not an event a coding job acts on');
        }

        [$url, $message] = $event;
        $session = AgentTaskSession::forPullRequest($url, $this->receiver->app, $this->receiver->company);
        $plan = $session?->plan;

        if ($plan === null) {
            return $this->skipped('no coding job opened ' . $url);
        }

        WakeAgentForPlanJob::dispatch($plan, WakeAgentForPlanJob::REASON_PULL_REQUEST, $message);

        return [
            'message' => 'Woke the agent of plan ' . $plan->getId() . ' about ' . $url,
            'pull_request' => $url,
            'job_id' => $session->task_id,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}|null the pull request's URL and what to tell the agent
     */
    private function describe(string $event, array $payload): ?array
    {
        $action = (string) ($payload['action'] ?? '');

        return match ($event) {
            'pull_request_review' => $action === 'submitted' ? $this->review($payload) : null,
            'issue_comment' => $action === 'created' ? $this->comment($payload) : null,
            'check_suite' => $action === 'completed' ? $this->failedChecks($payload) : null,
            'pull_request' => $action === 'closed' ? $this->closed($payload) : null,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}|null
     */
    private function review(array $payload): ?array
    {
        $pullRequest = (array) ($payload['pull_request'] ?? []);
        $review = (array) ($payload['review'] ?? []);
        $reviewer = (string) ($review['user']['login'] ?? '');

        if ($reviewer === ''
            || $reviewer === ($pullRequest['user']['login'] ?? null)
            || ! $this->trusted((string) ($review['author_association'] ?? ''))
        ) {
            return null;
        }

        $state = str_replace('_', ' ', strtolower((string) ($review['state'] ?? 'commented')));

        return [
            (string) ($pullRequest['html_url'] ?? ''),
            sprintf(
                'Review on %s by %s: %s.%s',
                $pullRequest['html_url'] ?? 'the pull request',
                $reviewer,
                $state,
                $this->quote((string) ($review['body'] ?? ''))
            ),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}|null
     */
    private function comment(array $payload): ?array
    {
        $issue = (array) ($payload['issue'] ?? []);
        $author = (string) ($payload['comment']['user']['login'] ?? '');

        // Comments on plain issues arrive on the same event; only a pull request carries this key.
        if (! isset($issue['pull_request'])
            || $author === ''
            || $author === ($issue['user']['login'] ?? null)
            || ! $this->trusted((string) ($payload['comment']['author_association'] ?? ''))
        ) {
            return null;
        }

        return [
            (string) ($issue['html_url'] ?? ''),
            sprintf(
                'Comment on %s by %s.%s',
                $issue['html_url'] ?? 'the pull request',
                $author,
                $this->quote((string) ($payload['comment']['body'] ?? ''))
            ),
        ];
    }

    /**
     * A check suite names its pull requests by number only, so the URL is built from the repository.
     *
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}|null
     */
    private function failedChecks(array $payload): ?array
    {
        $suite = (array) ($payload['check_suite'] ?? []);
        $number = $suite['pull_requests'][0]['number'] ?? null;
        $repository = (string) ($payload['repository']['html_url'] ?? '');

        $failed = in_array($suite['conclusion'] ?? null, self::FAILED_CHECKS, true);

        if (! $failed || $number === null || $repository === '') {
            return null;
        }

        $url = $repository . '/pull/' . (int) $number;

        return [
            $url,
            sprintf(
                'Checks %s on %s (%s, commit %s).',
                str_replace('_', ' ', (string) $suite['conclusion']),
                $url,
                $suite['app']['name'] ?? 'CI',
                substr((string) ($suite['head_sha'] ?? ''), 0, 7)
            ),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}|null
     */
    private function closed(array $payload): ?array
    {
        $pullRequest = (array) ($payload['pull_request'] ?? []);
        $url = (string) ($pullRequest['html_url'] ?? '');
        $by = (string) ($pullRequest['merged_by']['login'] ?? ($payload['sender']['login'] ?? 'someone'));

        return [
            $url,
            ($pullRequest['merged'] ?? false) === true
                ? sprintf('%s was merged by %s.', $url, $by)
                : sprintf('%s was closed without merging by %s.', $url, $by),
        ];
    }

    /**
     * On a public repository anyone can comment, and a comment becomes a prompt to an agent with push access.
     */
    private function trusted(string $association): bool
    {
        return in_array($association, ['OWNER', 'MEMBER', 'COLLABORATOR'], true);
    }

    private function quote(string $body): string
    {
        $body = Str::trimToNull($body);

        return $body === null ? '' : "\n\n> " . str_replace("\n", "\n> ", Str::limit($body, self::MAX_BODY));
    }

    /**
     * @return array<string, mixed>
     */
    private function skipped(string $reason): array
    {
        return ['message' => 'Skipped: ' . $reason, 'skipped' => true];
    }
}
