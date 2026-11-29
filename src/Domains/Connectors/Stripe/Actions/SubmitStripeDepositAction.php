<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Stripe\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\ActionEngine\Engagements\Actions\CreateEngagementAction;
use Kanvas\ActionEngine\Engagements\DataTransferObject\Engagement as EngagementData;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Engagements\Repositories\EngagementRepository;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\Connectors\Stripe\Enums\CustomFieldEnum;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Social\Messages\Models\Message;

/**
 * A paid deposit gets one submitted engagement, whichever of checkout.session.completed and invoice.paid
 * Stripe delivers first; the second adds to it. A second submission would notify the lead's stakeholders
 * again, and the jacket folder shows only the newest one, hiding a receipt filed on the older.
 */
class SubmitStripeDepositAction
{
    /**
     * The receipt is downloaded (up to 30s) and uploaded while the lock is held, so it has to outlive both.
     */
    public const int LOCK_SECONDS = 120;

    public function __construct(
        protected Engagement $sentEngagement,
        protected Message $sentMessage,
    ) {
    }

    /**
     * Both webhooks read and write the deposit under it, or two near-simultaneous deliveries each create a
     * submission.
     */
    public static function lock(Message $sentMessage, callable $callback): mixed
    {
        return Cache::lock('stripe-deposit:' . $sentMessage->getId(), self::LOCK_SECONDS)->block(15, $callback);
    }

    /**
     * @param array<Filesystem> $files
     */
    public function execute(array $payload, array $files = []): Engagement
    {
        $submitted = $this->existingSubmission();

        if ($submitted !== null) {
            foreach ($files as $file) {
                $submitted->message->addFile($file, $file->name);
            }

            return $submitted;
        }

        $lead = $this->sentEngagement->lead;
        $action = $this->sentMessage->message['verb'] ?? null;

        $firstEngagement = EngagementRepository::findEngagementForLeadBuilder(
            $lead,
            $action,
            'sent',
            'DESC'
        )->first();

        $taskId = $lead->get('check_list_status') ?? $lead->company->get('default_checklist_id');
        $taskListId = is_array($taskId) && isset($taskId['activeTaskListId']) ? $taskId['activeTaskListId'] : $taskId;

        $submitted = new CreateEngagementAction(new EngagementData(
            app: $lead->app,
            company: $lead->company,
            user: $lead->owner ?? $this->sentEngagement->user,
            lead: $lead,
            action: $action,
            requestId: (string) ($firstEngagement ?? $this->sentEngagement)->entity_uuid,
            source: 'stripe',
            status: ActionStatusEnum::SUBMITTED,
            people: $lead->people,
            receiverId: $lead->receiver?->getId(),
            taskId: (int) $taskListId,
            via: 'webhook',
            data: $payload,
            files: $files,
        ))->execute();

        $submittedMessage = Message::getById($submitted->message_id, $lead->app);
        $submittedMessage->parent_id = $this->sentMessage->getId();
        $submittedMessage->saveOrFail();

        $this->sentMessage->set(CustomFieldEnum::STRIPE_DEPOSIT_ENGAGEMENT_ID->value, $submitted->getId());

        return $submitted;
    }

    protected function existingSubmission(): ?Engagement
    {
        $engagementId = $this->sentMessage->get(CustomFieldEnum::STRIPE_DEPOSIT_ENGAGEMENT_ID->value);

        if (! $engagementId) {
            return null;
        }

        return Engagement::query()
            ->where('id', (int) $engagementId)
            ->where('leads_id', $this->sentEngagement->leads_id)
            ->notDeleted()
            ->first();
    }
}
