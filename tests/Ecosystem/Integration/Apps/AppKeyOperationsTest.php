<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Apps;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Actions\CheckAppKeyOperationAction;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Enums\AppKeyOperationResultEnum;
use Kanvas\Apps\Enums\AppKeyOperationsModeEnum;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\AppKeyOperation;
use Kanvas\Apps\Models\AppKeySource;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Tests\TestCase;

final class AppKeyOperationsTest extends TestCase
{
    private const string ME = '{ me { id } }';
    private const string SETTINGS = '{ adminAppSettings { key } }';
    private const string COMMAND = 'kanvas:app-key-operations';

    private Apps $currentApp;
    private Users $member;
    private AppKey $appKey;
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->member = $this->createUser();
        $this->appKey = new CreateAppKeyAction(
            new AppKeyInput('operations-' . fake()->unique()->uuid(), $this->currentApp, $this->member),
            createUserInApp: false
        )->execute();
        $this->session = $this->member->createToken('test')->toArray();
    }

    protected function tearDown(): void
    {
        AppKeyOperation::query()->where('client_id', $this->appKey->client_id)->delete();
        AppKeySource::query()->where('client_id', $this->appKey->client_id)->delete();

        parent::tearDown();
    }

    public function testAnOpenKeyRunsAnythingAndNothingIsRecorded(): void
    {
        $this->send(self::ME)->assertJsonMissingPath('errors');
        $this->send(self::SETTINGS)->assertJsonMissingPath('errors');

        $this->assertSame(0, $this->recorded()->count());
    }

    public function testRecordingRefusesNothing(): void
    {
        $this->operations(['--record' => true])->assertExitCode(0)->run();

        $this->send(self::ME, agent: 'Shop/1 CFNetwork/3896')->assertJsonMissingPath('errors');
        $this->send(self::SETTINGS, signedIn: true, agent: 'okhttp/4.9')->assertJsonMissingPath('errors');

        $this->assertSame(
            [['adminAppSettings', true, 'okhttp/4.9'], ['me', false, 'Shop/1']],
            $this->recorded()->orderBy('operation')->get()
                ->map(fn (AppKeyOperation $used) => [$used->operation, $used->signed_in, $used->client])
                ->all()
        );
    }

    public function testAnOperationIsWrittenOnceUntilItIsDueAgain(): void
    {
        // Redis would not follow the test's clock.
        config(['cache.default' => 'array']);
        $this->freezeSecond();
        $firstSeen = now()->toDateTimeString();
        $this->operations(['--record' => true])->run();

        $this->send('{ a: me { id } b: me { id } }');
        $this->travel(59)->minutes();
        $this->send(self::ME);
        $this->assertSame([$firstSeen], $this->recorded()->pluck('last_seen_at')->all());

        $this->travel(2)->minutes();
        $this->send(self::ME);
        $this->assertSame([now()->toDateTimeString()], $this->recorded()->pluck('last_seen_at')->all());
    }

    public function testItRecordsWhatTheListDidWithAnOperation(): void
    {
        $this->enforce('me');

        $this->send(self::ME);
        $this->send(self::SETTINGS);
        $this->send(self::SETTINGS, signedIn: true);

        $this->assertSame(
            [
                ['adminAppSettings', false, AppKeyOperationResultEnum::REFUSED],
                ['adminAppSettings', true, AppKeyOperationResultEnum::WITHOUT_KEY],
                ['me', false, AppKeyOperationResultEnum::ALLOWED],
            ],
            $this->recorded()->orderBy('operation')->orderBy('signed_in')->get()
                ->map(fn (AppKeyOperation $used) => [$used->operation, $used->signed_in, $used->result])
                ->all()
        );
        $this->operations([])->expectsOutputToContain('without_key')->assertExitCode(0)->run();
    }

    public function testAChangedResultIsWrittenWithoutWaiting(): void
    {
        $this->operations(['--record' => true])->run();
        $this->send(self::SETTINGS);
        $this->assertSame([AppKeyOperationResultEnum::ALLOWED], $this->recorded()->pluck('result')->all());

        $this->operations(['--allow' => ['me'], '--enforce' => true, '--force' => true])->run();
        $this->assertRefused($this->send(self::SETTINGS));
        $this->assertSame([AppKeyOperationResultEnum::REFUSED], $this->recorded()->pluck('result')->all());

        $this->operations(['--allow' => ['adminAppSettings']])->run();
        $this->send(self::SETTINGS)->assertJsonMissingPath('errors');
        $this->assertSame([AppKeyOperationResultEnum::ALLOWED], $this->recorded()->pluck('result')->all());
    }

    public function testAFailedWriteIsTriedAgain(): void
    {
        $this->operations(['--record' => true])->run();
        $check = $this->check();

        AppKeyOperation::creating(fn () => throw new RuntimeException('Not written'));

        try {
            $this->assertSame(AppKeyOperationResultEnum::ALLOWED, $check->execute());
            $this->assertSame(0, $this->recorded()->count());
        } finally {
            AppKeyOperation::flushEventListeners();
        }

        $this->assertSame(AppKeyOperationResultEnum::ALLOWED, $check->execute());
        $this->assertSame(1, $this->recorded()->count());
    }

    public function testTheListHoldsOnEveryGraphQLEndpoint(): void
    {
        $this->enforce('me');

        foreach (['/graphql', '/2026-01-graphql'] as $endpoint) {
            $this->send(self::ME, endpoint: $endpoint)
                ->assertJsonMissingPath('errors')
                ->assertJsonPath('data.me.id', $this->memberId());
            $this->assertRefused($this->send(self::SETTINGS, endpoint: $endpoint), $endpoint);
        }
    }

    public function testAResultHeldBackByTheLimitIsWrittenOnceItLifts(): void
    {
        $limit = 'app-key-operations:' . $this->appKey->client_id;
        $this->operations(['--record' => true])->run();
        $this->check()->execute();

        $this->operations(['--allow' => ['regions'], '--enforce' => true, '--force' => true])->run();
        RateLimiter::increment($limit, 3600, 1000);
        $this->assertSame(AppKeyOperationResultEnum::REFUSED, $this->check()->execute());
        $this->assertSame([AppKeyOperationResultEnum::ALLOWED], $this->recorded()->pluck('result')->all());

        RateLimiter::clear($limit);
        $this->check()->execute();
        $this->assertSame([AppKeyOperationResultEnum::REFUSED], $this->recorded()->pluck('result')->all());
    }

    public function testACallerCannotFillTheRecord(): void
    {
        $this->operations(['--record' => true])->run();
        RateLimiter::increment('app-key-operations:' . $this->appKey->client_id, 3600, 1000);

        $this->assertSame(AppKeyOperationResultEnum::ALLOWED, $this->check()->execute());
        $this->assertSame(0, $this->recorded()->count());
    }

    public function testOnlyWhatIsOnTheListRuns(): void
    {
        $this->enforce('me');

        $this->send(self::ME)->assertJsonMissingPath('errors')->assertJsonPath('data.me.id', $this->memberId());

        foreach ([
            self::SETTINGS,
            '{ me: adminAppSettings { key } }',
            'query me { ...f } fragment f on Query { adminAppSettings { key } }',
            'mutation { setAppSetting(input: {key: "operations-test", value: "1"}) }',
            'mutation { me: setAppSetting(input: {key: "operations-test", value: "1"}) }',
        ] as $query) {
            $this->assertRefused($this->send($query), $query);

            // With a login it goes on without the key, and these fields need one.
            $response = $this->send($query, signedIn: true);
            $this->assertNotEmpty($response->json('errors'), $query);
            $this->assertEmpty(array_filter($response->json('data') ?? []), $query);
        }

        $this->assertNull($this->currentApp->get('operations-test'));
    }

    public function testEveryOperationOfARequestIsChecked(): void
    {
        $this->enforce('me');

        $response = $this->send('{ first: me { id } second: adminAppSetting(key: "x") third: me { id } }');

        $this->assertRefused($response);
        $response->assertJsonPath('data.first.id', $this->memberId())->assertJsonPath('data.second', null);
    }

    public function testAnythingElseRunsWithTheLoginAndNotTheKey(): void
    {
        $stranger = $this->createUser();
        $own = $this->personOf($this->member);
        $strangers = $this->personOf($stranger);
        $query = $this->peoples($own, $strangers);
        $atStrangers = [AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $this->branchOf($stranger)->uuid];

        $this->assertEqualsCanonicalizing(
            [$own, $strangers],
            $this->send("{ {$query} }", signedIn: true)->json('data.peoples.data.*.id')
        );
        $this->assertSame(
            [$strangers],
            $this->send("{ {$query} }", signedIn: true, headers: $atStrangers)->json('data.peoples.data.*.id')
        );

        $this->enforce('me');

        foreach ([[], $atStrangers] as $headers) {
            foreach (["{ {$query} }", "{ me { id } {$query} }", "{ {$query} me { id } }"] as $request) {
                $response = $this->send($request, signedIn: true, headers: $headers);

                $response->assertJsonMissingPath('errors');
                $this->assertSame([$own], $response->json('data.peoples.data.*.id'), $request);
            }
        }

        $this->assertRefused($this->send("{ {$query} }"));
        $this->assertRefused($this->send("{ {$query} }", headers: $atStrangers));
        $this->send("{ {$query} }", headers: ['Authorization' => 'Bearer not-a-token'])
            ->assertJsonMissingPath('data.peoples');
    }

    public function testTheKeyIsGoneForTheRestOfTheRequest(): void
    {
        $this->enforce('adminAppSetting');
        $peoples = $this->peoples($this->personOf($this->member));
        $setting = 'setting: adminAppSetting(key: "operations-test")';

        $this->send("{ {$setting} {$peoples} }", signedIn: true)
            ->assertJsonMissingPath('errors')
            ->assertJsonCount(1, 'data.peoples.data');

        $this->send("{ {$peoples} {$setting} }", signedIn: true)
            ->assertJsonCount(1, 'data.peoples.data')
            ->assertJsonCount(1, 'errors')
            ->assertJsonPath('errors.0.path', ['setting']);
    }

    public function testTheHoldersReachIntoACompanyGoesWithTheKey(): void
    {
        $branch = $this->branchOf($this->createUser());
        $ownCompanyId = $this->member->currentCompanyId();
        app()->scoped(CompaniesBranches::class, fn () => $branch);
        app()->scoped(AppKey::class, fn () => $this->appKey);

        $this->assertSame($branch->companies_id, $this->member->currentCompanyId());

        app()->offsetUnset(AppKey::class);

        $this->assertSame($ownCompanyId, $this->member->currentCompanyId());
    }

    public function testFieldsInsideAnAllowedOperationAreNotOperations(): void
    {
        $this->enforce('me');

        $this->send('{ me { id companies { id } } }')->assertJsonMissingPath('errors');

        $this->assertSame(['me'], $this->recorded()->pluck('operation')->all());
    }

    public function testAnOperationCanNeedASignedInPerson(): void
    {
        $this->operations(['--allow-signed-in' => ['me'], '--enforce' => true])->assertExitCode(0)->run();

        $this->assertRefused($this->send(self::ME));
        $this->send(self::ME, headers: ['Authorization' => 'Bearer not-a-token'])->assertJsonMissingPath('data.me.id');
        $this->send(self::ME, signedIn: true)
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.me.id', $this->memberId());
    }

    public function testAnAccessTokenIsNotHeldToTheList(): void
    {
        $this->enforce('me');
        $token = AppAccessToken::issue($this->appKey, Sessions::getById($this->session['sessionId']))->token;

        $this->send(self::SETTINGS, headers: [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $token])
            ->assertJsonMissingPath('errors');
        $this->assertSame(0, $this->recorded()->count());
    }

    public function testALimitedKeyIsNotALoginOutsideGraphQL(): void
    {
        $this->assertNotSame(401, $this->enroll());

        $this->enforce('me');

        $this->assertSame(401, $this->enroll());
        $this->assertFalse(app()->bound(AppKey::class));
    }

    public function testRotatingTheKeyKeepsItsLimit(): void
    {
        $this->enforce('me');

        $this->artisan('kanvas:app-key-revoke', [...$this->arguments(), '--rotate' => true, '--force' => true])
            ->assertExitCode(0)->run();
        $this->appKey = $this->storedKey();

        $this->assertRefused($this->send(self::SETTINGS));
    }

    public function testTheListIsKeptWhenTheLimitIsTurnedOff(): void
    {
        $this->operations([
            '--allow' => ['me, products', 'orders'],
            '--allow-signed-in' => ['appUsers'],
            '--enforce' => true,
        ])->run();
        $this->operations(['--remove' => ['orders'], '--off' => true])->assertExitCode(0)->run();

        $key = $this->storedKey();
        $this->assertSame(AppKeyOperationsModeEnum::OPEN, $key->operations_mode);
        $this->assertEquals(['appUsers' => true, 'me' => false, 'products' => false], $key->allowed_operations);
        $this->send(self::SETTINGS)->assertJsonMissingPath('errors');
    }

    public function testAnEmptyListIsNotEnforced(): void
    {
        $this->operations(['--enforce' => true])->assertExitCode(1)->run();
        $this->assertFalse($this->storedKey()->enforcesOperations());

        $this->enforce('me');
        $this->operations(['--remove' => ['me']])->assertExitCode(1)->run();
        $this->assertEquals(['me' => false], $this->storedKey()->allowed_operations);
    }

    public function testOptionsThatDoNotMakeSenseAreRefused(): void
    {
        foreach ([
            ['--record' => true, '--enforce' => true],
            ['--allow' => ['me { id }']],
            ['--allow' => ['me'], '--allow-signed-in' => ['me']],
        ] as $options) {
            $this->operations($options)->assertExitCode(1)->run();
        }

        $this->assertNull($this->storedKey()->allowed_operations);
    }

    public function testItAsksBeforeRefusingAnOperationInUse(): void
    {
        $this->operations(['--record' => true])->run();
        $this->send(self::SETTINGS);
        $question = 'Save the list?';
        $options = ['--allow' => ['me'], '--enforce' => true];

        $this->operations($options)
            ->expectsOutputToContain('adminAppSettings')
            ->expectsConfirmation($question, 'no')
            ->assertExitCode(0)
            ->run();
        $this->assertSame(AppKeyOperationsModeEnum::RECORD, $this->storedKey()->operations_mode);

        $this->operations($options)->expectsConfirmation($question, 'yes')->assertExitCode(0)->run();
        $this->assertTrue($this->storedKey()->enforcesOperations());
    }

    public function testItShowsWhatTheKeyRuns(): void
    {
        $this->operations(['--record' => true, '--allow' => ['me']])->run();
        $this->send(self::ME, agent: 'Shop/1 CFNetwork/3896');

        $this->operations([])
            ->expectsOutputToContain('operations: record')
            ->expectsOutputToContain('Shop/1')
            ->assertExitCode(0)
            ->run();
    }

    private function check(): CheckAppKeyOperationAction
    {
        return new CheckAppKeyOperationAction(
            appKey: $this->storedKey(),
            operation: 'me',
            signedIn: false,
            ip: '203.0.113.7',
        );
    }

    private function enforce(string ...$operations): void
    {
        $this->operations(['--allow' => $operations, '--enforce' => true])->assertExitCode(0)->run();
    }

    private function operations(array $options): PendingCommand
    {
        return $this->artisan(self::COMMAND, [...$this->arguments(), ...$options]);
    }

    private function arguments(): array
    {
        return ['app_id' => $this->currentApp->getId(), '--key' => $this->appKey->client_id];
    }

    private function storedKey(): AppKey
    {
        return AppKey::query()->disableCache()->where('client_id', $this->appKey->client_id)->sole();
    }

    private function recorded(): mixed
    {
        return AppKeyOperation::query()->where('client_id', $this->appKey->client_id);
    }

    private function personOf(Users $user): string
    {
        return (string) People::factory()
            ->withCompanyId($user->currentCompanyId())
            ->withUserId($user->getId())
            ->create()
            ->getId();
    }

    private function peoples(string ...$ids): string
    {
        return 'peoples(where: { column: ID, operator: IN, value: [' . implode(', ', $ids) . '] }) { data { id } }';
    }

    private function branchOf(Users $user): CompaniesBranches
    {
        return $user->getCurrentCompany()->branches()->firstOrFail();
    }

    private function memberId(): string
    {
        return (string) $this->member->getId();
    }

    private function send(
        string $query,
        bool $signedIn = false,
        string $agent = 'test-client',
        array $headers = [],
        string $endpoint = '/graphql'
    ): TestResponse {
        $this->forgetCaller();

        return $this->withHeaders([
            AppEnums::KANVAS_APP_HEADER->getValue() => $this->currentApp->key,
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $this->appKey->client_secret_id,
            'User-Agent' => $agent,
            ...$signedIn ? ['Authorization' => 'Bearer ' . $this->session['token']] : [],
            ...$headers,
        ])->postJson($endpoint, ['query' => $query]);
    }

    private function enroll(): int
    {
        $this->forgetCaller();

        return $this->withHeaders([
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $this->appKey->client_secret_id,
        ])->postJson('/v1/runner/enroll', ['hostname' => 'operations-test', 'os' => 'linux'])->getStatusCode();
    }

    private function forgetCaller(): void
    {
        $this->flushHeaders();
        auth()->forgetGuards();
        app()->offsetUnset(AppKey::class);
        app()->offsetUnset(AppAccessToken::class);
        app()->offsetUnset(CompaniesBranches::class);
    }

    private function assertRefused(TestResponse $response, string $message = ''): void
    {
        $this->assertStringContainsString('This app key cannot be used for', (string) $response->getContent(), $message);
    }
}
