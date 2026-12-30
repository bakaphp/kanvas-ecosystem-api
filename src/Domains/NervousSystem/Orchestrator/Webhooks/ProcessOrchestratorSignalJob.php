<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Webhooks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Kanvas\Intelligence\Agents\Exceptions\StructuredReadCutOffException;
use Kanvas\Intelligence\Agents\Models\Agent;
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
use Kanvas\NervousSystem\Project\Enums\ProjectStatusEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Actions\PostChannelMessageAction;
use Kanvas\Users\Models\Users;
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
 * (`RouteSignalAction`) decides forward / approval / triage. A project forward reuses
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
    private ?StoreSignalFileAction $archive = null;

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
        if ($signal === null) {
            new RecordSignalEventAction($this->receiver)->execute('ignored', $source, 'empty_or_filtered');

            return ['status' => 'ignored', 'reason' => 'empty_or_filtered'];
        }

        $this->archive = new StoreSignalFileAction($signal, $this->receiver);

        $existing = new RequestSignalTriageAction($this->receiver)->existing($signal);
        if ($existing !== null) {
            return $existing;
        }

        $candidates = $this->candidateProjects($config);
        $records = $this->matchRecords($signal, $config);

        // A meeting with a customer is about that customer as a whole, and one with a single project
        // (or none) has nothing to fan out across — route the signal whole.
        if ($records !== [] || count($candidates) <= 1 || ! $signal->kind->coversSeveralTopics()) {
            return $this->route($signal, [$signal], $candidates, $records);
        }

        // Split multi-topic signals so each project receives only its relevant segments.
        try {
            $segments = new SegmentSignalAction($signal, $this->receiver->app)->execute();
        } catch (Throwable $e) {
            new RecordSignalEventAction($this->receiver)->execute(
                'segmentation_cut_off',
                $signal,
                $e instanceof StructuredReadCutOffException ? $e->reasonCode : 'invalid_segments',
            );
            $segments = [$signal];
        }

        return $this->route($signal, $segments, $candidates);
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
     * @param list<InboundSignal> $segments
     * @param list<Project> $candidates
     * @param list<RoutingCandidate> $records
     */
    private function route(
        InboundSignal $parent,
        array $segments,
        array $candidates,
        array $records = [],
    ): array {
        $groups = $held = $results = [];
        foreach ($segments as $segment) {
            try {
                $decision = new RouteSignalAction($segment, $this->receiver->app)->execute($candidates, $records);
            } catch (Throwable) {
                $decision = RoutingDecision::triage(0, 'classification_error');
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
            } catch (Throwable) {
                $result = ['reason' => $group[0][1]->project() ? 'ingest_failed' : 'delivery_failed'];
            }
            foreach ($group as [$segment, $decision]) {
                if (! isset($result['status'])) {
                    $held[] = [$segment, RoutingDecision::triage($decision->confidence, $result['reason'])];

                    continue;
                }
                new RecordSignalEventAction($this->receiver)->execute(
                    'routed',
                    $segment,
                    target: $decision->target,
                    confidence: $decision->confidence,
                    duplicate: $result['status'] === 'duplicate',
                    messageId: $result['message_id'],
                );
                $results[] = ['external_id' => $segment->externalId] + $result;
            }
        }

        if ($held !== []) {
            $review = new RequestSignalTriageAction($this->receiver)->execute($parent, $held, $this->archive);
            array_push($results, ...$review['results']);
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
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return (array) ($this->receiver->configuration ?? []);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function inboxProject(array $config): ?Project
    {
        $inboxId = (int) ($config['inbox_project_id'] ?? 0);
        if ($inboxId <= 0) {
            return null;
        }

        return Project::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->notDeleted()
            ->where('id', $inboxId)
            ->first();
    }

    /**
     * @param array<string, mixed> $config
     */
    private function orchestratorUser(array $config): ?Users
    {
        $agentId = (int) ($config['orchestrator_agent_id'] ?? 0);
        if ($agentId <= 0) {
            return null;
        }

        return Agent::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->notDeleted()
            ->where('id', $agentId)
            ->first()?->user;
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
            ->whereNull('metadata->orchestrator_inbox')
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

        $decision->target->assertProjectChannel();
        $file = $this->archive?->execute();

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

        if ($delivery->status === SignalDeliveryStatusEnum::NO_AGENT) {
            return ['reason' => 'no_agent'];
        }
        if ($delivery->status === SignalDeliveryStatusEnum::FAILED) {
            return ['reason' => 'delivery_failed'];
        }

        $this->feedToInbox($signal, sprintf(
            '%s %s "%s" (#%d) — %s',
            $delivery->status->value,
            $target->type->value,
            $target->label(),
            $target->id(),
            $delivery->reason,
        ));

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
     * every processed signal, mirroring the receiver logs. Approval/triage already
     * land their own message in the Inbox, so they don't get a duplicate feed line. Non-locked, from the
     * orchestrator user, workflow suppressed (it's a log line, not work). No-ops when the Inbox isn't
     * provisioned — the ledger still has the full record.
     */
    private function feedToInbox(InboundSignal $signal, string $outcome): void
    {
        try {
            $config = $this->config();
            $inbox = $this->inboxProject($config);
            $author = $this->orchestratorUser($config);
            $channel = $inbox?->channels()->fromApp($this->receiver->app)->fromCompany($this->receiver->company)
                ->find($inbox->default_channel_id);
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
