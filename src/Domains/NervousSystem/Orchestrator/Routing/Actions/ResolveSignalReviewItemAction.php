<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Closure;
use Illuminate\Support\Facades\DB;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Approvals\Services\ApproverSelfAssignService;
use Kanvas\Approvals\Services\CompanyAuthorityService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use Kanvas\NervousSystem\Orchestrator\Routing\Services\SignalReviewQueue;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Project\Actions\IngestToProjectAction;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Kanvas\Users\Models\Users;
use Throwable;

final readonly class ResolveSignalReviewItemAction
{
    public function __construct(private Message $message, private Users $reviewer)
    {
    }

    public function canReview(SignalReview $review): bool
    {
        $request = $this->routingRequest($review);

        return $request->liveApproverRow($this->reviewer) !== null
            || ($request->policy?->allow_authority_override === true && $request->company !== null
                && CompanyAuthorityService::authorityOf($request->company, $this->reviewer) !== null);
    }

    private function routingRequest(SignalReview $review): ApprovalRequest
    {
        $request = $review->pendingRequest($this->message);
        if (! $request || $review->state !== 'pending' || (int) $review->approval_request_id !== $request->getId()
            || $request->requiredApprovalsAtCurrentStep() !== 1 || $request->nextLiveStep() !== null) {
            throw new ValidationException('A valid single-step routing approval is required.');
        }

        return $request;
    }

    public function execute(
        string $externalId,
        ?int $projectId = null,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $dismissReason = null,
        ?Closure $create = null,
    ): Message {
        if ($projectId !== null && ($targetType !== null || $targetId !== null)) {
            throw new ValidationException('Specify only one destination.');
        }
        if ($projectId !== null) {
            $targetType = 'project';
            $targetId = $projectId;
        }
        if (($targetType === null) !== ($targetId === null && $create === null)
            || ($targetId !== null && $create !== null)
            || ($dismissReason !== null && ($targetType !== null || trim($dismissReason) === ''))) {
            throw new ValidationException('Specify a destination or a nonempty dismissal reason.');
        }
        $review = SignalReview::forMessage($this->message);
        $resolve = function (SignalReviewItem $item) use ($review, $targetType, $targetId, $dismissReason, $create): void {
            if ($dismissReason !== null) {
                self::dismiss(
                    $item,
                    $this->reviewer->getId(),
                    $dismissReason,
                    $review,
                );

                return;
            }
            $this->deliver(
                $review,
                $item,
                $targetType ?? ($item->suggested_project_id ? 'project' : $item->record_type),
                $create ? $create() : ($targetId ?? $item->suggested_project_id ?? $item->record_id),
            );
        };

        return $review->claimed(function (SignalReview $review) use ($externalId, $resolve): Message {
            $message = $this->message->refresh();
            if ($review->state === 'resolved' && $review->items()->where('external_id', $externalId)
                ->where('resolver_id', $this->reviewer->getId())->exists()) {
                return $message;
            }
            $request = $this->routingRequest($review);
            new ApproverSelfAssignService()->ensureCanDecide($request, $this->reviewer);
            $request->requireApproverRow($this->reviewer);

            try {
                $review->getConnection()->transaction(function () use ($review, $externalId, $resolve): void {
                    $item = $review->items()->where('external_id', $externalId)->lockForUpdate()->firstOrFail();
                    if (in_array($item->status, Status::TERMINAL, true)) {
                        return;
                    }
                    SignalReviewQueue::defer(
                        fn () => DB::connection('crm')->transaction(
                            fn () => DB::connection('social')->transaction(fn () => $resolve($item)),
                        ),
                    );
                });
            } catch (Throwable $e) {
                $review->items()->where('external_id', $externalId)->whereNotIn('status', Status::TERMINAL)
                    ->update(['status' => Status::FAILED->value]);
                $this->projectStatus($review);

                throw $e;
            }
            SignalReviewQueue::defer(function () use ($review, $request): void {
                $this->projectStatus($review);
                if ($review->items()->whereNotIn('status', Status::TERMINAL)->exists()) {
                    return;
                }
                $error = new ApproveAction($request, $this->reviewer)->execute()->handlerError();
                if ($error !== null) {
                    throw new ValidationException($error);
                }
            });

            return $message->refresh();
        });
    }

    public static function dismiss(
        SignalReviewItem $item,
        int $resolverId,
        string $reason,
        SignalReview $review
    ): void {
        $item->dismissal_reason = trim($reason);
        $item->resolver_id = $resolverId;
        $item->resolved_at = now();
        $item->transition(Status::DISMISSED);
        new RecordSignalEventAction($review->receiver())->execute(
            'dismissed',
            $review->signal($item),
            'human_dismissed',
            $review,
        );
    }

    private function projectStatus(SignalReview $review): void
    {
        MessageApproval::updateContext($this->message, $review->projection());
    }

    private function deliver(
        SignalReview $review,
        SignalReviewItem $item,
        ?string $type,
        ?int $id,
    ): void {
        $receiver = $review->receiver();
        $signal = $review->signal($item);
        $archive = new StoreSignalFileAction($review->signal(), $receiver, $review->filesystem_id);
        if (! $id) {
            throw new ValidationException('Select a destination.');
        }
        $wake = ! $review->items()->where('destination_type', $type)->where('destination_id', $id)
            ->where('status', Status::RESOLVED)->exists();
        if ($type === 'project') {
            $project = Project::query()->fromApp($review->apps_id)->fromCompany($review->companies_id)->notDeleted()
                ->where('id', '!=', $receiver->configuration['inbox_project_id'] ?? 0)->findOrFail($id);
            $target = RoutingCandidate::forProject($project);
            $file = $archive->execute();
            $messageId = self::ingest(
                $project,
                $signal->kind,
                $item->content,
                $file,
                $file ? $signal->digest($file) : null,
                $wake,
            )->getId();
        } else {
            $lookup = static fn (string $model) => $model::query()
                ->fromApp($review->apps_id)->fromCompany($review->companies_id)
                ->notDeleted()->findOrFail($id);
            $target = match ($type) {
                'person' => RoutingCandidate::forPerson($lookup(People::class)),
                'deal' => RoutingCandidate::forDeal($lookup(Deal::class)),
                'lead' => RoutingCandidate::forLead($lookup(Lead::class)),
                'organization' => RoutingCandidate::forOrganization($lookup(Organization::class)),
                default => throw new ValidationException('Select a valid destination.'),
            };
            $delivery = new DeliverSignalToRecordAction($target, $signal, $archive)->execute($wake);
            if (! $delivery->status->reachedRecord()) {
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
        $line = sprintf(
            'Topic %d → %s: %s: %s',
            $item->segment_index ?: 1,
            $type,
            $target->label(),
            $delivery->status->value ?? 'delivered',
        );
        $this->message->addMessage(['content' => $this->message->contentText() . "\n" . $line]);
        new RecordSignalEventAction($receiver)->execute(
            'resolved',
            $signal,
            'human_confirmed',
            $review,
            $target,
            $item->confidence,
        );
    }

    public static function ingest(
        Project $project,
        ProjectIngestTypeEnum $type,
        string $content,
        ?Filesystem $file,
        ?string $body,
        bool $wake = true,
    ): Message {
        return new IngestToProjectAction(
            project: $project,
            type: $type,
            content: $content,
            wakeAgent: $wake,
            body: $file !== null ? $body : null,
            storedFiles: $file !== null ? [$file] : [],
        )->execute();
    }
}
