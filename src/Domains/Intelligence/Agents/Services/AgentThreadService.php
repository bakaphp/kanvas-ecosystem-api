<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Leads\Services\ContactHistoryService;
use Kanvas\Intelligence\Sessions\Models\Session;

/**
 * A thread is everything one agent and one contact have said to each other: the agent's sessions with
 * the person (one per channel: SMS, email, WhatsApp, voice) and the contact history entries it wrote.
 * Agents call for different reasons, so each reads only its own thread, plus the threads of the agents
 * listed in its `shared_thread_agent_ids`. Facts about the person (name, lead status, owner) are not
 * part of any thread and stay shared.
 */
class AgentThreadService
{
    /** canal_id of a voice session: one per agent and person, whatever number the call used. */
    public const string VOICE_CANAL = 'voice';

    /**
     * This agent and the agents whose threads it may read, limited to live agents of its own company
     * and app: an id that was deleted or moved never widens what it reads.
     *
     * @return list<int>
     */
    public static function readableAgentIds(Agent $agent): array
    {
        $shared = $agent->sharedThreadAgentIds();
        if ($shared === []) {
            return [$agent->getId()];
        }

        $live = Agent::query()
            ->fromApp($agent->app)
            ->fromCompany($agent->company)
            ->notDeleted()
            ->whereIn('id', $shared)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_unique([$agent->getId(), ...$live]));
    }

    /**
     * The agent's voice session with this person, created on their first call. Its updated_at marks
     * the last call.
     */
    public static function touchVoiceThread(Agent $agent, People $people): Session
    {
        $session = Session::firstOrCreateForEntity(
            $people,
            extraKey: ['agents_id' => $agent->getId(), 'canal_id' => self::VOICE_CANAL],
        );
        if (! $session->wasRecentlyCreated) {
            $session->touch();
        }

        return $session;
    }

    /**
     * One entry per agent this person has a thread with, most recent first.
     *
     * @return list<array{agent_id: int, agent_name: string, channels: list<string>, contacts_count: int, last_contact_at: ?string, entries: list<array<string, mixed>>}>
     */
    public static function forPeople(People $people): array
    {
        $leadIds = $people->leads()->notDeleted()->pluck('id')->all();
        $sessions = Session::query()
            ->fromApp($people->app)
            ->fromCompany($people->company)
            ->whereNotNull('agents_id')
            ->notDeleted()
            ->withoutAiAssist()
            ->where(fn ($query) => $query
                ->where(fn ($person) => $person
                    ->where('entity_namespace', People::class)
                    ->where('entity_id', $people->getId()))
                ->when($leadIds !== [], fn ($withLeads) => $withLeads->orWhere(fn ($lead) => $lead
                    ->where('entity_namespace', Lead::class)
                    ->whereIn('entity_id', $leadIds))))
            ->get();

        $threads = [];
        foreach ($sessions as $session) {
            $agentId = (int) $session->agents_id;
            $threads[$agentId]['channels'][] = self::channelOf($session);
            $threads[$agentId]['last'] = self::latest(
                $threads[$agentId]['last'] ?? null,
                $session->updated_at?->toIso8601String()
            );
        }

        foreach (new ContactHistoryService()->allForPeople($people) as $entry) {
            $agentId = (int) ($entry['agent_id'] ?? 0);
            if ($agentId <= 0) {
                continue;
            }
            $threads[$agentId]['channels'][] = (string) ($entry['channel'] ?? '');
            $threads[$agentId]['entries'][] = $entry;
            $threads[$agentId]['last'] = self::latest($threads[$agentId]['last'] ?? null, $entry['at'] ?? null);
        }

        $agents = Agent::query()
            ->fromApp($people->app)
            ->fromCompany($people->company)
            ->whereIn('id', array_keys($threads))
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($threads as $agentId => $thread) {
            $agent = $agents->get($agentId);
            if ($agent === null) {
                continue;
            }
            $entries = $thread['entries'] ?? [];
            $result[] = [
                'agent_id' => $agentId,
                'agent_name' => $agent->name,
                'channels' => array_values(array_unique(array_filter($thread['channels'] ?? []))),
                'contacts_count' => count($entries),
                'last_contact_at' => $thread['last'] ?? null,
                'entries' => $entries,
            ];
        }

        usort($result, fn (array $a, array $b): int => strcmp((string) $b['last_contact_at'], (string) $a['last_contact_at']));

        return $result;
    }

    private static function channelOf(Session $session): string
    {
        return $session->canal_id === self::VOICE_CANAL ? 'voice' : ($session->getChannel() ?? 'chat');
    }

    private static function latest(?string $current, mixed $candidate): ?string
    {
        if (! is_string($candidate) || $candidate === '') {
            return $current;
        }
        if ($current === null) {
            return $candidate;
        }

        return Carbon::parse($candidate)->greaterThan(Carbon::parse($current)) ? $candidate : $current;
    }
}
