<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Actions\RequestAgentApprovalAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Orchestrator\Actions\EnsureCompanyOrchestratorAgentAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\SignalReviewApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Jobs\RetrySignalTriageJob;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReviewItem;
use Kanvas\NervousSystem\Orchestrator\Routing\Notifications\SignalTriageRecoveryFailedNotification;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Throwable;

final class RequestSignalTriageAction
{
    private const array BACKOFF = [1, 5, 15, 60, 240];

    public function __construct(private ReceiverWebhook $receiver)
    {
    }

    private function reviews(): Builder
    {
        return SignalReview::query()->fromApp($this->receiver->app)->fromCompany($this->receiver->company)
            ->notDeleted()->where('receiver_id', $this->receiver->getId());
    }

    private function identity(InboundSignal $parent): string
    {
        return hash('sha256', json_encode([
            $this->receiver->apps_id,
            $this->receiver->companies_id,
            $this->receiver->getId(),
            $parent->source,
            trim($parent->externalId) !== '' ? $parent->externalId : $parent,
        ], JSON_THROW_ON_ERROR));
    }

    public function existing(InboundSignal $parent): ?array
    {
        $id = $this->reviews()->where('identity', $this->identity($parent))->value('id');
        if ($id === null) {
            return null;
        }

        $result = $this->recover($id);

        return count($result['results']) === 1 ? $result['results'][0] : $result;
    }

    /** @param non-empty-list<array{InboundSignal, RoutingDecision}> $held */
    public function execute(InboundSignal $parent, array $held, ?StoreSignalFileAction $archive = null): array
    {
        // Commit the exact work before crossing into Social or the approval connection.
        $review = DB::connection('intelligence')->transaction(function () use ($parent, $held): SignalReview {
            $tenant = ['apps_id' => $this->receiver->apps_id, 'companies_id' => $this->receiver->companies_id];
            $review = $this->reviews()->firstOrCreate(['identity' => $this->identity($parent)], $tenant + [
                'receiver_id' => $this->receiver->getId(),
                'external_id' => $parent->externalId,
                'source' => $parent->source->value,
                'original' => (array) $parent,
            ]);
            if ($review->wasRecentlyCreated) {
                foreach ($held as [$signal, $decision]) {
                    $review->items()->create($tenant + [
                        'external_id' => $signal->externalId,
                        'segment_index' => $signal->metadata['segment_index'] ?? 0,
                        'ingest_type' => $signal->kind->value,
                        'held' => ['title' => $signal->title, 'content' => $signal->content],
                        'suggested_type' => $decision->target?->type->value,
                        'suggested_id' => $decision->target?->id(),
                        'confidence' => $decision->confidence,
                        'reason' => $decision->reasonCode(),
                        'status' => Status::PENDING,
                    ]);
                }
            }

            return $review;
        });

        return $this->recover($review->getId(), archive: $archive);
    }

    public function recover(int $id, ?int $attempt = null, ?StoreSignalFileAction $archive = null): array
    {
        return DB::connection('intelligence')->transaction(function () use ($id, $attempt, $archive): array {
            $review = $this->reviews()->lockForUpdate()->findOrFail($id);
            $staleRetry = $attempt !== null
                && ($review->status !== 'escalation_pending' || $attempt !== $review->attempts + 1);
            if ($review->status === 'resolved' || $staleRetry) {
                return $this->result($review);
            }

            $parent = $review->signal();
            $review->attempts = $attempt ?? $review->attempts;
            $wasOpen = $review->status === 'open';

            try {
                $this->open($review, $archive ?? new StoreSignalFileAction($parent, $this->receiver));
                $review->status = 'open';
                $review->next_retry_at = null;
            } catch (Throwable) {
                $review->status = 'escalation_pending';
                $this->schedule($review, $attempt);
            }
            $review->saveOrFail();

            foreach ($review->items()->get() as $item) {
                if ($item->status === Status::RESOLVED) {
                    continue;
                }
                $item->status = $review->status === 'open' ? $item->requestedStatus() : Status::PENDING;
                $item->saveOrFail();
                if (! $wasOpen || $item->status === Status::PENDING) {
                    new RecordSignalEventAction($this->receiver)->execute(
                        $item->status->value,
                        $item->signal($parent),
                        $item->reason,
                        $review,
                        confidence: $item->confidence,
                    );
                }
            }

            return $this->result($review);
        });
    }

    private function open(SignalReview $review, StoreSignalFileAction $archive): void
    {
        $file = $review->reviewAttachment() ?? $archive->execute();
        $review->filesystem_id = $file?->getId();
        $message = $review->approval_message_id ? Message::query()->fromApp($review->apps_id)
            ->fromCompany($review->companies_id)->notDeleted()->find($review->approval_message_id) : null;
        $request = $message?->pendingApproval(MessageApproval::APPROVAL_TYPE);
        if ($message === null || $request === null
            || ! $message->channels()->fromApp($review->apps_id)->fromCompany($review->companies_id)
                ->where('channels.is_deleted', 0)->exists()) {
            $message = $this->request($review);
            $request = $message->pendingApproval(MessageApproval::APPROVAL_TYPE);
        }
        if ($request === null || ! $message->isLocked() || ! MessageApproval::isPending($message)
            || MessageApproval::handler($message) !== SignalReviewApprovalHandler::class
            || (int) $request->apps_id !== (int) $review->apps_id
            || (int) $request->companies_id !== (int) $review->companies_id
            || (int) ($request->payload['context']['review_id'] ?? 0) !== (int) $review->getId()) {
            throw new ValidationException('Pending approval unavailable.');
        }
        $review->approval_message_id = $message->getId();
        $review->approval_request_id = $request->getId();
        if ($file !== null && ! $message->files()->whereKey($file->getId())->exists()) {
            $message->addFile($file, $file->name);
        }
    }

    private function request(SignalReview $review): Message
    {
        $dependencies = $this->dependencies();
        if ($dependencies === null) {
            new EnsureCompanyOrchestratorAgentAction($this->receiver->app, $this->receiver->company)
                ->repair($this->receiver);
            $this->receiver = $review->receiver();
            $dependencies = $this->dependencies();
        }
        if ($dependencies === null) {
            throw new ValidationException('Inbox unavailable.');
        }

        [$inbox, $channel, $author] = $dependencies;

        return new RequestAgentApprovalAction(
            channel: $channel,
            author: $author,
            content: 'Review signal #' . $review->getId() . ' and assign each item to its destination.',
            kind: SignalReviewApprovalHandler::KIND,
            handler: SignalReviewApprovalHandler::class,
            context: $review->projection(),
            verb: 'orchestrator-approval',
            entity: $inbox,
            correlation: $review->identity,
        )->execute();
    }

    private function dependencies(): ?array
    {
        $config = $this->receiver->configuration;
        $inbox = Project::query()->fromApp($this->receiver->app)->fromCompany($this->receiver->company)
            ->notDeleted()->find((int) ($config['inbox_project_id'] ?? 0));
        $channel = $inbox?->channels()->fromApp($this->receiver->app)->fromCompany($this->receiver->company)
            ->find($inbox->default_channel_id);
        $author = Agent::query()->fromApp($this->receiver->app)->fromCompany($this->receiver->company)
            ->notDeleted()->find((int) ($config['orchestrator_agent_id'] ?? 0))?->user;

        return $channel && $author ? [$inbox, $channel, $author] : null;
    }

    private function schedule(SignalReview $review, ?int $attempt): void
    {
        if ($attempt === null && $review->next_retry_at?->isFuture()) {
            return;
        }
        $delay = self::BACKOFF[$review->attempts] ?? null;
        if ($delay !== null) {
            $review->next_retry_at = now()->addMinutes($delay);
            RetrySignalTriageJob::dispatch(
                $review->apps_id,
                $review->companies_id,
                $review->getId(),
                $review->attempts + 1,
            )->delay($review->next_retry_at);

            return;
        }

        $review->next_retry_at = null;
        if ($review->owner_notified_at === null) {
            new RecordSignalEventAction($this->receiver)->execute(
                'escalation_failed',
                $review->signal(),
                'inbox_unavailable',
                $review,
            );
            $review->company->user->notify(new SignalTriageRecoveryFailedNotification($review));
            $review->owner_notified_at = now();
        }
    }

    private function result(SignalReview $review): array
    {
        $results = $review->items()->get()->map(fn (SignalReviewItem $item): array => [
            'status' => $item->status === Status::RESOLVED ? 'duplicate' : $item->status->value,
            'outcome' => $item->requestedStatus()->value,
            'reason' => $item->reason,
            'external_id' => $item->external_id,
            'review_id' => $review->getId(),
            'message_id' => $item->message_id,
            'approval_message_id' => $item->status->actionable() ? $review->approval_message_id : null,
            'suggested_project_id' => $item->suggestedProjectId(),
        ])->all();

        return ['status' => 'fan_out', 'segments' => count($results), 'results' => $results];
    }
}
