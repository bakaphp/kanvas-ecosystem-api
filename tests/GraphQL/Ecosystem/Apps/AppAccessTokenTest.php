<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Apps;

use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Enums\AppEnums;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AppAccessTokenTest extends TestCase
{
    private const string CREATE = 'mutation ($app: ID!) { createAppAccessToken(app: $app) { token expires_in } }';
    private const string SECRETS = '{ apps(first: 100) { data { key secrets { client_id client_secret_id } } } }';
    private const string PASSWORD = 'Current-2026!';
    private const string ADMIN_ONLY = '{ appUsers(first: 1) { data { id } } }';

    private Apps $currentApp;
    private Users $member;
    private AppKey $appKey;
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        config(['kanvas.app_key.access_token_seconds' => 3600]);

        $this->currentApp = app(Apps::class);
        $this->member = $this->createUser();
        $this->appKey = $this->keyFor($this->member);
        $this->session = $this->member->createToken('test')->toArray();
    }

    public function testASignedInMemberOpensTheAppWithoutItsKey(): void
    {
        $response = $this->createAccessToken()->assertJsonMissing(['errors']);

        $token = $response->json('data.createAppAccessToken.token');

        $this->assertNotEmpty($token);
        $this->assertSame(3600, $response->json('data.createAppAccessToken.expires_in'));
        $this->assertStringNotContainsString($this->appKey->client_secret_id, $response->getContent());

        $this->send(self::ADMIN_ONLY, ['X-Kanvas-Key' => $token])
            ->assertOk()
            ->assertJsonMissingPath('errors');
    }

    public function testItActsAsTheKeyOwner(): void
    {
        $this->send('{ me { id } }', ['X-Kanvas-Key' => $this->accessToken()])
            ->assertJsonPath('data.me.id', (string) $this->member->getId());
    }

    public function testOnlyTheKeyItselfCountsAsUse(): void
    {
        $this->send('{ me { id } }', ['X-Kanvas-Key' => $this->accessToken()])->assertJsonMissingPath('errors');
        $this->assertNull($this->appKey->refresh()->last_used_date);

        $this->send('{ me { id } }', ['X-Kanvas-Key' => $this->appKey->client_secret_id]);
        $this->assertNotNull($this->appKey->refresh()->last_used_date);
    }

    public function testAnAccessTokenCannotReadKeys(): void
    {
        config(['kanvas.app_key.secret_readable' => true]);

        $response = $this->send(self::SECRETS, ['X-Kanvas-Key' => $this->accessToken()]);

        $this->assertNotEmpty($response->json('errors'));
        $this->assertStringNotContainsString($this->appKey->client_secret_id, $response->getContent());
    }

    public function testAMemberReadsTheirKeyWhenKeysAreReadable(): void
    {
        config(['kanvas.app_key.secret_readable' => true]);

        $response = $this->send(self::SECRETS, ['Authorization' => 'Bearer ' . $this->session['token']]);

        $this->assertStringContainsString($this->appKey->client_secret_id, $response->getContent());
    }

    public function testKeysAreNotAnswered(): void
    {
        $secret = $this->appKey->client_secret_id;

        foreach ([['Authorization' => 'Bearer ' . $this->session['token']], ['X-Kanvas-Key' => $secret]] as $headers) {
            $response = $this->send(self::SECRETS, $headers)->assertJsonMissingPath('errors');

            $this->assertStringNotContainsString($secret, $response->getContent());
            $this->assertStringContainsString('****' . substr($secret, -4), $response->getContent());
        }

        $this->send(self::ADMIN_ONLY, ['X-Kanvas-Key' => $secret])->assertJsonMissingPath('errors');
        $this->send(self::ADMIN_ONLY, ['X-Kanvas-Key' => $this->accessToken()])->assertJsonMissingPath('errors');
    }

    public function testNeitherAKeyNorAnAccessTokenOpensAnApp(): void
    {
        foreach ([$this->appKey->client_secret_id, $this->accessToken()] as $credential) {
            $this->assertRefused($this->createAccessToken(['X-Kanvas-Key' => $credential]));
        }
    }

    public function testAMemberWithoutAKeyIsRefused(): void
    {
        $token = $this->createUser()->createToken('test')->toArray()['token'];

        $this->assertRefused($this->createAccessToken(['Authorization' => 'Bearer ' . $token]));
    }

    public function testAMemberWithALockedKeyIsRefused(): void
    {
        $this->appKey->expires_at = now()->subDay()->toDateTimeString();
        $this->appKey->saveOrFail();

        $this->assertRefused($this->createAccessToken());
    }

    public function testAnUnknownAppIsRefused(): void
    {
        $this->assertRefused($this->createAccessToken(app: fake()->uuid()));
    }

    public function testSigningOutEndsIt(): void
    {
        $token = $this->accessToken();
        Sessions::query()->where('id', $this->session['sessionId'])->delete();

        $this->assertExpired($token);
    }

    public function testLockingTheKeyEndsIt(): void
    {
        $token = $this->accessToken();
        $this->appKey->expires_at = now()->subDay()->toDateTimeString();
        $this->appKey->saveOrFail();

        $this->assertExpired($token);
    }

    public function testRevokingTheKeyEndsIt(): void
    {
        $token = $this->accessToken();
        $this->appKey->softDelete();

        $this->assertExpired($token);
    }

    public function testItExpires(): void
    {
        config(['kanvas.app_key.access_token_seconds' => -1]);

        $this->assertExpired($this->accessToken());
    }

    public function testItEndsWithTheSignIn(): void
    {
        Sessions::query()->where('id', $this->session['sessionId'])->update(['expires_at' => now()->addMinutes(5)]);

        $expiresIn = $this->createAccessToken()->json('data.createAppAccessToken.expires_in');

        $this->assertGreaterThan(0, $expiresIn);
        $this->assertLessThanOrEqual(300, $expiresIn);
    }

    public function testItEndsWithTheKey(): void
    {
        $this->appKey->expires_at = now()->addMinutes(5)->toDateTimeString();
        $this->appKey->saveOrFail();

        $expiresIn = $this->createAccessToken()->json('data.createAppAccessToken.expires_in');

        $this->assertGreaterThan(0, $expiresIn);
        $this->assertLessThanOrEqual(300, $expiresIn);
    }

    public function testItNamesTheAppItOpens(): void
    {
        $claims = json_decode(base64_decode(strtr(explode('.', $this->accessToken())[1], '-_', '+/')), true);

        $this->assertSame($this->currentApp->key, $claims['aud']);
    }

    public function testAnAccessTokenCannotStartOnboarding(): void
    {
        $response = $this->send(
            'mutation { startOnboarding(input: { app_name: "Access token test" }) { app_key } }',
            ['X-Kanvas-Key' => $this->accessToken()]
        );

        $this->assertNotEmpty($response->json('errors'));
        $this->assertNull($response->json('data.startOnboarding'));
    }

    #[DataProvider('signInDetailMutations')]
    public function testAnAccessTokenCannotChangeSignInDetails(string $mutation, string $input): void
    {
        $profile = $this->member->getAppProfile($this->currentApp);
        $profile->password = Hash::make(self::PASSWORD);
        $profile->saveOrFail();
        $before = $this->signInDetails();
        $query = 'mutation { ' . $mutation . '(' . str_replace('UUID', $this->member->uuid, $input) . ') }';

        $response = $this->send($query, ['X-Kanvas-Key' => $this->accessToken()]);

        $this->assertStringContainsString('Not available with an access token', $response->getContent());
        $this->assertNull($response->json('data.' . $mutation));
        $this->assertSame($before, $this->signInDetails());
    }

    public static function signInDetailMutations(): array
    {
        return [
            'own password' => [
                'changePassword',
                'current_password: "' . self::PASSWORD . '", new_password: "Changed-2026!", '
                    . 'new_password_confirmation: "Changed-2026!"',
            ],
            'password by uuid' => ['appUserUpdatePassword', 'uuid: "UUID", password: "Changed-2026!"'],
            'password reset' => ['appResetUserPassword', 'user_id: "UUID", password: "Changed-2026!"'],
            'another email' => ['appUserUpdateEmail', 'uuid: "UUID", email: "changed@example.com"'],
            'own email' => ['updateEmail', 'email: "changed@example.com"'],
        ];
    }

    public function testThePermanentKeyStillChangesAPassword(): void
    {
        $before = $this->signInDetails();

        $this->send(
            'mutation { appUserUpdatePassword(uuid: "' . $this->member->uuid . '", password: "Changed-2026!") }',
            ['X-Kanvas-Key' => $this->appKey->client_secret_id]
        )->assertJsonPath('data.appUserUpdatePassword', true);

        $this->assertNotSame($before, $this->signInDetails());
    }

    public function testAnAccessTokenCannotEnrollAMachine(): void
    {
        $token = $this->accessToken();
        $this->startAsNewVisitor();

        $this->withHeaders([AppEnums::KANVAS_APP_HEADER->getValue() => $this->currentApp->key, 'X-Kanvas-Key' => $token])
            ->postJson('/v1/runner/enroll', ['hostname' => 'access-token-test', 'os' => 'linux'])
            ->assertForbidden()
            ->assertJsonMissingPath('token');
    }

    public function testATamperedTokenIsRefused(): void
    {
        [$header, $claims, $signature] = explode('.', $this->accessToken());

        $this->assertExpired($header . '.' . $claims . '.' . strrev($signature));
        $this->assertExpired('not.a.token');
    }

    public function testALoginTokenAndAnAccessTokenAreNotInterchangeable(): void
    {
        $this->assertExpired($this->session['token']);

        $response = $this->send('{ me { id } }', ['Authorization' => 'Bearer ' . $this->accessToken()]);

        $this->assertNull($response->json('data.me.id'));
    }

    public function testThePermanentKeyKeepsWorking(): void
    {
        $this->send(self::ADMIN_ONLY, ['X-Kanvas-Key' => $this->appKey->client_secret_id])
            ->assertOk()
            ->assertJsonMissingPath('errors');
    }

    private function keyFor(Users $user): AppKey
    {
        return new CreateAppKeyAction(
            new AppKeyInput('access-token-test-' . fake()->unique()->uuid(), $this->currentApp, $user),
            createUserInApp: false
        )->execute();
    }

    private function accessToken(): string
    {
        return AppAccessToken::issue($this->appKey, Sessions::getById($this->session['sessionId']))->token;
    }

    private function createAccessToken(?array $headers = null, ?string $app = null): TestResponse
    {
        return $this->send(
            self::CREATE,
            $headers ?? ['Authorization' => 'Bearer ' . $this->session['token']],
            ['app' => $app ?? $this->currentApp->key]
        );
    }

    private function signInDetails(): array
    {
        $profile = $this->member->getAppProfile($this->currentApp)->refresh();

        return [$this->member->refresh()->email, $profile->email, $profile->password];
    }

    /**
     * The suite's signed-in user, and what the last request bound to the container, would otherwise
     * answer for the credential being tested.
     */
    private function startAsNewVisitor(): void
    {
        $this->app['auth']->forgetGuards();
        app()->offsetUnset(AppKey::class);
        app()->offsetUnset(AppAccessToken::class);
        $this->flushHeaders();
    }

    private function send(string $query, array $headers, array $variables = []): TestResponse
    {
        $this->startAsNewVisitor();

        return $this
            ->withHeaders([AppEnums::KANVAS_APP_HEADER->getValue() => $this->currentApp->key, ...$headers])
            ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
    }

    private function assertExpired(string $token): void
    {
        $this->send('{ me { id } }', ['X-Kanvas-Key' => $token])
            ->assertUnauthorized()
            ->assertJson(['message' => 'Access token expired']);
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertNotEmpty($response->json('errors'));
        $this->assertNull($response->json('data.createAppAccessToken'));
    }
}
