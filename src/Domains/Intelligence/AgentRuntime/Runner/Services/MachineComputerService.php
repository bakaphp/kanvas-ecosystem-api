<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Imagick;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject\RuntimeArtifact;
use Kanvas\Intelligence\AgentRuntime\Runner\Exceptions\ScreenNotSeenException;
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

    /** NOCA keeps a state 30 s. Past this, x and y are refused, and typing looks at the screen again first. */
    private const int STATE_FRESH_SECONDS = 25;

    /** How long a conversation keeps the screen after its last action: another one would act under it. */
    private const int HELD_SECONDS = 90;
    private const int TIMEOUT_SECONDS = 45;
    private const array FAILED_STATUSES = ['not_dispatched', 'refused', 'failed', 'unknown'];
    private const string FOCUS_UNPROVEN = 'visual_focus_precondition_failed';
    private const string TYPED_MARKER = 'KANVAS_TYPED:';

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?RunnerCommandService $commands = null,
        /** The conversation looking at the screen; what one saw is never another's to act on. */
        private readonly string $viewer = '',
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
     * @param int|null $display 1 is the main one; null, the one this conversation last looked at
     * @return array{image: string, width: int, height: int, display: int, displays: int}
     */
    public function screenshot(?int $display = null): array
    {
        return array_diff_key($this->observe($display), ['state_id' => true, 'scale' => true]);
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
        $state = $this->seenState();

        return $this->act('/mouse/click', [
            'state_id' => $state['state_id'],
            'target' => $this->point($state, $x, $y),
            'button' => $button,
            'count' => max(1, min(3, $count)),
        ]);
    }

    /**
     * Into whatever has focus: NOCA's typing takes only a focused or a semantic target, never a point.
     *
     * @return array<string, mixed>
     */
    public function type(string $text): array
    {
        try {
            return $this->act('/keyboard/type', [
                'state_id' => $this->freshState()['state_id'],
                'target' => ['focused' => true],
                'text' => $text,
            ]);
        } catch (ValidationException $refused) {
            if ($text === '' || ! str_contains($refused->getMessage(), self::FOCUS_UNPROVEN)) {
                throw $refused;
            }

            return $this->typeIntoFrontmostApp($text, $refused);
        }
    }

    /**
     * NOCA proves focus through macOS accessibility, and Chrome shows it no window, so a field focused in a
     * Chrome page is refused. The Mac's own keyboard events type into the app in front instead, and the result
     * names that app so the agent can check it with a screenshot.
     *
     * The text travels as an argument with one character in front, so text that starts with "-" is never read
     * as an osascript option.
     *
     * @return array<string, mixed>
     */
    private function typeIntoFrontmostApp(string $text, ValidationException $refused): array
    {
        $script = [
            'on run argv',
            'tell application "System Events"',
            'set appName to name of first application process whose frontmost is true',
            'keystroke (text 2 thru -1 of (item 1 of argv))',
            'end tell',
            'return "' . self::TYPED_MARKER . '" & appName',
            'end run',
        ];
        $output = $this->commands()->shell(
            'osascript ' . implode(' ', array_map(fn (string $line): string => '-e ' . escapeshellarg($line), $script))
            . ' ' . escapeshellarg('x' . $text),
            30
        );

        if (preg_match('/' . preg_quote(self::TYPED_MARKER, '/') . '(.+)/', $output, $typed) !== 1) {
            throw new ValidationException(
                $refused->getMessage() . ' Typing through the Mac\'s keyboard failed too: '
                . Str::limit(trim($output), 200) . ' If it says it is not allowed to send keystrokes, kanvas-agent '
                . 'needs Accessibility in System Settings → Privacy & Security.'
            );
        }

        return ['dispatched' => true, 'typed_into' => trim($typed[1]), 'via' => 'keyboard'];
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

        $focused = ['state_id' => $this->freshState()['state_id'], 'target' => ['focused' => true]];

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
        $state = $this->seenState();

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
     * What this conversation last looked at. Never a new capture in its place: x and y were read from the old
     * one, and a window may have moved since.
     *
     * @return array{state_id: string, scale: float, taken_at: int}
     */
    public function seenState(): array
    {
        return $this->recentState() ?? throw new ScreenNotSeenException(
            'The last look at ' . $this->machine->name . ' is too old for x and y to be trusted. Nothing was done.'
        );
    }

    /**
     * @return array{state_id: string, scale: float, taken_at: int}|null
     */
    private function recentState(): ?array
    {
        $state = Cache::get($this->stateKey());

        return is_array($state) && now()->getTimestamp() - (int) ($state['taken_at'] ?? 0) < self::STATE_FRESH_SECONDS ? $state : null;
    }

    /**
     * For an action on whatever has the focus, which reads no position from the capture.
     *
     * @return array{state_id: string, scale: float, taken_at: int}
     */
    private function freshState(): array
    {
        $state = $this->recentState();

        if ($state !== null) {
            return $state;
        }

        $this->takeTheScreen();
        $observed = $this->observe();

        return ['state_id' => $observed['state_id'], 'scale' => $observed['scale'], 'taken_at' => now()->getTimestamp()];
    }

    /**
     * @return array{
     *     state_id: string, image: string, width: int, height: int, scale: float, display: int, displays: int
     * }
     */
    private function observe(?int $display = null): array
    {
        $displays = $this->displayIds();

        if ($display !== null && ! isset($displays[$display - 1])) {
            throw new ValidationException(
                $this->machine->name . ' has no display ' . $display . '; it has ' . count($displays) . '.'
            );
        }

        // By id, since positions move when the main display changes. One unplugged since falls back to the main one.
        $display ??= (int) array_search((string) Cache::get($this->displayKey()), $displays, true) + 1;
        $displayId = $displays[$display - 1];
        $data = $this->request(
            'GET',
            '/screenshot/',
            ['display_id' => $displayId, 'media_type' => 'image/jpeg']
        );
        $state = (array) ($data['state'] ?? []);
        $stateId = (string) ($state['header']['state_id'] ?? '');

        if ($stateId === '') {
            throw new ValidationException('The screenshot came back without a state to act on.');
        }

        $captureWidth = (int) ($state['geometry']['image_width_px'] ?? 0);
        $image = $this->scaled($this->imageBytes((array) ($state['image'] ?? [])));
        $scale = $captureWidth > 0 && $image['width'] > 0 ? $captureWidth / $image['width'] : 1.0;

        Cache::put($this->stateKey(), ['state_id' => $stateId, 'scale' => $scale, 'taken_at' => now()->getTimestamp()], 60);
        Cache::put($this->displayKey(), $displayId, now()->addDay());

        return [
            'state_id' => $stateId,
            ...$image,
            'scale' => $scale,
            'display' => $display,
            'displays' => count($displays),
        ];
    }

    /**
     * The main display first, then the others in macOS's order: the numbering `screencapture -D` uses.
     *
     * @return non-empty-list<string>
     */
    private function displayIds(): array
    {
        $screen = $this->request('GET', '/screenshot/screen');
        $ids = collect((array) ($screen['displays'] ?? []))
            ->sortByDesc(fn (array $display): bool => ($display['primary'] ?? false) === true)
            ->map(fn (array $display): string => (string) $display['display_id'])
            ->values()
            ->all();

        return $ids === [] ? ['1'] : $ids;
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
        $this->takeTheScreen();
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
     * NOCA's own reason for an action that was not dispatched, which it reports beside the result's
     * `execution` as `error: {code, message}` (e.g. visual_focus_precondition_failed: "The captured root does
     * not own current focus"), so a refusal says why instead of only that it happened.
     *
     * @param array<int|string, mixed> $node
     * @return list<string>
     */
    private function executionReasons(array $node): array
    {
        $reasons = [];
        $error = is_array($node['execution'] ?? null) && is_array($node['error'] ?? null) ? $node['error'] : [];
        $text = trim(implode(': ', array_filter([
            is_string($error['code'] ?? null) ? $error['code'] : null,
            is_string($error['message'] ?? null) ? $error['message'] : null,
        ])));

        if ($text !== '') {
            $reasons[] = $text;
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

    /**
     * One conversation uses a screen at a time. Taking it over after another one needs a look of one's own first:
     * the focus and the windows are where the other left them.
     */
    private function takeTheScreen(): void
    {
        $key = 'machine-computer-user:' . $this->machine->getId();
        $last = Cache::get($key);

        if (is_array($last) && $last['viewer'] !== $this->viewer) {
            if (now()->getTimestamp() - (int) $last['at'] < self::HELD_SECONDS) {
                throw new ValidationException(
                    'Another conversation is using ' . $this->machine->name . ' right now, so nothing was done. '
                    . 'Try again in a couple of minutes.'
                );
            }

            if ((int) ($this->recentState()['taken_at'] ?? 0) <= (int) $last['at']) {
                throw new ScreenNotSeenException(
                    'Another conversation used ' . $this->machine->name . ' since your last look. Nothing was done.'
                );
            }
        }

        Cache::put($key, ['viewer' => $this->viewer, 'at' => now()->getTimestamp()], now()->addDay());
    }

    private function stateKey(): string
    {
        return 'machine-computer-state:' . $this->machine->getId() . ':' . $this->viewer;
    }

    private function displayKey(): string
    {
        return 'machine-computer-display:' . $this->machine->getId() . ':' . $this->viewer;
    }

    private function commands(): RunnerCommandService
    {
        return $this->commands ?? new RunnerCommandService($this->machine);
    }
}
