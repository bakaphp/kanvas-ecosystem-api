<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Actions\ProvisionCodingSessionAction;
use Kanvas\Connectors\OpenCode\Actions\PushSessionBranchAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\SetCodingRepositorySecretsAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentCodingRepositorySecret;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretFiles;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretRedactor;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\Intelligence\Integration\Harness\Fakes\FakeCodingSshClient;
use Tests\TestCase;

/**
 * The files a developer gets on day one, written into an agent's checkouts and kept out of git and out
 * of everything a run says to people.
 */
final class CodingRepositorySecretsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string REPO = 'acme/api';
    private const string ENV = "APP_ENV=local\nDB_PASSWORD=\"s3cret-db-pass\"\n# comment\nSTRIPE_KEY=sk_test_abcdefgh123\n";

    public function testFilesAreStoredEncryptedAndMergedPerRepository(): void
    {
        $agent = $this->makeAgent();

        new SetCodingRepositorySecretsAction($agent, self::REPO, '.env', self::ENV)->execute();
        new SetCodingRepositorySecretsAction($agent, self::REPO, 'config/test.key', 'a-private-key-line')->execute();

        $this->assertSame(
            ['.env' => self::ENV, 'config/test.key' => 'a-private-key-line'],
            AgentCodingRepositorySecret::filesFor($agent, self::REPO)
        );
        $this->assertSame([], AgentCodingRepositorySecret::filesFor($agent, 'acme/other'));

        $raw = (string) DB::connection('intelligence')->table('agent_coding_repository_secrets')
            ->where('agent_id', $agent->getId())
            ->value('files');
        $this->assertStringNotContainsString('s3cret-db-pass', $raw, 'Stored encrypted, not in plain text.');

        new SetCodingRepositorySecretsAction($agent, self::REPO, '.env', null)->execute();
        $this->assertSame(['config/test.key' => 'a-private-key-line'], AgentCodingRepositorySecret::filesFor($agent, self::REPO));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathsOutsideTheRepository(): array
    {
        return [
            'absolute' => ['/etc/passwd'],
            'climbs out' => ['../outside.env'],
            'kanvas scratch' => ['.kanvas/agent.md'],
            'recipe' => ['.kanvas-setup/setup.sh'],
            'git' => ['.git/config'],
            'opencode config' => ['opencode.json'],
            'opencode config behind ./' => ['./opencode.json'],
            'kanvas scratch behind ./' => ['./.kanvas/agent.md'],
            'empty' => ['  '],
        ];
    }

    #[DataProvider('pathsOutsideTheRepository')]
    public function testAPathOutsideTheRepositoryOrOwnedByKanvasIsRefused(string $path): void
    {
        $this->expectException(ValidationException::class);

        new SetCodingRepositorySecretsAction($this->makeAgent(), self::REPO, $path, 'x')->execute();
    }

    public function testTheRedactorMasksLongValuesAndLeavesShortOnesAlone(): void
    {
        $redactor = SessionSecretRedactor::fromFiles(['.env' => self::ENV]);

        $said = $redactor->redact('Connected with s3cret-db-pass and sk_test_abcdefgh123 in local mode.');

        $this->assertSame('Connected with [secret] and [secret] in local mode.', $said);
    }

    public function testTheRedactorReadsExportLinesJsonCredentialsAndKeyFiles(): void
    {
        $redactor = SessionSecretRedactor::fromFiles([
            '.env' => "export API_TOKEN='tok-1234567890'\n",
            'config/service.json' => '{"client_email": "bot@acme.iam", "private_key": "line-one\\nline-two-secret", "token": "\\u0041BCDEFGHIJ"}',
            'config/key.pem' => "-----BEGIN KEY-----\nTWFueSBoYW5kcyBtYWtlIGxpZ2h0IHdvcms=\n-----END KEY-----",
        ]);

        $said = $redactor->redact(
            'tok-1234567890 / bot@acme.iam / line-one\\nline-two-secret / line-one' . "\n" . 'line-two-secret'
            . ' / TWFueSBoYW5kcyBtYWtlIGxpZ2h0IHdvcms= / ABCDEFGHIJ'
        );

        $this->assertSame('[secret] / [secret] / [secret] / [secret] / [secret] / [secret]', $said);
    }

    public function testTheRedactorMasksWhatIsLoadedWhenTheLineHasAComment(): void
    {
        $redactor = SessionSecretRedactor::fromFiles([
            '.env' => "API_KEY=abcd1234efgh # sandbox\nTOKEN=\"quoted-value-9\" # old\nHASHED=with#inside99",
        ]);

        $this->assertSame(
            '[secret] [secret] [secret]',
            $redactor->redact('abcd1234efgh quoted-value-9 with#inside99')
        );
    }

    public function testARunKeepsMaskingWhatItWasGivenAfterAnAdminChangesIt(): void
    {
        [$run] = $this->codingJobInAConversation();
        $run->repo_slug = self::REPO;
        $run->saveOrFail();
        SessionSecretFiles::remember($run, ['old.env' => 'API_KEY=the-first-value']);
        new SetCodingRepositorySecretsAction($run->agent, self::REPO, '.env', 'API_KEY=the-second-value')->execute();

        $redactor = SessionSecretRedactor::for($run->refresh());

        $this->assertSame('[secret] [secret]', $redactor->redact('the-first-value the-second-value'));
        $this->assertSame(['.env', 'old.env'], SessionSecretFiles::paths($run));
        $this->assertStringNotContainsString(
            'the-first-value',
            (string) json_encode(Cache::get('harness:secret-files:' . $run->getId()))
        );
    }

    public function testAPushKeepsTheSecretFilesOutOfTheCommit(): void
    {
        [$run] = $this->codingJobInAConversation();
        $run->repo_slug = self::REPO;
        $run->saveOrFail();
        new SetCodingRepositorySecretsAction($run->agent, self::REPO, 'config/test.env', self::ENV)->execute();
        $push = new PushSessionBranchAction($run->refresh(), 'Change');

        $stage = new ReflectionMethod($push, 'keepSecretsOutOfTheCommit')->invoke($push, '/ws');

        $this->assertStringContainsString("cat-file -e HEAD:'config/test.env'", $stage);
        $this->assertStringContainsString("restore --source=HEAD --staged -- 'config/test.env'", $stage);
        $this->assertStringContainsString("rm --cached -q --ignore-unmatch -- 'config/test.env'", $stage);
        $this->assertTrue(new ReflectionMethod($push, 'isKanvasArtifact')->invoke($push, 'config/test.env'));
    }

    public function testTheProvisionerWritesSecretsPrivateAndHidesThemFromGit(): void
    {
        $ssh = new FakeCodingSshClient(['git -C' => '/ws/.git']);
        [$run] = $this->codingJobInAConversation();
        $action = new ProvisionCodingSessionAction($run, app(Apps::class), static::$cachedUser->getCurrentCompany());

        new ReflectionMethod($action, 'writeSecrets')->invoke($action, $ssh, '/ws', ['config/test.env' => 'K=value12345']);
        new ReflectionMethod($action, 'excludeFromGit')->invoke($action, $ssh, '/ws', ['config/test.env']);

        $this->assertSame('K=value12345', $ssh->files['/ws/config/test.env'] ?? null);
        $this->assertStringContainsString("chmod 600 '/ws/config/test.env'", $ssh->commandStartingWith("mkdir -p '/ws/config'"));
        $this->assertNotSame('', $ssh->commandStartingWith("grep -qxF '/config/test.env'"), 'Added to .git/info/exclude.');
    }

    public function testASecretIsNeverWrittenThroughASymlinkOrOverATrackedFile(): void
    {
        [$run] = $this->codingJobInAConversation();
        $action = new ProvisionCodingSessionAction($run, app(Apps::class), static::$cachedUser->getCurrentCompany());
        $write = new ReflectionMethod($action, 'writeSecrets');

        foreach (['link' => 'symlink', 'tracked' => 'tracked'] as $answer => $message) {
            $ssh = new FakeCodingSshClient(["cd '/ws' && for p" => $answer]);

            try {
                $write->invoke($action, $ssh, '/ws', ['config/test.env' => 'K=value12345']);
                $this->fail('A ' . $answer . ' destination must be refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertSame([], $ssh->files, 'Nothing was written.');
            }
        }
    }

    public function testASecretPathIsExcludedFromGitLiterally(): void
    {
        $ssh = new FakeCodingSshClient(['git -C' => '/ws/.git']);
        [$run] = $this->codingJobInAConversation();
        $action = new ProvisionCodingSessionAction($run, app(Apps::class), static::$cachedUser->getCurrentCompany());

        new ReflectionMethod($action, 'excludeFromGit')->invoke($action, $ssh, '/ws', ['config/test[1].env']);

        $this->assertNotSame('', $ssh->commandStartingWith("grep -qxF '/config/test\\[1\\].env'"));
    }

    public function testAPushIsRefusedWhenACommitOnTheBranchCarriesASecretFile(): void
    {
        [$run] = $this->codingJobInAConversation();
        $run->repo_slug = self::REPO;
        $run->saveOrFail();
        new SetCodingRepositorySecretsAction($run->agent, self::REPO, '.env', self::ENV)->execute();
        $push = new PushSessionBranchAction($run->refresh(), 'Change');
        $check = new ReflectionMethod($push, 'assertNoSecretsInHistory');

        $check->invoke($push, new FakeCodingSshClient(), '/ws');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/secret file/');
        $check->invoke($push, new FakeCodingSshClient(["cd '/ws' && base=" => 'abc123']), '/ws');
    }

    public function testWhatARunSaysIsPostedWithTheSecretsMasked(): void
    {
        Notification::fake();
        [$run] = $this->codingJobInAConversation();
        $run->repo_slug = self::REPO;
        $run->saveOrFail();
        new SetCodingRepositorySecretsAction($run->agent, self::REPO, '.env', self::ENV)->execute();

        new AbsorbHarnessTickAction($run->refresh(), new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(),
            narration: ['The .env has DB_PASSWORD=s3cret-db-pass, so the tests can connect.'],
        ))->execute();

        $posted = Message::query()
            ->whereIn('id', $run->plan->socialChannels->flatMap->messages->pluck('id'))
            ->get()
            ->map(fn (Message $message): string => (string) ($message->message['content'] ?? ''))
            ->filter(fn (string $content): bool => str_contains($content, 'DB_PASSWORD'))
            ->values();

        $this->assertCount(1, $posted);
        $this->assertStringNotContainsString('s3cret-db-pass', (string) $posted->first());
        $this->assertStringContainsString(SessionSecretRedactor::MASK, (string) $posted->first());
    }

    public function testTheCommandListsPathsButNeverValues(): void
    {
        $agent = $this->makeAgent();
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, self::ENV);

        $this->artisan('kanvas:coding:repo-secrets', [
            '--agent' => $agent->getId(),
            '--repo' => 'https://github.com/acme/api',
            '--file' => '.env',
            '--from' => $file,
        ])->assertSuccessful();
        unlink($file);

        $this->artisan('kanvas:coding:repo-secrets', ['--agent' => $agent->getId(), '--repo' => self::REPO, '--list' => true])
            ->expectsOutput('.env')
            ->doesntExpectOutputToContain('s3cret-db-pass')
            ->assertSuccessful();
    }
}
