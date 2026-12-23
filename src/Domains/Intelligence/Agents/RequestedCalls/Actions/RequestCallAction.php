<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls\Actions;

use Baka\Support\Str;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Str as LaravelStr;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Intelligence\Agents\Actions\Voice\PlaceOutboundVoiceCallAction;
use Kanvas\Intelligence\Agents\Enums\AgentPhoneChannelEnum;
use Kanvas\Intelligence\Agents\Exceptions\VoiceRuntimeUnreachableException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\RequestedCalls\CallingHours;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Intelligence\Agents\Support\CompanyTeam;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\NervousSystem\Capability\Enums\AgentAbilityEnum;
use Kanvas\Users\Models\Users;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Throwable;

/**
 * Have a voice agent phone a person because someone asked: the `request_call` tool and the admin's
 * `requestVoiceCall` both end here, so both run every check in code, never in a prompt.
 *
 * Without `confirmed` nothing is dialed: the result says who would be called, from which number, by
 * which agent and why, or why not. With it, the call goes to the runtime with a brief for the
 * calling agent and the person's id, and is noted on the person. The person who answers talks to
 * the calling agent, with its tools, as any customer would: the requester's permissions never come
 * along (no human is set on outbound calls).
 *
 * Results are arrays the agent can read back: `status` is refused, choose_person, preview, placed,
 * or unconfirmed (the runtime didn't answer, so the call may be live).
 */
class RequestCallAction
{
    public function __construct(
        private readonly CallRequest $request,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        if (! $this->requesterMayCall()) {
            return $this->refused(
                'not_allowed',
                'Only a company administrator, or someone given permission to request calls, can ask for a call.'
            );
        }

        $reason = trim($this->request->reason);
        if ($reason === '') {
            return $this->refused('no_reason', 'Say why the person should be called.');
        }

        $subject = $this->request->subject;
        $subjectRefusal = $subject?->refusal();
        if ($subjectRefusal !== null) {
            return $this->refused('subject', $subjectRefusal);
        }

        if ($this->request->userId !== null && $this->request->peopleId !== null) {
            return $this->refused(
                'one_person',
                'Pass people_id for a contact or user_id for a colleague, not both.'
            );
        }

        $teamMember = $this->request->userId !== null ? $this->teamMember($this->request->userId) : null;
        if (is_array($teamMember)) {
            return $teamMember;
        }

        $people = $teamMember !== null ? $this->contactOf($teamMember) : $this->person();
        if (is_array($people)) {
            return $people;
        }

        // A colleague is called on the phone on their profile, whatever their contact record holds.
        $number = $teamMember !== null ? $this->profileNumber($teamMember) : $this->callableNumber($people);
        if ($number === null) {
            return $this->refused(
                'no_number',
                "{$people->getDisplayName()} has no phone number that can be called."
            );
        }
        if (ConsentGuard::isPersonDoNotContact($people)) {
            return $this->refused(
                'do_not_contact',
                "{$people->getDisplayName()} asked not to be contacted, so they can't be called."
            );
        }

        $agent = $this->callingAgent();
        if (is_array($agent)) {
            return $agent;
        }

        $hours = new CallingHours($this->request->company);
        $closed = $hours->closed();
        if ($closed !== null) {
            return [
                ...$this->refused('outside_hours', $closed['message']),
                'opens_at' => $closed['opens_at'],
                'opens_at_spoken' => $closed['opens_at_spoken'],
            ];
        }

        $today = $hours->now()->toDateString();
        $perDay = $this->callsPerPersonPerDay();
        $log = new CallRequestLog($people);
        $earlier = $log->reachedOn($today, $perDay);
        if ($earlier !== null) {
            return $this->alreadyCalled($people, $earlier, $perDay);
        }

        $call = [
            'person' => [
                'people_id' => $people->getId(),
                'name' => $people->getDisplayName(),
                ...($teamMember !== null ? ['team_member' => true, 'user_id' => $this->request->userId] : []),
            ],
            'number' => $number,
            'agent' => ['agent_id' => $agent->getId(), 'name' => $agent->name],
            'reason' => $reason,
            'facts' => $subject?->facts() ?? [],
        ];

        if (! $this->request->confirmed) {
            return [
                'status' => 'preview',
                ...$call,
                'message' => 'Nothing has been dialed. Read this back and ask whether to call '
                    . "{$people->getDisplayName()} now; call again with confirmed: true only after they say yes.",
            ];
        }

        $requestRef = 'call:' . LaravelStr::uuid()->toString();
        $entry = [
            'ref' => $requestRef,
            'date' => $today,
            'local_time' => $hours->now()->format('H:i'),
            'at' => now('UTC')->toIso8601String(),
            'requested_by' => $this->request->requester->getId(),
            'agent_id' => $agent->getId(),
            'reason' => $reason,
            'subject' => $subject?->reference(),
            'status' => CallRequestLog::PLACING,
            // Read back by voiceAgentLeadContext when the call connects: the runtime hands the bot
            // its context as one Twilio stream parameter, capped at 500 characters.
            'call_brief' => $this->brief(
                agent: $agent,
                people: $people,
                reason: $reason,
                facts: $call['facts'],
            ),
            'call_context' => $this->callContext($people, $reason),
            // A colleague: the call is answered as a colleague's (voiceAgentLeadContext), not a lead's.
            ...($teamMember !== null ? [CallRequestLog::TEAM_MEMBER_USER_ID => $teamMember->getId()] : []),
        ];

        // Written before dialing, so a status the runtime posts right away finds its request. The
        // daily check runs again under the lock: two confirmations at once place one call.
        try {
            $earlier = $log->locked(function (CallRequestLog $log) use ($today, $perDay, $entry): ?array {
                $earlier = $log->reachedOn($today, $perDay);
                if ($earlier === null) {
                    $log->add($entry);
                }

                return $earlier;
            });
        } catch (LockTimeoutException) {
            return $this->refused(
                'busy',
                "Another call for {$people->getDisplayName()} is being placed right now; try again in a moment."
            );
        }
        if ($earlier !== null) {
            return $this->alreadyCalled($people, $earlier, $perDay);
        }

        try {
            $placed = new PlaceOutboundVoiceCallAction(
                agent: $agent,
                toNumber: $number,
                context: ['people_id' => (string) $people->getId(), 'request_ref' => $requestRef],
                idempotencyKey: $requestRef,
            )->execute();
        } catch (VoiceRuntimeUnreachableException) {
            // The runtime dials before it replies, so the call may be live: the entry stays (and
            // counts for today), and its status or transcript can still land on it.
            $this->afterDialing(fn () => $log->locked(fn (CallRequestLog $log): bool => $log->update(
                $requestRef,
                [],
                onlyIfStatus: CallRequestLog::PLACING,
                status: CallRequestLog::UNCONFIRMED
            )));

            return [
                'status' => 'unconfirmed',
                ...$call,
                'request_ref' => $requestRef,
                'message' => "The phone system didn't confirm the call, so {$people->getDisplayName()} may be "
                    . "getting it now. Don't ask for another call today. {$this->whatHappensNext()}",
            ];
        } catch (ValidationException $e) {
            $this->afterDialing(fn () => $log->locked(fn (CallRequestLog $log) => $log->remove($requestRef)));

            return $this->refused('runtime', 'The call could not be placed: ' . $e->getMessage());
        }

        // Only while still placing: a status that already ended it stays.
        $this->afterDialing(fn () => $log->locked(fn (CallRequestLog $log): bool => $log->update(
            $requestRef,
            ['call_id' => $placed['call_id'] ?? null],
            onlyIfStatus: CallRequestLog::PLACING,
            status: CallRequestLog::PLACED
        )));

        return [
            'status' => 'placed',
            ...$call,
            'call_id' => $placed['call_id'] ?? null,
            'request_ref' => $requestRef,
            'message' => "{$agent->name} is calling {$people->getDisplayName()} now. {$this->whatHappensNext()}",
        ];
    }

    /**
     * Said with every call that went (or may have gone) out: the agent that took the request can't
     * follow the call, and claimed it was "monitoring" it when nothing told it otherwise.
     */
    private function whatHappensNext(): string
    {
        $requester = $this->request->requester->fullName();

        return "You can't follow the call or report on it while it's going. When it ends, {$requester} "
            . 'gets a notification with the outcome, and can ask you later with requested_call_status.';
    }

    /**
     * How many calls on request may reach one person a day: the company's
     * `voice-calls-per-person-per-day`, else 1. 0 lifts the limit (testing, internal use).
     */
    private function callsPerPersonPerDay(): int
    {
        $perDay = $this->request->company->get(ConfigurationEnum::VOICE_CALLS_PER_PERSON_PER_DAY->value);

        return is_numeric($perDay) ? max(0, (int) $perDay) : 1;
    }

    /**
     * @param array<string, mixed> $earlier The latest call that counts for today.
     * @return array<string, mixed>
     */
    private function alreadyCalled(People $people, array $earlier, int $perDay): array
    {
        $name = $people->getDisplayName();
        $when = $perDay === 1
            ? "{$name} was already called on request today, at {$earlier['local_time']}. "
            : "{$name} was already called on request {$perDay} times today, the last at {$earlier['local_time']}. ";

        return $this->refused(
            'already_called_today',
            $when . 'Calls that went unanswered can be tried again; this one can be tried tomorrow.'
        );
    }

    /**
     * Bookkeeping once the runtime answered: the call is out (or refused) either way, so a busy lock
     * is reported, never turned into an error the agent would read back.
     */
    private function afterDialing(callable $write): void
    {
        try {
            $write();
        } catch (LockTimeoutException $e) {
            report($e);
        }
    }

    /**
     * A person (never the company's AI user) who owns the app, or is an admin or owner or holds the
     * ability in the scope of the requester's app (Users::isAdmin() plus the ability, read in that
     * app: on a voice call the process scope is the runtime key's app, which can be another one).
     * Bouncer caches abilities per process, so a refusal is checked once more after a refresh, the
     * way admin tools do: a grant made seconds ago must work.
     */
    private function requesterMayCall(): bool
    {
        $requester = $this->request->requester;
        $aiUserId = $this->request->company->get(ConfigurationEnum::AI_AGENT_USER_ID->value);
        if ($aiUserId !== null && (int) $aiUserId === $requester->getId()) {
            return false;
        }
        if ($requester->isOwnerOf($this->request->app)) {
            return true;
        }

        $scope = RolesEnums::getScope($this->request->app);

        return Bouncer::scope()->onceTo($scope, function () use ($requester): bool {
            $allowed = fn (): bool => $requester->isAn(RolesEnums::ADMIN->value, RolesEnums::OWNER->value)
                || $requester->can(AgentAbilityEnum::REQUEST_VOICE_CALLS->value);
            if ($allowed()) {
                return true;
            }
            Bouncer::refreshFor($requester);

            return $allowed();
        });
    }

    /**
     * @return People|array<string, mixed> the person to call, or the result to return
     */
    private function person(): People|array
    {
        if ($this->request->peopleId !== null) {
            try {
                return People::getByIdFromCompanyApp(
                    $this->request->peopleId,
                    $this->request->company,
                    $this->request->app
                );
            } catch (ModelNotFoundException) {
                return $this->refused(
                    'not_found',
                    "There is no contact {$this->request->peopleId} in this company."
                );
            }
        }

        $candidates = $this->request->subject?->people() ?? [];
        if ($candidates === []) {
            return $this->refused(
                'no_person',
                'Say who to call: pass the people_id of a contact, or the user_id of a colleague.'
            );
        }
        if (count($candidates) > 1) {
            return [
                'status' => 'choose_person',
                'people' => array_map(
                    fn (People $people): array => [
                        'people_id' => $people->getId(),
                        'name' => $people->getDisplayName(),
                    ],
                    $candidates
                ),
                'message' => 'Nothing has been dialed. Several contacts can be called about this; '
                    . 'ask which one and pass its people_id.',
            ];
        }

        return $candidates[0];
    }

    /**
     * A colleague to call: an active member of the request's company in its app, with a phone on
     * their profile that can be called.
     *
     * @return Users|array<string, mixed> the member, or the result to return
     */
    private function teamMember(int $userId): Users|array
    {
        $member = new CompanyTeam($this->request->app, $this->request->company)->member($userId);
        if ($member === null) {
            return $this->refused(
                'not_a_team_member',
                "User {$userId} doesn't work at {$this->request->company->name}: find them with find_team_member."
            );
        }

        if ($this->profileNumber($member) === null) {
            return $this->refused(
                'no_number',
                "{$member->fullName()} has no phone number on their profile that can be called."
            );
        }

        return $member;
    }

    /**
     * The company's contact record for a colleague, found or created from their profile.
     *
     * @return People|array<string, mixed> the contact, or the result to return
     */
    private function contactOf(Users $member): People|array
    {
        try {
            return new FindOrCreateTeamMemberContactAction(
                member: $member,
                app: $this->request->app,
                company: $this->request->company,
                createdBy: $this->request->requester,
            )->execute();
        } catch (Throwable $e) {
            report($e);

            return $this->refused(
                'no_contact',
                "{$member->fullName()} couldn't be set up as a contact to call, so nothing was dialed."
            );
        }
    }

    /**
     * The phone on a member's profile as a valid E.164 number, or null.
     */
    private function profileNumber(Users $member): ?string
    {
        $number = Str::toE164(CompanyTeam::phoneOf($member));

        return Str::isE164($number) ? $number : null;
    }

    /**
     * The person's first cell phone or phone that makes a valid E.164 number.
     */
    private function callableNumber(People $people): ?string
    {
        foreach ($people->getAllPhones() as $contact) {
            if ($contact->isOptedOut()) {
                continue;
            }

            $number = Str::toE164((string) $contact->value);
            if (Str::isE164($number)) {
                return $number;
            }
        }

        return null;
    }

    /**
     * The agent named in the request, else the subject's usual agent, else the company's default
     * calling agent. Never the agent that took the request: its tools are for staff, and the person
     * called gets the calling agent's tools.
     *
     * @return Agent|array<string, mixed> the calling agent, or the result to return
     */
    private function callingAgent(): Agent|array
    {
        [$reference, $setting] = $this->agentReference();
        if ($reference === null) {
            return $this->refused(
                'no_calling_agent',
                'Requested calls are not set up for this company: pick a default calling agent in the company settings.'
            );
        }

        $agent = $this->findAgent($reference, $setting);
        if (is_array($agent)) {
            return $agent;
        }

        $number = (string) $agent->phoneNumber(AgentPhoneChannelEnum::VOICE);
        $canCall = $agent->is_active
            && Str::isE164($number)
            && $agent->placesRequestedCalls();
        if (! $canCall) {
            return $this->refused(
                'agent_cannot_call',
                "{$agent->name} can't place requested calls: it needs to be active, have a voice number, "
                    . 'and be allowed to place requested calls on its voice settings.'
            );
        }

        return $agent;
    }

    /**
     * What names the calling agent, and the company setting it came from (null when the request
     * named it). A setting that is set is used as written, even when it is wrong: falling through to
     * another agent would place the call with an agent nobody chose.
     *
     * @return array{0: mixed, 1: ?ConfigurationEnum}
     */
    private function agentReference(): array
    {
        if ($this->request->agentId !== null) {
            return [$this->request->agentId, null];
        }

        $settings = [$this->request->subject?->defaultAgentSetting(), ConfigurationEnum::VOICE_CALLING_AGENT_ID];
        foreach (array_filter($settings) as $setting) {
            $value = $this->request->company->get($setting->value);
            $unset = $value === null || (is_scalar($value) && trim((string) $value) === '');
            if (! $unset) {
                return [$value, $setting];
            }
        }

        return [null, null];
    }

    /**
     * The agent with this id or uuid (the admin shows uuids, so settings often hold one), in the
     * request's company and app. Anything else is refused, never read as a number: (int) of a uuid
     * is its leading digits, which names some other agent.
     *
     * @return Agent|array<string, mixed> the agent, or the result to return
     */
    private function findAgent(mixed $reference, ?ConfigurationEnum $setting): Agent|array
    {
        $company = $this->request->company;
        $app = $this->request->app;
        $value = is_int($reference) || is_string($reference) ? trim((string) $reference) : '';
        $isId = preg_match('/^[1-9][0-9]*$/', $value) === 1;
        $isUuid = LaravelStr::isUuid($value);

        if (! $isId && ! $isUuid) {
            return $setting !== null
                ? $this->refused(
                    'invalid_calling_agent_setting',
                    "The company setting {$setting->value} must hold the calling agent's id or uuid."
                )
                : $this->refused('agent_not_found', "There is no agent {$value} in this company.");
        }

        try {
            // A uuid is resolved to its id, then found the same way an id is: active rows only.
            $id = $isId ? (int) $value : Agent::getByUuidFromCompanyApp($value, $company, $app)->getId();

            return Agent::getByIdFromCompanyApp($id, $company, $app);
        } catch (ModelNotFoundException) {
            return $this->refused(
                'agent_not_found',
                $setting !== null
                    ? "The company setting {$setting->value} names agent {$value}, which is not in this company."
                    : "There is no agent {$value} in this company."
            );
        }
    }

    /**
     * The values the calling agent's `{{placeholders}}` fill from: the subject's facts, who is
     * called, why and for whom.
     *
     * @return array<string, string>
     */
    private function callContext(People $people, string $reason): array
    {
        return [
            ...$this->request->subject?->facts() ?? [],
            'customer_name' => $people->getDisplayName(),
            'call_reason' => $reason,
            'requested_by' => $this->request->requester->fullName(),
        ];
    }

    /**
     * Who asked, the goal and the facts, and how to open: the reason comes first, and earlier
     * contacts are background. On dev the calling agent opened with the person's last contact,
     * never passed the message on, pitched its own demo and promised emails nobody sent. An offer
     * the agent has no tool for would be a promise it can't keep.
     *
     * @param array<string, string> $facts
     */
    private function brief(
        Agent $agent,
        People $people,
        string $reason,
        array $facts
    ): string {
        $spanish = str_starts_with(strtolower((string) ($agent->voice_config['language'] ?? 'en')), 'es');
        $company = $this->request->company->name;
        $requester = $this->request->requester->fullName();
        $factLines = implode('; ', array_map(
            fn (string $key, string $value): string => str_replace('_', ' ', $key) . ": {$value}",
            array_keys($facts),
            $facts
        ));

        $name = $people->getDisplayName();
        $brief = $spanish
            ? "Llamas a {$name} de parte de {$requester}, de {$company}. Motivo: {$reason}."
            : "You are calling {$name} on behalf of {$requester} at {$company}. Reason: {$reason}.";
        if ($factLines !== '') {
            $brief .= ($spanish ? ' Datos: ' : ' Facts: ') . $factLines . '.';
        }

        return $brief . ($spanish
            ? " Después del saludo, di que llamas de parte de {$requester} y transmite el motivo antes de"
                . ' cualquier otro tema. Los contactos anteriores son contexto, no el tema de la llamada. No'
                . ' empieces tu propia venta ni agendes nada a menos que la persona lo pida. No prometas nada'
                . " en nombre de {$requester} ni de {$company}, y no digas que se envió un correo, una"
                . ' invitación o un mensaje si no lo hizo una herramienta. No ofrezcas nada que no puedas'
                . ' hacer con tus herramientas.'
            : " After your hello, say that {$requester} asked you to call and pass on the reason before"
                . ' any other topic. Earlier contacts are background, not the topic of this call. Do not'
                . ' start your own sales pitch or book anything unless the person asks. Do not promise'
                . " anything on behalf of {$requester} or {$company}, and do not say an email, invite or"
                . ' message was sent unless a tool did it. Do not offer anything you have no tool to do.');
    }

    /**
     * @return array{status: string, reason: string, message: string}
     */
    private function refused(string $reason, string $message): array
    {
        return ['status' => 'refused', 'reason' => $reason, 'message' => "Nothing was dialed. {$message}"];
    }
}
