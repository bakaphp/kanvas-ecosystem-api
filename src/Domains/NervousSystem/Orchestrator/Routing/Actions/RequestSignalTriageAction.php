<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Intelligence\Agents\Actions\RequestAgentApprovalAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Orchestrator\Actions\EnsureCompanyOrchestratorAgentAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Approval\SignalReviewApprovalHandler as Handler;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Jobs\RetrySignalTriageJob;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Notifications\SignalTriageRecoveryFailedNotification;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\RequestMessageApprovalAction;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Models\ReceiverWebhook;
use RuntimeException;
use Throwable;

final readonly class RequestSignalTriageAction
{
    private const array DELAYS = [1, 5, 15, 60, 240];

    public function __construct(private ReceiverWebhook $receiver)
    {
    }

    private function identity(InboundSignal $signal): array
    {
        $identity = [
            'apps_id' => (int) $this->receiver->apps_id,
            'companies_id' => (int) $this->receiver->companies_id,
            'receiver_id' => $this->receiver->getId(),
            'source' => $signal->source->value,
            'parent_external_id' => $signal->externalId,
        ];
        $fingerprint = $signal->externalId === '' ? [$signal->kind, $signal->content, $signal->occurredAt] : [];

        $key = hash('sha256', json_encode([$identity, $fingerprint], JSON_THROW_ON_ERROR));

        return ['idempotency_key' => $key] + $identity;
    }

    public function existing(InboundSignal $signal): ?SignalReview
    {
        return SignalReview::query()->fromApp($this->receiver->app)->fromCompany($this->receiver->company)
            ->notDeleted()->where($this->identity($signal))->first();
    }

    /** @param list<array{InboundSignal, RoutingDecision}> $held */
    public function execute(InboundSignal $signal, array $held, StoreSignalFileAction $archive): array
    {
        // Commit the entire holding set before touching Social or the approval connection.
        $review = DB::connection('intelligence')->transaction(function () use ($signal, $held): SignalReview {
            $review = SignalReview::query()->firstOrCreate($this->identity($signal), [
                'original_signal' => (array) $signal,
            ]);
            if ($review->wasRecentlyCreated) {
                foreach ($held as [$segment, $decision]) {
                    $project = $decision->project();
                    $review->items()->create([
                        'apps_id' => $review->apps_id,
                        'companies_id' => $review->companies_id,
                        'external_id' => $segment->externalId,
                        'parent_external_id' => $signal->externalId,
                        'segment_index' => $segment->metadata['segment_index'] ?? 0,
                        'content' => $segment->content,
                        'title' => $segment->title,
                        'ingest_type' => $segment->kind->value,
                        'suggested_project_id' => $project?->getId(),
                        'record_type' => $project === null ? $decision->target?->type->value : null,
                        'record_id' => $project === null ? $decision->target?->id() : null,
                        'suggested_name' => $decision->target?->label(),
                        'confidence' => $decision->confidence,
                        'reason_code' => RecordSignalEventAction::reason($decision->reason),
                        'status' => Status::ESCALATION_PENDING,
                    ]);
                }
            }

            return $review;
        });

        return $this->resume($review, archive: $archive);
    }

    public function resume(SignalReview $review, ?int $attempt = null, ?StoreSignalFileAction $archive = null): array
    {
        return $review->claimed(function (SignalReview $review) use ($attempt, $archive): array {
            if ((int) $review->receiver_id !== $this->receiver->getId()
                || (int) $review->apps_id !== (int) $this->receiver->apps_id
                || (int) $review->companies_id !== (int) $this->receiver->companies_id) {
                throw new RuntimeException('Review does not belong to this receiver.');
            }
            if ($review->state === 'escalation_failed' && ! $review->owner_notified) {
                $this->notifyOwner($review);
            }
            $staleRetry = $attempt !== null && ($review->state !== 'escalation_pending'
                || $attempt !== $review->attempt_count + 1);
            if ($review->state === 'resolved' || $staleRetry) {
                return ['status' => $review->state, 'review_id' => $review->getId()];
            }
            $events = new RecordSignalEventAction($this->receiver);
            $signal = $review->signal();
            $items = $review->items()->whereNotIn('status', Status::TERMINAL)->get();
            foreach ($items as $item) {
                if ($item->status === Status::ESCALATION_PENDING) {
                    $item->transition($item->reviewStatus());
                }
            }

            try {
                $message = $this->request($review, $archive ?? new StoreSignalFileAction(
                    $signal,
                    $this->receiver,
                    $review->filesystem_id,
                ));
            } catch (Throwable $e) {
                report($e);
                $message = null;
            }
            $review->attempt_count = $attempt ?? $review->attempt_count;
            if ($message === null) {
                foreach ($items as $item) {
                    $item->transition(Status::ESCALATION_PENDING);
                }

                return $this->pending($review, $events);
            }

            $alreadyPending = $review->state === 'pending';
            $review->state = 'pending';
            $review->next_retry_at = null;
            $review->saveOrFail();
            if (! $alreadyPending) {
                foreach ($items as $item) {
                    $events->execute(
                        $item->reviewStatus()->value,
                        $review->signal($item),
                        $item->reason_code,
                        $review,
                        confidence: $item->confidence,
                    );
                }
            }
            $first = $items->first();
            $status = $items->count() === 1 ? $first->reviewStatus()->value : 'triage';

            return [
                'status' => $status,
                'outcome' => $status,
                'review_id' => $review->getId(),
                'approval_message_id' => $message->getId(),
                'suggested_project_id' => $items->count() === 1 ? $first->suggested_project_id : null,
            ];
        });
    }

    private function request(SignalReview $review, StoreSignalFileAction $archive): ?Message
    {
        $receiver = $this->receiver;
        $slug = 'signal-review-' . $review->idempotency_key;
        [$inbox, $channel, $author] = $this->infrastructure();
        if (! $channel || ! $author) {
            new EnsureCompanyOrchestratorAgentAction($receiver->app, $receiver->company)->recover($receiver);
            [$inbox, $channel, $author] = $this->infrastructure();
        }
        if (! $channel || ! $author) {
            return null;
        }

        $message = Message::query()->fromApp($receiver->app)->fromCompany($receiver->company)
            ->notDeleted()->where('slug', $slug)->first();
        if ($message === null) {
            $message = new RequestAgentApprovalAction(
                channel: $channel,
                author: $author,
                content: $this->prompt($review, $author->getAppProfile($receiver->app)->displayname),
                kind: Handler::KIND,
                handler: Handler::class,
                context: $review->projection(),
                verb: 'orchestrator-approval',
                entity: $inbox,
                slug: $slug,
            )->execute();
            $request = $review->pendingRequest($message);
        } else {
            $request = $review->pendingRequest($message);
            if (! $message->channels()->whereKey($channel->getId())->exists()) {
                $channel->addMessage($message, $author);
            }
            if ($request === null) {
                new RequestMessageApprovalAction(
                    $message,
                    Handler::KIND,
                    Handler::class,
                    $review->projection(),
                )->execute();
                $request = $review->pendingRequest($message);
            }
        }
        if ($request === null) {
            return null;
        }
        $review->approval_message_id = $message->getId();
        $review->approval_request_id = $request->getId();
        $file = $archive->execute();
        $review->filesystem_id = $file?->getId() ?? $review->filesystem_id;
        $review->saveOrFail();
        if ($file && ! $message->files()->whereKey($file->getId())->exists()) {
            $message->addFile($file, $file->name);
        }

        return $message;
    }

    private function prompt(SignalReview $review, string $handle): string
    {
        $lines = ["Reply and mention @{$handle} with a destination, creation request or dismissal reason per topic: "
            . $review->signal()->title];
        foreach ($review->items as $item) {
            $type = $item->suggested_project_id ? 'project' : $item->record_type;
            $proposal = $type ? "{$type}: {$item->suggested_name}" : 'no match';
            $lines[] = sprintf("Topic %d: %s → %s\n%s", $item->segment_index ?: 1, $item->title, $proposal, $item->excerpt());
        }

        return implode("\n\n", $lines);
    }

    public function infrastructure(): array
    {
        $receiver = $this->receiver;
        $inbox = Project::query()->fromApp($receiver->app)->fromCompany($receiver->company)->notDeleted()
            ->find($receiver->configuration['inbox_project_id'] ?? 0);
        $channel = Channel::query()->fromApp($receiver->app)->fromCompany($receiver->company)->notDeleted()
            ->where('entity_id', $inbox?->getId())->where('entity_namespace', Project::class)
            ->find($inbox?->default_channel_id ?? 0);
        $agent = Agent::query()->fromApp($receiver->app)->fromCompany($receiver->company)->notDeleted()
            ->where('id', $inbox?->agent_id)->find($receiver->configuration['orchestrator_agent_id'] ?? 0);

        return [$inbox, $channel, $agent?->user?->is_deleted ? null : $agent?->user];
    }

    private function pending(SignalReview $review, RecordSignalEventAction $events): array
    {
        if ($review->state === 'escalation_pending' && $review->next_retry_at?->isFuture()
            && ! $review->isDirty('attempt_count')) {
            return ['status' => $review->state, 'review_id' => $review->getId()];
        }

        $delay = self::DELAYS[$review->attempt_count] ?? null;
        $previousAttempt = $review->getOriginal('attempt_count');
        $review->state = $delay === null ? 'escalation_failed' : 'escalation_pending';
        $review->next_retry_at = $delay === null ? null : now()->addMinutes($delay);
        $review->saveOrFail();
        if ($delay !== null) {
            $job = new RetrySignalTriageJob(
                $review->apps_id,
                $review->companies_id,
                $review->getId(),
                $review->attempt_count + 1,
            )->delay($review->next_retry_at);
            $review->getConnection()->afterCommit(static function () use ($job, $review, $previousAttempt): void {
                try {
                    dispatch($job);
                } catch (Throwable $e) {
                    // Make the original attempt replayable if the queue rejected the next one.
                    SignalReview::query()->whereKey($review->getId())->where('state', 'escalation_pending')
                        ->where('attempt_count', $job->attempt - 1)
                        ->update(['attempt_count' => $previousAttempt, 'next_retry_at' => null]);

                    throw $e;
                }
            });
        }
        $events->execute(
            $review->state,
            $review->signal(),
            $delay === null ? 'retry_exhausted' : 'inbox_unavailable',
            $review,
        );
        if ($delay === null && ! $review->owner_notified) {
            $this->notifyOwner($review);
        }

        return ['status' => $review->state, 'review_id' => $review->getId()];
    }

    private function notifyOwner(SignalReview $review): void
    {
        $this->receiver->company->user->notify(new SignalTriageRecoveryFailedNotification(
            $this->receiver->company,
            $this->receiver->app,
            $review->getId(),
        ));
        $review->owner_notified = true;
        $review->saveOrFail();
    }
}
