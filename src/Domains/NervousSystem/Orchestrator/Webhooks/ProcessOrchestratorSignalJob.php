<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Webhooks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Kanvas\Intelligence\Agents\Exceptions\StructuredReadCutOffException;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\DeliverSignalToRecordAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\MatchSignalToRecordsAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RecordSignalEventAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveExternalAttendeesAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RouteSignalAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SegmentSignalAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SetMeetingRoutingAction;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingOutcomeEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingTargetTypeEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalDeliveryStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Actions\IngestToProjectAction;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectStatusEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Actions\PostChannelMessageAction;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;
use Symfony\Component\HttpFoundation\HeaderBag;
use Throwable;

/**
 * The company-level orchestrator endpoint: one `ReceiverWebhook` per company (NOT bound to a project)
 * receives unlabeled signals — meeting transcripts, emails, CRM events, … — and routes each to the
 * record that owns it. The receiver's `configuration.signal_source` selects the adapter, and
 * `configuration.destinations` which levels it routes to (`deal`, `lead`, `organization`, `project`;
 * default projects only). A receiver the meeting-notes integration switched on routes to every level,
 * so a level added later reaches it without the integration being saved again. The routing cascade
 * (`RouteSignalAction`) decides forward / approval / triage / drop. A project forward reuses
 * `IngestToProjectAction` (which dedups and wakes the PM); a deal, lead or organization forward is
 * `DeliverSignalToRecordAction`. Every outcome is recorded in the ledger.
 *
 * Contrast with `ProcessProjectWebhookJob`, which is bound to ONE project via `configuration.project_id`.
 */
#[WorkflowAction(name: 'Orchestrator Signal Ingest')]
class ProcessOrchestratorSignalJob extends ProcessWebhookJob
{
    /** Receiver configuration key: the levels this receiver routes to. */
    public const string DESTINATIONS = 'destinations';

    /** The whole signal's file, shared by every message it is routed to — segments included. */
    private StoreSignalFileAction $archive;

    #[Override]
    public static function authenticateRequest(Request $request, ReceiverWebhook $receiver): bool
    {
        $configured = self::configuredSource((array) ($receiver->configuration ?? []));
        $source = SignalSourceEnum::forHeaders($request->headers, $configured);

        // A receiver with no valid source is reported by execute(), not refused here.
        return $source === null || $source->adapter()->authenticate($request, $receiver->company);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function execute(): array
    {
        $payload = $this->webhookRequest->payload ?? [];
        /** @var array<string, mixed> $config */
        $config = $this->receiver->configuration ?? [];

        $configured = self::configuredSource($config);
        if ($configured === null) {
            return ['status' => 'error', 'reason' => 'receiver has no valid signal_source'];
        }

        $headers = new HeaderBag((array) ($this->webhookRequest->headers ?? []));
        $source = SignalSourceEnum::forHeaders($headers, $configured);

        $signal = SignalSourceEnum::parseWithFallback($payload, $source, $this->receiver->company);
        $events = new RecordSignalEventAction($this->receiver);
        if ($signal === null) {
            $events->execute('ignored', reason: $source === SignalSourceEnum::SENTRY && $payload !== [] ? 'source_filtered' : 'empty_content', source: $source);

            return ['status' => 'ignored', 'reason' => 'empty content'];
        }

        $triage = new RequestSignalTriageAction($this->receiver);
        $existing = $triage->existing($signal);
        if ($existing !== null) {
            return $triage->resume($existing);
        }
        $this->archive = new StoreSignalFileAction($signal, $this->receiver);
        $candidates = $this->candidateProjects($config);
        $records = $this->matchRecords($signal, $config);
        $segments = [$signal];
        if ($records === [] && count($candidates) > 1 && $signal->kind->coversSeveralTopics()) {
            try {
                $segments = new SegmentSignalAction($signal, $this->receiver->app)->execute();
            } catch (StructuredReadCutOffException $e) {
                $events->execute('segmentation_cut_off', $signal, $e->reasonCode);
            } catch (Throwable $e) {
                report($e);
                $events->execute('segmentation_cut_off', $signal, 'segmentation_failed');
            }
        }

        return $this->fanOut(
            $signal,
            $segments,
            $candidates,
            $records,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function configuredSource(array $config): ?SignalSourceEnum
    {
        return SignalSourceEnum::tryFrom((string) ($config['signal_source'] ?? $config['type'] ?? ''));
    }

    /**
     * The deals, leads and organizations an outside attendee belongs to, when the receiver routes to them.
     *
     * @param array<string, mixed> $config
     *
     * @return list<RoutingCandidate>
     */
    private function matchRecords(InboundSignal $signal, array $config): array
    {
        $types = $this->recordTypes($config);
        if ($types === []) {
            return [];
        }

        $external = new ResolveExternalAttendeesAction($this->receiver->app, $this->receiver->company, array_values(array_map('strval', (array) ($config['internal_domains'] ?? []))))->execute($signal);

        return new MatchSignalToRecordsAction(
            $this->receiver->app,
            $this->receiver->company,
            $external,
            $types
        )->execute();
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<RoutingTargetTypeEnum>
     */
    private function recordTypes(array $config): array
    {
        $types = ! empty($config[SetMeetingRoutingAction::SET_BY_INTEGRATION])
            ? RoutingTargetTypeEnum::cases()
            : array_map(
                static fn (mixed $type): ?RoutingTargetTypeEnum => RoutingTargetTypeEnum::tryFrom((string) $type),
                (array) ($config[self::DESTINATIONS] ?? [RoutingTargetTypeEnum::PROJECT->value])
            );

        return array_values(array_filter(
            $types,
            static fn (?RoutingTargetTypeEnum $type): bool => $type !== null && $type !== RoutingTargetTypeEnum::PROJECT
        ));
    }

    /**
     * @param list<Project> $candidates
     * @param list<RoutingCandidate> $records
     */
    private function decide(InboundSignal $signal, array $candidates, array $records = []): RoutingDecision
    {
        $decision = new RouteSignalAction($signal, $this->receiver->app)->execute($candidates, $records);

        if ($signal->kind === ProjectIngestTypeEnum::ERROR_REPORT && $decision->outcome === RoutingOutcomeEnum::DROP) {
            return RoutingDecision::triage($decision->confidence, $decision->reason);
        }

        return $decision;
    }

    /**
     * @param list<InboundSignal> $segments
     * @param list<Project> $candidates
     * @param list<RoutingCandidate> $records
     */
    private function fanOut(
        InboundSignal $original,
        array $segments,
        array $candidates,
        array $records,
    ): array {
        $groups = $held = $results = [];
        $events = new RecordSignalEventAction($this->receiver);
        foreach ($segments as $segment) {
            try {
                $decision = $this->decide($segment, $candidates, $records);
            } catch (Throwable $e) {
                report($e);
                $decision = RoutingDecision::triage(0, 'classification_failed');
            }
            if ($decision->outcome === RoutingOutcomeEnum::FORWARD && $decision->target !== null) {
                $groups[$decision->target->key()][] = [$segment, $decision];
            } else {
                $held[] = [$segment, $decision];
            }
        }

        foreach ($groups as $group) {
            try {
                $result = $this->forwardGroup($group);
            } catch (Throwable $e) {
                report($e);
                $result = ['status' => 'failed'];
            }
            if (! in_array($result['status'], ['routed', 'duplicate'], true)) {
                foreach ($group as [$segment, $decision]) {
                    $reason = match (true) {
                        $decision->project() !== null => 'ingest_failed',
                        $result['status'] === SignalDeliveryStatusEnum::NO_AGENT->value => 'no_agent',
                        default => 'delivery_failed',
                    };
                    $held[] = [$segment, RoutingDecision::triage($decision->confidence, $reason, $decision->target)];
                }

                continue;
            }
            $duplicate = $result['status'] === 'duplicate';
            foreach ($group as [$segment, $decision]) {
                $result['segment_messages'][$segment->externalId] = $result['message_id'];
                $events->execute(
                    'routed',
                    $segment,
                    reason: $duplicate ? 'duplicate' : null,
                    destination: $decision->target,
                    confidence: $decision->confidence,
                    duplicate: $duplicate,
                );
            }
            $results[] = $result;
        }
        if ($held !== []) {
            $results[] = new RequestSignalTriageAction($this->receiver)->execute($original, $held, $this->archive);
        }

        return count($segments) === 1 ? $results[0] : [
            'status' => 'fan_out',
            'segments' => count($segments),
            'projects' => count($groups),
            'results' => $results,
        ];
    }

    /**
     * Forward one project's segment(s). A single segment forwards as-is; several are merged under their
     * titles into one ingest so the PM is woken once with all of its relevant topics.
     *
     * @param list<array{0: InboundSignal, 1: RoutingDecision}> $group
     *
     * @return array<string, mixed>
     */
    private function forwardGroup(array $group): array
    {
        [$firstSegment, $decision] = $group[0];

        if (count($group) === 1) {
            return $this->forward($firstSegment, $decision);
        }

        $parts = [];
        foreach ($group as [$segment]) {
            $parts[] = "## {$segment->title}\n{$segment->content}";
        }

        return $this->forward($firstSegment->withContent(implode("\n\n", $parts)), $decision);
    }

    /**
     * The company's open projects — the routing candidate set. The orchestrator's own Inbox project
     * (if configured) is never a routing target.
     *
     * @param array<string, mixed> $config
     *
     * @return list<Project>
     */
    private function candidateProjects(array $config): array
    {
        $inboxId = (int) ($config['inbox_project_id'] ?? 0);

        return Project::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->notDeleted()
            ->whereIn('status', ProjectStatusEnum::openStatusValues())
            ->where(fn (Builder $query) => $query->whereNull('metadata->orchestrator_inbox')
                ->orWhere('metadata->orchestrator_inbox', false))
            ->when(
                $inboxId > 0,
                fn (Builder $query): Builder => $query->where('id', '!=', $inboxId),
            )
            ->get()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function forward(InboundSignal $signal, RoutingDecision $decision): array
    {
        $project = $decision->project();
        if ($project === null) {
            return $this->deliverToRecord($signal, $decision);
        }

        $file = $this->archive->execute();

        $ingest = new IngestToProjectAction(
            project: $project,
            type: $signal->kind,
            content: $signal->content,
            body: $file !== null ? $signal->digest($file) : null,
            storedFiles: $file !== null ? [$file] : [],
        );
        $message = $ingest->execute();

        $this->feedToInbox($signal, $ingest->wasDuplicate()
            ? sprintf('already on %s (#%d) — duplicate', $project->title, $project->getId())
            : sprintf('routed to %s (#%d)', $project->title, $project->getId()));

        return [
            'status' => $ingest->wasDuplicate() ? 'duplicate' : 'routed',
            'outcome' => RoutingOutcomeEnum::FORWARD->value,
            'reason' => $decision->reason,
            'project_id' => $project->getId(),
            'message_id' => $message->getId(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliverToRecord(InboundSignal $signal, RoutingDecision $decision): array
    {
        /** @var RoutingCandidate $target */
        $target = $decision->target;

        $delivery = new DeliverSignalToRecordAction($target, $signal, $this->archive)->execute();

        if ($delivery->status === SignalDeliveryStatusEnum::DELIVERED) {
            $this->feedToInbox($signal, $target->key());
        }

        return [
            'status' => $delivery->status->value,
            'outcome' => RoutingOutcomeEnum::FORWARD->value,
            'reason' => $decision->reason,
            'target' => $target->key(),
            $target->type->value . '_id' => $target->id(),
            'agent_id' => $delivery->agent?->getId(),
            'message_id' => $delivery->messageId,
            'delivery_reason' => $delivery->reason,
        ];
    }

    /**
     * Post a one-line entry to the Inbox channel so the Inbox project reads as a human-visible feed of
     * every processed signal (routed / duplicate), mirroring the receiver logs. Approval/triage already
     * land their own message in the Inbox, so they don't get a duplicate feed line. Non-locked, from the
     * orchestrator user, workflow suppressed (it's a log line, not work). No-ops when the Inbox isn't
     * provisioned — the ledger still has the full record.
     */
    private function feedToInbox(InboundSignal $signal, string $outcome): void
    {
        try {
            [$inbox, $channel, $author] = new RequestSignalTriageAction($this->receiver)->infrastructure();
            if ($channel === null || $author === null) {
                return;
            }

            new PostChannelMessageAction(
                channel: $channel,
                author: $author,
                verb: 'orchestrator-signal-log',
                content: sprintf('📥 "%s" → %s', $signal->title, $outcome),
                extraPayload: ['from_ia' => true],
                runWorkflow: false,
                entity: $inbox,
                messageTypeName: 'orchestrator-signal-log',
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
