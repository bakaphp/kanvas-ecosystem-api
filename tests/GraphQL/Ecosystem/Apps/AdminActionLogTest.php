<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Apps;

use GraphQL\Language\AST\DirectiveNode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Enums\AdminCredentialEnum;
use Kanvas\Apps\Models\AdminActionLog;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Apps\Support\LoggableArguments;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Enums\AppEnums;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use RuntimeException;
use Tests\TestCase;

final class AdminActionLogTest extends TestCase
{
    private const string IP = '203.0.113.40';

    /**
     * Mutations the machines behind an app key run all day; a row for each would bury the rest.
     */
    private const array NOT_ADMIN_ACTIONS = [
        'createCities',
        'updateCities',
        'deleteCities',
        'createCountry',
        'updateCountry',
        'deleteCountry',
        'createState',
        'updateState',
        'deleteState',
        'runVoiceAgentTool',
        'captureVoiceLead',
        'recordVoiceTranscript',
        'recordRequestedCallStatus',
        'publicAgentChat',
        'generateCheckoutSession',
        'sendOrderEmail',
        'orderChangeCustomer',
    ];

    private Apps $currentApp;
    private Users $member;
    private AppKey $appKey;
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->currentApp = app(Apps::class);
        $this->member = $this->createUser();
        $this->appKey = new CreateAppKeyAction(
            new AppKeyInput('admin-log-' . fake()->unique()->uuid(), $this->currentApp, $this->member),
            createUserInApp: false
        )->execute();
        $this->session = $this->member->createToken('test')->toArray();
    }

    protected function tearDown(): void
    {
        AdminActionLog::query()->where('users_id', $this->member->getId())->delete();

        parent::tearDown();
    }

    public function testItKeepsWhoDidWhatWithWhichKeyAndFromWhere(): void
    {
        $this->setSetting($this->keyHeader())->assertJsonMissingPath('errors');

        $log = $this->log();

        $this->assertSame('setUserSetting', $log->action);
        $this->assertSame(AdminCredentialEnum::APP_KEY, $log->credential);
        $this->assertSame($this->appKey->client_id, $log->client_id);
        $this->assertSame((int) $this->currentApp->getId(), (int) $log->apps_id);
        $this->assertSame(self::IP, $log->ip);
        $this->assertSame('admin-log-test', $log->user_agent);
        $this->assertTrue($log->succeeded);
        $this->assertNull($log->error);
        $this->assertSame(
            [
                'key' => 'admin_log_test',
                'value' => LoggableArguments::HIDDEN,
                'entity_uuid' => $this->member->uuid,
            ],
            $log->arguments['input']
        );
    }

    public function testAnAccessTokenAndASignInAreToldApartFromTheKey(): void
    {
        $token = AppAccessToken::issue($this->appKey, Sessions::getById($this->session['sessionId']))->token;

        $this->setSetting(['X-Kanvas-Key' => $token]);
        $this->assertSame(AdminCredentialEnum::ACCESS_TOKEN, $this->log()->credential);

        $this->rotate('not-the-password');
        $log = $this->log();
        $this->assertSame(AdminCredentialEnum::LOGIN, $log->credential);
        $this->assertNull($log->client_id);
    }

    public function testARefusedActionIsKeptWithTheReasonAndWithoutThePassword(): void
    {
        $password = 'wrong-' . Str::random(20);

        $this->rotate($password)->assertJsonPath('data', null);

        $log = $this->log();
        $this->assertSame('rotateAppKey', $log->action);
        $this->assertFalse($log->succeeded);
        $this->assertNotEmpty($log->error);
        $this->assertSame(LoggableArguments::HIDDEN, $log->arguments['password']);
        $this->assertStringNotContainsString($password, $log->toJson());
    }

    public function testACallerWithNoKeyLeavesNoRow(): void
    {
        $before = AdminActionLog::query()->where('action', 'setUserSetting')->where('ip', '203.0.113.41')->count();

        $response = $this->setSetting(['X-Forwarded-For' => '203.0.113.41']);

        $this->assertNotNull($response->json('errors'));
        $this->assertSame(
            $before,
            AdminActionLog::query()->where('action', 'setUserSetting')->where('ip', '203.0.113.41')->count()
        );
    }

    public function testAFailedRecordDoesNotFailTheAction(): void
    {
        AdminActionLog::creating(fn () => throw new RuntimeException('no room'));

        try {
            $this->setSetting($this->keyHeader())->assertJsonPath('data.setUserSetting', true);
        } finally {
            AdminActionLog::flushEventListeners();
        }
    }

    public function testOnlyWhatWasActedOnIsReadable(): void
    {
        $hidden = LoggableArguments::HIDDEN;

        $this->assertSame(
            [
                'userId' => '7',
                'systemModule' => 'Lead',
                'roleIds' => ['1', '2'],
                'password' => $hidden,
                'invite_hash' => $hidden,
                'token' => $hidden,
                'input' => [
                    'name' => 'filesystem',
                    'value' => $hidden,
                    'is_active' => true,
                    'custom_fields' => $hidden,
                    'role_ids' => [3, $hidden],
                ],
                'data' => $hidden,
            ],
            LoggableArguments::from([
                'userId' => '7',
                'systemModule' => 'Lead',
                'roleIds' => ['1', '2'],
                'password' => 'a',
                'invite_hash' => 'b',
                'token' => 'c',
                'input' => [
                    'name' => 'filesystem',
                    'value' => ['key' => 'd', 'private_key_id' => 'e'],
                    'is_active' => true,
                    'custom_fields' => [['name' => 'x', 'data' => 'f']],
                    'role_ids' => [3, ['id' => 'g']],
                ],
                'data' => ['key' => 'h'],
            ], ['input'])
        );
    }

    public function testAFreeFormArgumentAndAnAnsweredFailureAreNotTakenAtTheirWord(): void
    {
        $secret = 'sent-' . Str::random(20);

        $this->send(
            'mutation ($data: Mixed!) {
                sendNotificationAnonymousBaseOnTemplate(
                    template_name: "no-such-template", data: $data, email: "someone@example.com", subject: "Hi"
                )
            }',
            $this->keyHeader(),
            ['data' => ['key' => $secret]]
        );
        $log = $this->log();
        $this->assertSame('sendNotificationAnonymousBaseOnTemplate', $log->action);
        $this->assertSame(LoggableArguments::HIDDEN, $log->arguments['data']);
        $this->assertStringNotContainsString($secret, $log->toJson());

        $response = $this->send(
            'mutation ($input: runWorkflowEntityInput!) { runWorkflowFromEntity(input: $input) }',
            $this->keyHeader(),
            [
                'input' => [
                    'entity_namespace' => Users::class,
                    'entity_id' => $this->member->getId(),
                    'action' => 'no-such-action',
                ],
            ]
        );
        $log = $this->log();
        $this->assertSame('runWorkflowFromEntity', $log->action);
        $this->assertFalse($log->succeeded, $response->getContent());
        $this->assertNotEmpty($log->error);
    }

    public function testAMutationAnsweringFalseIsKeptAsNotDone(): void
    {
        $response = $this->send(
            'mutation ($key: String!) { deleteAppSetting(key: $key) }',
            $this->keyHeader(),
            ['key' => 'never-set-' . Str::random(20)]
        );

        $response->assertJsonPath('data.deleteAppSetting', false);
        $this->assertFalse($this->log()->succeeded);
    }

    public function testARefusalKeepsItsReasonAndAnyOtherErrorOnlyItsClass(): void
    {
        $this->rotate('not-the-password');
        $this->assertSame('Current password is incorrect', $this->log()->error);

        $this->send('mutation { retryWebhookCall(id: 0) }', $this->keyHeader(), []);
        $this->assertStringContainsString('Exception', $this->log()->error);
        $this->assertStringNotContainsString(' ', $this->log()->error);
    }

    /**
     * A new mutation behind the app key has to be logged, or listed here as one that should not be.
     */
    public function testEveryAppKeyMutationIsLoggedOrKnowinglyLeftOut(): void
    {
        $missing = [];

        foreach (app(SchemaBuilder::class)->schema()->getMutationType()->getFields() as $name => $field) {
            $directives = array_map(
                fn (DirectiveNode $directive): string => $directive->name->value,
                iterator_to_array($field->astNode->directives)
            );

            if (in_array('guardByAppKey', $directives, true) && ! in_array('logsAdminAction', $directives, true)) {
                $missing[] = $name;
            }
        }

        $this->assertEqualsCanonicalizing(self::NOT_ADMIN_ACTIONS, $missing);
    }

    public function testTheCommandFiltersByAddress(): void
    {
        $this->setSetting($this->keyHeader());

        Artisan::call('kanvas:admin-actions', ['--ip' => self::IP, '--user' => $this->member->getId()]);
        $this->assertStringContainsString('setUserSetting', Artisan::output());

        Artisan::call('kanvas:admin-actions', ['--ip' => '198.51.100.1', '--user' => $this->member->getId()]);
        $this->assertStringNotContainsString('setUserSetting', Artisan::output());
    }

    public function testRowsPastTheRetentionAreDropped(): void
    {
        $this->setSetting($this->keyHeader());
        $this->rotate('not-the-password');
        AdminActionLog::query()
            ->where('users_id', $this->member->getId())
            ->where('action', 'setUserSetting')
            ->update(['created_at' => now()->subDays(AdminActionLog::RETENTION_DAYS + 1)]);

        $this->artisan('model:prune', ['--model' => [AdminActionLog::class]])->assertExitCode(0);

        $this->assertSame('rotateAppKey', $this->log()->action);
        $this->assertSame(1, AdminActionLog::query()->where('users_id', $this->member->getId())->count());
    }

    private function log(): AdminActionLog
    {
        return AdminActionLog::query()->where('users_id', $this->member->getId())->latest('id')->firstOrFail();
    }

    private function keyHeader(): array
    {
        return ['X-Kanvas-Key' => $this->appKey->client_secret_id];
    }

    private function setSetting(array $headers): TestResponse
    {
        return $this->send(
            'mutation ($input: ModuleConfigInput!) { setUserSetting(input: $input) }',
            $headers,
            ['input' => ['key' => 'admin_log_test', 'value' => 'x', 'entity_uuid' => $this->member->uuid]]
        );
    }

    private function rotate(string $password): TestResponse
    {
        return $this->send(
            'mutation ($app: ID!, $password: String!) { rotateAppKey(app: $app, password: $password) { secret } }',
            ['Authorization' => 'Bearer ' . $this->session['token']],
            ['app' => $this->currentApp->key, 'password' => $password]
        );
    }

    /**
     * The suite's signed-in user, and what the last request bound to the container, would otherwise
     * answer for the credential being tested.
     */
    private function send(string $query, array $headers, array $variables): TestResponse
    {
        $this->app['auth']->forgetGuards();
        app()->offsetUnset(AppKey::class);
        app()->offsetUnset(AppAccessToken::class);

        return $this->flushHeaders()
            ->withHeaders([
                AppEnums::KANVAS_APP_HEADER->getValue() => $this->currentApp->key,
                'X-Forwarded-For' => self::IP,
                'User-Agent' => 'admin-log-test',
                ...$headers,
            ])
            ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
    }
}
