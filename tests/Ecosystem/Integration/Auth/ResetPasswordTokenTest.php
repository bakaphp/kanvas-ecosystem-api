<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Auth;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\RegisterUsersAction;
use Kanvas\Auth\DataTransferObject\RegisterInput;
use Kanvas\Auth\Services\ForgotPassword;
use Kanvas\Auth\Support\PasswordResetToken;
use Kanvas\Exceptions\ModelNotFoundException as ExceptionsModelNotFoundException;
use Kanvas\Notifications\Templates\ResetPassword;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Tests\TestCase;

final class ResetPasswordTokenTest extends TestCase
{
    private Apps $currentApp;
    private Users $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);

        $this->user = new RegisterUsersAction(
            RegisterInput::from([
                'email' => uniqid('reset-', true) . '@example.com',
                'password' => fake()->password(12),
                'firstname' => fake()->firstName(),
                'lastname' => fake()->lastName(),
            ])
        )->execute();
    }

    public function testConsumedTokenIsNulledAndCannotBeReused(): void
    {
        $hashKey = $this->user->generateForgotHash($this->currentApp);
        $service = new ForgotPassword($this->currentApp);

        $this->assertTrue($service->reset(fake()->password(12), $hashKey));
        $this->assertNull($this->user->getAppProfile($this->currentApp)->user_activation_forgot);

        $this->expectException(ExceptionsModelNotFoundException::class);
        $service->reset(fake()->password(12), $hashKey);
    }

    public function testTheQueuedEmailIsEncrypted(): void
    {
        $this->assertTrue(is_a(ResetPassword::class, ShouldBeEncrypted::class, true));
    }

    public function testOnlyTheHashOfTheTokenIsStored(): void
    {
        $token = $this->user->generateForgotHash($this->currentApp);

        $this->assertSame(
            PasswordResetToken::hash($token),
            $this->user->getAppProfile($this->currentApp)->user_activation_forgot
        );
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $token = $this->user->generateForgotHash($this->currentApp);
        $this->travel(61)->minutes();

        $this->expectException(ExceptionsModelNotFoundException::class);
        new ForgotPassword($this->currentApp)->reset(fake()->password(12), $token);
    }

    public function testChangingTheExpiryDoesNotExtendTheToken(): void
    {
        $token = $this->user->generateForgotHash($this->currentApp);
        $later = now()->addYear()->getTimestamp() . substr($token, 10);

        $this->expectException(ExceptionsModelNotFoundException::class);
        new ForgotPassword($this->currentApp)->reset(fake()->password(12), $later);
    }

    public function testAResetClosesEverySession(): void
    {
        $this->user->createToken('test');
        $sessions = Sessions::where('users_id', $this->user->getId())->where('apps_id', $this->currentApp->getId());
        $this->assertSame(1, $sessions->count());

        $token = $this->user->generateForgotHash($this->currentApp);
        new ForgotPassword($this->currentApp)->reset(fake()->password(12), $token);

        $this->assertSame(0, $sessions->count());
    }

    public function testAnAddressGetsFiveResetEmailsAnHour(): void
    {
        Notification::fake();

        for ($i = 0; $i < 6; $i++) {
            // Each call is its own request, as from a browser.
            request()->attributes->remove('once_per_request.forgotPassword');
            $this->graphQL(
                'mutation ($data: ForgotPasswordInput!) { forgotPassword(data: $data) }',
                ['data' => ['email' => $i % 2 ? $this->user->email : strtoupper($this->user->email)]]
            )->assertGraphQLErrorFree()->assertJsonPath('data.forgotPassword', true);
        }

        Notification::assertSentToTimes($this->user, ResetPassword::class, 5);
    }

    public function testAnEmailThatCannotBeQueuedAnswersTheSame(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Queue is down'));

        $this->graphQL(
            'mutation ($data: ForgotPasswordInput!) { forgotPassword(data: $data) }',
            ['data' => ['email' => $this->user->email]]
        )->assertGraphQLErrorFree()->assertJsonPath('data.forgotPassword', true);
    }

    public function testTheEmailedLinkOpensTheReset(): void
    {
        Notification::fake();
        $service = new ForgotPassword($this->currentApp);
        $service->forgot($this->user->email);

        Notification::assertSentTo(
            $this->user,
            ResetPassword::class,
            function (ResetPassword $mail) use ($service): bool {
                (fn (Users $user) => $this->toUser = $user)->call($mail, $this->user);
                $token = basename((string) $mail->getData()['resetUrl']);

                return $service->reset(fake()->password(12), $token);
            }
        );
    }

    /**
     * A consumed token used to be blanked to '' rather than nulled, so an empty
     * hash matched every user that had already reset their password.
     */
    public function testBlankHashKeyDoesNotMatchAConsumedToken(): void
    {
        $consumed = $this->user->getAppProfile($this->currentApp);
        $consumed->user_activation_forgot = '';
        $consumed->saveOrFail();

        $this->expectException(ExceptionsModelNotFoundException::class);

        new ForgotPassword($this->currentApp)->reset(fake()->password(12), '');
    }
}
