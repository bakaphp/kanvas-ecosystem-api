<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Enums\ArtifactComponentEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
use Kanvas\Intelligence\Notifications\AgentReplyNotification;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\PostChannelMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * An agent asks a person to decide something, without being asked first: it writes the question on a
 * channel that person reads and pushes it to them.
 *
 * The options ride on the message as `artifacts`, the `actions` block of `ArtifactBlockService`, and
 * not as a fence inside `content`: a client that draws no artifacts yet would show the raw JSON. Each
 * option's `message` is what the client sends as the person's own chat message when they pick it, so
 * a decision taken on a button and one typed by hand reach the agent the same way. That is also why
 * the question has to stand on its own as text.
 *
 * Not `RequestAgentApprovalAction`: that one holds a draft (locked, discarded on a "no") for whoever
 * the approval policy resolves. This is a question to one named person, with nothing held.
 */
final class AskUserForDecisionAction
{
    /**
     * @param list<array{label: string, message: string, variant?: string}> $options
     */
    public function __construct(
        private readonly Channel $channel,
        private readonly Agent $agent,
        private readonly Users $recipient,
        private readonly string $question,
        private readonly array $options,
        private readonly string $verb,
        private readonly ?string $title = null,
        private readonly ?Model $entity = null,
        private readonly ?string $sessionId = null,
    ) {
    }

    public function execute(): Message
    {
        $props = ['items' => $this->options];
        $errors = new ArtifactBlockService()->errors(ArtifactComponentEnum::ACTIONS, $props);

        if ($errors !== []) {
            throw new ValidationException('Invalid decision options: ' . implode('; ', $errors));
        }

        $payload = AiChatMessagePayload::from([
            // Whatever a caller interpolates (a lead's title) must not become markup or a script link.
            'content' => Str::markdown($this->question, ['html_input' => 'escape', 'allow_unsafe_links' => false]),
            'from_me' => true,
            'from_ia' => true,
            'session_id' => $this->sessionId,
            'agent_id' => $this->agent->getId(),
            'raw_data' => $this->question,
        ])->toArray();

        $message = new PostChannelMessageAction(
            channel: $this->channel,
            author: $this->agent->user ?? $this->channel->company->getAiAgentUserOrFail(),
            verb: $this->verb,
            content: $payload['content'],
            extraPayload: [
                ...$payload,
                'artifacts' => [array_filter([
                    'version' => 1,
                    'component' => ArtifactComponentEnum::ACTIONS->value,
                    'title' => Str::trimToNull($this->title),
                    'props' => $props,
                ])],
            ],
            entity: $this->entity,
            tags: [$this->verb],
        )->execute();

        try {
            $this->recipient->notify(new AgentReplyNotification($message, $this->agent));
        } catch (Throwable $e) {
            // The question is on the channel either way; a push that failed must not undo it.
            report($e);
        }

        return $message;
    }
}
