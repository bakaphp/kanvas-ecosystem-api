<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineRuntimeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\AgentBrowserProfile;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use SensitiveParameter;

/**
 * The logged-in Chrome an agent's opencode drives, as the Playwright MCP server entry of `opencode.json`.
 *
 * Extension mode (`--extension`) attaches to the Chrome a person keeps open; launching a browser of our
 * own cannot read its logins (Playwright starts Chrome with `--use-mock-keychain`). Host machines only:
 * a container has no person's Chrome to attach to.
 *
 * `--user-data-dir` is not optional. The launchd job's HOME is the agent's own `.home`, and Playwright
 * finds Chrome's folder through HOME, so without it every call fails with "Playwright Extension not found".
 *
 * The token is referenced, never copied: opencode reads `{file:…}` when it starts the server, so the
 * secret stays in one file on the Mac. A missing file resolves to an empty value and the extension falls
 * back to its connect page, which a person approves with a click.
 */
final readonly class AgentBrowser
{
    public const string SERVER_NAME = 'playwright';

    public const string TAB_GROUP = 'Kanvas agent';

    public const string TOKEN_ENV = 'PLAYWRIGHT_MCP_EXTENSION_TOKEN';

    /** Relative to the machine's workspace root: what the browser keeps there, shared by its agents. */
    private const string DIRECTORY = '.kanvas-browser';

    /** The token a person saved by hand, used by an agent that carries none of its own. */
    public const string TOKEN_FILE = self::DIRECTORY . '/token';

    /** Relative to the session's workspace; under `.kanvas/`, so it never reaches a diff. */
    public const string SNAPSHOT_DIRECTORY = '.kanvas/playwright';

    /**
     * Relative to the machine's workspace root. Chrome saves a site's export where its profile says, not
     * where the job works, so the agent's profile is pointed here by hand and `.kanvas/send --download`
     * reads from here.
     */
    public const string DOWNLOADS_DIRECTORY = self::DIRECTORY . '/downloads';

    public function __construct(
        public string $profile,
        public string $chromeDirectory,
        public string $tokenFile,
        public string $downloadsDirectory,
        #[SensitiveParameter]
        public ?string $token = null,
    ) {
    }

    public static function for(Agent $agent, AgentMachine $machine, string $workspaceRoot): ?self
    {
        $profile = AgentBrowserProfile::of($agent);
        $user = Str::trimToNull($machine->ssh_user);

        if ($profile === null || $user === null || $machine->runtimeMode() !== MachineRuntimeEnum::HOST) {
            return null;
        }

        $root = rtrim($workspaceRoot, '/');
        // The extension shows the token as `NAME=value`, and that whole line is what gets pasted.
        $token = Str::trimToNull(Str::after((string) AgentBrowserProfile::tokenOf($agent), self::TOKEN_ENV . '='));

        return new self(
            profile: $profile,
            chromeDirectory: '/Users/' . $user . '/Library/Application Support/Google/Chrome',
            tokenFile: $token === null
                ? $root . '/' . self::TOKEN_FILE
                : $root . '/' . self::DIRECTORY . '/agent-' . $agent->getId() . '.token',
            downloadsDirectory: $root . '/' . self::DOWNLOADS_DIRECTORY,
            token: $token,
        );
    }

    /**
     * Extension mode attaches to a running Chrome and never starts one, so a job on a Mac where Chrome was
     * quit waits on a browser that is not there. `open` over SSH starts it in the logged-in desktop session;
     * a Chrome already running is left alone, since `--args` only applies at launch.
     */
    public function openCommand(): string
    {
        return "pgrep -xq 'Google Chrome' || open -a 'Google Chrome' --args --profile-directory="
            . escapeshellarg($this->profile);
    }

    /**
     * @return array<string, mixed>
     */
    public function mcpServer(string $workspace): array
    {
        return [
            'type' => 'local',
            'enabled' => true,
            'command' => [
                'playwright-mcp',
                '--extension',
                '--browser', 'chrome',
                '--user-data-dir', $this->chromeDirectory,
                '--profile-dir-name', $this->profile,
                '--session-name', self::TAB_GROUP,
                '--background',
                '--output-dir', rtrim($workspace, '/') . '/' . self::SNAPSHOT_DIRECTORY,
                '--image-responses', 'omit',
            ],
            'environment' => [
                self::TOKEN_ENV => '{file:' . $this->tokenFile . '}',
            ],
        ];
    }
}
