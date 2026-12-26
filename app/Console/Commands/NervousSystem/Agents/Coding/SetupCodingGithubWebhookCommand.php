<?php

declare(strict_types=1);

namespace App\Console\Commands\NervousSystem\Agents\Coding;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Connectors\Github\Actions\EnsureGithubPullRequestReceiverAction;
use Kanvas\Connectors\Github\Webhooks\ProcessGithubPullRequestWebhookJob;
use Kanvas\Intelligence\Agents\Models\Agent;

class SetupCodingGithubWebhookCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:coding:github-webhook
        {--agent= : A coding agent of the company; the receiver serves all of its agents}
        {--rotate : Make a new secret (paste it into GitHub again)}';

    protected $description = 'Create the receiver GitHub sends pull request events to, so coding agents '
        . 'act on reviews and failed checks.';

    public function handle(): int
    {
        /** @var Agent|null $agent */
        $agent = Agent::query()->where('id', (int) $this->option('agent'))->first();

        if ($agent === null) {
            $this->error('Pass --agent with a valid agent id.');

            return self::FAILURE;
        }

        $this->overwriteAppService($agent->app);

        $receiver = new EnsureGithubPullRequestReceiverAction(
            $agent,
            rotateSecret: (bool) $this->option('rotate')
        )->execute();
        $secret = (string) ($receiver->configuration[ProcessGithubPullRequestWebhookJob::SECRET_KEY] ?? '');

        $this->info('In the repository (or organization) on GitHub: Settings → Webhooks → Add webhook');
        $this->line('  Payload URL:  ' . $receiver->getUrl());
        $this->line('  Content type: application/json');
        $this->line('  Secret:       ' . $secret);
        $this->line('  Events:       Check suites, Issue comments, Pull requests, Pull request reviews');

        return self::SUCCESS;
    }
}
