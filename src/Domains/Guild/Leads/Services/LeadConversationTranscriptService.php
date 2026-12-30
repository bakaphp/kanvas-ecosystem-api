<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\ChatHistory\KanvasHistoryTrimmer;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Intelligence\Agents\Services\ModelContextWindowService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message as SocialMessage;
use NeuronAI\Chat\Enums\MessageRole;
use NeuronAI\Chat\Messages\Message;

/**
 * Reads through the agent's own store and fold so a summary sees exactly what the agent saw —
 * every channel for the lead, internal verbs (and earlier summaries) already filtered out.
 *
 * Given agent ids, only those agents' threads: a message an agent wrote counts when it names one of
 * them; one that names no agent (the customer's own texts) counts when it is on a channel where one of
 * them has a session.
 */
class LeadConversationTranscriptService
{
    /**
     * @param list<int>|null $agentIds
     *
     * @return list<string>
     */
    public static function lines(Lead|People $lead, ?array $agentIds = null): array
    {
        $user = $lead->company->getAiAgentUser() ?? $lead->user;

        if ($user === null) {
            return [];
        }

        $store = new EntityRollupMessageStore(
            app: $lead->app,
            company: $lead->company,
            user: $user,
            entity: $lead,
        );

        $messages = self::ofAgents($store->loadActive($lead->uuid), $lead, $agentIds);

        return array_values(array_filter(array_map(
            static function (Message $message): ?string {
                $content = trim($message->getContent() ?? '');

                if ($content === '') {
                    return null;
                }

                return $message->getRole() === MessageRole::ASSISTANT->value
                    ? "[Agent] {$content}"
                    : $content;
            },
            // The rollup has no cap of its own; a long-lived lead's whole history would otherwise go to the model.
            KanvasHistoryTrimmer::make()->trim(
                KanvasHistoryTrimmer::fold($messages),
                ModelContextWindowService::MIN_HISTORY_TOKENS,
            ),
        )));
    }

    /**
     * @param list<Message> $messages
     * @param list<int>|null $agentIds
     *
     * @return list<Message>
     */
    private static function ofAgents(array $messages, Lead|People $lead, ?array $agentIds): array
    {
        if ($agentIds === null || $messages === []) {
            return $messages;
        }

        $socialIds = array_values(array_filter(array_map(
            static fn (Message $message): int => (int) str_replace('social:', '', (string) $message->getId()),
            $messages,
        )));
        $threadChannelIds = Session::query()
            ->fromApp($lead->app)
            ->fromCompany($lead->company)
            ->whereIn('agents_id', $agentIds)
            ->whereNotNull('channel_id')
            ->pluck('channel_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $kept = SocialMessage::query()
            ->whereIn('id', $socialIds)
            ->with('channels')
            ->get()
            ->filter(static function (SocialMessage $message) use ($agentIds, $threadChannelIds): bool {
                $agentId = (int) ($message->getMessage()['agent_id'] ?? 0);
                if ($agentId > 0) {
                    return in_array($agentId, $agentIds, true);
                }

                return $message->channels->contains(
                    static fn (Channel $channel): bool => in_array((int) $channel->getId(), $threadChannelIds, true)
                );
            })
            ->map(static fn (SocialMessage $message): string => 'social:' . $message->getId())
            ->all();

        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => in_array((string) $message->getId(), $kept, true),
        ));
    }
}
