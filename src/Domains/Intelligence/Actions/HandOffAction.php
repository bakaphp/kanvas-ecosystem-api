<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Support\Collection;
use Kanvas\Companies\Services\CompanyManagerService;
use Kanvas\Guild\Leads\Actions\CreateLeadTypeAction;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\DataTransferObject\LeadType as LeadTypeDto;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Handoffs\Actions\OpenHandoffAction;
use Kanvas\Guild\Leads\Handoffs\DataTransferObject\Handoff as HandoffData;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUrgencyEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Guild\Leads\Models\LeadRotation;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\HandOffTemplateEnum;
use Kanvas\Intelligence\Enums\HandOffTypeEnum;
use Kanvas\Intelligence\Notifications\HandOffNotification;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Notifications\Services\CompanyNameNotificationService;
use Kanvas\Notifications\Support\NotificationRecipients;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

class HandOffAction
{
    use ReportsToolOutcome;

    private const string DEFAULT_MANAGER_ROLE = 'Manager';
    private const string SERVICE_MANAGER_ROLE = 'ServiceManager';
    private const string HANDOFF_NOTIFICATIONS_ROLE = 'HandoffNotifications';
    private const string SERVICE_LEAD_TYPE_NAME = 'Service';
    private const string LEGACY_DEDUP_FIELD = 'handoff_dedup';
    private const string MAX_NOTIFICATIONS_SETTING = 'ai_handoff_max_notifications';
    private const int DEFAULT_MAX_NOTIFICATIONS = 1;
    public const string NOTE_TAG = 'handoff';
    public const string LEDGER_EVENT = 'lead.handoff.created';

    /** How far past the count a resend looks for a free sequence when a concurrent one took the next. */
    private const int RESEND_CLAIM_ATTEMPTS = 5;
    private const string NOT_PASSED_ALONG = 'Do not tell the customer this was passed along.';

    /**
     * @param bool $resend The caller knows the lead is already handed off and has a new request the
     *                     owner must see. Never part of `$params`: that array is workflow input, and a
     *                     retried activity must not be able to ask for another notification.
     */
    public function __construct(
        protected readonly Lead $lead,
        protected readonly AppInterface $app,
        protected readonly array $params = [],
        protected readonly bool $resend = false,
    ) {
    }

    public function execute(): array
    {
        $handOffType = HandOffTypeEnum::tryFrom(strtolower((string) ($this->params['handoff_type'] ?? '')))
            ?? HandOffTypeEnum::HUMAN;

        $notificationsSent = $this->notificationsSent();
        $maxNotifications = $this->maxNotificationsAllowed();

        // A resend about a handoff still waiting is a reminder whatever slots are left: taking the
        // first-handoff path again would re-fire the trigger and re-apply the handoff type.
        if ($this->resend && Handoff::openFor($this->lead) !== null) {
            return $this->resendToOwner($handOffType, $notificationsSent, $maxNotifications);
        }

        // Claim before anything can notify, and claim atomically: HandOffActivity retries 3x,
        // fireHandOffWorkflow() re-enters this action through the AI trigger, and the tool and
        // workflow lanes can fire concurrently.
        $claimedSequence = $this->claimNotificationSlot($notificationsSent, $maxNotifications, $handOffType);

        if ($claimedSequence === null) {
            return $this->resend
                ? $this->resendToOwner($handOffType, $notificationsSent, $maxNotifications)
                : $this->alreadyHandedOff($notificationsSent, $maxNotifications);
        }

        $leadOwner = $this->getLeadOwner();
        $this->recordAssignee($claimedSequence, $leadOwner);
        $handOffUserRole = $this->getHandOffUserRole($handOffType);

        $this->fireHandOffWorkflow($handOffType);
        $this->applyHandOffType($handOffType);

        $this->lead->set(ConfigurationEnum::AGENT_HAND_OFF->value, 1);
        $this->lead->set(ConfigurationEnum::AGENT_HAND_OFF_TYPE->value, $handOffType->value);

        $handOffNotification = $this->createHandOffNotification(
            $leadOwner,
            $handOffType,
        );
        $managers = $this->handOffManagers($leadOwner, $handOffUserRole);
        $recipients = collect([$leadOwner])->merge($managers);

        try {
            $this->notify($recipients, $handOffNotification);
        } catch (Throwable $e) {
            // The slot is spent, so a retry would be refused as a duplicate: the open handoff is what
            // keeps the request alive for the reminders and the overdue alert.
            $this->openHandoff(
                $handOffType,
                $leadOwner,
                $managers,
                notified: collect()
            );

            throw $e;
        }

        $this->recordNote('Handoff', $handOffType, $recipients);
        $handoff = $this->openHandoff($handOffType, $leadOwner, $managers);
        $this->recordOnLedger(
            $handOffType,
            $recipients,
            $claimedSequence,
            handoff: $handoff
        );
        $this->askOwner($handoff, $leadOwner);

        return [
            'success' => true,
            'handoff_id' => $handoff?->getKey(),
            'message' => 'Handoff processed successfully to ' . $leadOwner->displayname,
            'manager_notified' => $managers->count(),
            'notifications_sent' => $claimedSequence,
            'max_notifications' => $maxNotifications,
        ];
    }

    /**
     * No `success` key on purpose: an agent read `success: true` here as "the salesperson has it" and
     * told the customer so, when nobody had been notified.
     */
    private function alreadyHandedOff(int $notificationsSent, int $maxNotifications): array
    {
        // `0` handoff notifications is the company's kill switch, and a resend honours it.
        $resendAvailable = $maxNotifications > 0;

        return $this->noop(
            [
                'message' => 'This lead was already handed off. Nobody was notified this time.',
                'duplicate' => true,
                'notified' => false,
                'resend_available' => $resendAvailable,
                'notifications_sent' => max($notificationsSent, $maxNotifications),
                'max_notifications' => $maxNotifications,
            ],
            self::NOT_PASSED_ALONG . ' ' . ($resendAvailable
                ? 'If the customer has made a new request the salesperson has to see, call again with '
                    . 'resend: true and that request in conversation_summary.'
                : 'Handoff notifications are turned off for this company.'),
        );
    }

    /**
     * Only notifies. The handoff trigger, the lead type and the handoff fields belong to the first
     * handoff; running them again would re-apply the AI mode and re-open the workflow lane.
     * Uncapped: every resend the agent asks for reaches the owner.
     */
    private function resendToOwner(
        HandOffTypeEnum $handOffType,
        int $notificationsSent,
        int $maxNotifications
    ): array {
        if ($maxNotifications === 0) {
            return $this->denied(
                'Not sent: handoff notifications are turned off for this company.',
                guidance: self::NOT_PASSED_ALONG,
            );
        }

        if (Str::trimToNull($this->params['conversation_summary'] ?? null) === null) {
            return $this->invalidArgs('A resend needs the new request in conversation_summary.');
        }

        $sequence = $this->claimNotificationSlot(
            $notificationsSent,
            $notificationsSent + self::RESEND_CLAIM_ATTEMPTS,
            $handOffType
        );

        if ($sequence === null) {
            return $this->failed(
                'Not sent: the notification could not be recorded.',
                guidance: self::NOT_PASSED_ALONG,
            );
        }

        $owner = $this->currentOwner();
        $this->recordAssignee($sequence, $owner);
        $notification = $this->createHandOffNotification($owner, $handOffType);
        $notification->setSubject('Lead Handoff Update - ' . $this->lead->people->name);

        $recipients = collect([$owner]);
        $this->notify($recipients, $notification);
        $this->recordNote('Handoff update', $handOffType, $recipients);
        $handoff = $this->openHandoff(
            $handOffType,
            $owner,
            $this->handOffManagers($owner, $this->getHandOffUserRole($handOffType)),
            $recipients
        );
        $this->recordOnLedger(
            $handOffType,
            $recipients,
            $sequence,
            resend: true,
            handoff: $handoff
        );
        $this->askOwner($handoff, $owner);

        return $this->ok([
            'message' => 'Resent to ' . $owner->displayname,
            'resent' => true,
            'notified' => true,
            'notifications_sent' => $sequence,
        ]);
    }

    private function notify(Collection $recipients, HandOffNotification $notification): void
    {
        new CompanyNameNotificationService($this->lead->company, $this->lead->app)->send(
            $recipients,
            $notification,
            fn (string $fromCompany) => $notification->getSubject() . $fromCompany
        );
    }

    /**
     * Private, so no CRM note push carries it out of Kanvas. It names who could be notified when it
     * ran: the lead's owner can change a second later, and nothing else keeps the recipients.
     */
    private function recordNote(string $title, HandOffTypeEnum $handOffType, Collection $recipients): void
    {
        $notified = $this->reachable($recipients)
            ->map(fn (Users $user): string => (string) $user->displayname)
            ->implode(', ');
        $summary = Str::trimToNull($this->params['conversation_summary'] ?? null);

        $lines = [
            $title . ' (' . str_replace('_', ' ', $handOffType->value) . ')',
            'Notified: ' . ($notified !== '' ? $notified : 'nobody'),
        ];

        if ($summary !== null) {
            $lines[] = 'Summary: ' . $summary;
        }

        new RecordLeadNoteAction($this->lead)->execute(
            body: implode("\n", $lines),
            tag: self::NOTE_TAG,
            isPublic: false,
            // Without a notes channel the note lands on the lead's default channel, where only an
            // internal verb keeps the rollup from replaying it to the agent as its own reply.
            messageTypeVerb: LeadMessageTypeEnum::INTERNAL->value,
        );
    }

    /**
     * `notified` is who could be reached when it ran, the same people the note names. It does not
     * prove anyone read it.
     */
    private function recordOnLedger(
        HandOffTypeEnum $handOffType,
        Collection $recipients,
        int $sequence,
        bool $resend = false,
        ?Handoff $handoff = null,
    ): void {
        $notified = $this->reachable($recipients)
            ->map(fn (Users $user): int => (int) $user->getId())
            ->values()
            ->all();

        try {
            $this->lead->emitLedgerEvent(self::LEDGER_EVENT, payload: [
                'handoff_id' => $handoff?->getKey(),
                'handoff_type' => $handOffType->value,
                'need' => $handoff?->need,
                'urgency' => $handoff?->urgency->value,
                'due_at' => $handoff?->due_at?->toIso8601String(),
                'sequence' => $sequence,
                'resend' => $resend,
                'notified' => $notified !== [],
                'notified_user_ids' => $notified,
                'recipient_user_ids' => $recipients->map(fn (Users $user): int => (int) $user->getId())->values()->all(),
                'owner_id' => $this->lead->leads_owner_id,
                'summary' => Str::trimToNull($this->params['conversation_summary'] ?? null),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The record that follows this request until it is resolved or cancelled. A lead that already
     * has one open gets a reminder on it instead. Never a reason to lose the handoff:
     * the people were already notified.
     */
    private function openHandoff(
        HandOffTypeEnum $handOffType,
        Users $owner,
        Collection $managers,
        ?Collection $notified = null,
    ): ?Handoff {
        try {
            $messageId = (int) ($this->params['message_id'] ?? 0);

            return new OpenHandoffAction(new HandoffData(
                lead: $this->lead,
                handoffType: $handOffType->value,
                owner: $owner,
                managers: $managers,
                notified: $this->reachable($notified ?? collect([$owner])->merge($managers)),
                summary: Str::trimToNull($this->params['conversation_summary'] ?? null),
                need: Str::trimToNull($this->params['need'] ?? null),
                urgency: HandoffUrgencyEnum::tryFrom(strtolower((string) ($this->params['urgency'] ?? '')))
                    ?? HandoffUrgencyEnum::NORMAL,
                scheduledFor: $this->scheduledFor(),
                message: $messageId > 0
                    ? Message::query()
                        ->fromApp($this->lead->app)
                        ->fromCompany((int) $this->lead->companies_id)
                        ->notDeleted()
                        ->find($messageId)
                    : null,
            ))->execute();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Only a handoff this call generated is asked about: a reminder on one already open would ask
     * the owner the same question again. Never a reason to fail the handoff, which is already out.
     */
    private function askOwner(?Handoff $handoff, Users $owner): void
    {
        if ($handoff === null || ! $handoff->wasRecentlyCreated) {
            return;
        }

        try {
            new AskOwnerAboutHandoffAction($handoff, $owner)->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The time agreed with the customer. One that cannot be read is left out, never guessed. */
    private function scheduledFor(): ?CarbonImmutable
    {
        $dueAt = Str::trimToNull($this->params['due_at'] ?? null);

        if ($dueAt === null) {
            return null;
        }

        try {
            // Kept as the same instant in the app's zone: the column holds no offset.
            return CarbonImmutable::parse($dueAt)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private function reachable(Collection $recipients): Collection
    {
        return $recipients->filter(
            fn (Users $user): bool => NotificationRecipients::canReceive($user, $this->lead->app)
        );
    }

    protected function getLeadOwner(): Users
    {
        if (! empty($this->params['rotation_id'])) {
            try {
                $rotation = LeadRotation::getById($this->params['rotation_id'], $this->app);
                $agent = $rotation->getAgent();
                if ($agent) {
                    $this->lead->leads_owner_id = $agent->getId();
                    $this->lead->saveOrFail();

                    return $agent;
                }
            } catch (Exception) {
            }
        }

        return $this->currentOwner();
    }

    private function currentOwner(): Users
    {
        return $this->lead->owner ?? $this->lead->user;
    }

    protected function fireHandOffWorkflow(HandOffTypeEnum $handOffType): void
    {
        $triggerType = $handOffType === HandOffTypeEnum::HUMAN
            ? TriggersEnum::HUMAN_HANDOFF->value
            : TriggersEnum::HANDOFF->value;

        $this->lead->announceAiTrigger($triggerType);
    }

    protected function applyHandOffType(HandOffTypeEnum $handOffType): void
    {
        if ($handOffType === HandOffTypeEnum::SERVICE) {
            $serviceLeadType = $this->getOrCreateServiceLeadType();
            $this->lead->leads_types_id = $serviceLeadType->getId();
            $this->lead->saveOrFail();
        }

        if ($handOffType === HandOffTypeEnum::COMPLIANCE_INTERNAL) {
            $this->lead->people->optOutPhoneContacts();
        }
    }

    protected function getHandOffUserRole(HandOffTypeEnum $handOffType): string
    {
        return $handOffType === HandOffTypeEnum::SERVICE
            ? self::SERVICE_MANAGER_ROLE
            : ($this->lead->company->get('ai_agent_handoff_user_role') ?? self::HANDOFF_NOTIFICATIONS_ROLE ?? self::DEFAULT_MANAGER_ROLE);
    }

    protected function createHandOffNotification(
        Users $leadOwner,
        HandOffTypeEnum $handOffType,
    ): HandOffNotification {
        $notification = new HandOffNotification(
            lead: $this->lead,
            templateName: $this->params['template_name'] ?? HandOffTemplateEnum::EMAIL->value,
            data: [
                'lead' => $this->lead,
                'agent' => $leadOwner,
                'company' => $this->lead->company,
                'app' => $this->lead->app,
                'user' => $leadOwner,
                'handoff_type' => $handOffType->value,
                'lead_name' => $this->lead->people->name,
                'lead_id' => $this->lead->getId(),
                'people_id' => $this->lead->people->getId(),
                'branch_id' => $this->lead->companies_branches_id,
                ...$this->params,
            ]
        );

        $this->configureNotificationChannels($notification, $handOffType);

        return $notification;
    }

    protected function configureNotificationChannels(
        HandOffNotification $notification,
        HandOffTypeEnum $handOffType,
    ): void {
        $companyHandOffOnlySms = (bool) $this->lead->company->get('ai_human_handoff_only_sms');
        $companyHandOffOnlyMail = (bool) $this->lead->company->get('ai_human_handoff_only_mail');
        $companyComplianceHandOffOnlyPush = (bool) $this->lead->company->get('ai_compliance_handoff_only_push');

        // Not gated on the handoff type: a tenant that says "only sms" means every handoff, not
        // just the human ones.
        $notification->narrowToCompanyChannels($this->lead->company);

        if ($handOffType === HandOffTypeEnum::COMPLIANCE_INTERNAL) {
            $notification->setTemplateName(HandOffTemplateEnum::COMPLIANCE_EMAIL->value);
            $notification->setSubject('Lead Compliance Handoff Notification - ' . $this->lead->people->name);
            $notification->setPushTemplateName(HandOffTemplateEnum::COMPLIANCE_PUSH->value);
            $notification->setSmsTemplateName(HandOffTemplateEnum::COMPLIANCE_SMS->value);

            if ($companyComplianceHandOffOnlyPush && ! $companyHandOffOnlySms && ! $companyHandOffOnlyMail) {
                $notification->setChannelOnlyPush();
            }
        }

        $notification->setDatabaseTemplateName(HandOffTemplateEnum::DATABASE->value);
    }

    protected function handOffManagers(Users $leadOwner, string $handOffUserRole): Collection
    {
        return new CompanyManagerService($this->lead->company, $this->lead->app)
            ->getManagersByRole($handOffUserRole)
            ->reject(fn (Users $manager) => $manager->getId() === $leadOwner->getId())
            ->toBase();
    }

    protected function getOrCreateServiceLeadType(): LeadType
    {
        $leadType = LeadType::where('apps_id', $this->lead->app->getId())
            ->where('companies_id', $this->lead->company->getId())
            ->where('name', self::SERVICE_LEAD_TYPE_NAME)
            ->where('is_deleted', 0)
            ->first();

        if ($leadType) {
            return $leadType;
        }

        return new CreateLeadTypeAction(
            new LeadTypeDto(
                apps: $this->lead->app,
                companies: $this->lead->company,
                name: self::SERVICE_LEAD_TYPE_NAME,
                description: 'Service lead type',
                is_active: 1,
            )
        )->execute();
    }

    /**
     * How many handoff notifications this lead is allowed to generate, in total, for its whole
     * lifetime. `0` is a valid kill switch — a company that sets it stops handoff notifications
     * outright while the agent keeps flipping the lead's handoff state.
     */
    protected function maxNotificationsAllowed(): int
    {
        $configured = $this->lead->company->get(self::MAX_NOTIFICATIONS_SETTING)
            ?? $this->app->get(self::MAX_NOTIFICATIONS_SETTING);

        if ($configured === null || ! is_numeric($configured)) {
            return self::DEFAULT_MAX_NOTIFICATIONS;
        }

        return max(0, (int) $configured);
    }

    /**
     * Reporting metadata on a slot already claimed: a failed write must not stop the notification,
     * or the claim would turn every retry into a duplicate and nobody would be told.
     */
    private function recordAssignee(int $sequence, Users $owner): void
    {
        try {
            LeadHandOffNotification::query()
                ->where('leads_id', $this->lead->getKey())
                ->where('sequence', $sequence)
                ->update(['assigned_users_id' => $owner->getKey()]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Take the next notification slot, or return null when there is none left to take.
     *
     * `UNIQUE(leads_id, sequence)` is the lock. insertOrIgnore reports how many rows it wrote, so
     * losing the race is a 0 rather than an exception. It walks forward rather than inserting a
     * single sequence because the observed count can lag the truth two ways: a concurrent winner
     * may already hold it, and a legacy lead's first notification has no row to count. The walk is
     * what keeps the ceiling exact in both cases — do not collapse it to one insert.
     */
    protected function claimNotificationSlot(
        int $notificationsSent,
        int $maxNotifications,
        HandOffTypeEnum $handOffType
    ): ?int {
        for ($sequence = $notificationsSent + 1; $sequence <= $maxNotifications; $sequence++) {
            $claimed = LeadHandOffNotification::query()->insertOrIgnore([
                'apps_id' => $this->lead->apps_id,
                'companies_id' => $this->lead->companies_id,
                'leads_id' => $this->lead->getKey(),
                'sequence' => $sequence,
                'handoff_type' => $handOffType->value,
                'reason' => Str::trimToNull($this->params['reason_code'] ?? null),
                'summary' => Str::trimToNull($this->params['conversation_summary'] ?? null),
                'created_at' => now(),
            ]);

            if ($claimed > 0) {
                return $sequence;
            }
        }

        return null;
    }

    /**
     * Keyed on the lead alone. `$params` must never be part of the dedup identity: it carries the
     * LLM's `conversation_summary`, which is different prose on every call, so any key derived
     * from it lets the agent re-hand-off the same lead indefinitely.
     */
    protected function notificationsSent(): int
    {
        $claims = LeadHandOffNotification::query()
            ->where('leads_id', $this->lead->getKey())
            ->count();

        // Leads handed off before this table existed carry a hashed `handoff_dedup_<md5>` custom
        // field instead, which means at least one notification already went out — so they stay
        // gated without a backfill.
        if ($claims === 0 && $this->hasLegacyDedupMarker()) {
            return 1;
        }

        return $claims;
    }

    protected function hasLegacyDedupMarker(): bool
    {
        return $this->lead->getCustomFieldsQueryBuilder()
            ->where('name', 'like', self::LEGACY_DEDUP_FIELD . '%')
            ->exists();
    }
}
