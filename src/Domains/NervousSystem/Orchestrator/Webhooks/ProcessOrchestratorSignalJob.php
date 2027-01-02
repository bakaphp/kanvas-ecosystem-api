<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Webhooks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Kanvas\Intelligence\Agents\Exceptions\StructuredReadCutOffException;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\MatchSignalToRecordsAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RecordSignalEventAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveExternalAttendeesAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RouteSignalAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SegmentSignalAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SetMeetingRoutingAction;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingDecision;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\RoutingTargetTypeEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\Actions\StoreSignalFileAction;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectStatusEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;
use Symfony\Component\HttpFoundation\HeaderBag;
use Throwable;

/**
 * Company receivers hold every source in one review. Matching and classification only suggest
 * destinations; ResolveSignalReviewItemAction delivers each topic after approval.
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
            $filtered = $source === SignalSourceEnum::SENTRY && $payload !== [];
            $events->execute(
                'ignored',
                reason: $filtered ? 'source_filtered' : 'empty_content',
                source: $source,
            );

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
        if ($signal->kind->coversSeveralTopics()) {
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

        $external = new ResolveExternalAttendeesAction(
            $this->receiver->app,
            $this->receiver->company,
            array_values(array_map('strval', (array) ($config['internal_domains'] ?? []))),
        )->execute($signal);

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
    private function fanOut(
        InboundSignal $original,
        array $segments,
        array $candidates,
        array $records,
    ): array {
        $held = [];
        $chunked = mb_strlen($original->content) > SegmentSignalAction::CONTENT_CHAR_CAP;
        foreach ($segments as $segment) {
            try {
                $decision = new RouteSignalAction($segment, $this->receiver->app)->execute($candidates, $records);
            } catch (Throwable $e) {
                report($e);
                $decision = RoutingDecision::triage(0, 'classification_failed');
            }
            $key = $chunked ? $decision->target?->key() : null;
            if ($key === null) {
                $held[] = [$segment, $decision];
            } elseif (isset($held[$key])) {
                [$first, $prior] = $held[$key];
                $held[$key] = [
                    $first->withContent($first->content . "\n\n" . $segment->title . "\n" . $segment->content),
                    $prior->confidence <= $decision->confidence ? $prior : $decision,
                ];
            } else {
                $held[$key] = [$segment, $decision];
            }
        }

        $result = new RequestSignalTriageAction($this->receiver)->execute($original, array_values($held), $this->archive);

        return count($held) === 1 ? $result : [
            'status' => 'fan_out',
            'segments' => count($held),
            'projects' => 0,
            'results' => [$result],
        ];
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
            ->fromCompany($this->receiver->companies_id)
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
}
