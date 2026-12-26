<?php

declare(strict_types=1);

namespace Tests\GraphQL\Intelligence\Concerns;

use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Jobs\ProcessAgentChatTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use NeuronAI\Chat\Messages\Message as NeuronMessage;
use Tests\Stubs\Intelligence\FakeNeuronProvider;

/**
 * A lead whose person has AI Assist, and a question asked on it through aiAgentUserChat. Needs
 * MakesLeadConversations for the lead.
 */
trait AsksAiAssist
{
    private const string QUESTION = 'What did she ask about the blue one?';

    /**
     * @param class-string $handler
     * @param bool $openedByAMessage the person's channel as live ones exist: a message sent to its slug
     *                               opened it, so it is named after the slug, and it got its session later
     *
     * @return array{Lead, Agent}
     */
    private function openAssist(string $handler, bool $openedByAMessage = false): array
    {
        $lead = $this->makeLead();
        $agent = $this->agent($handler);

        if ($openedByAMessage) {
            $this->sendToAssistSlug($lead->people);
        }

        new CreateAIAssistChannelAction($lead, app(Apps::class), $agent->getId())->execute();

        if ($openedByAMessage) {
            $feed = new PeopleAiAssistChannelService()->findForPeople($lead->people);
            $feed->update(['name' => $feed->slug]);
        }

        return [$lead, $agent];
    }

    /** What createMessage does for a slug that has no channel yet. */
    private function sendToAssistSlug(People $people, bool $namesThePerson = true): ?Channel
    {
        $slug = SessionChannelService::aiAssistSlug($people);

        new CreateMessageAction(
            new MessageInput(
                app: $people->app,
                company: $people->company,
                user: auth()->user(),
                type: MessageTypeService::getOrCreate($people->app, LeadMessageTypeEnum::AI_ASSIST->value),
                message: ['content' => 'Asked before the channel existed', 'from_me' => true, 'from_human' => true],
                channel_slug: $slug,
            ),
            $namesThePerson ? SystemModulesRepository::getByModelName(People::class, $people->app) : null,
            $namesThePerson ? $people->getId() : null,
        )->execute();

        $this->assertSame(
            $slug,
            Channel::getBySlug($slug, $people->app, $people->company)?->name,
            'createMessage names a new channel after its slug',
        );

        return new PeopleAiAssistChannelService()->findForPeople($people);
    }

    /**
     * @param class-string $handler
     */
    private function agent(string $handler): Agent
    {
        $app = app(Apps::class);
        $type = AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => $handler]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);
    }

    private function personSession(People $people): Session
    {
        return Session::query()
            ->answeringOn(new PeopleAiAssistChannelService()->findForPeople($people))
            ->firstOrFail();
    }

    private function runQueuedTurn(): void
    {
        $this->runTurn(Queue::pushed(ProcessAgentChatTurnJob::class)->sole());
    }

    /**
     * Through the queue's own serialization: the job is rebuilt from the database, as in a worker.
     */
    private function runTurn(ProcessAgentChatTurnJob $job): void
    {
        unserialize(serialize($job))->handle();
    }

    private function sentToTheModel(): string
    {
        return implode("\n", array_map(
            fn (NeuronMessage $message): string => (string) $message->getContent(),
            FakeNeuronProvider::$lastMessages,
        ));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function ask(Lead $lead, Agent $agent, array $input = []): TestResponse
    {
        return $this->graphQL('
            mutation($input: UserChatInput!) {
                aiAgentUserChat(input: $input) { session_id status streaming question_id }
            }
        ', [
            'input' => [
                'agent_id' => (string) $agent->getId(),
                'session_id' => $this->personSession($lead->people)->uuid,
                'lead_id' => (string) $lead->getId(),
                'message' => self::QUESTION,
                ...$input,
            ],
        ]);
    }

    private function assertAsked(TestResponse $response): void
    {
        $this->assertArrayNotHasKey('errors', $response->json(), (string) $response->getContent());
    }
}
