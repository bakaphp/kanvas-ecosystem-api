<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Voice;

use Baka\Support\Str;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadConversationTranscriptService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Intelligence\Agents\Services\StaffConversationService;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Intelligence\Agents\Support\CompanyTeam;
use Kanvas\Intelligence\Leads\Services\ContactHistoryService;
use Kanvas\Users\Models\Users;
use Throwable;

use function Sentry\captureException;

/**
 * Who is behind a phone number and what we know about them, as a compact context the voice agent
 * opens the call with: the lead (or the bare contact) plus the shared contact history, so the
 * agent knows how and when we last talked, on any channel.
 *
 * A staff member calling in (VoiceCallerLookupService::staffCaller(): an agent that recognizes
 * staff by phone, an inbound call) gets a colleague's context instead (`is_staff`), and no lead or
 * contact data, even when their number is also on a contact or lead. It carries their own recent chat
 * with the agent, so a call picks up what they said in the console.
 *
 * A call placed on request (`$requestRef`) also gets that request's `call_brief` and
 * `call_context` (placeholder values), when this agent is the one placing it. A request to a
 * colleague (`request_call(user_id)`, its `team_member_user_id`) is a colleague's call too, though
 * outbound: the staff context and the brief, never the lead or contact history of a record that
 * shares their number.
 *
 * Best-effort: returns null rather than throwing, so a call is never blocked by a lookup miss.
 * The `summary` is a short, bounded block to hand the LLM as call context.
 */
class BuildVoiceAgentLeadContextAction
{
    // Keep the payload small enough to ride along as a Twilio <Stream> parameter.
    private const int CONTEXT_INFO_MAX = 800;
    private const int RECENT_MESSAGES = 6;
    private const int RECENT_MESSAGES_MAX = 600;
    private const int MESSAGE_MAX = 160;

    public function __construct(
        private readonly Agent $agent,
        private readonly string $phone,
        private readonly ?int $peopleId = null,
        private readonly ?string $requestRef = null,
        private readonly ?string $direction = null,
    ) {
    }

    /**
     * @return array<string, mixed>|null compact lead context, or null when none resolves
     */
    public function execute(): ?array
    {
        try {
            $staff = VoiceCallerLookupService::staffCaller($this->agent, $this->direction, $this->phone);
            if ($staff !== null) {
                return $this->staffContext($staff);
            }

            [$person, $lead] = $this->resolve();
            if ($person === null) {
                return null; // truly unknown number — nothing to recognize
            }

            $requested = $this->request($person);
            $colleague = $this->requestedColleague($requested);
            if ($colleague !== null) {
                return [...$this->staffContext($colleague, calling: true), ...$this->briefOf($requested)];
            }

            // Known lead -> full context. Known contact with no lead -> a lighter
            // "returning caller" context (recognition without pretending we have a
            // lead). Both set is_returning so callers can tailor the greeting.
            $context = $lead !== null
                ? $this->leadContext($lead)
                : $this->contactContext($person);

            return [...$context, ...$this->briefOf($requested)];
        } catch (Throwable $e) {
            captureException($e);

            return null; // never block the call over a context miss
        }
    }

    /**
     * A colleague calling in: who they are, and that they are not a customer, so the agent helps
     * them instead of selling to them. Tools act as them (RunVoiceAgentToolAction), and their own
     * permissions decide what those tools may do.
     *
     * @return array<string, mixed>
     */
    private function staffContext(Users $staff, bool $calling = false): array
    {
        $name = trim(($staff->firstname ?? '') . ' ' . ($staff->lastname ?? ''));
        $name = $name !== '' ? $name : Str::trimToNull((string) $staff->displayname);
        $team = Str::trimToNull((string) $this->agent->company?->name);
        $who = $name ?? 'a staff member';
        $of = $team !== null ? "the {$team} team" : 'the company team';
        // Not on a call placed to them: whoever answers has proved nothing.
        $chat = $calling ? null : $this->recentChat($staff);

        return [
            'lead_id' => null,
            'name' => $name,
            'status' => null,
            'stage' => null,
            'owner' => null,
            'vehicle_interest' => null,
            'context_info' => null,
            'recent_messages' => $chat,
            'is_returning' => true,
            'is_staff' => true,
            'summary' => implode("\n", array_filter([
                "You're speaking with {$who}, a member of {$of}, not a customer.",
                "Help them as a colleague: don't sell to them, qualify them or book them as a lead.",
                $calling
                    ? 'You called them because a colleague asked you to: pass on what they asked, '
                        . 'and answer their questions about it.'
                    : 'When they ask you to do something your tools can do (call someone, look something up), '
                        . 'use the tool: it acts as them, and their permissions decide what it may do. '
                        . 'If a tool refuses, say why.',
                $chat,
            ])),
        ];
    }

    /**
     * The request this call was placed for, when this agent is the one placing it.
     *
     * @return array<string, mixed>|null
     */
    private function request(People $person): ?array
    {
        $request = $this->requestRef !== null ? new CallRequestLog($person)->find($this->requestRef) : null;

        return $request !== null && (int) ($request['agent_id'] ?? 0) === $this->agent->getId() ? $request : null;
    }

    /**
     * The colleague a request was placed to, while they are still an active member of the company.
     *
     * @param array<string, mixed>|null $request
     */
    private function requestedColleague(?array $request): ?Users
    {
        $userId = CallRequestLog::teamMemberOf($request);
        $company = $this->agent->company;
        if ($userId === null || $company === null) {
            return null;
        }

        return new CompanyTeam($this->agent->app, $company)->member($userId);
    }

    /**
     * @param array<string, mixed>|null $request
     *
     * @return array{call_brief?: string, call_context?: array<string, string>}
     */
    private function briefOf(?array $request): array
    {
        if ($request === null) {
            return [];
        }

        return array_filter([
            'call_brief' => $request['call_brief'] ?? null,
            'call_context' => $request['call_context'] ?? null,
        ]);
    }

    /**
     * The person behind the number, with their active lead or else their last one.
     *
     * @return array{0: People|null, 1: Lead|null}
     */
    private function resolve(): array
    {
        $company = $this->agent->company;
        $person = $company !== null
            ? VoiceCallerLookupService::resolve(
                $this->agent->app,
                $company,
                $this->phone,
                $this->peopleId,
                $this->requestRef
            )
            : null;
        if ($person === null) {
            return [null, null];
        }

        return [
            $person,
            LeadsRepository::getPeopleCurrentLead($person),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function leadContext(Lead $lead): array
    {
        $name = trim(($lead->firstname ?? '') . ' ' . ($lead->lastname ?? ''));
        if ($name === '') {
            $name = (string) ($lead->title ?? '');
        }

        $vehicle = trim((string) $lead->get(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value));
        $contextInfo = $this->historyText(
            new ContactHistoryService()->forLead($lead),
            $lead->getAiContextInfo()['voice_context'] ?? null,
        );

        $context = [
            'lead_id' => $lead->getId(),
            'name' => $name !== '' ? $name : null,
            // Guard with is_object: these relations resolve to the raw FK int
            // (e.g. 0) when unset — a voice-captured lead has status/stage/owner
            // of 0 — and ?-> only guards null, so ?->name on an int throws.
            'status' => is_object($lead->status) ? $lead->status->name : null,
            'stage' => is_object($lead->stage) ? $lead->stage->name : null,
            'owner' => is_object($lead->owner) ? $lead->owner->displayname : null,
            'vehicle_interest' => $vehicle !== '' ? $vehicle : null,
            'context_info' => $contextInfo,
            'recent_messages' => $this->recentMessages($lead),
            'is_returning' => true,
        ];
        $context['summary'] = $this->summarize($context);

        return $context;
    }

    /**
     * A known contact with no lead: a returning caller, or a customer we call about something
     * else (an invoice, an order). Worded without leads, which mean nothing to the agent here.
     *
     * @return array<string, mixed>
     */
    private function contactContext(People $person): array
    {
        $name = VoiceCallerLookupService::knownName($person);
        $history = $this->historyText(new ContactHistoryService()->forPeople($person));
        $messages = $this->recentMessages($person);
        $summary = $name !== null
            ? "We already know this contact: {$name}."
            : 'We have this number on file, but not their name yet.';

        return [
            'lead_id' => null,
            'name' => $name,
            'status' => null,
            'stage' => null,
            'owner' => null,
            'vehicle_interest' => null,
            'context_info' => $history,
            'recent_messages' => $messages,
            'is_returning' => true,
            'summary' => implode("\n", array_filter([
                $summary,
                $history !== null ? "Previous contacts:\n{$history}" : null,
                $messages,
            ])),
        ];
    }

    /**
     * The last few SMS / email / chat turns, as the lead's text agent sees them, so a call
     * that follows a text conversation picks it up. Best-effort: a failure here only drops
     * the block, never the rest of the context.
     */
    private function recentMessages(Lead|People $entity): ?string
    {
        return $this->recentBlock(
            'Recent messages:',
            fn (): array => LeadConversationTranscriptService::lines($entity)
        );
    }

    private function recentChat(Users $staff): ?string
    {
        return $this->recentBlock(
            'Your latest messages with them, by chat or phone:',
            fn (): array => new StaffConversationService($this->agent, $staff)->recentLines(self::RECENT_MESSAGES)
        );
    }

    /**
     * The newest lines that fit under the heading.
     *
     * @param callable(): list<string> $read
     */
    private function recentBlock(string $heading, callable $read): ?string
    {
        try {
            $lines = $read();
        } catch (Throwable $e) {
            captureException($e);

            return null;
        }

        $kept = [];
        $length = mb_strlen($heading);

        foreach (array_reverse(array_slice($lines, -self::RECENT_MESSAGES)) as $line) {
            $line = Str::limit($line, self::MESSAGE_MAX);
            $length += mb_strlen($line) + 1;

            if ($length > self::RECENT_MESSAGES_MAX) {
                break;
            }

            array_unshift($kept, $line);
        }

        return $kept !== [] ? implode("\n", [$heading, ...$kept]) : null;
    }

    /**
     * Recent contacts newest first. A legacy voice summary in LEAD_CONTEXT_INFO stands in
     * only while the lead has no history yet. Bounded to fit a Twilio <Stream> parameter.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    private function historyText(array $entries, ?string $legacy = null): ?string
    {
        $text = trim(implode("\n", array_filter([
            new ContactHistoryService()->toPromptLines($entries),
            $entries === [] ? $legacy : null,
        ])));

        return $text !== '' ? mb_substr($text, 0, self::CONTEXT_INFO_MAX) : null;
    }

    /**
     * @param array<string, mixed> $c
     */
    private function summarize(array $c): string
    {
        $lines = [];
        $lines[] = $c['name'] !== null
            ? "You're speaking with {$c['name']}."
            : "You're speaking with a customer.";

        $state = trim(($c['status'] ?? '') . ' / ' . ($c['stage'] ?? ''), ' /');
        if ($state !== '') {
            $lines[] = "Status: {$state}.";
        }
        if ($c['owner'] !== null) {
            $lines[] = "Assigned salesperson (a colleague, not you): {$c['owner']}.";
        }
        if ($c['vehicle_interest'] !== null) {
            $lines[] = "Interest: {$c['vehicle_interest']}.";
        }
        if ($c['context_info'] !== null) {
            $lines[] = "Previous contacts:\n{$c['context_info']}";
        }
        if ($c['recent_messages'] !== null) {
            $lines[] = $c['recent_messages'];
        }

        return implode("\n", $lines);
    }
}
