<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Services;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

/**
 * A short, channel-agnostic log of AI contacts (voice call, SMS, ...) so whichever agent
 * reaches the person next knows when and how we last talked and what came of it.
 *
 * Kept in its own custom field, never in LEAD_CONTEXT_INFO: that is the BDC pipeline's array
 * context, merged into the SMS agent's session state.
 *
 * Voice capture stores it on the People, lead or not, so a contact who never becomes a lead has the
 * same history as one who does. A lead can hold entries of its own; reads merge the lead's and its
 * person's.
 *
 * Each entry names the agent that made the contact (`agent_id`): a contact's history is one thread
 * per agent (see AgentThreadService). Reads given agent ids return only those agents' entries, so an
 * agent never picks up another agent's conversation; entries written before agents were recorded
 * name none and are left out of such reads.
 */
class ContactHistoryService
{
    public const int MAX_ENTRIES = 10;

    public function record(
        Lead|People $entity,
        string $channel,
        ?string $direction,
        string $summary,
        ?int $agentId = null,
    ): void {
        $summary = Str::trimToNull($summary);
        if ($summary === null) {
            return;
        }

        $entries = $this->entries($entity);
        array_unshift($entries, [
            'channel' => $channel,
            'direction' => $direction,
            'summary' => $summary,
            'at' => now()->toIso8601String(),
            'agent_id' => $agentId,
        ]);

        $entity->set(
            ConfigurationEnum::LEAD_CONTACT_HISTORY->value,
            array_slice($entries, 0, self::MAX_ENTRIES)
        );
    }

    /**
     * Newest first, across the lead and its person. With $agentIds, only those agents' entries.
     *
     * @param list<int>|null $agentIds
     *
     * @return array<int, array{channel: string, direction: ?string, summary: string, at: string, agent_id?: ?int}>
     */
    public function forLead(Lead $lead, int $limit = 5, ?array $agentIds = null): array
    {
        $entries = $this->entries($lead);
        if ($lead->people !== null) {
            $entries = array_merge($entries, $this->entries($lead->people));
        }

        return $this->newest($this->ofAgents($entries, $agentIds), $limit);
    }

    /**
     * @param list<int>|null $agentIds
     *
     * @return array<int, array{channel: string, direction: ?string, summary: string, at: string, agent_id?: ?int}>
     */
    public function forPeople(People $people, int $limit = 5, ?array $agentIds = null): array
    {
        return $this->newest($this->ofAgents($this->entries($people), $agentIds), $limit);
    }

    /**
     * Every entry of a person and their leads, newest first, all agents: for the thread view, which
     * groups them by agent_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForPeople(People $people): array
    {
        $entries = $this->entries($people);
        foreach ($people->leads()->notDeleted()->get() as $lead) {
            $entries = array_merge($entries, $this->entries($lead));
        }

        return $this->newest($entries, PHP_INT_MAX);
    }

    /**
     * One line per contact for an LLM prompt. A summary that already carries its own
     * "[voice outbound ...]" header (the voice runtime adds one) is used as-is.
     *
     * @param array<int, array{channel: string, direction: ?string, summary: string, at: string}> $entries
     */
    public function toPromptLines(array $entries): string
    {
        return implode("\n", array_map(
            fn (array $entry): string => str_starts_with($entry['summary'], '[')
                ? '- ' . $entry['summary']
                : sprintf(
                    '- [%s %s, %s] %s',
                    $entry['channel'],
                    $entry['direction'] ?? '',
                    $entry['at'],
                    $entry['summary']
                ),
            $entries
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function entries(Lead|People $entity): array
    {
        $value = $entity->get(ConfigurationEnum::LEAD_CONTACT_HISTORY->value);

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param list<int>|null $agentIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function ofAgents(array $entries, ?array $agentIds): array
    {
        if ($agentIds === null) {
            return $entries;
        }

        return array_values(array_filter(
            $entries,
            fn (array $entry): bool => isset($entry['agent_id']) && in_array((int) $entry['agent_id'], $agentIds, true)
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     *
     * @return array<int, array<string, mixed>>
     */
    private function newest(array $entries, int $limit): array
    {
        usort($entries, fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));

        return array_slice($entries, 0, $limit);
    }
}
