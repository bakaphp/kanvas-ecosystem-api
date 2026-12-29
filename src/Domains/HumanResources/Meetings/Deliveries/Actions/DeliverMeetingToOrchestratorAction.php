<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Baka\Support\Str;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryDocument;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;

/**
 * Hands the meeting to the company's orchestrator as one more call on its receiver, in the plain
 * transcript format it already reads, and lets its own routing decide: a project, a deal, a lead,
 * an organization, its inbox, or nothing. The call is stored like any webhook's, so the receiver's
 * log shows it.
 *
 * Run from the queue only: the receiver's job signs in as the receiver's user.
 *
 * An owner with a webhook of their own (`webhook_meeting`) is sent there instead.
 */
class DeliverMeetingToOrchestratorAction
{
    public function __construct(
        protected readonly MeetingDelivery $delivery,
    ) {
    }

    public function execute(): MeetingDelivery
    {
        $meeting = $this->delivery->meeting;
        $webhook = Str::trimToNull((string) $meeting->user?->get(MeetingSettingEnum::USER_WEBHOOK->value));

        if ($webhook !== null) {
            return new DeliverMeetingToUserWebhookAction($this->delivery, $webhook)->execute();
        }

        $receiver = $this->receiver($meeting);

        // Setting an orchestrator up (an agent, an inbox, a receiver) is a company's decision, not a side effect of one meeting.
        if ($receiver === null) {
            return $this->delivery->fail(
                'The company has no orchestrator receiver. Connect a meeting source or set the orchestrator up, then deliver again.'
            );
        }

        $payload = [
            'type' => 'transcript',
            'transcript' => new MeetingDeliveryDocument($meeting)->plainTimestampedTranscript(),
            'meeting_uuid' => $meeting->uuid,
        ];

        $call = ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $receiver->getId(),
            'uuid' => Str::uuid()->toString(),
            'url' => '/receiver/' . $receiver->uuid,
            'payload' => $payload,
            'raw_payload' => json_encode($payload),
            'status' => 'pending',
        ]);

        $results = new ProcessOrchestratorSignalJob($call)->handle();

        if ($results === null) {
            return $this->delivery->fail('The orchestrator could not process the meeting (receiver call ' . $call->uuid . ').');
        }

        return $this->concludeFrom($results);
    }

    /**
     * The company's one orchestrator receiver, as `ResolveOrchestratorReceiverAction` finds it,
     * without provisioning one.
     */
    protected function receiver(Meeting $meeting): ?ReceiverWebhook
    {
        return ReceiverWebhook::query()
            ->where('apps_id', $meeting->apps_id)
            ->where('companies_id', $meeting->companies_id)
            ->notDeleted()
            ->forJob(ProcessOrchestratorSignalJob::class)
            ->first();
    }

    /**
     * @param array<string, mixed> $results what the orchestrator answered for the call
     */
    protected function concludeFrom(array $results): MeetingDelivery
    {
        $status = (string) ($results['status'] ?? '');
        $said = (string) ($results['delivery_reason'] ?? $results['reason'] ?? '');
        $messageId = (int) ($results['message_id'] ?? $results['approval_message_id'] ?? 0) ?: null;

        return match (true) {
            $status === 'routed' => $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DELIVERED,
                'The orchestrator routed it. ' . $said,
                $messageId,
            ),
            $status === 'duplicate' => $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DUPLICATE,
                'The orchestrator already had this meeting. ' . $said,
                $messageId,
            ),
            $status === 'fan_out' => $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DELIVERED,
                sprintf(
                    'The orchestrator split it into %d topics across %d projects.',
                    (int) ($results['segments'] ?? 0),
                    (int) ($results['projects'] ?? 0)
                ),
            ),
            // Held for a person: it reached the orchestrator's inbox only when a message was written there.
            in_array($status, ['approval', 'triage'], true) && $messageId !== null => $this->delivery->conclude(
                MeetingDeliveryStatusEnum::DELIVERED,
                'It waits in the orchestrator\'s inbox for a person to route it. ' . $said,
                $messageId,
            ),
            default => $this->delivery->fail(trim(
                'The orchestrator did not deliver it (' . ($status !== '' ? $status : 'no answer') . '). ' . $said
            )),
        };
    }
}
