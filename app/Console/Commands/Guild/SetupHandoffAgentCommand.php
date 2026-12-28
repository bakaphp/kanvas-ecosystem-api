<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Guild\Leads\Handoffs\Actions\SetupHandoffAgentAction;
use Kanvas\Intelligence\Agents\Models\Agent;

class SetupHandoffAgentCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-guild:setup-handoff-agent {agent_id : A classifier agent of the company}';

    protected $description = "Subscribe a company's handoff agent to the lead events it has to judge.";

    public function handle(): int
    {
        $agent = Agent::query()->notDeleted()->findOrFail((int) $this->argument('agent_id'));
        $this->overwriteAppService($agent->app);

        $eventTypes = new SetupHandoffAgentAction(
            $agent,
            $agent->user ?? $agent->company->getAiAgentUserOrFail()
        )->execute();

        $this->info('Agent ' . $agent->getId() . ' now listens to: ' . implode(', ', $eventTypes));

        return self::SUCCESS;
    }
}
