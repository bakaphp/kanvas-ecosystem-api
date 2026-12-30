<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Voice;

use Baka\Support\Str;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RecordCallOutcomeAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Intelligence\Agents\Services\StaffConversationService;
use Kanvas\Intelligence\Agents\Services\VoiceCallerLookupService;
use Kanvas\Intelligence\Support\SummarySections;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Throwable;

use function Sentry\captureException;

/**
 * Voice data plane: file a finished call as ONE `voice` Message on the caller's person and active
 * lead — the histories every channel's agent reads, the same way SMS is filed. Its content is the
 * runtime's summary of the call (what the next agent reads), followed by its "Action items:",
 * "Key questions:" and "Topics:" sections in the layout meeting notes use. The turns ride along in
 * the payload's `transcript` and in an attached .md file, for anyone who needs the whole
 * conversation. Without a summary (an older runtime), the content is the transcript itself as
 * "Customer:/Agent:" lines.
 *
 * Every lookup and write takes the agent's app, so the runtime's app key never decides where the
 * call lands. Filing on the lead and person channels looks up a role under Bouncer's scope,
 * which the mutation sets to that app.
 *
 * Runs after capture, so the caller usually has a person already. When they don't (capture failed
 * or never ran), one is created from the number, so the call is never lost; only a withheld number,
 * which names nobody, is skipped. A staff member calling in (VoiceCallerLookupService::staffCaller())
 * is no customer, and filing their call would create a contact from their number: it goes into their
 * own chat with the agent instead (StaffConversationService), where the console picks it up. When
 * Kanvas placed the call for a named person (`$peopleId`), the call goes on that person, see
 * VoiceCallerLookupService::resolve(). A call placed on someone's
 * request (`$requestRef`) also tells them how it went; one placed to a colleague
 * (`request_call(user_id)`) only does that: it isn't a customer conversation, so no message is filed
 * on anyone. The slug is the call's CallSid, so a re-sent call saves nothing twice (and uploads no
 * second file). A file the storage refuses is reported and
 * left out: the message still saves. No Message workflow fires: these are records of a call that
 * already happened, not messages to answer.
 * Best-effort: returns a structured result; never throws.
 */
class RecordVoiceTranscriptAction
{
    public const string MESSAGE_VERB = 'voice';
    public const int MAX_TURNS = 300;
    public const int MAX_TURN_CHARS = 2000;
    public const int MAX_SUMMARY_CHARS = 2000;
    public const int MAX_LIST_ITEMS = 10;
    public const int MAX_LIST_ITEM_CHARS = 300;

    private const array SPEAKERS = ['customer' => 'Customer', 'agent' => 'Agent'];

    /**
     * @param list<array{role: string, text: string}> $turns in call order
     * @param array<mixed> $actionItems next steps, owner first ("Agent: text the price")
     * @param array<mixed> $keyQuestions what the customer asked
     * @param array<mixed> $topics what was discussed
     */
    public function __construct(
        private readonly Agent $agent,
        private readonly string $phone,
        private readonly string $callSid,
        private readonly array $turns,
        private readonly ?string $direction = null,
        private readonly ?string $summary = null,
        private readonly array $actionItems = [],
        private readonly array $keyQuestions = [],
        private readonly array $topics = [],
        private readonly ?int $peopleId = null,
        private readonly ?string $requestRef = null,
        private readonly ?string $outcome = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        try {
            return $this->record();
        } catch (Throwable $e) {
            captureException($e);
            logger()->error('recordVoiceTranscript failed', [
                'phone' => $this->phone,
                'call_sid' => $this->callSid,
                'agent_id' => $this->agent->getId(),
                'exception' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return ['status' => 'error', 'message' => "The call transcript couldn't be saved."];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function record(): array
    {
        $company = $this->agent->company;
        if ($company === null) {
            return ['status' => 'error', 'message' => 'No company is set for this agent.'];
        }

        $turns = $this->speakableTurns();
        $summary = Str::trimToNull(mb_substr((string) $this->summary, 0, self::MAX_SUMMARY_CHARS));
        if ($turns === [] && $summary === null) {
            return ['status' => 'skipped', 'reason' => 'nothing_said', 'saved' => 0];
        }

        if (Str::phoneSearchTerms($this->phone) === []) {
            return ['status' => 'skipped', 'reason' => 'no_caller_number', 'saved' => 0];
        }

        $staff = VoiceCallerLookupService::staffCaller($this->agent, $this->direction, $this->phone);
        if ($staff !== null) {
            return $this->recordStaffCall($staff, $summary, $turns);
        }

        $user = $company->getAiAgentUser() ?? $this->agent->user;
        $resolved = VoiceCallerLookupService::resolve(
            $this->agent->app,
            $company,
            $this->phone,
            $this->peopleId,
            $this->requestRef
        );
        if ($resolved !== null && $this->isColleagueCall($resolved)) {
            $this->recordOutcome($resolved, $summary);

            return [
                'status' => 'success',
                'people_id' => $resolved->getId(),
                'lead_id' => null,
                'saved' => 0,
                'reason' => 'colleague_call',
            ];
        }

        $people = $resolved ?? new CreateVoiceCallerPeopleAction($this->agent, $this->phone, $user)->execute();

        $lead = LeadsRepository::getPeopleActiveLead($people);
        $saved = Message::query()
            ->fromApp($this->agent->app)
            ->where('slug', $this->slug())
            ->exists();

        if (! $saved) {
            $notes = $this->notes($summary);
            $message = $this->createCallMessage(
                $user,
                $company,
                $people,
                $notes ?? $this->transcriptText($turns),
                $turns,
            );
            $this->file(
                $message,
                $people,
                $lead,
                $user
            );
            $this->attachTranscriptFile(
                $message,
                $people,
                $user,
                $notes,
                $turns
            );
        }

        $this->recordOutcome($people, $summary);

        return [
            'status' => 'success',
            'people_id' => $people->getId(),
            'lead_id' => $lead?->getId(),
            'saved' => $saved ? 0 : 1,
        ];
    }

    /**
     * @param list<array{role: string, text: string}> $turns
     *
     * @return array<string, mixed>
     */
    private function recordStaffCall(Users $staff, ?string $summary, array $turns): array
    {
        // Every later chat turn reads this back, so a call with no summary keeps only its start.
        $notes = $this->notes($summary)
            ?? mb_substr($this->transcriptText($turns, 'Caller'), 0, self::MAX_SUMMARY_CHARS);
        $saved = new StaffConversationService($this->agent, $staff)->recordCall($this->callSid, $notes);

        return [
            'status' => 'success',
            'people_id' => null,
            'lead_id' => null,
            'saved' => $saved ? 1 : 0,
            'reason' => 'staff_caller',
        ];
    }

    private function notes(?string $summary): ?string
    {
        return $summary !== null ? implode("\n\n", [$summary, ...$this->sections()]) : null;
    }

    /**
     * A call someone requested: they hear how it went (RecordCallOutcomeAction announces it once).
     */
    private function recordOutcome(People $people, ?string $summary): void
    {
        if ($this->requestRef === null) {
            return;
        }

        new RecordCallOutcomeAction(
            people: $people,
            requestRef: $this->requestRef,
            outcome: $this->callOutcome($summary),
            summary: $summary,
        )->execute();
    }

    /**
     * A call placed on request to a colleague (its request names the team member).
     */
    private function isColleagueCall(People $people): bool
    {
        if ($this->requestRef === null) {
            return false;
        }

        return CallRequestLog::teamMemberOf(new CallRequestLog($people)->find($this->requestRef)) !== null;
    }

    /**
     * Voicemail or answered: from the runtime's `outcome` when it sends one, else from the summary
     * header, which ends with it (`[voice outbound <time> UTC, voicemail]`).
     */
    private function callOutcome(?string $summary): string
    {
        $voicemail = $this->outcome !== null
            ? $this->outcome === 'voicemail'
            : $summary !== null && str_contains($summary, ', voicemail]');

        return $voicemail ? RecordCallOutcomeAction::VOICEMAIL : RecordCallOutcomeAction::ANSWERED;
    }

    /**
     * The lines worth keeping: a known role and some text, capped in count and length.
     *
     * @return list<array{role: string, text: string}>
     */
    private function speakableTurns(): array
    {
        $turns = [];

        foreach (array_slice($this->turns, 0, self::MAX_TURNS) as $turn) {
            $role = (string) ($turn['role'] ?? '');
            $text = Str::trimToNull(mb_substr((string) ($turn['text'] ?? ''), 0, self::MAX_TURN_CHARS));
            if ($text === null || ! isset(self::SPEAKERS[$role])) {
                continue;
            }

            $turns[] = ['role' => $role, 'text' => $text];
        }

        return $turns;
    }

    /**
     * The summary's list sections, each list cleaned and capped. Empty ones are left out.
     *
     * @return list<string>
     */
    private function sections(): array
    {
        return SummarySections::render([
            'Action items' => $this->cleanList($this->actionItems),
            'Key questions' => $this->cleanList($this->keyQuestions),
            'Topics' => $this->cleanList($this->topics),
        ]);
    }

    /**
     * @param array<mixed> $items
     *
     * @return list<string>
     */
    private function cleanList(array $items): array
    {
        $clean = [];

        foreach ($items as $item) {
            $text = is_string($item) ? Str::trimToNull(mb_substr($item, 0, self::MAX_LIST_ITEM_CHARS)) : null;
            if ($text !== null && ! in_array($text, $clean, true)) {
                $clean[] = $text;
            }
        }

        return array_slice($clean, 0, self::MAX_LIST_ITEMS);
    }

    /**
     * The whole call as a markdown file on the message, like a routed meeting's transcript: the
     * activity feed shows the summary, the file holds everything. Best-effort: a storage error is
     * reported and the message stays as it is.
     *
     * @param string|null $notes the message content: summary and sections, when there is a summary
     * @param list<array{role: string, text: string}> $turns
     */
    private function attachTranscriptFile(
        Message $message,
        People $people,
        Users $user,
        ?string $notes,
        array $turns
    ): void {
        if ($turns === []) {
            return;
        }

        try {
            $file = new FilesystemServices($this->agent->app, $this->agent->company)->uploadContents(
                $this->transcriptDocument($people, $notes, $turns),
                $this->transcriptFileName($people),
                $user
            );
            // A record of a past call, like the message itself: no attach-file workflow fires.
            $message->withoutWorkflows(fn () => $message->addFile($file, $file->name));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param list<array{role: string, text: string}> $turns
     */
    private function transcriptDocument(People $people, ?string $notes, array $turns): string
    {
        $caller = VoiceCallerLookupService::knownName($people) ?? 'the caller';
        $headline = sprintf(
            'Call%s with %s on %s UTC',
            $this->direction !== null ? " ({$this->direction})" : '',
            $caller,
            now('UTC')->format('Y-m-d H:i')
        );

        return implode("\n\n", array_filter([
            $headline,
            sprintf('Participants: %s (%s), %s (AI agent)', $caller, $this->phone, $this->agent->name),
            $notes,
            "Transcript:\n" . $this->transcriptText($turns),
        ])) . "\n";
    }

    /**
     * `call-<direction>-<caller>-<date>.md`; a caller with no name goes by the phone's last 4 digits.
     */
    private function transcriptFileName(People $people): string
    {
        $name = VoiceCallerLookupService::knownName($people);
        $caller = $name !== null ? Str::slug(Str::limit($name, 40, '')) : '';
        if ($caller === '') {
            $caller = substr(Str::digitsOnly($this->phone), -4);
        }
        $parts = ['call', Str::slug($this->direction ?? 'voice'), $caller, now('UTC')->format('Y-m-d')];

        return implode('-', array_filter($parts)) . '.md';
    }

    /**
     * @param list<array{role: string, text: string}> $turns
     */
    private function transcriptText(array $turns, string $caller = self::SPEAKERS['customer']): string
    {
        $speakers = [...self::SPEAKERS, 'customer' => $caller];

        return implode("\n", array_map(
            fn (array $turn): string => $speakers[$turn['role']] . ': ' . $turn['text'],
            $turns,
        ));
    }

    private function slug(): string
    {
        return "voice-{$this->callSid}";
    }

    /**
     * @param list<array{role: string, text: string}> $turns
     */
    private function createCallMessage(
        Users $user,
        Companies $company,
        People $people,
        string $content,
        array $turns,
    ): Message {
        // The agent's record of the call, not something the customer sent: a contact message would
        // count as their last inbound (follow-up silence, the WhatsApp reply window) and as a reply
        // in engagement reports.
        $payload = AiChatMessagePayload::from([
            'content' => $content,
            'from_me' => true,
            'from_ia' => true,
            'session_id' => $this->callSid,
            'agent_id' => $this->agent->getId(),
            'message_id' => $this->callSid,
            'chat_jid' => $this->phone,
            'raw_data' => ['direction' => $this->direction],
        ])->toArray();
        $payload['transcript'] = $turns;

        $createMessage = new CreateMessageAction(new MessageInput(
            app: $this->agent->app,
            company: $company,
            user: $user,
            type: MessageTypeService::getOrCreate($this->agent->app, self::MESSAGE_VERB),
            message: $payload,
            is_public: 1,
            slug: $this->slug(),
            people: $people,
        ));
        $createMessage->runWorkflow = false;

        return $createMessage->execute();
    }

    private function file(
        Message $message,
        People $people,
        ?Lead $lead,
        Users $user
    ): void {
        if ($lead !== null) {
            new LeadChannelService()->recordOnLeadAndPerson($message, $lead, $user);

            return;
        }

        new PeopleChannelService()->recordOnPerson($message, $people, $user);
    }
}
