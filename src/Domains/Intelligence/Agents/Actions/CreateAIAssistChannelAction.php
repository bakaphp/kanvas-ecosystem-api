<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Sessions\Actions\CreateSessionAction;
use Kanvas\Intelligence\Sessions\DataTransferObject\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;

/**
 * Opens the AI Assist channel of a lead or of a person. A lead's brings the person's with it: what is
 * said on the lead's channel is copied there (CopyLeadAiAssistMessageToPersonListener).
 */
class CreateAIAssistChannelAction
{
    public function __construct(
        protected readonly Lead|People $entity,
        protected readonly Apps $app,
        protected readonly int $agentId,
    ) {
    }

    public static function isEnabled(Lead|People $entity, Apps $app): bool
    {
        return (bool) ($entity->company->get(ConfigurationEnum::AI_ASSIST_ENABLED->value)
            ?? $app->get(ConfigurationEnum::AI_ASSIST_ENABLED->value)
            ?? false);
    }

    /**
     * Returns null when AI Assist is off for the company (and app), so callers can `?->execute()`.
     * Agent precedence: explicit workflow param, then the company's configured agent, then the fallback.
     */
    public static function ifEnabled(
        Lead|People $entity,
        Apps $app,
        array $params,
        int $fallbackAgentId
    ): ?self {
        if (! self::isEnabled($entity, $app)) {
            return null;
        }

        $agentId = $params['ai_assist_agent_id']
            ?? $entity->company->get(ConfigurationEnum::AI_ASSIST_AGENT_ID->value)
            ?? $fallbackAgentId;

        return new self($entity, $app, (int) $agentId);
    }

    /**
     * False when nobody would answer on the channel this opens.
     */
    public function hasActiveAgent(): bool
    {
        return Agent::query()
            ->servingCompany($this->app, $this->entity->company)
            ->whereKey($this->agentId)
            ->exists();
    }

    public function execute(): array
    {
        $owner = $this->channelOwner();
        $slug = SessionChannelService::aiAssistSlug($this->entity);

        $channelDto = ChannelDto::from([
            'apps' => $this->app,
            'companies' => $this->entity->company,
            'users' => $owner,
            'entity_id' => $this->entity->getId(),
            'entity_namespace' => $this->entity::class,
            'name' => ChannelNameEnum::AI_ASSIST->value,
            'slug' => $slug,
        ]);

        $channel = new CreateChannelAction($channelDto)->execute();

        // A message sent before this opened the channel under its slug as the name, and the rule that
        // answers here goes by the name.
        if ($channel->name !== ChannelNameEnum::AI_ASSIST->value) {
            $channel->update(['name' => ChannelNameEnum::AI_ASSIST->value]);
        }

        $channel->set(ConfigurationEnum::AGENT_CHANNEL_TYPE->value, 'AI_ASSIST');

        // On every opening, not only a new channel's: a lead that came to this person later (a merge,
        // a corrected owner) brings what it already held, and a copy that failed is finished.
        if ($this->entity instanceof People) {
            new PeopleAiAssistChannelService()->copyLeadsHistory($this->entity, $channel);
        }

        // A person's channel that starts with their leads' history has their greeting already.
        if ($channel->wasRecentlyCreated && ! $channel->messages()->exists()) {
            $this->greet($channel);
        }

        $sessionDto = Session::from([
            'agent' => Agent::getById($this->agentId),
            'channel' => $channel,
            'app' => $this->app,
            'company' => $this->entity->company,
            'entity_id' => $this->entity->getId(),
            'entity_namespace' => $this->entity::class,
            'user' => $owner->toArray(),
            'canal_id' => $slug,
        ]);

        $session = new CreateSessionAction($sessionDto)->execute();

        // The person's is an addition to the lead's: failing to open it leaves the lead's as it is.
        if ($this->entity instanceof Lead && $this->entity->people !== null) {
            rescue(fn () => new self($this->entity->people, $this->app, $this->agentId)->execute());
        }

        return [
            'channel' => $channel,
            'session' => $session,
            'is_new_channel' => $channel->wasRecentlyCreated,
        ];
    }

    /**
     * A person imported with no creator still gets the channel, filed under the company's agent user.
     */
    private function channelOwner(): Users
    {
        $owner = $this->entity->user ?? $this->entity->company->getAiAgentUser();

        if (! $owner instanceof Users) {
            throw new ValidationException(
                'No user to open the AI Assist channel of ' . $this->entity::class . ' ' . $this->entity->getId()
            );
        }

        return $owner;
    }

    /**
     * Seed the freshly-created channel with an intro message so the user knows what this channel is for.
     * Company config wins over app config; if neither is set, nothing is posted.
     *
     * A lead of a person who was greeted shows that same message: one of its own would be copied to
     * the person's channel, a greeting more per lead.
     */
    private function greet(Channel $channel): void
    {
        $greeting = $this->entity->company->get(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value)
            ?? $this->app->get(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value);

        if (empty($greeting)) {
            return;
        }

        $greeting = (string) $greeting;
        $personGreeting = $this->entity instanceof Lead && $this->entity->people !== null
            ? new PeopleAiAssistChannelService()->greetingOf($this->entity->people, $greeting)
            : null;

        if ($personGreeting === null) {
            $this->postGreetingMessage($channel, $greeting);

            return;
        }

        $channel->attachFromAnotherChannel($personGreeting);
        $personGreeting->addEntity($this->entity);
    }

    private function postGreetingMessage(Channel $channel, string $greeting): void
    {
        $user = $this->entity->company->getAiAgentUser() ?? $this->channelOwner();

        $messageInput = new MessageInput(
            app: $this->app,
            company: $this->entity->company,
            user: $user,
            type: MessageTypeService::getOrCreate($this->app, LeadMessageTypeEnum::AI_ASSIST->value),
            message: AiChatMessagePayload::from([
                'content' => $greeting,
                'from_me' => true,
                'from_ia' => true,
                'agent_id' => $this->agentId,
                'raw_data' => $greeting,
            ])->toArray(),
            tags: ['ai-assist'],
        );

        $createMessage = new CreateMessageAction($messageInput);
        $createMessage->runWorkflow = false;
        $message = $createMessage->execute();

        $channel->addMessage($message);

        $this->entity instanceof Lead
            ? $message->addLeadAndPerson($this->entity)
            : $message->addEntity($this->entity);
    }
}
