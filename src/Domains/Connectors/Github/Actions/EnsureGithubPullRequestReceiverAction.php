<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Github\Actions;

use Illuminate\Support\Str;
use Kanvas\Connectors\Github\Webhooks\ProcessGithubPullRequestWebhookJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;

/**
 * One receiver per company for its coding agents' pull requests: GitHub sends every repository's events
 * to the same URL, and the job finds the coding job by the pull request's URL. Kanvas generates the
 * secret, which a person pastes into the GitHub webhook once.
 */
class EnsureGithubPullRequestReceiverAction
{
    public function __construct(
        private readonly Agent $agent,
        private readonly bool $rotateSecret = false,
    ) {
    }

    public function execute(): ReceiverWebhook
    {
        $action = WorkflowAction::where('model_name', ProcessGithubPullRequestWebhookJob::class)->firstOrFail();

        /** @var ReceiverWebhook|null $receiver */
        $receiver = ReceiverWebhook::query()
            ->fromApp($this->agent->app)
            ->fromCompany($this->agent->company)
            ->where('action_id', $action->getId())
            ->notDeleted()
            ->first();

        if ($receiver !== null && ! $this->rotateSecret) {
            return $receiver;
        }

        $receiver ??= new ReceiverWebhook();
        $receiver->apps_id = $this->agent->app->getId();
        $receiver->companies_id = $this->agent->company->getId();
        // ProcessWebhookJob logs in as the receiver's user, so the agent's own user acts, not whoever ran setup.
        $receiver->users_id = $this->agent->user->getId();
        $receiver->action_id = $action->getId();
        $receiver->name = 'GitHub pull requests';
        $receiver->description = 'Reviews, comments, failed checks and merges on coding agents\' pull requests';
        $receiver->configuration = [
            ...($receiver->configuration ?? []),
            ProcessGithubPullRequestWebhookJob::SECRET_KEY => Str::random(40),
        ];
        $receiver->is_active = true;
        $receiver->run_async = true;
        $receiver->saveOrFail();

        return $receiver;
    }
}
