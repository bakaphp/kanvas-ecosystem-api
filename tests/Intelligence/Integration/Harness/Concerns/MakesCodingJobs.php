<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness\Concerns;

use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Tests\Traits\MakesPlans;

/**
 * A coding job asked for in a person's conversation with an agent: the plan with its origin, its one
 * task, and the run working it. Needs `MakesPlans` on the test.
 */
trait MakesCodingJobs
{
    use MakesPlans;

    /**
     * @param array<string, mixed> $planInput
     * @return array{0: AgentTaskSession, 1: Channel}
     */
    protected function codingJobInAConversation(
        HarnessStatusEnum $status = HarnessStatusEnum::RUNNING,
        array $planInput = [],
        ?Companies $runCompany = null,
        ?Agent $agent = null,
    ): array {
        $app = app(Apps::class);
        $human = static::$cachedUser;

        $channel = new CreateChannelAction(
            new ChannelDto(
                apps: $app,
                companies: $human->getCurrentCompany(),
                users: $human,
                entity_id: (int) $human->getKey(),
                entity_namespace: Users::class,
                name: 'DM ' . fake()->unique()->lexify('?????'),
                slug: (string) Str::uuid(),
            ),
        )->execute();

        $agent ??= $this->makeAgent();
        $conversation = Session::create([
            'uuid' => 'coding-' . fake()->unique()->lexify('?????'),
            'apps_id' => $app->getId(),
            'companies_id' => $human->getCurrentCompany()->getId(),
            'entity_namespace' => Users::class,
            'entity_id' => $human->getId(),
            'agents_id' => $agent->getId(),
            'channel_id' => $channel->getId(),
            'content' => '',
            'user' => ['id' => $human->getId()],
        ]);

        /** @var Plan $plan */
        $plan = $this->makePlan([
            'plan_type' => DispatchHarnessTaskAction::PLAN_TYPE,
            'created_by_agent_id' => $agent->getId(),
            'origin_channel_id' => $channel->getId(),
            'origin_session_id' => $conversation->getId(),
            'origin_users_id' => $human->getId(),
            'input' => $planInput,
        ], $agent);
        $task = $this->makeTask($plan, TaskStatusEnum::IN_PROGRESS);
        $task->agent_id = $agent->getId();
        $task->saveOrFail();

        $run = new AgentTaskSession();
        $run->apps_id = $plan->apps_id;
        $run->companies_id = $runCompany?->getId() ?? $plan->companies_id;
        $run->users_id = $human->getId();
        $run->agent_id = $agent->getId();
        $run->plan_id = $plan->getId();
        $run->task_id = $task->getId();
        $run->harness = HarnessEnum::OPENCODE->value;
        $run->status = $status->value;
        $run->saveOrFail();

        // The token counters' database defaults, which a finished run prices.
        return [$run->refresh(), $channel];
    }

    /**
     * @return list<string>
     */
    protected function saidIn(Channel $channel, string $needle): array
    {
        $contents = $channel->messages()->get()
            ->map(fn (Message $message): string => (string) ($message->message['content'] ?? ''))
            ->all();

        return array_values(array_filter($contents, fn (string $content): bool => str_contains($content, $needle)));
    }
}
