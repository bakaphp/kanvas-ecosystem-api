<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Services\ApproverSelfAssignService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\ProjectRoutingApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalDeliveryStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

final readonly class ResolveSignalReviewItemAction
{
    public function __construct(private Message $message, private Users $reviewer)
    {
    }

    public function execute(string $externalId, ?int $projectId = null): Message
    {
        $review = SignalReview::forMessage($this->message);

        return $review->claimed(function (SignalReview $review) use ($externalId, $projectId): Message {
            $message = $this->message->refresh();
            $item = $review->items()->where('external_id', $externalId)->firstOrFail();
            if ($review->state === 'resolved' && (int) $item->resolver_id === $this->reviewer->getId()) {
                return $message;
            }
            $request = $review->pendingRequest($message);
            if (! $request || $review->state !== 'pending' || (int) $review->approval_request_id !== $request->getId()
                || $request->requiredApprovalsAtCurrentStep() !== 1 || $request->nextLiveStep() !== null) {
                throw new ValidationException('A valid single-step routing approval is required.');
            }
            new ApproverSelfAssignService()->ensureCanDecide($request, $this->reviewer);
            $request->requireApproverRow($this->reviewer);
            if ($item->status !== Status::RESOLVED) {
                try {
                    $this->deliver($review, $item, $projectId);
                } catch (Throwable $e) {
                    $item->transition(Status::FAILED);
                    $this->projectStatus($review);

                    throw $e;
                }
            }
            $this->projectStatus($review);
            if (! $review->items()->where('status', '!=', Status::RESOLVED)->exists()) {
                new ApproveAction($request, $this->reviewer)->execute();
            }

            return $message->refresh();
        });
    }

    private function projectStatus(SignalReview $review): void
    {
        $approval = $this->message->message['approval'];
        $approval['context'] = $review->projection();
        $this->message->addMessage(['approval' => $approval]);
    }

    private function deliver(SignalReview $review, SignalReviewItem $item, ?int $projectId): void
    {
        $receiver = $review->receiver();
        $signal = $review->signal($item);
        $archive = new StoreSignalFileAction($review->signal(), $receiver, $review->filesystem_id);
        $projectId ??= $item->suggested_project_id;
        if ($projectId !== null) {
            $project = Project::query()->fromApp($receiver->app)->fromCompany($receiver->company)->notDeleted()
                ->where('id', '!=', $receiver->configuration['inbox_project_id'] ?? 0)->findOrFail($projectId);
            $target = RoutingCandidate::forProject($project);
            $file = $archive->execute();
            $messageId = ProjectRoutingApprovalHandler::ingest(
                $project,
                $signal->kind,
                $item->content,
                $file,
                $file ? $signal->digest($file) : null,
            )->getId();
        } else {
            $lookup = static fn (string $model) =>
                $model::getByIdFromCompanyApp($item->record_id, $receiver->company, $receiver->app);
            $target = match ($item->record_type) {
                'deal' => RoutingCandidate::forDeal($lookup(Deal::class)),
                'lead' => RoutingCandidate::forLead($lookup(Lead::class)),
                'organization' => RoutingCandidate::forOrganization($lookup(Organization::class)),
                default => throw new ValidationException('Select a project.'),
            };
            $delivery = new DeliverSignalToRecordAction($target, $signal, $archive)->execute();
            if (! in_array($delivery->status, [SignalDeliveryStatusEnum::DELIVERED, SignalDeliveryStatusEnum::DUPLICATE], true)) {
                throw new ValidationException('The proposed record is not available for delivery.');
            }
            $messageId = $delivery->messageId;
        }
        $item->destination_type = $target->type->value;
        $item->destination_id = $target->id();
        $item->resolved_message_id = $messageId;
        $item->resolved_at = now();
        $item->resolver_id = $this->reviewer->getId();
        $item->transition(Status::RESOLVED);
        new RecordSignalEventAction($receiver)->execute(
            'resolved',
            $signal,
            'human_confirmed',
            $review,
            $target,
            $item->confidence,
        );
    }
}
