<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Slack\Actions;

use Illuminate\Support\Collection;
use Kanvas\Connectors\Slack\Client;
use Kanvas\Connectors\Slack\Services\SlackRoomsContextService;
use Kanvas\Connectors\Slack\Services\SlackThreadContextService;
use Kanvas\Connectors\Slack\Services\SlackUnpromptedMessageService;
use Kanvas\Intelligence\Agents\Actions\BaseAgentChannelReplyAction;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Kanvas\Intelligence\Agents\Helpers\AttachmentPromptBuilder;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Jobs\ContinueAgentTurnJob;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Services\MessageBurstService;
use NeuronAI\Exceptions\RunInFlightException;
use Override;
use Throwable;

class AgentChannelResponderAction extends BaseAgentChannelReplyAction
{
    private const string WORKING = ':hourglass_flowing_sand: working on it…';
    private const string FAILED = ':warning: Something went wrong on my side. Try again.';
    private const string EMPTY_REPLY = ':warning: I came back without an answer on that one. Try asking again, or break it into smaller steps.';
    private const string CONTINUING = ':hourglass_flowing_sand: That took more steps than one pass allows — still working, I\'ll post here when done.';
    private const string REPLY_UNDELIVERABLE = ':white_check_mark: Done — but my reply was too long to post here.';

    protected string $messageTypeVerb = 'slack';
    protected string $communicationChannel = 'slack';
    protected bool $supportsHumanApproval = false;

    // "AI mode off" is a per-lead, customer-facing switch. It must not mute an internal teammate.
    protected bool $respectsLeadAiMode = false;

    #[Override]
    public function execute(array $params = []): array
    {
        $client = Client::getInstanceByAgent($this->agent);
        $slackChannelId = (string) ($this->message->message['slack_channel'] ?? '');
        $threadTs = (string) ($this->message->message['slack_thread_ts'] ?? '');
        $burstMessageIds = $params['burst_message_ids'] ?? [];
        $burst = $this->burst($burstMessageIds);
        $prompt = self::promptFrom($burst);
        $inboundText = $this->withUnpromptedMessages($prompt->text);
        $inboundText = $this->withRoomsContext($this->withThreadContext($inboundText, $burstMessageIds));

        // Slack was ack'd the moment the event arrived; a turn with tool calls runs 10-30s after
        // that. Post a placeholder so the thread shows the agent working, not silence. The answer
        // then replaces it as a fresh post — an edit would notify nobody.
        $placeholderTs = $client->postMessage(
            $slackChannelId,
            self::WORKING,
            $threadTs
        );

        try {
            $kernel = new AgentChatKernel(
                agent: $this->agent,
                session: $this->session,
                message: $inboundText,
                // The human is the actor here, not the AI service user: Slack is an internal
                // surface, so the agent is talking to a teammate it should be able to name.
                user: $this->message->user,
                images: $prompt->images,
                sourceChannel: $this->channel,
                sourceMessage: $this->message,
                documents: $prompt->documents,
                persistConversation: false,
                burstMessageIds: $burstMessageIds,
                yieldsToRunningTurn: $params['yields_to_running_turn'] ?? false,
                inbox: $params['inbox'] ?? null,
            );
            $response = $kernel->execute();
        } catch (RunInFlightException $e) {
            // The messages go back to waiting and post their own placeholder when they run. Guarded: a
            // Slack error here would replace the exception that sends them back, and lose them.
            rescue(fn () => $client->deleteMessage($slackChannelId, $placeholderTs));

            throw $e;
        } catch (Throwable $e) {
            $client->updateMessage($slackChannelId, $placeholderTs, self::FAILED);

            throw $e;
        }

        $responseText = ChatHelper::extractTextFromResponse($response);

        // createMessage() refuses an empty reply, stranding the placeholder. A turn that spent its whole
        // tool budget often ends with no text; the continuation posts the answer on its own.
        if (trim($responseText) === '') {
            $continued = ContinueAgentTurnJob::dispatchIfCutShort($kernel, $responseText);

            $client->updateMessage(
                $slackChannelId,
                $placeholderTs,
                $continued ? self::CONTINUING : self::EMPTY_REPLY
            );

            return [
                'message' => 'Agent returned an empty reply',
                'continued' => $continued,
            ];
        }

        $reply = $this->createMessage(
            $responseText,
            $slackChannelId,
            $this->message,
            $this->channel
        );

        $delivered = false;

        if (! $reply->is_locked) {
            try {
                $client->replacePlaceholderWithReply(
                    $slackChannelId,
                    $placeholderTs,
                    $responseText,
                    $threadTs !== '' ? $threadTs : null,
                );
                $delivered = true;
            } catch (Throwable $e) {
                report($e);

                try {
                    $client->updateMessage(
                        $slackChannelId,
                        $placeholderTs,
                        self::REPLY_UNDELIVERABLE
                    );
                } catch (Throwable) {
                }
            }
        }

        // Only once the reply is in the thread, so the follow-up lands after it — and never for a locked
        // reply, since the follow-up is pushed straight to Slack and would get around the lock.
        if ($delivered) {
            ContinueAgentTurnJob::dispatchIfCutShort($kernel, $responseText);
        }

        return [
            'response' => $responseText,
            'message_id' => $reply->getId(),
        ];
    }

    /**
     * Files the user dropped in Slack were re-hosted on the message at ingest: split into the native image
     * bucket and the audio/PDF/doc bucket so the agent can actually see them.
     *
     * @param Collection<int, Message> $messages
     */
    public static function promptFrom(Collection $messages): InboundPrompt
    {
        ['images' => $images, 'documents' => $documents] = self::mediaOf($messages);

        return new InboundPrompt(
            text: AttachmentPromptBuilder::withFilesystemMarkers(
                AttachmentPromptBuilder::withAttachments(MessageBurstService::promptFor($messages), $documents),
                $messages->flatMap(static fn (Message $message): iterable => $message->files),
            ),
            images: $images,
            documents: $documents,
        );
    }

    /**
     * A tag inside a thread hands the agent the whole thread, not just the line that tagged it:
     * the replies written without its handle are on the channel row and nowhere in its own history.
     *
     * @param list<int> $burstMessageIds
     */
    private function withThreadContext(string $inboundText, array $burstMessageIds): string
    {
        $thread = new SlackThreadContextService()->render($this->channel, $this->message, $burstMessageIds);

        if ($thread === null) {
            return $inboundText;
        }

        return $thread . "\n\nLatest message, addressed to you:\n" . $inboundText;
    }

    private function withUnpromptedMessages(string $inboundText): string
    {
        $said = new SlackUnpromptedMessageService()->render($this->channel, $this->message);

        if ($said === null) {
            return $inboundText;
        }

        return $said . "\n\nTheir message:\n" . $inboundText;
    }

    /**
     * Nothing in the agent's history says which rooms it is in — see SlackRoomsContextService.
     */
    private function withRoomsContext(string $inboundText): string
    {
        $rooms = new SlackRoomsContextService()->render($this->agent, $this->channel);

        if ($rooms === null) {
            return $inboundText;
        }

        return $rooms . "\n\n" . $inboundText;
    }
}
