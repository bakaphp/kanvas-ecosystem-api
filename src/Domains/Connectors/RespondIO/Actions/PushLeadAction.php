<?php

declare(strict_types=1);

namespace Kanvas\Connectors\RespondIO\Actions;

use Baka\Support\Str;
use Illuminate\Support\Collection;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Connectors\RespondIO\Client;
use Kanvas\Connectors\RespondIO\Enums\CustomFieldEnum;
use Kanvas\Connectors\RespondIO\Exceptions\ContactNotReadyException;
use Kanvas\Connectors\RespondIO\Jobs\CompleteLeadPushJob;
use Kanvas\Connectors\RespondIO\WhatsAppTransport;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Social\Messages\Models\Message;

class PushLeadAction
{
    /**
     * Marks a comment as ours, so the comment.created webhook it comes back as is not filed as a new note.
     */
    public const string COMMENT_PREFIX = '[Kanvas] ';

    public const string DEFAULT_LIFECYCLE_STAGE = 'New Lead';

    private const int COMMENT_MAX_LENGTH = 1000;

    private const int MAX_COMMENTS_PER_NOTE = 3;

    public const string TRUNCATION_MARKER = ' […]';

    private const int MAX_NOTES = 10;

    // Where a website form's free text lands when the receiver has no template to map it to the description.
    public const string FORM_MESSAGE_FIELD = 'message';

    private ?Client $client = null;

    private ?string $identifier = null;

    public function __construct(
        protected Lead $lead,
        protected ?string $lifecycleStage = null,
        protected ?int $firstMessageChannelId = null
    ) {
    }

    /**
     * A contact Respond.io is still creating is not a failed push: the push runs again later.
     */
    public function execute(): array
    {
        try {
            return $this->push();
        } catch (ContactNotReadyException) {
            CompleteLeadPushJob::dispatch($this->lead, $this->lifecycleStage, $this->firstMessageChannelId)
                ->delay(now()->addSeconds(CompleteLeadPushJob::FIRST_DELAY_IN_SECONDS));

            return ['follow_up' => 'deferred'];
        }
    }

    /**
     * Respond.io accepts a new contact before it has finished creating it, and answers 449 to
     * everything else about it until then. Every step here can be repeated, so the whole push is
     * what a caller retries.
     *
     * @throws ContactNotReadyException
     */
    public function push(): array
    {
        $people = $this->lead->people;

        if (! $people) {
            throw new ValidationException('Lead has no people record to push to Respond.io');
        }

        $response = $this->client()->createOrUpdateContact($this->identifier(), $this->buildContactPayload());

        $contactId = (string) ($response['id'] ?? '');
        if ($contactId !== '') {
            $people->set(CustomFieldEnum::RESPONDIO_CONTACT_ID->value, $contactId);
        }

        // The first call that answers 449 while the contact is still being created.
        $contact = $this->client()->getContact($this->identifier());

        $response['follow_up'] = [
            'conversation' => $this->openConversation($contact),
            'lifecycle' => $this->applyLifecycleStage($contact),
            'tags' => $this->pushTags(),
            'notes' => $this->pushNotes(),
            'first_message' => $this->sendFirstMessage(),
        ];

        return $response;
    }

    protected function client(): Client
    {
        return $this->client ??= new Client($this->lead->app, $this->lead->company);
    }

    protected function identifier(): string
    {
        return $this->identifier ??= $this->resolveIdentifier() ?? throw new ValidationException(
            'Lead people record has no phone or email to use as Respond.io identifier'
        );
    }

    /**
     * An inbox only lists open conversations. A retry finds the one it opened last time still open,
     * and Respond.io refuses to open it again, so an open conversation is left alone. Any other
     * refusal is reported in the run's result and the stage, tags and notes still go out.
     */
    protected function openConversation(array $contact): string
    {
        if (($contact['status'] ?? null) === 'open') {
            return 'already_open';
        }

        try {
            $this->client()->updateConversationStatus($this->identifier(), 'open');
        } catch (ValidationException $e) {
            if ($e instanceof ContactNotReadyException) {
                throw $e;
            }

            return 'refused: ' . $e->getMessage();
        }

        return 'opened';
    }

    /**
     * A contact made through the API has no lifecycle stage, and the inbox's stage lists leave it
     * out. One already in a stage keeps it: a returning customer is not a new lead again.
     */
    protected function applyLifecycleStage(array $contact): ?string
    {
        $current = Str::trimToNull((string) ($contact['lifecycle'] ?? ''));

        if ($current !== null) {
            return $current;
        }

        $stage = $this->lifecycleStage ?? self::DEFAULT_LIFECYCLE_STAGE;

        try {
            $this->client()->updateContactLifecycle($this->identifier(), $stage);
        } catch (ValidationException $e) {
            if ($e instanceof ContactNotReadyException) {
                throw $e;
            }

            // Stage names are the workspace's own; one it does not have is no reason to lose the rest.
            return null;
        }

        return $stage;
    }

    protected function pushTags(): int
    {
        $tags = $this->buildTags();

        if ($tags !== []) {
            $this->client()->addContactTags($this->identifier(), $tags);
        }

        return count($tags);
    }

    /**
     * The lead's description, once, then the notes not sent yet. The id of the last note sent is kept
     * on the lead, so a retry or a second push does not post the same comment twice.
     */
    protected function pushNotes(): int
    {
        $stored = $this->lead->get(CustomFieldEnum::RESPONDIO_LAST_PUSHED_NOTE_ID->value);
        $lastPushedId = $stored === null ? null : (int) $stored;
        $progress = $lastPushedId;
        $pushed = 0;

        try {
            if ($progress === null) {
                $pushed += $this->pushComment($this->descriptionText());
                $progress = 0;
            }

            foreach ($this->notesAfter($progress) as $note) {
                $pushed += $this->pushComment(EmailComposer::withoutSignatureToken($note->contentText()));
                $progress = $note->getId();
            }
        } finally {
            if ($progress !== $lastPushedId) {
                $this->lead->withoutWorkflows(
                    fn () => $this->lead->set(CustomFieldEnum::RESPONDIO_LAST_PUSHED_NOTE_ID->value, $progress)
                );
            }
        }

        return $pushed;
    }

    protected function descriptionText(): string
    {
        $description = Str::trimToNull((string) $this->lead->description);

        if ($description !== null) {
            return $description;
        }

        $formMessage = $this->lead->get(self::FORM_MESSAGE_FIELD);

        return is_scalar($formMessage) ? (string) $formMessage : '';
    }

    /**
     * The inbox orders conversations by their last message, and a comment is not one: a contact with
     * no message sits under every other conversation. So the greeting already written for the lead
     * goes out as an email, once, and only when the rule names the channel to send it on. A refusal
     * is reported in the run's result; the rest of the push has already gone out.
     */
    protected function sendFirstMessage(): ?string
    {
        // 0 is what a rule param left empty arrives as.
        if (! $this->firstMessageChannelId) {
            return null;
        }

        if ($this->lead->get(CustomFieldEnum::RESPONDIO_FIRST_MESSAGE_ID->value) !== null) {
            return 'already_sent';
        }

        $text = $this->firstMessageText();

        if ($text === null) {
            return 'not_written_yet';
        }

        if ($this->firstEmail() === '') {
            return 'no_email';
        }

        try {
            $response = $this->client()->sendEmail(
                identifier: $this->identifier(),
                channelId: $this->firstMessageChannelId,
                subject: $this->lead->emailThreadSubject() ?? (string) $this->lead->company->name,
                text: $text
            );
        } catch (ValidationException $e) {
            if ($e instanceof ContactNotReadyException) {
                throw $e;
            }

            return 'refused: ' . $e->getMessage();
        }

        $this->lead->withoutWorkflows(
            fn () => $this->lead->set(
                CustomFieldEnum::RESPONDIO_FIRST_MESSAGE_ID->value,
                (string) ($response['messageId'] ?? 'sent')
            )
        );

        return 'sent';
    }

    /**
     * The stored greeting is the last channel's, so it may end with the SMS opt-out line.
     */
    protected function firstMessageText(): ?string
    {
        $text = $this->lead->get(LeadConfigurationEnum::FIRST_MESSAGE->value);

        if (! is_string($text)) {
            return null;
        }

        return Str::trimToNull(SmsOptOutNoticeService::withoutNotice($text));
    }

    /**
     * Oldest first. What Respond.io itself filed on the lead (its comments, its call summaries) is
     * left out: it is there already.
     *
     * @return Collection<int, Message>
     */
    protected function notesAfter(int $messageId): Collection
    {
        $channel = $this->lead->notes;

        if ($channel === null) {
            return new Collection();
        }

        return $channel->messages()
            ->where('messages.id', '>', $messageId)
            ->whereHas(
                'messageType',
                fn ($query) => $query->where('verb', 'not like', WhatsAppTransport::VERB_PREFIX . '%')
            )
            ->orderByDesc('messages.id')
            ->limit(self::MAX_NOTES)
            ->get()
            ->sortBy('id')
            ->values();
    }

    protected function pushComment(string $text): int
    {
        $text = Str::trimToNull($text);

        if ($text === null) {
            return 0;
        }

        $chunkLength = self::COMMENT_MAX_LENGTH - mb_strlen(self::COMMENT_PREFIX);
        $room = $chunkLength * self::MAX_COMMENTS_PER_NOTE;

        // Cut, but visibly: the whole note stays in Kanvas, and whoever reads the inbox knows to look there.
        if (mb_strlen($text) > $room) {
            $text = mb_substr($text, 0, $room - mb_strlen(self::TRUNCATION_MARKER)) . self::TRUNCATION_MARKER;
        }

        foreach (mb_str_split($text, $chunkLength) as $chunk) {
            $this->client()->addContactComment($this->identifier(), self::COMMENT_PREFIX . $chunk);
        }

        return 1;
    }

    /**
     * @return array<int, string>
     */
    protected function buildTags(): array
    {
        $tags = [];

        foreach ($this->lead->tags()->pluck('name') as $name) {
            $name = (string) $name;
            if ($name !== '') {
                $tags[] = $name;
            }
        }

        return $tags;
    }

    protected function resolveIdentifier(): ?string
    {
        $phone = $this->firstPhone();
        if ($phone !== '') {
            return 'phone:' . Str::toE164($phone);
        }

        $email = $this->firstEmail();
        if ($email !== '') {
            return 'email:' . $email;
        }

        return null;
    }

    protected function buildContactPayload(): array
    {
        $people = $this->lead->people;
        $payload = [
            'firstName' => (string) ($people->firstname ?? ''),
            'lastName' => (string) ($people->lastname ?? ''),
        ];

        $email = $this->firstEmail();
        if ($email !== '') {
            $payload['email'] = $email;
        }

        $phone = $this->firstPhone();
        if ($phone !== '') {
            $payload['phone'] = Str::toE164($phone);
        }

        return $payload;
    }

    protected function firstPhone(): string
    {
        $people = $this->lead->people;

        $cell = $people->getCellPhones()->first()?->value;
        if ($cell !== null && $cell !== '') {
            return (string) $cell;
        }

        return (string) ($people->getAllPhones()->first()?->value ?? '');
    }

    protected function firstEmail(): string
    {
        return (string) ($this->lead->people->getEmails()->first()?->value ?? '');
    }
}
