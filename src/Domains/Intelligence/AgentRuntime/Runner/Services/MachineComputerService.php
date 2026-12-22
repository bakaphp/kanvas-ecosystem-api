<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Illuminate\Support\Facades\Cache;
use Imagick;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject\RuntimeArtifact;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Looks at and acts on a Mac's screen through NVIDIA NOCA's computer controller, which the machine's
 * kanvas-agent installs, runs on 127.0.0.1 and relays to (`desktop.request`).
 *
 * NOCA acts only against a recent observation: every action carries the `state_id` of a screenshot,
 * which lives 30 seconds. The model sees a scaled-down copy of that screenshot, so its coordinates are
 * multiplied back to the capture's own pixels, which NOCA maps to the desktop itself.
 */
class MachineComputerService
{
    /** A machine custom field: set, the machine's agent installs and runs NOCA. */
    public const string ENABLED_KEY = 'RUNNER_DESKTOP_WORKER';

    public const string NOCA_VERSION = '0.0.1';
    public const string NOCA_ARCHIVE_SHA256 = '4f7a333285fddca5b604dd27064ceb01f56a0562b95331c28bfb72b89d694249';

    public const int MODEL_IMAGE_MAX_WIDTH = 1280;

    /** NOCA keeps a state 30 s; one older than this is refreshed before an action instead of failing it. */
    private const int STATE_FRESH_SECONDS = 20;
    private const int TIMEOUT_SECONDS = 45;
    private const array FAILED_STATUSES = ['not_dispatched', 'refused', 'failed', 'unknown'];

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * Only for a Mac someone turned it on for: the package is ~96 MB and the agent asks for two macOS
     * permissions to use it.
     *
     * @return list<RuntimeArtifact>
     */
    public static function artifactsFor(AgentMachine $machine): array
    {
        if (! $machine->isRunner() || ! (bool) $machine->get(self::ENABLED_KEY)) {
            return [];
        }

        if (($machine->runner_capabilities['machine']['os'] ?? null) !== 'darwin') {
            return [];
        }

        return [
            new RuntimeArtifact(
                name: 'noca',
                version: self::NOCA_VERSION,
                url: 'https://github.com/NVIDIA/NOCA/releases/download/v' . self::NOCA_VERSION
                    . '/noca-controllers-macos-arm64-v' . self::NOCA_VERSION . '.tar.gz',
                format: 'tar.gz',
                target: 'runtime/noca-v' . self::NOCA_VERSION,
                sha256: self::NOCA_ARCHIVE_SHA256,
            ),
        ];
    }

    /**
     * @return array{image: string, width: int, height: int}
     */
    public function screenshot(): array
    {
        $state = $this->observe();

        return ['image' => $state['image'], 'width' => $state['width'], 'height' => $state['height']];
    }

    /**
     * @return array<string, mixed>
     */
    public function click(
        int $x,
        int $y,
        string $button = 'left',
        int $count = 1
    ): array {
        $state = $this->freshState();

        return $this->act('/mouse/click', [
            'state_id' => $state['state_id'],
            'target' => $this->point($state, $x, $y),
            'button' => $button,
            'count' => max(1, min(3, $count)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * At x, y when given, else into whatever has focus. Found in testing: NOCA refused "focused" typing into a
     * web page, since Chrome does not expose its pages to macOS accessibility unless asked, so the focused
     * field could not be resolved; a point needs no accessibility.
     *
     * @return array<string, mixed>
     */
    public function type(string $text, ?int $x = null, ?int $y = null): array
    {
        $state = $this->freshState();

        return $this->act('/keyboard/type', [
            'state_id' => $state['state_id'],
            'target' => $x !== null && $y !== null ? $this->point($state, $x, $y) : ['focused' => true],
            'text' => $text,
        ]);
    }

    /**
     * "cmd+s", "enter", "shift+tab": one key is a press, several are pressed together.
     *
     * @return array<string, mixed>
     */
    public function keys(string $combination): array
    {
        $keys = array_values(array_filter(array_map(
            fn (string $key): string => strtolower(trim($key)),
            explode('+', $combination)
        )));

        if ($keys === []) {
            throw new ValidationException('Name a key, or keys joined with "+", such as "enter" or "cmd+s".');
        }

        $state = $this->freshState();

        $focused = ['state_id' => $state['state_id'], 'target' => ['focused' => true]];

        return count($keys) === 1
            ? $this->act('/keyboard/keyPress', [...$focused, 'key' => $keys[0]])
            : $this->act('/keyboard/hotkey', [...$focused, 'keys' => $keys]);
    }

    /**
     * @return array<string, mixed>
     */
    public function scroll(
        int $x,
        int $y,
        string $direction,
        int $amount
    ): array {
        $state = $this->freshState();

        return $this->act('/mouse/scroll', [
            'state_id' => $state['state_id'],
            'target' => $this->point($state, $x, $y),
            'direction' => $direction,
            'amount' => max(1, min(50, $amount)),
        ]);
    }

    /**
     * @param array{scale: float} $state
     * @return array{point: array{space: string, x: int, y: int}}
     */
    private function point(array $state, int $x, int $y): array
    {
        return ['point' => [
            'space' => 'capture_px',
            'x' => (int) round($x * $state['scale']),
            'y' => (int) round($y * $state['scale']),
        ]];
    }

    /**
     * The state the model last looked at, or a new one when it is too old to act on. A new capture
     * keeps the coordinates meaningful as long as the screen is the same size, which it is.
     *
     * @return array{state_id: string, scale: float, taken_at: int}
     */
    private function freshState(): array
    {
        $state = Cache::get($this->stateKey());

        if (is_array($state) && time() - (int) ($state['taken_at'] ?? 0) < self::STATE_FRESH_SECONDS) {
            return $state;
        }

        $observed = $this->observe();

        return ['state_id' => $observed['state_id'], 'scale' => $observed['scale'], 'taken_at' => time()];
    }

    /**
     * @return array{state_id: string, image: string, width: int, height: int, scale: float}
     */
    private function observe(): array
    {
        $screen = $this->request('GET', '/screenshot/screen');
        $displayId = $this->primaryDisplay((array) ($screen['displays'] ?? []));
        $data = $this->request('GET', '/screenshot/', ['display_id' => $displayId, 'media_type' => 'image/jpeg']);
        $state = (array) ($data['state'] ?? []);
        $stateId = (string) ($state['header']['state_id'] ?? '');

        if ($stateId === '') {
            throw new ValidationException('The screenshot came back without a state to act on.');
        }

        $captureWidth = (int) ($state['geometry']['image_width_px'] ?? 0);
        $image = $this->scaled($this->imageBytes((array) ($state['image'] ?? [])));
        $scale = $captureWidth > 0 && $image['width'] > 0 ? $captureWidth / $image['width'] : 1.0;

        Cache::put($this->stateKey(), ['state_id' => $stateId, 'scale' => $scale, 'taken_at' => time()], 60);

        return ['state_id' => $stateId, ...$image, 'scale' => $scale];
    }

    /**
     * @param array<int, mixed> $displays
     */
    private function primaryDisplay(array $displays): string
    {
        foreach ($displays as $display) {
            if (is_array($display) && ($display['primary'] ?? false) === true) {
                return (string) $display['display_id'];
            }
        }

        return (string) ($displays[0]['display_id'] ?? '1');
    }

    /**
     * Small captures come inline; a large one is a short-lived artifact fetched with the same token.
     *
     * @param array<string, mixed> $payload
     */
    private function imageBytes(array $payload): string
    {
        $artifact = '/artifacts/' . rawurlencode((string) ($payload['artifact_id'] ?? ''));
        $base64 = ($payload['disposition'] ?? null) === 'artifact'
            ? (string) ($this->raw($artifact)['body_base64'] ?? '')
            : (string) ($payload['base64'] ?? '');

        $bytes = base64_decode($base64, true);

        if ($bytes === false || $bytes === '') {
            throw new ValidationException('The screenshot came back without an image.');
        }

        return $bytes;
    }

    /**
     * @return array{image: string, width: int, height: int}
     */
    private function scaled(string $bytes): array
    {
        $image = new Imagick();
        $image->readImageBlob($bytes);

        if ($image->getImageWidth() > self::MODEL_IMAGE_MAX_WIDTH) {
            $image->thumbnailImage(self::MODEL_IMAGE_MAX_WIDTH, 0);
        }

        $image->setImageFormat('jpeg');
        $image->setImageCompressionQuality(75);

        return [
            'image' => $image->getImageBlob(),
            'width' => $image->getImageWidth(),
            'height' => $image->getImageHeight(),
        ];
    }

    /**
     * `ok: true` from NOCA is not success: each action reports whether it was dispatched, and a refused
     * or uncertain one has to read as a failure to the agent.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function act(string $path, array $body): array
    {
        $data = $this->request('POST', $path, body: $body);
        $statuses = $this->executionStatuses($data);
        $failed = array_values(array_intersect($statuses, self::FAILED_STATUSES));

        // The state an action was taken against is spent; the next action observes again.
        Cache::forget($this->stateKey());

        if ($failed !== [] || ! in_array('dispatched', $statuses, true)) {
            $seen = implode(', ', $statuses ?: ['no result']);
            $why = $this->executionReasons($data);

            throw new ValidationException(
                'The action did not go through on ' . $this->machine->name . ' (' . $seen . ')'
                . ($why !== [] ? ': ' . implode('; ', $why) : '') . '. '
                . 'Take a new screenshot: the window may have moved, lost focus or closed.'
            );
        }

        return ['dispatched' => true];
    }

    /**
     * NOCA's own words next to a status that is not "dispatched" (`execution.reason`, `.message`, `.error`, an
     * error code), so a refusal says why instead of only that it happened.
     *
     * @param array<int|string, mixed> $node
     * @return list<string>
     */
    private function executionReasons(array $node): array
    {
        $reasons = [];
        $execution = is_array($node['execution'] ?? null) ? $node['execution'] : [];

        foreach (['reason', 'message', 'error', 'code', 'detail'] as $key) {
            $value = $execution[$key] ?? null;

            if (is_array($value)) {
                $value = $value['message'] ?? $value['code'] ?? null;
            }

            if (is_string($value) && trim($value) !== '') {
                $reasons[] = trim($value);
            }
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                $reasons = [...$reasons, ...$this->executionReasons($child)];
            }
        }

        return array_values(array_unique($reasons));
    }

    /**
     * Only `execution.status`: `cleanup.status` shares some of its words ("failed", "unknown") and
     * says nothing about whether the action happened.
     *
     * @param array<int|string, mixed> $node
     * @return list<string>
     */
    private function executionStatuses(array $node): array
    {
        $statuses = is_string($node['execution']['status'] ?? null) ? [$node['execution']['status']] : [];

        foreach ($node as $child) {
            if (is_array($child)) {
                $statuses = [...$statuses, ...$this->executionStatuses($child)];
            }
        }

        return array_values(array_unique($statuses));
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed> NOCA's `data`
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null
    ): array {
        $response = $this->raw($path, $method, $query, $body);
        $json = (array) ($response['json'] ?? []);

        if (($response['status'] ?? 0) >= 400 || ($json['ok'] ?? false) !== true) {
            throw new ValidationException($this->explain((array) ($json['error'] ?? [])));
        }

        return (array) ($json['data'] ?? []);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function raw(
        string $path,
        string $method = 'GET',
        array $query = [],
        ?array $body = null
    ): array {
        return $this->commands()->send('desktop.request', [
            'method' => $method,
            'path' => $path,
            'query' => $query === [] ? null : $query,
            'body' => $body,
            'timeout_seconds' => self::TIMEOUT_SECONDS,
        ], self::TIMEOUT_SECONDS + 5);
    }

    /**
     * @param array<string, mixed> $error
     */
    private function explain(array $error): string
    {
        $message = (string) ($error['message'] ?? 'The desktop worker refused the request.');

        if (($error['code'] ?? null) === 'unsupported_capability') {
            return $message . ' On a Mac this means kanvas-agent is missing a macOS permission: System Settings → '
                . 'Privacy & Security → Screen Recording and Accessibility, both for kanvas-agent.';
        }

        return $message;
    }

    private function stateKey(): string
    {
        return 'machine-computer-state:' . $this->machine->getId();
    }

    private function commands(): RunnerCommandService
    {
        return $this->commands ?? new RunnerCommandService($this->machine);
    }
}
