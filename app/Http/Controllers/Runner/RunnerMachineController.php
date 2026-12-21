<?php

declare(strict_types=1);

namespace App\Http\Controllers\Runner;

use App\Http\Controllers\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Broadcast;
use Kanvas\Connectors\OpenCode\Services\CodingRuntimeReadinessService;
use Kanvas\Connectors\OpenCode\Services\CodingWorkspaceService;
use Kanvas\Connectors\OpenCode\Services\HostRuntimeArtifactsService;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbPushedHarnessEventsAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Runner\Actions\RecordRunnerCheckInAction;
use Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject\RuntimeArtifact;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerSubscriptionService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Everything an enrolled kanvas-agent calls. Not the receiver controller: that logs every call's
 * headers and body, and here they carry the machine token and command output.
 */
class RunnerMachineController extends BaseController
{
    private const int HEARTBEAT_SECONDS = 30;

    public function hello(Request $request): JsonResponse
    {
        $input = $request->validate([
            'hostname' => ['nullable', 'string', 'max:255'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'capabilities' => ['nullable', 'array'],
            'workspace_root' => ['nullable', 'string', 'max:255', 'starts_with:/', 'not_regex:#(^|/)\.\.(/|$)#'],
        ]);

        $machine = new RecordRunnerCheckInAction(
            machine: $this->machine($request),
            hostname: $input['hostname'] ?? null,
            agentVersion: $input['agent_version'] ?? null,
            capabilities: $input['capabilities'] ?? null,
            workspaceRoot: $input['workspace_root'] ?? null,
        )->execute();

        return response()->json([
            'machine' => $machine->runnerSummary(),
            'heartbeat_seconds' => self::HEARTBEAT_SECONDS,
            'pusher' => $this->pusher($machine),
            'workspace_root' => CodingWorkspaceService::rootFor($machine),
            'provision' => array_map(
                fn (RuntimeArtifact $artifact): array => $artifact->toArray(),
                [
                    ...HostRuntimeArtifactsService::forMachine($machine),
                    ...MachineComputerService::artifactsFor($machine),
                ]
            ),
        ]);
    }

    /**
     * Runs the same host check `kanvas:coding:setup` runs, through this machine's own agent, so
     * `kanvas-agent install` can end on "ready" or on the exact thing to fix.
     */
    public function readiness(Request $request, CodingRuntimeReadinessService $readiness): JsonResponse
    {
        $machine = $this->machine($request);

        if (! $machine->isRunnerOnline()) {
            return response()->json(['message' => 'The machine has not connected yet.'], 409);
        }

        $problems = $readiness->hostProblems($machine, $machine->app);

        return response()->json([
            'ready' => $problems === [],
            'problems' => $problems,
        ]);
    }

    public function heartbeat(Request $request): Response
    {
        new RecordRunnerCheckInAction($this->machine($request))->execute();

        return response()->noContent();
    }

    public function commands(Request $request): JsonResponse
    {
        return response()->json([
            'commands' => new RunnerCommandService($this->machine($request))->pending(),
        ]);
    }

    public function result(Request $request, string $id): Response|JsonResponse
    {
        $input = $request->validate([
            'ok' => ['required', 'boolean'],
            'data' => ['nullable', 'array'],
            'error' => ['nullable', 'string'],
        ]);

        $delivered = new RunnerCommandService($this->machine($request))->complete($id, [
            'ok' => (bool) $input['ok'],
            'data' => $input['data'] ?? null,
            'error' => $input['error'] ?? null,
        ]);

        return $delivered
            ? response()->noContent()
            : response()->json(['message' => 'Nobody is waiting for command ' . $id . ' any more.'], 404);
    }

    public function chunk(Request $request, string $id): Response|JsonResponse
    {
        $input = $request->validate([
            'chunk_base64' => ['required', 'string'],
        ]);

        // A 404 is how the agent learns the caller has what it needed and kills the command.
        return new RunnerCommandService($this->machine($request))->appendChunk($id, $input['chunk_base64'])
            ? response()->noContent()
            : response()->json(['message' => 'Nobody is listening to command ' . $id . ' any more.'], 404);
    }

    /**
     * A batch of events the machine's agent follows for a run (see `RunnerSubscriptionService`). 410
     * tells the agent to close the stream: the subscription is unknown, not this machine's, or its run
     * is over.
     */
    public function subscriptionEvents(Request $request, string $id): Response|JsonResponse
    {
        $input = $request->validate([
            'chunk_base64' => ['required', 'string'],
        ]);

        $machine = $this->machine($request);
        $subscriptions = new RunnerSubscriptionService($machine);
        $sessionId = (int) ($subscriptions->contextFor($id)['harness_session_id'] ?? 0);
        $session = $sessionId > 0 ? AgentTaskSession::findInApp($sessionId, $machine->app) : null;
        $events = base64_decode($input['chunk_base64'], true);

        if ($session === null || $session->agent_machine_id !== $machine->getId()) {
            $subscriptions->forget($id);

            return response()->json(['message' => 'Nobody follows subscription ' . $id . '.'], 410);
        }

        if ($events === false) {
            return response()->json(['message' => 'chunk_base64 is not base64.'], 422);
        }

        if (! new AbsorbPushedHarnessEventsAction($session)->execute($events)) {
            $subscriptions->forget($id);

            return response()->json(['message' => 'The run is over.'], 410);
        }

        return response()->noContent();
    }

    /**
     * Signs the one private channel this machine may listen on, the same way Laravel's broadcasting
     * auth signs a user's channels.
     */
    public function broadcastingAuth(Request $request): JsonResponse
    {
        $input = $request->validate([
            'socket_id' => ['required', 'string', 'max:64'],
            'channel_name' => ['required', 'string', 'max:200'],
        ]);

        $channel = 'private-' . RunnerCommandService::channelFor($this->machine($request));

        if ($input['channel_name'] !== $channel) {
            return response()->json(['message' => 'A machine may only listen on its own channel.'], 403);
        }

        $auth = Broadcast::driver('pusher')->getPusher()->authorizeChannel($channel, $input['socket_id']);

        return response()->json(json_decode($auth, true));
    }

    private function machine(Request $request): AgentMachine
    {
        return $request->attributes->get(AgentMachine::class);
    }

    /**
     * Null when broadcasting is not Pusher (local, tests): the agent then polls for commands instead.
     *
     * @return array<string, string>|null
     */
    private function pusher(AgentMachine $machine): ?array
    {
        $key = (string) config('broadcasting.connections.pusher.key');

        if (config('broadcasting.default') !== 'pusher' || $key === '') {
            return null;
        }

        return [
            'key' => $key,
            'cluster' => (string) config('broadcasting.connections.pusher.options.cluster'),
            'channel' => 'private-' . RunnerCommandService::channelFor($machine),
            'event' => RunnerCommandService::DOORBELL_EVENT,
            'auth_path' => '/v1/runner/broadcasting/auth',
        ];
    }
}
