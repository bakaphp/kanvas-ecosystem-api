<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Actions\RecordDealNoteAction;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Actions\RecordOrganizationNoteAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Jobs\WakeAgentInSessionJob;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\SignalDeliveryResult;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\MeetingAgentEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingTargetTypeEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalDeliveryStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Services\MeetingAgentLocatorService;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * Hands a routed signal to a deal or a lead (Sales Manager) or an organization (PM): it is written as an
 * internal note on the record, and the agent is woken with a short instruction pointing at it. The
 * wording follows the signal's kind (meeting, email, ...), so nothing here is specific to transcripts.
 * The `internal` verb keeps the note out of a customer-facing agent's history.
 *
 * A signal stored as a file leaves a digest in the note and the full text in the attachment, which
 * the agent pages through with read_file. Without a file the note carries the full text and the agent
 * reads it with read_message_content.
 *
 * A deal's or a lead's thread stops being read once it closes, and the next signal then goes to the
 * organization. So the same note is also written on the record's account, and the agent is told to
 * save its summary there too.
 *
 * Missing agents and failed writes leave the signal with the caller for review.
 */
class DeliverSignalToRecordAction
{
    private const int LOCK_SECONDS = 30;
    private const int LOCK_WAIT_SECONDS = 10;

    private ?Filesystem $file = null;

    public function __construct(
        private readonly RoutingCandidate $target,
        private readonly InboundSignal $signal,
        private readonly ?StoreSignalFileAction $archive = null
    ) {
        if ($target->project() !== null) {
            throw new InvalidArgumentException('Project delivery requires project ingestion.');
        }
    }

    public function execute(): SignalDeliveryResult
    {
        /** @var Deal|Lead|Organization|People $record */
        $record = $this->target->record;

        if ($record instanceof People) {
            $note = $this->recordOnce($this->target);

            return match (true) {
                $note instanceof Message => new SignalDeliveryResult(
                    SignalDeliveryStatusEnum::DELIVERED,
                    'Person note recorded.',
                    messageId: $note->getId(),
                ),
                $note === false => new SignalDeliveryResult(SignalDeliveryStatusEnum::DUPLICATE, 'Already recorded.'),
                default => new SignalDeliveryResult(SignalDeliveryStatusEnum::FAILED, 'Note failed.'),
            };
        }

        /** @var MeetingAgentEnum $role */
        $role = MeetingAgentEnum::forTarget($this->target->type);

        $agent = new MeetingAgentLocatorService()->resolve($role, $record->app, $record->company);
        if ($agent === null || $agent->user === null) {
            return new SignalDeliveryResult(
                SignalDeliveryStatusEnum::NO_AGENT,
                sprintf('No %s agent in this company; nothing was done.', $this->target->type->value)
            );
        }

        $note = $this->recordOnce($this->target);

        if ($note === null) {
            return new SignalDeliveryResult(
                SignalDeliveryStatusEnum::FAILED,
                sprintf('The note could not be written on %s.', $this->target->key()),
                $agent
            );
        }

        // Also on a resend: it is what fills in an account copy that failed or predates the copy.
        $account = $this->copyToAccount();
        $alsoOnAccount = $account !== null ? sprintf(' Also noted on %s.', $account->key()) : '';

        if ($note === false) {
            return new SignalDeliveryResult(
                SignalDeliveryStatusEnum::DUPLICATE,
                sprintf('Already delivered to %s.%s', $this->target->key(), $alsoOnAccount),
                $agent
            );
        }

        WakeAgentInSessionJob::dispatch(
            app: $record->app,
            agent: $agent,
            session: Session::firstOrCreateForEntity($record, extraKey: ['agents_id' => $agent->getId()]),
            instruction: $this->instruction($note),
            user: $agent->user,
        );

        return new SignalDeliveryResult(
            SignalDeliveryStatusEnum::DELIVERED,
            sprintf(
                'Delivered to %s and woke agent #%d.%s',
                $this->target->key(),
                $agent->getId(),
                $alsoOnAccount
            ),
            $agent,
            (int) $note->getId(),
        );
    }

    /**
     * Nothing in the schema refuses a second note with this slug, so the check and the write are
     * serialized: two copies of one signal arriving together would otherwise both pass the check.
     *
     * @return Message|false|null false when the signal is already on that record, null when the write failed
     */
    private function recordOnce(RoutingCandidate $target, ?string $origin = null): Message|false|null
    {
        /** @var Deal|Lead|Organization|People $record */
        $record = $target->record;
        $slug = $this->noteSlug($target);

        return Cache::lock('signal-delivery:' . $record->apps_id . ':' . $slug, self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            fn (): Message|false|null => $this->alreadyDelivered($record, $slug)
                ? false
                : $this->recordNote($record, $slug, $origin)
        );
    }

    /**
     * The account's copy carries the slug a direct delivery to that organization would, so a signal
     * that reaches the account both ways is written there once. A failure here is reported and never
     * undoes the delivery to the deal or the lead; resending the signal writes the missing copy.
     */
    private function copyToAccount(): ?RoutingCandidate
    {
        $organization = $this->account();
        if ($organization === null) {
            return null;
        }

        $account = RoutingCandidate::forOrganization($organization);

        try {
            $note = $this->recordOnce($account, sprintf(
                'From the %s "%s" (%s_id %d).',
                $this->target->type->value,
                $this->target->label(),
                $this->target->type->value,
                $this->target->id()
            ));
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return $note instanceof Message ? $account : null;
    }

    /**
     * The note is the delivery record: its slug names the signal and the record it landed on. The
     * source's id is hashed to keep it inside the column, and a source with no id is keyed by its
     * content so a resend of the same text still dedups.
     */
    private function noteSlug(RoutingCandidate $target): string
    {
        return sprintf(
            '%s-%s-%s-%d-%s',
            $this->signal->kind->noun(),
            $this->signal->source->value,
            $target->type->value,
            $target->id(),
            sha1($this->signal->externalId !== '' ? $this->signal->externalId : $this->signal->content),
        );
    }

    private function alreadyDelivered(Deal|Lead|Organization|People $record, string $slug): bool
    {
        return Message::query()
            ->withTrashed()
            ->fromApp($record->app)
            ->fromCompany($record->company)
            ->where('slug', $slug)
            ->exists();
    }

    private function recordNote(Deal|Lead|Organization|People $record, string $slug, ?string $origin): ?Message
    {
        $recorder = match (true) {
            $record instanceof People => new RecordPeopleNoteAction($record),
            $record instanceof Deal => new RecordDealNoteAction($record),
            $record instanceof Lead => new RecordLeadNoteAction($record),
            default => new RecordOrganizationNoteAction($record),
        };

        $kind = $this->signal->kind;
        $this->file = $this->archive?->execute();

        $body = $this->file !== null ? $this->signal->digest($this->file) : $this->signal->document();

        return $recorder->execute(
            body: $origin !== null ? $origin . "\n\n" . $body : $body,
            tag: $kind->noun() . '-' . $kind->bodyLabel(),
            messageTypeVerb: LeadMessageTypeEnum::INTERNAL->value,
            slug: $slug,
            files: $this->file !== null ? [$this->file] : [],
        );
    }

    private function instruction(Message $note): string
    {
        $noun = $this->signal->kind->noun();
        $body = $this->signal->kind->bodyLabel();

        [$record, $noteTool, $afterNote] = match ($this->target->type) {
            RoutingTargetTypeEnum::DEAL => [
                'deal',
                'add_deal_note',
                "Update the deal (stage, status, fields) only where the {$noun} clearly changed it.",
            ],
            RoutingTargetTypeEnum::LEAD => [
                'lead',
                'add_lead_note',
                "Update the lead (status, description, fields) only where the {$noun} clearly changed it.",
            ],
            default => [
                'organization (customer account)',
                'add_organization_note',
                "This turn is about the account, not one of your projects; don't create or move project "
                    . "work unless the {$noun} asked for it.",
            ],
        };

        [$where, $read] = $this->file !== null
            ? [
                sprintf(
                    'Its summary is message_id %d on that record\'s activity thread, and its full %s is the file '
                    . '"%s" attached to it (filesystem_id %d).',
                    (int) $note->getId(),
                    $body,
                    $this->file->name,
                    $this->file->getId()
                ),
                sprintf('read_file(filesystem_id: %d)', $this->file->getId()),
            ]
            : [
                sprintf('Its full %s is message_id %d on that record\'s activity thread.', $body, (int) $note->getId()),
                sprintf('read_message_content(message_id: %d)', (int) $note->getId()),
            ];

        $account = $this->account();

        $steps = [
            "Read the whole {$body} with {$read}, paging until has_more is false.",
            "Write ONE note with {$noteTool}: what was discussed, decisions, objections or risks, and the next "
                . "steps with an owner and a date when the {$noun} gave one.",
        ];

        if ($account !== null) {
            $steps[] = sprintf(
                'Save that same summary on the account "%s" with add_organization_note(organization_id: %d), '
                . 'opening with the %s it came from, so the history stays with the customer after this %s closes.',
                $account->name,
                $account->getId(),
                $record,
                $record
            );
        }

        $steps[] = $afterNote;

        $numbered = '';
        foreach ($steps as $index => $step) {
            $numbered .= ($index + 1) . '. ' . $step . "\n";
        }

        return sprintf(
            'A new %s was just routed to the %s "%s" (%s_id %d). %s' . "\n\n%s"
            . 'Do not contact the customer from this turn. If a follow-up message is needed, draft it inside the '
            . 'note for a person to send.',
            $noun,
            $record,
            $this->target->label(),
            $this->target->type->value,
            $this->target->id(),
            $where,
            $numbered,
        );
    }

    /**
     * The customer account a deal or a lead belongs to. `organization_id` is a raw column that imports
     * and merges write, so the account is checked against the record's tenant rather than trusted.
     */
    private function account(): ?Organization
    {
        $record = $this->target->record;
        if ($record instanceof Organization || (int) $record->organization_id <= 0) {
            return null;
        }

        $organization = $record->organization;

        return $organization !== null
            && (int) $organization->companies_id === (int) $record->companies_id
            && (int) $organization->apps_id === (int) $record->apps_id
            && ! $organization->is_deleted
            ? $organization
            : null;
    }
}
