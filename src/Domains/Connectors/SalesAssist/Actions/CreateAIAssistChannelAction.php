<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Actions;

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
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Opens the AI Assist channel of a lead or of a person. A lead's brings the person's with it: what is
 * said on the lead's channel is copied there (MirrorLeadAiAssistMessageToPersonListener).
 */
class CreateAIAssistChannelAction
{
    public function __construct(
        protected readonly Lead|People $record,
        protected readonly Apps $app,
        protected readonly int $agentId,
    ) {
    }

    /**
     * Returns null when AI Assist is off for the company (and app), so callers can `?->execute()`.
     * Agent precedence: explicit workflow param, then the company's configured agent, then the fallback.
     */
    public static function ifEnabled(
        Lead|People $record,
        Apps $app,
        array $params,
        int $fallbackAgentId
    ): ?self {
        $enabled = (bool) ($record->company->get(ConfigurationEnum::AI_ASSIST_ENABLED->value)
            ?? $app->get(ConfigurationEnum::AI_ASSIST_ENABLED->value)
            ?? false);

        if (! $enabled) {
            return null;
        }

        $agentId = $params['ai_assist_agent_id']
            ?? $record->company->get(ConfigurationEnum::AI_ASSIST_AGENT_ID->value)
            ?? $fallbackAgentId;

        return new self($record, $app, (int) $agentId);
    }

    public function execute(): array
    {
        $owner = $this->owner();
        $slug = $this->record instanceof People
            ? new PeopleAiAssistChannelService()->slugFor($this->record)
            : 'ai-assist-' . $this->record->getId();

        $channelDto = ChannelDto::from([
            'apps' => $this->app,
            'companies' => $this->record->company,
            'users' => $owner,
            'entity_id' => $this->record->getId(),
            'entity_namespace' => $this->record::class,
            'name' => ChannelNameEnum::AI_ASSIST->value,
            'slug' => $slug,
        ]);

        $channel = new CreateChannelAction($channelDto)->execute();

        $channel->set(ConfigurationEnum::AGENT_CHANNEL_TYPE->value, 'AI_ASSIST');

        // Every time, not only on a new channel: a copy that failed is finished by the next opening.
        if ($this->record instanceof People) {
            new PeopleAiAssistChannelService()->copyLeadsHistory($this->record, $channel);
        }

        // A person's channel that starts with their leads' history has their greeting already.
        if ($channel->wasRecentlyCreated && ! $channel->messages()->exists()) {
            $this->postGreetingMessage($channel);
        }

        $sessionDto = Session::from([
            'agent' => Agent::getById($this->agentId),
            'channel' => $channel,
            'app' => $this->app,
            'company' => $this->record->company,
            'entity_id' => $this->record->getId(),
            'entity_namespace' => $this->record::class,
            'user' => $owner->toArray(),
            'canal_id' => $slug,
        ]);

        $session = new CreateSessionAction($sessionDto)->execute();

        // The person's is an addition to the lead's: failing to open it leaves the lead's as it is.
        if ($this->record instanceof Lead && $this->record->people !== null) {
            try {
                new self($this->record->people, $this->app, $this->agentId)->execute();
            } catch (Throwable $exception) {
                report($exception);
            }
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
    private function owner(): Users
    {
        $owner = $this->record->user ?? $this->record->company->getAiAgentUser();

        if (! $owner instanceof Users) {
            throw new ValidationException(
                'No user to open the AI Assist channel of ' . $this->record::class . ' ' . $this->record->getId()
            );
        }

        return $owner;
    }

    /**
     * Seed the freshly-created channel with an intro message so the user knows what this channel is for.
     * Company config wins over app config; if neither is set, nothing is posted.
     */
    private function postGreetingMessage(Channel $channel): void
    {
        $greeting = $this->record->company->get(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value)
            ?? $this->app->get(ConfigurationEnum::AI_ASSIST_GREETING_MSG->value);

        if (empty($greeting)) {
            return;
        }

        $user = $this->record->company->getAiAgentUser() ?? $this->owner();

        $messageInput = new MessageInput(
            app: $this->app,
            company: $this->record->company,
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

        if ($this->record instanceof People) {
            $message->addEntity($this->record);

            return;
        }

        $message->addLeadAndPerson($this->record);
    }
}
