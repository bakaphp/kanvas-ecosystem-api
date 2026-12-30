<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Facades\DB;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Approvals\Services\ApproverSelfAssignService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\ProjectRoutingApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\SignalReviewApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalDeliveryStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Project\Enums\ProjectStatusEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;

final class ResolveSignalReviewItemAction
{
    public function __construct(private SignalReview $review, private UserInterface $actor)
    {
    }

    public function execute(int $itemId, ?int $projectId, bool $confirmRecord = false): Message
    {
        return DB::connection('intelligence')->transaction(function () use ($itemId, $projectId, $confirmRecord): Message {
            $this->review = SignalReview::query()->fromApp($this->review->apps_id)
                ->fromCompany($this->review->companies_id)->notDeleted()->lockForUpdate()
                ->findOrFail($this->review->getId());
            $item = $this->review->items()->lockForUpdate()->findOrFail($itemId);
            $message = Message::getByIdFromCompanyApp(
                $this->review->approval_message_id,
                $this->review->company,
                $this->review->app,
            );
            if ($item->status === Status::RESOLVED && (int) $item->reviewer_id === (int) $this->actor->getId()) {
                return $message;
            }
            if (! $item->status->actionable() || $this->review->status !== 'open'
                || ! $message->isLocked() || ! MessageApproval::isPending($message)
                || MessageApproval::handler($message) !== SignalReviewApprovalHandler::class) {
                throw new ValidationException('Item is not awaiting review.');
            }

            return DB::connection('ecosystem')->transaction(function () use ($message, $item, $projectId, $confirmRecord): Message {
                $request = ApprovalRequest::query()->fromApp($this->review->apps_id)
                    ->fromCompany($this->review->companies_id)->notDeleted()->lockForUpdate()
                    ->findOrFail($this->review->approval_request_id);
                $request->assertPending();
                if (! $request->is($message->pendingApproval(MessageApproval::APPROVAL_TYPE))
                    || ($request->payload['handler'] ?? null) !== SignalReviewApprovalHandler::class
                    || (int) ($request->payload['context']['review_id'] ?? 0) !== (int) $this->review->getId()) {
                    throw new ValidationException('Invalid review request.');
                }
                new ApproverSelfAssignService()->ensureCanDecide($request, $this->actor);
                $request->requireApproverRow($this->actor);
                $this->assign($item, $projectId, $confirmRecord);
                $this->decide($request, $message, $item);

                return $message->refresh();
            });
        });
    }

    private function assign(SignalReviewItem $item, ?int $projectId, bool $confirmRecord): void
    {
        $hasRecord = $item->suggested_id && $item->suggested_type !== 'project';
        if ($confirmRecord ? (! $hasRecord || $projectId !== null) : $projectId === null) {
            throw new ValidationException('Select an existing project or confirm the proposed record.');
        }
        $type = $confirmRecord ? $item->suggested_type : 'project';
        $id = $projectId ?? $item->suggested_id;
        if ($this->review->ballot_locked
            && ($item->destination_type !== $type || (int) $item->destination_id !== (int) $id)) {
            throw new ValidationException('A vote has already been recorded for these assignments.');
        }
        $item->destination_type = $type;
        $item->destination_id = $id;
        $this->destination($item);
        $item->saveOrFail();
    }

    private function decide(ApprovalRequest $request, Message $message, SignalReviewItem $item): void
    {
        // A multi-step or quorum policy votes on a frozen set of assignments. No delivery before quorum.
        $single = ! $this->review->ballot_locked && $request->requiredApprovalsAtCurrentStep() === 1
            && $request->nextLiveStep() === null;
        if ($this->review->items()->whereNull('destination_id')->exists()) {
            if ($single) {
                $this->deliver($item, $message);
            }
            $this->updateProjection($message);

            return;
        }

        $this->review->ballot_locked = true;
        $this->review->saveOrFail();
        $result = new ApproveAction(
            request: $request,
            approver: $this->actor,
            resolveItems: function () use ($message): void {
                foreach ($this->review->items()->whereNull('resolved_at')->get() as $pending) {
                    $this->deliver($pending, $message);
                }
                $this->review->status = 'resolved';
                $this->review->saveOrFail();
                $this->updateProjection($message);
            },
        )->execute();
        if ($result->handlerError() !== null) {
            throw new ValidationException('Could not settle the signal review.');
        }
        // Social writes survive a rollback on Intelligence. Publish a pending ballot only after the vote succeeds.
        if ($this->review->status === 'open') {
            $this->updateProjection($message);
        }
    }

    private function updateProjection(Message $message): void
    {
        $approval = $message->message['approval'];
        $approval['context'] = $this->review->projection();
        $message->addMessage(['approval' => $approval]);
    }

    private function destination(SignalReviewItem $item): RoutingCandidate
    {
        $app = $this->review->app;
        $company = $this->review->company;
        $id = $item->destination_id;

        return match ($item->destination_type) {
            'project' => RoutingCandidate::forProject(Project::query()->fromApp($app)->fromCompany($company)
                ->notDeleted()->whereIn('status', ProjectStatusEnum::openStatusValues())
                ->whereNull('metadata->orchestrator_inbox')
                ->where('id', '!=', (int) ($this->review->receiver()->configuration['inbox_project_id'] ?? 0))
                ->findOrFail($id)),
            'deal' => RoutingCandidate::forDeal(Deal::getByIdFromCompanyApp($id, $company, $app)),
            'lead' => RoutingCandidate::forLead(Lead::getByIdFromCompanyApp($id, $company, $app)),
            'organization' => RoutingCandidate::forOrganization(Organization::getByIdFromCompanyApp($id, $company, $app)),
            default => throw new ValidationException('Unknown destination.'),
        };
    }

    private function deliver(SignalReviewItem $item, Message $message): void
    {
        $target = $this->destination($item);
        $parent = $this->review->signal();
        $signal = $item->signal($parent);
        $receiver = $this->review->receiver();
        $file = $this->review->reviewAttachment();
        if ($file && ! $message->files()->whereKey($file->getId())->exists()) {
            throw new ValidationException('Review attachment is unavailable.');
        }
        if ($project = $target->project()) {
            $target->assertProjectChannel();
            $messageId = new ProjectRoutingApprovalHandler()->ingest(
                $project,
                $signal->kind,
                $signal->content,
                $file,
                $file ? $signal->digest($file) : null,
                'signal-review-' . $this->review->identity . '-' . $item->getId() . '-' . $target->id(),
            )->getId();
        } else {
            $delivery = new DeliverSignalToRecordAction(
                $target,
                $signal,
                new StoreSignalFileAction($parent, $receiver, $file),
            )->execute();
            $successful = [SignalDeliveryStatusEnum::DELIVERED, SignalDeliveryStatusEnum::DUPLICATE];
            if (! in_array($delivery->status, $successful, true)) {
                throw new ValidationException('Record delivery unavailable. The item remains held.');
            }
            $messageId = $delivery->messageId;
        }
        $item->message_id = $messageId;
        $item->reviewer_id = $this->actor->getId();
        $item->status = Status::RESOLVED;
        $item->resolved_at = now();
        $item->saveOrFail();
        new RecordSignalEventAction($receiver)->execute(
            'resolved',
            $signal,
            review: $this->review,
            target: $target,
            messageId: $messageId,
        );
    }
}
