<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Baka\Contracts\HashTableInterface;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Apps\Models\Settings;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\Enums\AppEnums;
use Kanvas\Intelligence\Agents\Jobs\AgentReceiverJob;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\UserConfig;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;
use Tests\TestCase;

class SettingsVisibilityTest extends TestCase
{
    private const string VALUE = 'visibility-probe-value';

    private string $suffix;

    /** @var array<int, array{HashTableInterface, string}> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->suffix = Str::lower(Str::random(10));
    }

    /** Redis and the ecosystem connection don't roll back. */
    protected function tearDown(): void
    {
        foreach ($this->written as [$entity, $name]) {
            $entity->del($name);
        }

        parent::tearDown();
    }

    public function testSavedStorageSettingsAreNotPublic(): void
    {
        $value = ['key' => 'a', 'secret' => self::VALUE, 'region' => 'us-east-1'];
        $app = app(Apps::class);
        $key = $app->keys()->first();
        $key->user()->firstOrFail()->assign(RolesEnums::OWNER->value);
        $name = 'storage-' . $this->suffix;
        $this->written[] = [$app, $name];

        $this->graphQL(
            'mutation($id: String!, $input: appSettingInput) { saveAppSettings(id: $id, input: $input) }',
            ['id' => $app->key, 'input' => ['name' => $name, 'value' => $value]],
            [],
            [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $key->client_secret_id]
        )->assertJsonMissingPath('errors');

        $this->assertSame($value, $app->get($name));
        $this->assertSame(0, (int) Settings::where('apps_id', $app->getId())->where('name', $name)->value('is_public'));
        $this->publicAppSettings()->assertDontSee(self::VALUE);
    }

    public function testThePublicListLeavesCredentialsOut(): void
    {
        $app = app(Apps::class);
        $this->writePublic($app, 'client_secret_' . $this->suffix);
        $this->writePublic($app, 'maps_api_key_' . $this->suffix, 'maps-' . $this->suffix);

        $this->publicAppSettings()->assertDontSee(self::VALUE)->assertSee('maps-' . $this->suffix);
        $this->graphQL('query($key: String!) { getAppSettings(key: $key) { settings } }', ['key' => $app->key])
            ->assertSuccessful()
            ->assertDontSee(self::VALUE)
            ->assertSee('maps-' . $this->suffix);
    }

    public function testCompanyAndUserListsLeaveCredentialsOut(): void
    {
        $user = auth()->user();
        $this->writePublic($user, 'refresh_token_' . $this->suffix);
        $this->writePublic($user->getCurrentCompany(), 'client_secret_' . $this->suffix);

        $this->graphQL('{ companySettings { settings } }')
            ->assertJsonMissingPath('errors')
            ->assertDontSee(self::VALUE);
        $this->graphQL('{ me { custom_fields(first: 1000) { data { name value } } } }')
            ->assertJsonMissingPath('errors')
            ->assertSee('refresh_token_' . $this->suffix)
            ->assertDontSee(self::VALUE);
    }

    public function testCustomFieldQueriesLeaveCredentialsOut(): void
    {
        foreach ([auth()->user(), auth()->user()->getCurrentCompany()] as $entity) {
            $plain = 'client_secret_' . $this->suffix;
            $encrypted = 'encrypted_' . $this->suffix;
            $ordinary = 'color_' . $this->suffix;

            $this->write($entity, $plain, self::VALUE);
            $this->write($entity, $ordinary, 'blue-' . $this->suffix);
            $this->written[] = [$entity, $encrypted];
            $entity->setEncrypted($encrypted, self::VALUE);

            foreach ([$plain, $encrypted] as $name) {
                $this->assertSame([null, null], $this->readOne($entity, $name));
            }

            $this->assertSame(['blue-' . $this->suffix, 'blue-' . $this->suffix], $this->readOne($entity, $ordinary));

            foreach ($this->readAll($entity) as $settings) {
                $this->assertArrayNotHasKey($plain, $settings);
                $this->assertArrayNotHasKey($encrypted, $settings);
                $this->assertSame('blue-' . $this->suffix, $settings[$ordinary]);
            }

            $this->assertSame(self::VALUE, $entity->get($plain), 'Server code still reads it.');
            $this->assertSame(self::VALUE, $entity->get($encrypted), 'Server code still reads it.');
        }
    }

    public function testAnApiKeyIsReadableOnlyWhenPublic(): void
    {
        $user = auth()->user();
        $name = 'maps_api_key_' . $this->suffix;

        $this->write($user, $name, self::VALUE);
        $this->assertSame([null, null], $this->readOne($user, $name));

        $user->set($name, self::VALUE, isPublic: true);
        $this->assertSame([self::VALUE, self::VALUE], $this->readOne($user, $name));
    }

    public function testAnAppKeyAloneDoesNotReadCredentials(): void
    {
        $owner = $this->createUser();
        $callers = $this->callersFor($owner);
        $secret = 'client_secret_' . $this->suffix;
        $ordinary = 'color_' . $this->suffix;
        $company = $owner->getCurrentCompany();

        foreach ([app(Apps::class), $company, $owner] as $entity) {
            $this->write($entity, $secret, self::VALUE);
            $this->write($entity, $ordinary, 'blue-' . $this->suffix);
        }

        $receiver = $this->receiverFor($company, $owner);
        $query = '{
            app: adminAppSettings { key value }
            appSecret: adminAppSetting(key: "' . $secret . '")
            appColor: adminAppSetting(key: "' . $ordinary . '")
            company: adminCompanySettings(entity_uuid: "' . $company->uuid . '") { key value }
            companySecret: adminCompanySetting(entity_uuid: "' . $company->uuid . '", key: "' . $secret . '")
            user: userSettings(entity_uuid: "' . $owner->uuid . '") { key value }
            receiverWebhooks(where: { column: ID, operator: EQ, value: ' . $receiver->getId() . ' }) {
                data { configuration }
            }
        }';

        foreach ($callers as $caller => [$credential, $login, $reads]) {
            $data = $this->sendAs($credential, $login, $query)->assertJsonMissingPath('errors')->json('data');

            foreach (['app', 'company', 'user'] as $list) {
                $values = array_column($data[$list], 'value', 'key');
                $this->assertSame($reads ? self::VALUE : null, $values[$secret], "{$caller}: {$list}");
                $this->assertSame('blue-' . $this->suffix, $values[$ordinary], "{$caller}: {$list}");
            }

            $this->assertSame($reads ? self::VALUE : null, $data['appSecret'], $caller);
            $this->assertSame($reads ? self::VALUE : null, $data['companySecret'], $caller);
            $this->assertSame('blue-' . $this->suffix, $data['appColor'], $caller);
            $this->assertEquals(
                ['agent_id' => 1, ...$reads ? ['signing_secret' => self::VALUE] : []],
                $data['receiverWebhooks']['data'][0]['configuration'],
                $caller
            );
        }
    }

    public function testAnAppKeyAloneDoesNotChangeASecret(): void
    {
        $owner = $this->createUser();
        $callers = $this->callersFor($owner);
        [$app, $company] = [app(Apps::class), $owner->getCurrentCompany()];
        $secret = 'client_secret_' . $this->suffix;
        $ordinary = 'color_' . $this->suffix;
        $customField = 'name: "' . $secret . '", system_module_uuid: "' . addslashes(Companies::class)
            . '", entity_id: "' . $company->uuid . '", data: "new"';

        $changes = [
            [$app, 'setAppSetting(input: {key: "' . $secret . '", value: "new"})', 'new'],
            [$app, 'deleteAppSetting(key: "' . $secret . '")', null],
            [$app, 'saveAppSettings(id: "' . $app->key . '", input: {name: "' . $secret . '", value: "new"})', 'new'],
            [$company, 'setCompanySetting(input: {entity_uuid: "' . $company->uuid . '", key: "' . $secret . '", value: "new"})', 'new'],
            [$company, 'deleteCompanySetting(input: {entity_uuid: "' . $company->uuid . '", key: "' . $secret . '", value: ""})', null],
            [$company, 'setCustomField(input: {' . $customField . '})', 'new'],
            [$company, 'deleteCustomField(input: {' . $customField . '})', null],
        ];

        foreach ($callers as $caller => [$credential, $login, $isTrusted]) {
            foreach ($changes as [$entity, $mutation, $after]) {
                $this->written[] = [$entity, $secret];
                $entity->setEncrypted($secret, self::VALUE);

                $response = $this->sendAs($credential, $login, 'mutation { ' . $mutation . ' }');

                $this->assertSame($isTrusted, $response->json('errors') === null, "{$caller}: {$mutation}");
                $this->assertSame($isTrusted ? $after : self::VALUE, $entity->get($secret), "{$caller}: {$mutation}");
                $this->assertSame(! $isTrusted || $after !== null, $entity->isSecret($secret), "{$caller}: {$mutation}");
            }

            $this->written[] = [$app, $ordinary];
            $this->sendAs($credential, $login, 'mutation { setAppSetting(input: {key: "' . $ordinary . '", value: "blue"}) }')
                ->assertJson(['data' => ['setAppSetting' => true]]);
        }
    }

    /**
     * @return array<string, array{string, ?string, bool}> credential, login, and whether it may read credentials
     */
    private function callersFor(Users $owner): array
    {
        $customer = $this->createUser();
        $customer->roles()->detach();
        $owner->assignOwnerOf(app(Apps::class));
        $key = new CreateAppKeyAction(
            new AppKeyInput('visibility-' . $this->suffix, app(Apps::class), $owner),
            createUserInApp: false
        )->execute();
        $session = $owner->createToken('test')->toArray();
        $token = AppAccessToken::issue($key, Sessions::getById($session['sessionId']))->token;

        return [
            'key alone' => [$key->client_secret_id, null, false],
            'key and a customer' => [$key->client_secret_id, $customer->createToken('test')->toArray()['token'], false],
            'key and an owner' => [$key->client_secret_id, $session['token'], true],
            'access token' => [$token, null, true],
        ];
    }

    private function receiverFor(Companies $company, Users $user): ReceiverWebhook
    {
        $action = WorkflowAction::firstOrCreate(['model_name' => AgentReceiverJob::class], ['name' => 'Agent Receiver']);
        $receiver = new ReceiverWebhook();
        $receiver->apps_id = app(Apps::class)->getId();
        $receiver->companies_id = $company->getId();
        $receiver->users_id = $user->getId();
        $receiver->action_id = $action->getId();
        $receiver->name = 'visibility-' . $this->suffix;
        $receiver->configuration = ['agent_id' => 1, 'signing_secret' => self::VALUE];
        $receiver->is_active = false;
        $receiver->saveOrFail();

        return $receiver;
    }

    private function sendAs(string $credential, ?string $login, string $query): TestResponse
    {
        $this->flushHeaders();
        auth()->forgetGuards();
        app()->offsetUnset(AppKey::class);
        app()->offsetUnset(AppAccessToken::class);

        return $this->withHeaders([
            AppEnums::KANVAS_APP_HEADER->getValue() => app(Apps::class)->key,
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $credential,
            ...$login ? ['Authorization' => 'Bearer ' . $login] : [],
        ])->postJson('/graphql', ['query' => $query]);
    }

    private function write(HashTableInterface $entity, string $name, string $value): void
    {
        $this->written[] = [$entity, $name];
        $entity->set($name, $value);
    }

    /** Straight to the row: `set()` does not flag a credential as public. */
    private function writePublic(HashTableInterface $entity, string $name, string $value = self::VALUE): void
    {
        $this->write($entity, $name, $value);

        [$model, $column] = match (true) {
            $entity instanceof Apps => [Settings::class, 'apps_id'],
            $entity::class === auth()->user()::class => [UserConfig::class, 'users_id'],
            default => [CompaniesSettings::class, 'companies_id'],
        };

        $model::where($column, $entity->getId())->where('name', $name)->update(['is_public' => 1]);
    }

    private function publicAppSettings(): TestResponse
    {
        return $this->graphQL('{ appSetting { settings } }')->assertJsonMissingPath('errors');
    }

    /** @return array{mixed, mixed} the query and the deprecated mutation */
    private function readOne(HashTableInterface $entity, string $name): array
    {
        return $this->read($entity, $name, 'customField', 'getCustomField');
    }

    /** @return array{mixed, mixed} the query and the deprecated mutation */
    private function readAll(HashTableInterface $entity): array
    {
        return $this->read($entity, 'any', 'customFields', 'getAllCustomField');
    }

    private function read(
        HashTableInterface $entity,
        string $name,
        string $query,
        string $mutation
    ): array {
        $input = ['name' => $name, 'system_module_uuid' => $entity::class, 'entity_id' => $entity->uuid];

        $viaQuery = $this->graphQL(
            'query($name: String!, $system_module_uuid: String!, $entity_id: String!) {
                ' . $query . '(name: $name, system_module_uuid: $system_module_uuid, entity_id: $entity_id)
            }',
            $input
        )->assertJsonMissingPath('errors');
        $viaMutation = $this->graphQL(
            'mutation($input: CustomFieldInput!) { ' . $mutation . '(input: $input) }',
            ['input' => $input]
        )->assertJsonMissingPath('errors');

        return [$viaQuery->json('data.' . $query), $viaMutation->json('data.' . $mutation)];
    }
}
