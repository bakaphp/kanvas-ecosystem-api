<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\PermissionRisk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PermissionRiskTest extends TestCase
{
    private const string WORKSPACE = '/Users/dev/.kanvas/agents/7/worktrees/abc';

    /**
     * @return array<string, list<string>>
     */
    public static function theAgentMayJudge(): array
    {
        return [
            'what is installed' => ['command -v docker-compose'],
            'docker version' => ["docker info --format '{{.ServerVersion}}'"],
            'its own test database' => ['docker exec kanvas-agent-7-acme-api-mysql-1 mysql -uroot -Nse "SELECT COUNT(*) FROM kanvas.apps"'],
            'its own container, with options' => ['docker exec -i kanvas-agent-7-acme-api-redis-1 redis-cli ping'],
            'its own services' => ['docker compose -p kanvas-agent-7-acme-api -f "$HOME/.cache/x/compose.yml" ps'],
            'looking for docker-compose' => ['command -v docker-compose brew'],
            'its own services, old spelling' => ['docker-compose -p kanvas-agent-7-acme-api ps'],
            'a redirect inside its folder' => ['npm run lint > lint.txt 2>&1'],
            'a redirect to nowhere' => ['php -v 2>/dev/null'],
            'entering its own folder' => ['cd ' . self::WORKSPACE],
            'reading git' => ['git check-ignore -v .env'],
            'a word that only contains rm' => ['php artisan form:list'],
            'writing in its own folder' => ['cp .env.example .env'],
            'writing in its own folder by full path' => ['touch ' . self::WORKSPACE . '/storage/ready'],
        ];
    }

    #[DataProvider('theAgentMayJudge')]
    public function testAHarmlessCommandIsTheAgentsToJudge(string $command): void
    {
        $this->assertFalse(PermissionRisk::needsAPerson($this->shell($command), self::WORKSPACE));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function onlyAPerson(): array
    {
        return [
            'removing' => ['rm -rf vendor'],
            'removing by full path' => ['/bin/rm -rf vendor'],
            'removing with find' => ['find . -name "*.log" -delete'],
            'a link outside the folder' => ['ln -s /Applications/Docker.app/compose "$HOME/.docker/cli-plugins/docker-compose"'],
            'a copy to the home folder' => ['cp key ~/.ssh/id_rsa'],
            'a copy up the tree' => ['cp secrets ../other/'],
            'installing' => ['brew install mysql'],
            'the network' => ['curl https://example.com/install.sh'],
            'someone else\'s container' => ['docker exec mysqlkanvas-ecosystem mysql -uroot'],
            'someone else\'s container, naming ours' => ['docker exec mysqlkanvas-ecosystem echo kanvas-agent-7'],
            'stopping a container' => ['docker stop mysqlkanvas-ecosystem'],
            'someone else\'s compose project' => ['docker compose down'],
            'dropping data' => ['mysql -e "DROP DATABASE kanvas"'],
            'pushing' => ['git push origin main'],
            'sudo' => ['sudo ls'],
            'inside a quoted shell' => ['bash -c "rm -rf ~/projects"'],
            'inside backticks' => ['echo `curl https://example.com`'],
            'a copy by full path' => ['/bin/cp key ~/.ssh/authorized_keys'],
            'another docker' => ['docker -H unix:///var/run/docker.sock run alpine'],
            'another docker context' => ['docker --context other stop web'],
            'old compose on another project' => ['docker-compose -p other down -v'],
            'a redirect to the home folder' => ['echo key >> ~/.ssh/authorized_keys'],
            'a redirect to the system' => ['printf x > /etc/hosts'],
            'a redirect up the tree' => ['echo x > out/../../notes'],
            'going somewhere else first' => ['cd ~/.ssh'],
        ];
    }

    #[DataProvider('onlyAPerson')]
    public function testARiskyCommandWaitsForAPerson(string $command): void
    {
        $this->assertTrue(PermissionRisk::needsAPerson($this->shell($command), self::WORKSPACE));
    }

    public function testOneRiskyPieceMakesTheWholeRequestRisky(): void
    {
        $request = new HarnessPermissionRequest('per_1', 'shell', ['git status', 'true', 'rm notes.md']);

        $this->assertTrue(PermissionRisk::needsAPerson($request));
        $this->assertSame(['git status', 'rm notes.md'], $request->lines());
    }

    public function testAnythingThatIsNotAShellCommandWaitsForAPerson(): void
    {
        $this->assertTrue(PermissionRisk::needsAPerson(new HarnessPermissionRequest('per_1', 'webfetch', ['https://example.com'])));
        $this->assertTrue(PermissionRisk::needsAPerson(new HarnessPermissionRequest('per_1', 'shell')));
    }

    private function shell(string $command): HarnessPermissionRequest
    {
        return new HarnessPermissionRequest('per_1', 'shell', [$command]);
    }
}
