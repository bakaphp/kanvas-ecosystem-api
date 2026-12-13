<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Jobs;

use Baka\Traits\KanvasJobsTrait;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\BatchRecipientResolverService;
use Kanvas\Intelligence\Agents\Actions\Outreach\PersistOutboundMessageAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Throwable;

class ProcessLeadCampaignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $timeout = 3600;

    private const int PROGRESS_EVERY = 50;

    private const int OVERLAP_RELEASE_SECONDS = 60;

    public int $maxExceptions = 3;

    public function __construct(
        public readonly Apps $app,
        public readonly Campaign $campaign,
    ) {
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        if (! $this->claim()) {
            return;
        }

        $resolver = new BatchRecipientResolverService();
        $channel = $this->campaign->channel;
        $manager = Users::getById($this->campaign->users_id, $this->app);
        $agent = $this->resolveSendingAgent();

        $recipients = $this->campaign->recipients()
            ->where('status', CampaignRecipientStatusEnum::PENDING->value)
            ->where('is_deleted', 0)
            ->with(['lead', 'people'])
            ->get();

        foreach ($recipients as $processed => $recipient) {
            /** @var CampaignRecipient $recipient */
            $recipient->leads_id !== null
                ? $this->sendToLead($recipient, $resolver, $channel, $manager, $agent)
                : $this->sendToPeople($recipient, $resolver, $channel, $manager, $agent);

            if (($processed + 1) % self::PROGRESS_EVERY === 0) {
                $this->campaign->syncCounts();
                $this->campaign->saveOrFail();
            }
        }

        $this->campaign->syncCounts();
        $this->campaign->status = ($this->campaign->sent_count === 0 && $this->campaign->failed_count > 0)
            ? CampaignStatusEnum::FAILED->value
            : CampaignStatusEnum::SENT->value;
        $this->campaign->saveOrFail();
    }

    /**
     * The job is dead for good: past retryUntil() before it ever ran (a backlog when a scheduled send
     * came due), or out of exceptions. Its pending recipients go back to failed so a retry can send
     * them; a retry reads the ledger, so a send that may already have left is not sent twice.
     */
    public function failed(Throwable $exception): void
    {
        $this->campaign->failPendingRecipients('job_failed');
    }

    /**
     * Two jobs on one campaign (a delayed one that outlived its run, and a retry's) would each read the
     * pending rows and send them twice, so they never run together. The later one waits and runs after:
     * dropped, a retry committed while the first was finishing would leave its rows with no job.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping('lead-campaign-' . $this->campaign->getId())
                ->releaseAfter(self::OVERLAP_RELEASE_SECONDS)
                ->expireAfter($this->timeout),
        ];
    }

    /**
     * Waiting on the overlap lock counts as an attempt; a deadline instead of a count lets a job wait out
     * a whole run (and a lock left by a dead worker, held up to the timeout) without failing.
     *
     * Laravel stores this deadline in the payload when the job is queued and checks it before the first
     * run too, so it counts from the scheduled send time: counted from now, a campaign scheduled for
     * tomorrow would fail before sending anything.
     */
    public function retryUntil(): DateTimeInterface
    {
        $scheduledAt = $this->campaign->scheduled_at;
        $startsAt = $scheduledAt !== null && $scheduledAt->isFuture() ? $scheduledAt->copy() : now();

        return $startsAt->addSeconds($this->timeout * 2);
    }

    /**
     * Takes the campaign under the row lock cancel and append use, and only from a state that is waiting
     * to send: a cancel that commits first wins, and a job for a finished campaign does nothing.
     */
    private function claim(): bool
    {
        $claimed = DB::connection('crm')->transaction(function (): bool {
            /** @var Campaign $campaign */
            $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();
            $waiting = [CampaignStatusEnum::SCHEDULED->value, CampaignStatusEnum::SENDING->value];
            if (! in_array($campaign->status, $waiting, true)) {
                return false;
            }

            $campaign->status = CampaignStatusEnum::SENDING->value;
            $campaign->saveOrFail();

            return true;
        });
        $this->campaign->refresh();

        return $claimed;
    }

    private function sendToLead(
        CampaignRecipient $recipient,
        BatchRecipientResolverService $resolver,
        string $channel,
        Users $manager,
        ?Agent $agent,
    ): void {
        $lead = $recipient->lead;

        if ($lead === null || (bool) $lead->get('do_not_contact')) {
            $this->markRecipient($recipient, CampaignRecipientStatusEnum::SKIPPED, 'do_not_contact');

            return;
        }

        $to = $resolver->deliverableContactValue($lead, $channel);
        if ($to === null) {
            $this->markRecipient($recipient, CampaignRecipientStatusEnum::SKIPPED, 'no_deliverable_contact');

            return;
        }

        try {
            $action = new SendMessageToLeadAction($lead)
                ->withSignatureOwner($manager)
                ->markedImportant((bool) $this->campaign->is_important)
                ->forCampaignRecipient($recipient);
            if ($this->campaign->template_name !== null) {
                $action->withEmailTemplate($this->campaign->template_name);
            }
            $sent = $action->execute(
                channel: $channel,
                message: $this->campaign->message,
                title: $this->campaign->subject,
                to: $to,
                fromAgent: $agent,
            );
            $recipient->destination = $to;
            // A delivery the ledger filed as failed (no connection, a template that would not render)
            // returns rather than throws; counted as sent, retry would never offer it again.
            if (($sent['success'] ?? true) === false) {
                $this->markRecipient(
                    $recipient,
                    CampaignRecipientStatusEnum::FAILED,
                    (string) ($sent['error'] ?? 'send_failed'),
                );

                return;
            }
            $recipient->sent_at = Carbon::now();
            $this->markRecipient($recipient, CampaignRecipientStatusEnum::SENT);
            $this->recordOutboundMessage(
                $lead,
                $channel,
                $to,
                $manager,
                $sent
            );

            // Per-customer audit note in the lead's own timeline, attributed to the manager
            // who ran the batch (not the AI). Self-guards; a note miss never fails the send.
            new RecordLeadNoteAction($lead)->execute(
                $this->campaign->subject !== null
                    ? $this->campaign->subject . "\n\n" . $this->campaign->message
                    : $this->campaign->message,
                'campaign',
                $manager,
                false,
            );
        } catch (Throwable $e) {
            report($e);
            $this->markRecipient(
                $recipient,
                CampaignRecipientStatusEnum::FAILED,
                substr($e->getMessage(), 0, 64)
            );
        }
    }

    /**
     * The people-only counterpart of sendToLead() — a recipient with no Lead behind it (a
     * bulk-imported campaign recipient). Email only: resolvePeople()/deliverableContactValueForPeople()
     * is the only People-shaped vetting the resolver has in v1.
     */
    private function sendToPeople(
        CampaignRecipient $recipient,
        BatchRecipientResolverService $resolver,
        string $channel,
        Users $manager,
        ?Agent $agent,
    ): void {
        $people = $recipient->people;

        if ($people === null || (bool) $people->get('do_not_contact')) {
            $this->markRecipient($recipient, CampaignRecipientStatusEnum::SKIPPED, 'do_not_contact');

            return;
        }

        $to = $resolver->deliverableContactValueForPeople($people, $channel);
        if ($to === null) {
            $this->markRecipient($recipient, CampaignRecipientStatusEnum::SKIPPED, 'no_deliverable_contact');

            return;
        }

        try {
            $sent = new SendEmailToPeopleAction($people)->execute(
                to: $to,
                message: $this->campaign->message,
                subject: $this->campaign->subject,
                attachmentUrls: CampaignRecipient::mergeAttachmentUrls(
                    $this->campaign->attachment_urls ?? [],
                    $recipient->attachment_urls ?? [],
                ),
                templateName: $this->campaign->template_name,
                important: (bool) $this->campaign->is_important,
                fromAgent: $agent,
                signatureOwner: $manager,
                campaignRecipient: $recipient,
                variables: $recipient->variables ?? [],
            );
            $recipient->destination = $to;
            $recipient->sent_at = Carbon::now();
            $this->markRecipient($recipient, CampaignRecipientStatusEnum::SENT);
            $this->recordOutboundMessage(
                $people,
                $channel,
                $to,
                $manager,
                $sent
            );

            new RecordPeopleNoteAction($people)->execute(
                $this->campaign->subject !== null
                    ? $this->campaign->subject . "\n\n" . $this->campaign->message
                    : $this->campaign->message,
                'campaign',
                $manager,
                false,
            );
        } catch (Throwable $e) {
            report($e);
            $this->markRecipient(
                $recipient,
                CampaignRecipientStatusEnum::FAILED,
                substr($e->getMessage(), 0, 64)
            );
        }
    }

    /**
     * Already delivered, so a failure here is reported and swallowed: it must never mark a sent
     * recipient failed, which would invite a resend.
     *
     * @param array<string, mixed> $providerResponse
     */
    private function recordOutboundMessage(
        Lead|People $entity,
        string $channel,
        string $to,
        Users $manager,
        array $providerResponse
    ): void {
        try {
            new PersistOutboundMessageAction(
                entity: $entity,
                user: $manager,
                channelType: $channel,
                recipient: $to,
                content: $this->campaign->message,
                subject: $this->campaign->subject,
                fromAi: false,
                tag: 'campaign',
            )->execute($providerResponse);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function markRecipient(
        CampaignRecipient $recipient,
        CampaignRecipientStatusEnum $status,
        ?string $reason = null
    ): void {
        $recipient->status = $status->value;
        if ($reason !== null) {
            $recipient->reason = $reason;
        }
        $recipient->saveOrFail();
    }

    /**
     * The agent the campaign leaves as: the one running the campaign tool, or the one picked in the UI
     * (`agent_id`). Stashed in `criteria` rather than a dedicated column — a campaign has no agent
     * concept of its own otherwise, and threading it through here is what lets sendToLead()/sendToPeople()
     * leave from that agent's own mailbox instead of the company's email connection. Null when nobody
     * picked one: it then leaves as the company.
     */
    private function resolveSendingAgent(): ?Agent
    {
        $agentId = $this->campaign->criteria['agents_id'] ?? null;

        if ($agentId === null) {
            return null;
        }

        try {
            return Agent::getById((int) $agentId, $this->app);
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
