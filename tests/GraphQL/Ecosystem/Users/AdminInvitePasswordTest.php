<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Users;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Enums\AppEnums;
use Kanvas\Notifications\Templates\Invite;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\AdminInvite;
use Kanvas\Users\Models\Users;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;

final class AdminInvitePasswordTest extends TestCase
{
    private Apps $currentApp;
    private Users $owner;
    private AppKey $appKey;
    private array $session;
    private string $password;
    private string $invited;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->currentApp = app(Apps::class);
        config(['kanvas.app.id' => $this->currentApp->key]);
        $this->password = fake()->password(12);
        $this->invited = fake()->unique()->uuid() . '@example.com';

        $this->owner = $this->createUser();
        $this->owner->assignOwnerOf($this->currentApp);
        $this->setPassword($this->owner);

        $this->appKey = $this->keyIn($this->currentApp);
        $this->session = $this->owner->createToken('test')->toArray();
    }

    public function testAnOwnerInvitesWithTheirPassword(): void
    {
        $this->invite(['password' => $this->password])->assertJsonPath('data.inviteAdmin.email', $this->invited);

        $this->assertSame($this->currentApp->getId(), $this->storedInvite()->apps_id);
    }

    public function testAWrongOrMissingPasswordInvitesNobody(): void
    {
        foreach ([[], ['password' => ''], ['password' => 'not-the-password']] as $arguments) {
            $response = $this->invite($arguments);

            $this->assertStringContainsString('Current password is incorrect', $response->getContent());
            $this->assertNull($this->storedInvite());
        }

        Notification::assertSentOnDemandTimes(Invite::class, 0);
    }

    public function testAnAccessTokenCannotInvite(): void
    {
        $token = AppAccessToken::issue($this->appKey, Sessions::getById($this->session['sessionId']))->token;

        foreach ([['X-Kanvas-Key' => $token], ['X-Kanvas-Key' => $token, ...$this->login()]] as $headers) {
            $response = $this->invite(['password' => $this->password], $headers);

            $this->assertStringContainsString('Not available with an access token', $response->getContent());
            $this->assertNull($this->storedInvite());
        }
    }

    public function testTheAppKeyInvitesWithoutAPassword(): void
    {
        $this->invite([], ['X-Kanvas-Key' => $this->appKey->client_secret_id])
            ->assertJsonPath('data.inviteAdmin.email', $this->invited);
    }

    public function testFromThePlatformAppAnOwnerInvitesToAnotherOfTheirApps(): void
    {
        $other = $this->otherApp();
        $this->owner->assignOwnerOf($other);

        $this->invite(['app' => $other->key, 'password' => $this->password])
            ->assertJsonPath('data.inviteAdmin.email', $this->invited);

        $invite = $this->storedInvite();
        $this->assertSame($other->getId(), $invite->apps_id);
        $this->assertTrue($invite->isForConsole());
        Notification::assertSentOnDemand(
            Invite::class,
            fn (Invite $sent): bool => $sent->getData()['app']->getId() === $other->getId()
        );
    }

    public function testAnExistingUserJoinsTheOtherAppOnly(): void
    {
        $other = $this->otherApp();
        $this->owner->assignOwnerOf($other);
        Bouncer::scope()->onceTo(
            RolesEnums::getScope($other),
            fn () => Bouncer::role()->firstOrCreate(['name' => RolesEnums::ADMIN->value])
        );
        $existing = $this->createUser();
        $this->setPassword($existing);
        $this->invited = $existing->email;

        $response = $this->invite(['app' => $other->key, 'password' => $this->password]);
        $this->assertNull($response->json('errors.0.extensions.debugMessage') ?? $response->json('errors.0.message'));
        $this->assertSame($this->invited, $response->json('data.inviteAdmin.email'));

        $this->assertCount(1, $other->getUserKeys($existing));
        $this->assertCount(0, $this->currentApp->getUserKeys($existing));
    }

    public function testOwningOneAppDoesNotInviteToAnother(): void
    {
        $response = $this->invite(['app' => $this->otherApp()->key, 'password' => $this->password]);

        $this->assertStringContainsString('Only an owner of this app can invite admins', $response->getContent());
        $this->assertNull($this->storedInvite());
    }

    private function storedInvite(): ?AdminInvite
    {
        return AdminInvite::query()->where('email', $this->invited)->first();
    }

    private function setPassword(Users $user): void
    {
        $profile = $user->getAppProfile($this->currentApp);
        $profile->password = Hash::make($this->password);
        $profile->saveOrFail();
    }

    private function keyIn(Apps $app): AppKey
    {
        return new CreateAppKeyAction(
            new AppKeyInput('invite-test-' . fake()->unique()->uuid(), $app, $this->owner),
            createUserInApp: false
        )->execute();
    }

    private function otherApp(): Apps
    {
        $other = $this->currentApp->replicate();
        $other->key = fake()->uuid();
        $other->name = 'Invite test ' . fake()->uuid();
        $other->saveQuietly();
        $other->associateUser(user: $this->owner, isActive: 1);
        $this->keyIn($other);

        return $other;
    }

    private function login(): array
    {
        return ['Authorization' => 'Bearer ' . $this->session['token']];
    }

    /**
     * The suite's signed-in user, and what the last request bound to the container, would otherwise
     * answer for the credential being tested.
     */
    private function invite(array $arguments, ?array $headers = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        app()->offsetUnset(AppKey::class);
        app()->offsetUnset(AppAccessToken::class);

        return $this->flushHeaders()
            ->withHeaders([
                AppEnums::KANVAS_APP_HEADER->getValue() => $this->currentApp->key,
                ...($headers ?? $this->login()),
            ])
            ->postJson('/graphql', [
                'query' => 'mutation ($input: AdminInviteInput!, $app: ID, $password: String) {
                    inviteAdmin(input: $input, app: $app, password: $password) { id email }
                }',
                'variables' => [
                    'input' => [
                        'email' => $this->invited,
                        'firstname' => fake()->firstName(),
                        'custom_fields' => [['name' => AdminInvite::CONSOLE_CUSTOM_FIELD, 'data' => true]],
                    ],
                    ...$arguments,
                ],
            ]);
    }
}
