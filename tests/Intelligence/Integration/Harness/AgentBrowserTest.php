<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\DataTransferObject\AgentBrowser;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\AgentBrowserProfile;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

class AgentBrowserTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string WORKSPACE = '/srv/kanvas/agents/7/worktrees/session-uuid';

    public function testAnAgentWithoutTheFlagHasNoBrowser(): void
    {
        $this->assertNull(AgentBrowser::for($this->agent(), $this->machine('host'), '/srv/kanvas'));
    }

    public function testAContainerMachineHasNoBrowserEvenWhenTheAgentIsFlagged(): void
    {
        $this->assertNull(AgentBrowser::for($this->agent('Default'), $this->machine('container'), '/srv/kanvas'));
    }

    public function testTheServerAttachesToTheMachineUsersChromeProfile(): void
    {
        $browser = AgentBrowser::for($this->agent('Profile 1'), $this->machine('host'), '/srv/kanvas/');

        $this->assertNotNull($browser);
        $server = $browser->mcpServer(self::WORKSPACE);
        $command = $server['command'];

        $this->assertSame('playwright-mcp', $command[0]);
        $this->assertContains('--extension', $command);
        $this->assertSame(
            '/Users/kanvasrun/Library/Application Support/Google/Chrome',
            $this->argument($command, '--user-data-dir')
        );
        $this->assertSame('Profile 1', $this->argument($command, '--profile-dir-name'));
        $this->assertSame(AgentBrowser::TAB_GROUP, $this->argument($command, '--session-name'));
        $this->assertSame(self::WORKSPACE . '/.kanvas/playwright', $this->argument($command, '--output-dir'));
    }

    /**
     * The token must never be copied into a file the agent can read: opencode resolves `{file:}` itself.
     */
    public function testTheTokenIsReferencedByPathNeverCopied(): void
    {
        $browser = AgentBrowser::for($this->agent('Default'), $this->machine('host'), '/srv/kanvas');

        $this->assertNotNull($browser);
        $this->assertSame(
            ['PLAYWRIGHT_MCP_EXTENSION_TOKEN' => '{file:/srv/kanvas/.kanvas-browser/token}'],
            $browser->mcpServer(self::WORKSPACE)['environment']
        );
    }

    /**
     * The value is pasted as the extension shows it, `NAME=value`. It goes to a file of the agent's own
     * and the session config still only points at that file.
     */
    public function testAnAgentsOwnTokenGetsItsOwnFileAndStaysOutOfTheConfig(): void
    {
        $agent = $this->agent('Default');
        $agent->set(AgentBrowserProfile::TOKEN_FIELD, ' PLAYWRIGHT_MCP_EXTENSION_TOKEN=tok_from-the_extension ');

        $browser = AgentBrowser::for($agent, $this->machine('host'), '/srv/kanvas');
        $this->assertNotNull($browser);

        $file = '/srv/kanvas/.kanvas-browser/agent-' . $agent->getId() . '.token';
        $config = new SessionConfigBuilder(
            app(Apps::class),
            mcpServers: [AgentBrowser::SERVER_NAME => $browser->mcpServer(self::WORKSPACE)],
        )->toJson();

        $this->assertSame('tok_from-the_extension', $browser->token);
        $this->assertSame($file, $browser->tokenFile);
        $this->assertStringContainsString('{file:' . $file . '}', $config);
        $this->assertStringNotContainsString('tok_from-the_extension', $config);
    }

    public function testAnAgentWithoutATokenKeepsTheFileSavedByHand(): void
    {
        $browser = AgentBrowser::for($this->agent('Default'), $this->machine('host'), '/srv/kanvas');

        $this->assertNotNull($browser);
        $this->assertNull($browser->token);
        $this->assertSame('/srv/kanvas/.kanvas-browser/token', $browser->tokenFile);
    }

    public function testTheConfigCarriesTheServerOnlyWhenGivenOne(): void
    {
        $app = app(Apps::class);
        $browser = AgentBrowser::for($this->agent('Default'), $this->machine('host'), '/srv/kanvas');
        $this->assertNotNull($browser);

        $with = new SessionConfigBuilder(
            $app,
            mcpServers: [AgentBrowser::SERVER_NAME => $browser->mcpServer(self::WORKSPACE)],
        )->toArray();

        $this->assertSame('local', $with['mcp']['playwright']['type']);
        $this->assertArrayNotHasKey('mcp', new SessionConfigBuilder($app)->toArray());
    }

    /**
     * The agent document tells a browser job to run `.kanvas/send`, so its bash rules have to allow it:
     * the deny-all refuses anything they do not name.
     */
    public function testOnlyABrowserSessionMayRunTheSendScript(): void
    {
        $app = app(Apps::class);
        $server = AgentBrowser::for($this->agent('Default'), $this->machine('host'), '/srv/kanvas');
        $this->assertNotNull($server);

        $browser = new SessionConfigBuilder(
            $app,
            mcpServers: [AgentBrowser::SERVER_NAME => $server->mcpServer(self::WORKSPACE)],
        )->toArray()['permission']['bash'];
        $plain = new SessionConfigBuilder($app)->toArray()['permission']['bash'];

        $this->assertSame('allow', $browser['.kanvas/send *']);
        $this->assertSame('allow', $browser['./.kanvas/send *']);
        $this->assertSame('deny', $browser['*']);
        $this->assertArrayNotHasKey('.kanvas/send *', $plain);
    }

    public function testChromeIsOpenedInTheAgentsProfileOnlyWhenItIsNotRunning(): void
    {
        $browser = AgentBrowser::for($this->agent('Profile 1'), $this->machine('host'), '/srv/kanvas');
        $this->assertNotNull($browser);

        $this->assertSame(
            ['-a', 'Google Chrome', '--args', '--profile-directory=Profile 1'],
            $this->runOpenCommand($browser, chromeRunning: false)
        );
        $this->assertNull($this->runOpenCommand($browser, chromeRunning: true));
    }

    public function testDownloadsLandInAFolderUnderTheWorkspaceRoot(): void
    {
        $browser = AgentBrowser::for($this->agent('Default'), $this->machine('host'), '/srv/kanvas/');

        $this->assertNotNull($browser);
        $this->assertSame('/srv/kanvas/.kanvas-browser/downloads', $browser->downloadsDirectory);
    }

    public function testTheAgentDocumentExplainsTheBrowserOnlyToAFlaggedSession(): void
    {
        $agent = $this->agent('Default');
        $browser = AgentBrowser::for($agent, $this->machine('host'), '/srv/kanvas');
        $this->assertNotNull($browser);

        $document = new SessionContextBuilder($agent, browser: $browser)->agentDocument();

        $this->assertStringContainsString('## The browser', $document);
        $this->assertStringContainsString('`.kanvas/send <path>`', $document);
        $this->assertStringContainsString('`/srv/kanvas/.kanvas-browser/downloads`', $document);
        $this->assertStringContainsString('`.kanvas/send --download "<name>"`', $document);
        $this->assertStringContainsString('Keep each step short', $document);
        $this->assertStringContainsString('never a file to send', $document);
        $this->assertStringContainsString('pipe it into that command without printing it', $document);
        $this->assertStringContainsString('Never guess a code', $document);
        $this->assertStringNotContainsString('## The browser', new SessionContextBuilder($agent)->agentDocument());
    }

    private function agent(?string $profile = null): Agent
    {
        [$app, $company, $user] = $this->context();
        $agent = $this->makeAgent($app, $company, $user);

        if ($profile !== null) {
            $agent->set(AgentBrowserProfile::FIELD, $profile);
        }

        return $agent;
    }

    private function machine(string $runtime): AgentMachine
    {
        $machine = new AgentMachine();
        $machine->runtime = $runtime;
        $machine->ssh_user = 'kanvasrun';

        return $machine;
    }

    /**
     * Runs the real command under `sh` with stand-in `pgrep` and `open` first on the PATH, so both
     * branches execute here as they do on the Mac.
     *
     * @return list<string>|null the arguments `open` received, null when it was not called
     */
    private function runOpenCommand(AgentBrowser $browser, bool $chromeRunning): ?array
    {
        $bin = sys_get_temp_dir() . '/kanvas-open-' . bin2hex(random_bytes(6));
        $opened = $bin . '/opened';

        File::ensureDirectoryExists($bin);
        File::put($bin . '/pgrep', "#!/bin/sh\nexit " . ($chromeRunning ? '0' : '1') . "\n");
        File::put($bin . '/open', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($opened) . "\n");
        chmod($bin . '/pgrep', 0755);
        chmod($bin . '/open', 0755);

        exec('PATH=' . escapeshellarg($bin . ':/usr/bin:/bin') . ' sh -c ' . escapeshellarg($browser->openCommand()));

        $arguments = is_file($opened) ? file($opened, FILE_IGNORE_NEW_LINES) : null;
        File::deleteDirectory($bin);

        return $arguments === null ? null : array_values($arguments);
    }

    /**
     * @param list<string> $command
     */
    private function argument(array $command, string $flag): ?string
    {
        $index = array_search($flag, $command, true);

        return $index === false ? null : ($command[$index + 1] ?? null);
    }
}
