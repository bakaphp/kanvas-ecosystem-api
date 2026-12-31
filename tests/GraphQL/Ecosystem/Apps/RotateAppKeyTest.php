<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Apps;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Apps\Notifications\AppKeyRotatedNotification;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Enums\AppEnums;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class RotateAppKeyTest extends TestCase
{
    private const string PASSWORD = 'Rotate-key-2026!';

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
        $profile = $this->member->getAppProfile($this->currentApp);
        $profile->password = Hash::make(self::PASSWORD);
        $profile->saveOrFail();

        $this->appKey = new CreateAppKeyAction(
            new AppKeyInput('rotate-test-' . fake()->unique()->uuid(), $this->currentApp, $this->member),
            createUserInApp: false
        )->execute();
        $this->session = $this->member->createToken('test')->toArray();
    }

    public function testTheNewKeyReplacesThePreviousOne(): void
    {
        $previous = $this->appKey->client_secret_id;
        $this->whoIs($previous);
        $this->assertNotNull($this->appKey->refresh()->last_used_date);

        $secret = $this->rotate()->assertJsonMissingPath('errors')->json('data.rotateAppKey.secret');

        $this->assertNull($this->appKey->refresh()->last_used_date);
        $this->assertSame(128, strlen($secret));
        $this->assertNotSame($previous, $secret);
        $this->assertSame((string) $this->member->getId(), $this->whoIs($secret));
        $this->assertNull($this->whoIs($previous));
    }

    public function testTheOwnerIsToldByEmail(): void
    {
        $secret = $this->rotate()->json('data.rotateAppKey.secret');

        Notification::assertSentOnDemand(
            AppKeyRotatedNotification::class,
            function (
                AppKeyRotatedNotification $notification,
                array $channels,
                AnonymousNotifiable $notifiable
            ) use ($secret): bool {
                $mail = implode(' ', $notification->toMail($notifiable)->introLines);

                return $notifiable->routes['mail'] === $this->member->email
                    && str_contains($mail, $this->currentApp->name)
                    && ! str_contains($mail, $secret);
            }
        );
    }

    public function testAWrongPasswordChangesNothing(): void
    {
        $this->assertRefused($this->rotate('not-the-password'));
    }

    public function testRepeatedWrongPasswordsLockItForAWhile(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->rotate('not-the-password');
        }

        $response = $this->rotate();

        $this->assertRefused($response);
        $this->assertStringContainsString('Too many attempts', $response->getContent());

        RateLimiter::clear('password_confirmation:' . $this->member->getId());
        $this->rotate()->assertJsonMissingPath('errors');
    }

    public function testOneRequestTriesOnePassword(): void
    {
        $query = 'mutation ($app: ID!) {
            a: rotateAppKey(app: $app, password: "not-the-password") { secret }
            b: rotateAppKey(app: $app, password: "' . self::PASSWORD . '") { secret }
        }';

        $this->send($query, $this->login(), ['app' => $this->currentApp->key]);

        $this->assertUnchanged();
    }

    public function testAKeyOrAnAccessTokenCannotReplaceTheKey(): void
    {
        $token = AppAccessToken::issue($this->appKey, Sessions::getById($this->session['sessionId']))->token;

        foreach ([$this->appKey->client_secret_id, $token] as $credential) {
            $this->assertRefused($this->rotate(headers: ['X-Kanvas-Key' => $credential]));
        }

        $this->assertRefused($this->rotate(headers: ['X-Kanvas-Key' => $token, ...$this->login()]));
    }

    public function testALockedKeyStaysLocked(): void
    {
        $this->appKey->expires_at = now()->subDay()->toDateTimeString();
        $this->appKey->saveOrFail();

        $this->assertRefused($this->rotate());
    }

    public function testASignInReachesOnlyItsOwnAppUnlessItIsThePlatformApp(): void
    {
        $other = $this->otherAppOfTheMember();
        $create = 'mutation ($app: ID!) { createAppAccessToken(app: $app) { token } }';

        config(['kanvas.app.id' => $this->currentApp->key]);
        $this->assertNotNull(
            $this->send($create, $this->login(), ['app' => $other->key])->json('data.createAppAccessToken.token')
        );

        config(['kanvas.app.id' => fake()->uuid()]);
        $this->assertNull(
            $this->send($create, $this->login(), ['app' => $other->key])->json('data.createAppAccessToken')
        );
        $this->assertNull($this->rotate(app: $other->key)->json('data.rotateAppKey'));
        $this->assertNotNull(
            $this->send($create, $this->login(), ['app' => $this->currentApp->key])->json('data.createAppAccessToken.token')
        );
    }

    private function otherAppOfTheMember(): Apps
    {
        $other = $this->currentApp->replicate();
        $other->key = fake()->uuid();
        $other->name = 'Rotate test ' . fake()->uuid();
        $other->saveQuietly();
        $other->associateUser(user: $this->member, isActive: 1);

        new CreateAppKeyAction(
            new AppKeyInput('rotate-test-' . fake()->unique()->uuid(), $other, $this->member),
            createUserInApp: false
        )->execute();

        return $other;
    }

    private function login(): array
    {
        return ['Authorization' => 'Bearer ' . $this->session['token']];
    }

    private function rotate(
        string $password = self::PASSWORD,
        ?array $headers = null,
        ?string $app = null
    ): TestResponse {
        return $this->send(
            'mutation ($app: ID!, $password: String!) { rotateAppKey(app: $app, password: $password) { secret } }',
            $headers ?? $this->login(),
            ['app' => $app ?? $this->currentApp->key, 'password' => $password]
        );
    }

    private function whoIs(string $key): ?string
    {
        return $this->send('{ me { id } }', ['X-Kanvas-Key' => $key])->json('data.me.id');
    }

    /**
     * The suite's signed-in user, and what the last request bound to the container, would otherwise
     * answer for the credential being tested.
     */
    private function send(string $query, array $headers, array $variables = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        app()->offsetUnset(AppKey::class);
        app()->offsetUnset(AppAccessToken::class);

        return $this->flushHeaders()
            ->withHeaders([AppEnums::KANVAS_APP_HEADER->getValue() => $this->currentApp->key, ...$headers])
            ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame(['rotateAppKey'], $response->json('errors.0.path'), $response->getContent());
        $this->assertNull($response->json('data.rotateAppKey'));
        $this->assertUnchanged();
    }

    private function assertUnchanged(): void
    {
        $this->assertSame(
            $this->appKey->client_secret_id,
            AppKey::query()->disableCache()->where('client_id', $this->appKey->client_id)->value('client_secret_id')
        );
    }
}
