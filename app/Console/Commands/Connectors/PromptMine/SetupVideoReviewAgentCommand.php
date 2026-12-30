<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\PromptMine;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\PromptMine\Agents\VideoReviewAgent;
use Kanvas\Intelligence\Agents\Actions\HireAgentAction;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Enums\AgentProviderEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;

/**
 * Safe to run again: it never edits an agent that exists, so instructions tuned in the agents UI survive.
 */
class SetupVideoReviewAgentCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:promptmine-setup-video-review-agent
        {app_id : The PromptMine app}
        {company_id : The company that owns the agent}';

    protected $description = 'Create the agent that decides if a generated PromptMine video is published';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $existing = Agent::fromApp($app)->notDeleted()->ofHandler(VideoReviewAgent::class)->orderBy('id')->first();

        if ($existing !== null) {
            $state = $existing->is_active ? 'active' : 'inactive';
            $this->info("{$existing->name} is already agent {$existing->getId()} on app {$app->getId()} ({$state}).");

            return self::SUCCESS;
        }

        $company = Companies::getById((int) $this->argument('company_id'));
        $agent = new HireAgentAction(
            app: $app,
            company: $company,
            hiredBy: $company->user,
            hiredByAgent: null,
            agentType: $this->agentType($app),
            name: VideoReviewAgent::TYPE_NAME,
            role: VideoReviewAgent::TYPE_NAME,
            instructions: VideoReviewAgent::DEFAULT_INSTRUCTIONS,
        )->execute();

        // On the agent and not on the app, where the setting would move every other agent of the app too.
        $agent->config = [
            ...($agent->config ?? []),
            'llm_provider' => AgentLlmProviderEnum::BEDROCK->value,
            'model' => VideoReviewAgent::DEFAULT_MODEL,
        ];
        $agent->saveOrFail();

        $this->info("{$agent->name} is agent {$agent->getId()} on app {$app->getId()}.");

        return self::SUCCESS;
    }

    private function agentType(Apps $app): AgentType
    {
        $type = AgentType::query()->firstOrNew([
            'apps_id' => $app->getId(),
            'handler' => VideoReviewAgent::class,
        ]);

        $type->name = VideoReviewAgent::TYPE_NAME;
        $type->description = 'Watches every generated video before it is public and decides if it is published.';
        $type->provider = AgentProviderEnum::LARAVEL->value;
        $type->role = json_encode(['role' => VideoReviewAgent::TYPE_NAME]);
        $type->instructions ??= VideoReviewAgent::DEFAULT_INSTRUCTIONS;
        $type->config ??= [];
        $type->multi_agent_list ??= [];
        $type->is_active = true;
        $type->is_published = true;
        $type->is_deleted = 0;
        $type->saveOrFail();

        return $type;
    }
}
