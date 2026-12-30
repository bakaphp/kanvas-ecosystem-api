<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Chat;

use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Kanvas\Intelligence\Agents\Events\AgentChatCancelledEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatFailedEvent;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Exceptions\AgentTurnCancelledException;
use Kanvas\Intelligence\Agents\Jobs\ContinueAgentTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use NeuronAI\Exceptions\RunInFlightException;
use Override;
use Throwable;

/**
 * The queued userChat turn: every message the person sent while the last one ran, answered as one.
 */
final class AnswerUserChatMessagesAction implements AnswersThreadInbox
{
    #[Override]
    public function answer(
        Apps $app,
        array $messages,
        bool $yieldsToRunningTurn,
        RunningTurnInboxService $inbox
    ): array {
        $first = $messages[0];
        $prompt = $this->promptFrom($app, $messages);
        /** @var Session $session */
        $session = Session::getById((int) $first['session_id'], $app);
        $agent = Agent::getByIdWithGlobalFallback(
            id: (int) $first['agent_id'],
            app: $app,
            company: $session->company
        );

        try {
            $kernel = new AgentChatKernel(
                agent: $agent,
                session: $session,
                message: $prompt->text,
                user: Users::getById((int) $first['user_id']),
                images: $prompt->images,
                attachments: $prompt->attachments,
                currentLead: $first['lead_id'] !== null
                    ? Lead::getByIdFromCompanyApp((int) $first['lead_id'], $agent->company, $app)
                    : null,
                documents: $prompt->documents,
                // Only userChat queues these, and its reply lands in the admin chat.
                rendersArtifacts: true,
                streams: in_array(true, array_column($messages, 'streams'), true),
                yieldsToRunningTurn: $yieldsToRunningTurn,
                requestIds: $prompt->requestIds,
                inbox: $inbox,
            );
            $reply = $kernel->execute();
        } catch (AgentReplySkippedException) {
            // A deactivated agent is not a failed turn, so the chat gets no error banner — it simply
            // never answers. report() would be a no-op here anyway, but the event would not.
            return [];
        } catch (AgentTurnCancelledException) {
            AgentChatCancelledEvent::dispatch($agent, $session->uuid, $inbox->answered($prompt)->requestIds);

            return [];
        } catch (Throwable $e) {
            if ($yieldsToRunningTurn && $e instanceof RunInFlightException) {
                throw $e;
            }

            report($e);

            AgentChatFailedEvent::dispatch($agent, $session->uuid, $inbox->answered($prompt)->requestIds);

            return [];
        }

        // Outside the try: the turn has already been saved and shown, so a failure to queue the follow-up
        // must not tell the chat that this turn failed.
        ContinueAgentTurnJob::dispatchIfCutShort($kernel, $reply);

        return ['response' => $reply];
    }

    #[Override]
    public function promptFrom(Apps $app, array $messages): InboundPrompt
    {
        return InboundPrompt::merge(...array_map(
            static fn (array $message): InboundPrompt => new InboundPrompt(
                text: $message['message'],
                images: $message['images'],
                documents: $message['documents'],
                attachments: self::attachments($app, $message['attachment_ids']),
                requestIds: array_values(array_filter([$message['request_id']])),
            ),
            $messages
        ));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Filesystem>
     */
    private static function attachments(Apps $app, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Filesystem::query()
            ->fromApp($app)
            ->whereIn('id', $ids)
            ->get()
            ->all();
    }
}
