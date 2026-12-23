<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Services\CodingRecipe;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\SetUpHarnessCodingRepositoryTool;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\Intelligence\Integration\Harness\Fakes\FakeCodingSshClient;
use Tests\TestCase;

/**
 * A repository's recipe (`.kanvas-setup/`) lets jobs run the project and its tests; it is read from the
 * base branch, so an agent cannot widen its own shell in its branch, and never reopens the never-list.
 */
final class CodingRepositoryRecipeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testTheRecipeAllowListDropsAnythingTheNeverListWouldDeny(): void
    {
        $patterns = CodingRecipe::patterns(
            "# what jobs here need\nvendor/bin/phpunit *\n\nsudo apt-get *\n*\ncurl *\ngit push origin *\nphp artisan migrate*\n"
        );

        $this->assertSame(['vendor/bin/phpunit *', 'php artisan migrate*'], $patterns);
    }

    public function testTheRecipeIsReadFromTheMirrorsBaseBranch(): void
    {
        $ssh = new FakeCodingSshClient([
            "git --git-dir='/srv/repos/1/acme/api.git' cat-file -e 'develop:.kanvas-setup/setup.sh'" => 'yes',
            "git --git-dir='/srv/repos/1/acme/api.git' show 'develop:.kanvas-setup/allow.txt'" => "make test\ncurl *\n",
        ]);

        $recipe = CodingRecipe::fromMirror($ssh, '/srv/repos/1/acme/api.git', 'develop');

        $this->assertTrue($recipe->exists);
        $this->assertSame(['make test'], $recipe->allow);
        $this->assertFalse(CodingRecipe::fromMirror(new FakeCodingSshClient(), '/srv/repos/1/acme/api.git', 'develop')->exists);
    }

    public function testASetupJobOrARecipeOpensTheSetupShellButNeverTheNeverList(): void
    {
        $plain = $this->bash();
        $setup = $this->bash(setup: true);
        $recipe = $this->bash(recipe: new CodingRecipe(true, ['make test']));
        $planOnRecipe = $this->bash(recipe: new CodingRecipe(true, ['make test']), planOnly: true);

        $this->assertSame('deny', $plain['*']);
        $this->assertArrayNotHasKey('docker compose -p kanvas-agent-*', $plain);

        $this->assertSame('ask', $setup['*']);
        $this->assertSame('allow', $setup['docker compose -p kanvas-agent-*']);
        $this->assertSame('allow', $setup['docker exec kanvas-agent-*']);
        $this->assertArrayNotHasKey('docker exec *', $setup);
        $order = array_keys($setup);
        $this->assertSame('ask', $setup['cp *~*']);
        $this->assertGreaterThan(array_search('cp *', $order, true), array_search('cp *~*', $order, true), 'The last match wins.');
        $this->assertGreaterThan(array_search('find *', $order, true), array_search('find *-delete*', $order, true));
        $this->assertArrayNotHasKey('docker compose *', $setup, 'A compose command outside the job\'s own project asks the person.');
        $this->assertSame('deny', $setup['git push*']);
        $this->assertSame(
            array_keys(CodingRecipe::NEVER_ALLOW),
            array_slice(array_keys($setup), -count(CodingRecipe::NEVER_ALLOW)),
            'The never-list comes last, because opencode takes the last matching rule.'
        );

        $this->assertSame('allow', $recipe['make test']);
        $this->assertSame('ask', $recipe['*']);

        $this->assertSame('deny', $planOnRecipe['*'], 'A plan run stays read-only even on a repository with a recipe.');
        $this->assertArrayNotHasKey('make test', $planOnRecipe);
    }

    public function testTheAgentDocumentTellsAJobToRunTheRecipeUnderItsOwnComposeProject(): void
    {
        $agent = $this->makeAgent();

        $with = new SessionContextBuilder(
            $agent,
            recipe: new CodingRecipe(true),
            composeProject: CodingRecipe::composeProject($agent->getId(), 'acme/api'),
        )->agentDocument();
        $without = new SessionContextBuilder($agent)->agentDocument();

        $this->assertStringContainsString('.kanvas-setup/setup.sh', $with);
        $this->assertStringContainsString('.kanvas-setup/test.sh', $with);
        $this->assertStringContainsString('docker compose -p kanvas-agent-' . $agent->getId() . '-acme-api', $with);
        $this->assertStringNotContainsString('.kanvas-setup', $without);
    }

    public function testTheSetupBriefNamesTheComposeProjectAndTheRecipeFiles(): void
    {
        $brief = SetUpHarnessCodingRepositoryTool::brief(7, 'acme/api', 'Start with the Unit suite.');

        $this->assertStringContainsString('docker compose -p kanvas-agent-7-acme-api', $brief);
        $this->assertStringContainsString('Do not publish fixed host ports', $brief);
        $this->assertStringContainsString('.kanvas-setup/allow.txt', $brief);
        $this->assertStringEndsWith('From the person: Start with the Unit suite.', $brief);
    }

    public function testASetupJobIsMarkedOnItsPlan(): void
    {
        [$setup] = $this->codingJobInAConversation(planInput: [AgentTaskSession::SETUP => true]);
        [$build] = $this->codingJobInAConversation();

        $this->assertTrue($setup->isSetup());
        $this->assertFalse($build->isSetup());
    }

    public function testTheResultSaysWhetherTheTestsPassed(): void
    {
        [$run] = $this->codingJobInAConversation();

        $run->handoff = '{"done":["x"],"tests":{"command":".kanvas-setup/test.sh","passed":false,"summary":"2 failed"}}';
        $this->assertSame("\n\n❌ Tests failing: 2 failed (`.kanvas-setup/test.sh`)", $this->testsLine($run));

        $run->handoff = '{"done":["x"],"tests":{"passed":true,"summary":"42 passed"}}';
        $this->assertSame("\n\n🧪 Tests passed: 42 passed", $this->testsLine($run));

        $run->handoff = '{"done":["x"],"tests":{"passed":null,"summary":"eslint was not found"}}';
        $this->assertSame("\n\n⚠️ Tests could not run: eslint was not found", $this->testsLine($run));

        $run->handoff = '{"done":["x"]}';
        $this->assertSame('', $this->testsLine($run));
    }

    /**
     * @return array<string, string>
     */
    private function bash(?CodingRecipe $recipe = null, bool $setup = false, bool $planOnly = false): array
    {
        $builder = new SessionConfigBuilder(app(Apps::class), planOnly: $planOnly, recipe: $recipe, setup: $setup);

        return new ReflectionMethod($builder, 'permissions')->invoke($builder)['bash'];
    }

    private function testsLine(AgentTaskSession $run): string
    {
        $action = new FinalizeHarnessSessionAction($run);

        return new ReflectionMethod($action, 'testsLine')->invoke($action);
    }
}
