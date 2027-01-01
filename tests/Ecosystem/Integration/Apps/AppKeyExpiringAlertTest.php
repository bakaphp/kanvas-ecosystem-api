<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Apps;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Actions\AlertAppKeyExpiringAction;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Apps\Notifications\AppKeyExpiringNotification;
use Kanvas\Auth\Actions\RegisterUsersAction;
use Kanvas\Auth\DataTransferObject\RegisterInput;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class AppKeyExpiringAlertTest extends TestCase
{
    private const string PLATFORM_EMAIL = 'platform-keys@example.com';

    private Users $keyOwner;
    private AppKey $appKey;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(now()->setTime(13, 0));

        config(['kanvas.capability_gap.alert_emails' => self::PLATFORM_EMAIL]);

        $this->keyOwner = new RegisterUsersAction(
            RegisterInput::from([
                'email' => fake()->unique()->safeEmail(),
                'password' => fake()->password(12),
                'firstname' => fake()->firstName(),
                'lastname' => fake()->lastName(),
            ])
        )->execute();

        $this->appKey = new CreateAppKeyAction(
            new AppKeyInput(
                'expiring-test-' . fake()->unique()->uuid(),
                app(Apps::class),
                $this->keyOwner
            ),
            createUserInApp: false
        )->execute();

        Notification::fake();
    }

    protected function tearDown(): void
    {
        $this->appKey->softDelete();
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[DataProvider('noticeDays')]
    public function testTheOwnerAndThePlatformAreToldSeparately(int $days): void
    {
        $this->expireIn($days);

        $this->runAlerts();

        $this->assertEqualsCanonicalizing(
            [mb_strtolower($this->keyOwner->email), self::PLATFORM_EMAIL],
            $this->told()
        );
    }

    public static function noticeDays(): array
    {
        return [
            'a week before' => [7],
            'three days before, late' => [3],
            'the day before' => [1],
            'the same day, late' => [0],
        ];
    }

    #[DataProvider('quietDays')]
    public function testNobodyIsToldOnOtherDays(?int $days): void
    {
        $this->expireIn($days);

        $this->runAlerts();

        $this->assertSame([], $this->told());
    }

    public static function quietDays(): array
    {
        return [
            'no date' => [null],
            'already expired' => [-1],
            'eight days left' => [8],
        ];
    }

    public function testEachNoticeGoesOutOnce(): void
    {
        $this->expireIn(7);
        $this->runAlerts();
        $this->travelDays(1);
        $this->runAlerts();
        $this->assertCount(2, $this->told());

        $this->travelDays(5);
        $this->runAlerts();
        $this->runAlerts();
        $this->assertCount(4, $this->told());
    }

    public function testMovingTheDateOwesNewNotices(): void
    {
        $this->expireIn(1);
        $this->runAlerts();

        $this->expireIn(5);
        $this->runAlerts();

        $this->assertCount(4, $this->told());
    }

    public function testAFailedEmailDoesNotStopTheOthersAndIsRetried(): void
    {
        $this->expireIn(7);

        $ownerEmail = mb_strtolower($this->keyOwner->email);
        $attempts = [];

        Notification::shouldReceive('send')->andReturnUsing(
            function (AnonymousNotifiable $notifiable) use (&$attempts, $ownerEmail): void {
                $attempts[] = $notifiable->routes['mail'];

                if ($attempts === [$ownerEmail]) {
                    throw new RuntimeException('Queue is down');
                }
            }
        );

        $this->assertSame(1, new AlertAppKeyExpiringAction($this->appKey)->execute());
        $this->assertSame(1, new AlertAppKeyExpiringAction($this->appKey)->execute());
        $this->assertSame([$ownerEmail, self::PLATFORM_EMAIL, $ownerEmail], $attempts);
    }

    public function testADeletedKeyIsNotAnnounced(): void
    {
        $this->expireIn(7);
        $this->appKey->softDelete();

        $this->runAlerts();

        $this->assertSame([], $this->told());
    }

    public function testAnOwnerOnThePlatformListIsToldOnce(): void
    {
        config(['kanvas.capability_gap.alert_emails' => mb_strtoupper($this->keyOwner->email)]);
        $this->expireIn(1);

        $this->runAlerts();

        $this->assertSame([mb_strtolower($this->keyOwner->email)], $this->told());
    }

    public function testTheEmailNamesTheKeyAndTheDateButNeverTheSecret(): void
    {
        $this->expireIn(1);

        $this->runAlerts();

        Notification::assertSentOnDemand(
            AppKeyExpiringNotification::class,
            function (AppKeyExpiringNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
                $mail = $notification->toMail($notifiable);
                $text = $mail->subject . ' ' . implode(' ', $mail->introLines);

                if (! str_contains($text, $this->appKey->client_id)) {
                    return false;
                }

                $this->assertStringContainsString('expires tomorrow', $mail->subject);
                $this->assertStringContainsString($this->appKey->name, $text);
                $this->assertStringContainsString($this->appKey->expires_at, $text);
                $this->assertStringNotContainsString($this->appKey->client_secret_id, $text);

                return true;
            }
        );
    }

    private function expireIn(?int $days): void
    {
        $this->appKey->expires_at = $days === null
            ? null
            : now()->addDays($days)->setTime(23, 20)->toDateTimeString();
        $this->appKey->saveOrFail();
    }

    private function travelDays(int $days): void
    {
        Carbon::setTestNow(now()->addDays($days));
    }

    private function runAlerts(): void
    {
        $this->artisan('kanvas:app-key-alert-expiring')->assertExitCode(0);
    }

    private function told(): array
    {
        $emails = [];

        Notification::sent(
            new AnonymousNotifiable(),
            AppKeyExpiringNotification::class,
            function (
                AppKeyExpiringNotification $notification,
                array $channels,
                AnonymousNotifiable $notifiable
            ) use (&$emails): bool {
                $text = implode(' ', $notification->toMail($notifiable)->introLines);

                if (str_contains($text, $this->appKey->client_id)) {
                    $emails[] = $notifiable->routes['mail'];
                }

                return true;
            }
        );

        return $emails;
    }
}
