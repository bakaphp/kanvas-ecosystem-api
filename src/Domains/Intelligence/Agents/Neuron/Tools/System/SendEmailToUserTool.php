<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\System;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Kanvas\Apps\Support\SmtpRuntimeConfiguration;
use Kanvas\Connectors\Mailgun\Actions\SendAsAgentMailboxAction;
use Kanvas\Connectors\Mailgun\Services\AgentMailboxService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\AttachesFilesToEmail;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTeammates;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksAskToTask;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\UserAgentChannelService;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Notifications\KanvasMailable;
use Kanvas\Notifications\Support\MarkdownEmailRenderer;
use Kanvas\Social\Messages\Actions\PostChannelMessageAction;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

#[AgentTool(name: 'Email Teammate', category: 'ecosystem')]
class SendEmailToUserTool extends Tool implements RequiresSystemAgent
{
    use AttachesFilesToEmail;
    use FindsTeammates;
    use HasKanvasContext;
    use LinksAskToTask;

    protected string $name = 'send_email_to_user';

    protected ?string $description = 'Send an email to an internal teammate — a Kanvas user in this company — identified by '
        . 'their email address. Use it when someone asks you to email a colleague / staff member. The '
        . 'recipient must be a member of this company; you cannot email arbitrary outside addresses. Only '
        . 'have a name? find_teammate first. To send them a file, pass its id in attachment_filesystem_ids. '
        . 'This is NOT for emailing the app\'s registered users or customers, nor a prospect/customer on a lead '
        . '(use send_lead_email for that).';

    public const string LEDGER_EVENT = 'agent.email.sent_to_user';

    public const string CHAT_VERB = 'agent-email';

    public function __construct(
        private readonly ?Agent $agent = null,
        private readonly ?Session $session = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'recipient_email',
                type: PropertyType::STRING,
                description: "The teammate's email address. Must belong to a user in this company.",
                required: true,
            ),
            new ToolProperty(
                name: 'subject',
                type: PropertyType::STRING,
                description: 'Subject line of the email. Short and specific.',
                required: true,
            ),
            new ToolProperty(
                name: 'body',
                type: PropertyType::STRING,
                description: 'The email body, written as the agent addressing the teammate. Markdown is supported '
                    . 'and rendered to HTML — do not add a signature or branding, the layout handles that.',
                required: true,
            ),
            new ToolProperty(
                name: 'task_id',
                type: PropertyType::INTEGER,
                description: 'When this email asks the teammate for something a task of yours is waiting on, the id '
                    . 'of that task. It records them as the person who owes the answer, so their reply reaches '
                    . 'you with the task in hand. Then snooze_task to when they said.',
                required: false,
            ),
            new ToolProperty(
                name: 'waiting_for',
                type: PropertyType::STRING,
                description: 'When this email asks the teammate for something and there is NO task yet: what you are '
                    . 'waiting on, e.g. "the Creza report". A follow-up task is opened for the person you are '
                    . 'talking to, parked on the teammate, and you are woken on `until` to chase it. Omit when you '
                    . 'passed task_id, or when the email asks for nothing.',
                required: false,
            ),
            new ToolProperty(
                name: 'until',
                type: PropertyType::STRING,
                description: 'With waiting_for: when the teammate said they would answer, as "YYYY-MM-DD HH:MM" in '
                    . 'the company\'s local time. Empty means tomorrow at 09:00.',
                required: false,
            ),
            $this->emailAttachmentsProperty(),
        ];
    }

    /**
     * @param array<int, mixed>|int|string|null $attachment_filesystem_ids
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        string $recipient_email,
        string $subject,
        string $body,
        ?int $task_id = null,
        ?string $waiting_for = null,
        ?string $until = null,
        array|int|string|null $attachment_filesystem_ids = null,
    ): array {
        if ($this->agent === null) {
            return ['status' => 'error', 'message' => 'No agent is in scope, so I cannot send an email.'];
        }

        $recipient_email = trim($recipient_email);
        $subject = trim($subject);
        $body = trim($body);

        if ($recipient_email === '' || $subject === '' || $body === '') {
            return ['status' => 'error', 'message' => 'A recipient email, a subject, and a body are all required.'];
        }

        $recipient = $this->teammateByEmail($recipient_email, $this->agent);

        if ($recipient === null) {
            return [
                'status' => 'error',
                'message' => "No teammate in this company has the email {$recipient_email}. Ask the user to confirm who to email.",
            ];
        }

        try {
            $attachments = $this->resolveEmailAttachments(
                $attachment_filesystem_ids,
                $this->agent->app,
                $this->agent->company
            );
        } catch (ValidationException $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        try {
            $from = $this->send($recipient, $subject, $body, $attachments);
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'error', 'message' => 'The email could not be sent right now. Tell the user you will follow up.'];
        }

        $this->recordInLedger($recipient, $subject, $body, $attachments);
        $channelId = $this->recordInAgentChat($recipient, $subject, $body . $this->emailAttachmentsLine($attachments));

        return [
            'status' => 'success',
            'to' => $recipient->email,
            'from' => $from,
            'subject' => $subject,
            'attachments' => $this->describeEmailAttachments($attachments),
            'message' => "Email sent to {$recipient->email}" . $this->attachedSummary($attachments) . '.',
            ...$this->recordAsk(
                $task_id,
                $waiting_for,
                $until,
                $this->agent,
                $recipient,
                $this->contextUser(),
                $this->session,
                $channelId,
            ),
        ];
    }

    /**
     * An agent with a mailbox of its own sends from it, so the teammate sees the agent's name and
     * address and a reply lands in the agent's inbox. The company SMTP sender is one identity shared
     * by every agent of the company, which is why it is only the fallback for an agent without one.
     *
     * @param Collection<int, Filesystem> $attachments
     */
    private function send(
        Users $recipient,
        string $subject,
        string $body,
        Collection $attachments
    ): string {
        $files = $attachments
            ->map(fn (Filesystem $file): array => [
                'filename' => $this->emailAttachmentName($file),
                'contents' => FilesystemServices::readBytes($file),
            ])
            ->values()
            ->all();
        $mailbox = new AgentMailboxService()->addressFor($this->agent);

        if ($mailbox !== null) {
            new SendAsAgentMailboxAction(
                agent: $this->agent,
                to: $recipient->email,
                subject: $subject,
                markdownBody: $body,
                attachments: $files,
            )->execute();

            return $mailbox;
        }

        $smtp = new SmtpRuntimeConfiguration($this->agent->app, $this->agent->company);
        $fromMail = $smtp->getFromEmail();
        $mail = new KanvasMailable($smtp->loadSmtpSettings(), MarkdownEmailRenderer::toEmailHtml($body))
            ->from($fromMail['address'], $fromMail['name'])
            ->to($recipient->email)
            ->subject($subject);

        foreach ($files as $file) {
            $mail->attachData(
                $file['contents'],
                $file['filename'],
                ['mime' => FilesystemServices::detectMimeTypeFromBytes($file['contents'])]
            );
        }

        Mail::send($mail);

        return (string) $fromMail['address'];
    }

    /**
     * @param Collection<int, Filesystem> $attachments
     */
    private function attachedSummary(Collection $attachments): string
    {
        return $attachments->isEmpty() ? '' : ' with ' . $attachments->count() . ' file(s) attached';
    }

    /**
     * The ledger is what read_my_ledger shows across every conversation of the agent. Delivery already
     * happened, so a ledger failure never fails the tool.
     *
     * @param Collection<int, Filesystem> $attachments
     */
    private function recordInLedger(
        Users $recipient,
        string $subject,
        string $body,
        Collection $attachments
    ): void {
        try {
            new AppendEventAction(new EventData(
                app: $this->agent->app,
                company: $this->agent->company,
                sourceDomain: 'Intelligence',
                eventType: self::LEDGER_EVENT,
                status: EventStatusEnum::SUCCESS,
                sourceEntityType: Users::class,
                sourceEntityId: $recipient->getId(),
                actorType: 'Agent',
                actorId: $this->agent->getId(),
                payload: [
                    'to' => $recipient->email,
                    'subject' => $subject,
                    'body' => $body,
                    'attachments' => $this->describeEmailAttachments($attachments),
                ],
            ))->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Files the email in the recipient's own chat with this agent, so they see it there and the agent
     * has it in history when they answer. The in-app chat replays `agent_conversation_messages`, not the
     * Social feed, so it is written to both; the conversation is created when they never chatted yet.
     *
     * @return int|null the agent-chat channel the copy landed in — where the recipient's reply shows up
     */
    private function recordInAgentChat(Users $recipient, string $subject, string $body): ?int
    {
        $agentUser = $this->agent->user;
        if ($agentUser === null) {
            return null;
        }

        $content = 'Emailed you: **' . $subject . "**\n\n" . $body;

        try {
            $session = new UserAgentChannelService()->resolveSession(
                human: $recipient,
                agent: $this->agent,
                app: $this->agent->app,
                company: $this->agent->company,
                entity: $recipient,
            );

            new PostChannelMessageAction(
                channel: $session->channel,
                author: $agentUser,
                verb: self::CHAT_VERB,
                content: $content,
                extraPayload: ['from_ia' => true, 'agent_id' => $this->agent->getId()],
            )->execute();

            $store = new KanvasConversationStore();
            $store->conversationForSession(
                userId: $recipient->getId(),
                sessionId: $session->uuid,
                agentId: $this->agent->getId(),
                appsId: $this->agent->app->getId(),
                companiesId: $this->agent->company->getId(),
                participant: $recipient,
            );
            $store->appendAssistantMessageForSession(
                appsId: $this->agent->app->getId(),
                companiesId: $this->agent->company->getId(),
                sessionId: $session->uuid,
                agentClass: $this->agent->type?->handler ?? $this->agent::class,
                content: $content,
                agentId: $this->agent->getId(),
                userId: $recipient->getId(),
            );

            return $session->channel_id !== null ? (int) $session->channel_id : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
