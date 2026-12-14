<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Notifications;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Notifications\Actions\DisableNotificationTypeAction;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Actions\SetNotificationSettingAction;
use Kanvas\Notifications\Enums\NotificationChannelEnum;
use Kanvas\Notifications\Exceptions\SigningSecretNotConfigured;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Models\UsersNotificationsSettings;
use Kanvas\Notifications\Repositories\NotificationSettingsRepository;
use Kanvas\Notifications\Support\MarketingSigner;
use Kanvas\Notifications\Support\UnsubscribeToken;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class MarketingConsentTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    private Apps $tenant;
    private Users $subscriber;
    private NotificationTypes $marketing;

    protected function setUp(): void
    {
        parent::setUp();

        config(['campaigns.signing_secret' => 'current-secret', 'campaigns.previous_signing_secret' => null]);

        $this->tenant = app(Apps::class);
        $this->subscriber = $this->createUser();
        $this->marketing = new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
    }

    public function testTheMarketingTypeIsCreatedOncePerApp(): void
    {
        $again = new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        $this->assertSame($this->marketing->getId(), $again->getId());
        $this->assertSame('marketing', $this->marketing->name);
        $this->assertSame($this->tenant->getId(), (int) $this->marketing->apps_id);
    }

    public function testAFirstTimeDisableThenReEnableLeavesTheUserEligible(): void
    {
        new DisableNotificationTypeAction($this->subscriber, $this->marketing)->execute();
        $this->assertFalse($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));

        new SetNotificationSettingAction($this->subscriber, $this->tenant, $this->marketing)->execute();

        $this->assertTrue($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testAFirstTimeDisableCreatesTheSettingAlreadyDisabled(): void
    {
        $enabledOnCreate = null;
        UsersNotificationsSettings::created(
            function (UsersNotificationsSettings $setting) use (&$enabledOnCreate): void {
                $enabledOnCreate = (int) $setting->is_enabled;
            }
        );

        new DisableNotificationTypeAction($this->subscriber, $this->marketing)->execute();

        $this->assertSame(0, $enabledOnCreate);
    }

    public function testDisablingKeepsTheChannelsOfAnExistingSetting(): void
    {
        UsersNotificationsSettings::query()->create([
            'users_id' => $this->subscriber->getId(),
            'apps_id' => $this->tenant->getId(),
            'notifications_types_id' => $this->marketing->getId(),
            'is_enabled' => 1,
            'channels' => [NotificationChannelEnum::PUSH->value],
        ]);

        new DisableNotificationTypeAction($this->subscriber, $this->marketing)->execute();

        $setting = NotificationSettingsRepository::getNotificationSettingsByType(
            $this->subscriber,
            $this->tenant,
            $this->marketing
        );
        $this->assertSame([NotificationChannelEnum::PUSH->value], $setting->channels);
        $this->assertFalse($setting->isEnable());
    }

    public function testTheMarketingTypeIsCreatedUnderALockThatIsReleasedAfterwards(): void
    {
        $lock = 'marketing-notification-type:' . $this->tenant->getId();

        new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        $probe = Cache::lock($lock, 10);
        $this->assertTrue($probe->get());
        $probe->release();
    }

    public function testACreationWaitsOnAConcurrentOneInsteadOfRacingIt(): void
    {
        $held = Cache::lock('marketing-notification-type:' . $this->tenant->getId(), 10);
        $this->assertTrue($held->get());

        try {
            $this->expectException(LockTimeoutException::class);
            new EnsureMarketingNotificationTypeAction($this->tenant)->execute();
        } finally {
            $held->release();
        }
    }

    public function testAUserWithNoSettingIsOptedIn(): void
    {
        $this->assertTrue($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testTheLinkTurnsMarketingOffForThatUserAndApp(): void
    {
        $this->get($this->unsubscribePath())->assertOk()->assertSee('method="post"', false);
        $this->assertTrue($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));

        $this->post($this->unsubscribePath(), ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertFalse($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testOneClickPostTurnsMarketingOff(): void
    {
        $this->post($this->unsubscribePath(), ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertFalse($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testUnsubscribingTwiceKeepsItOff(): void
    {
        $this->post($this->unsubscribePath())->assertOk();
        $this->post($this->unsubscribePath())->assertOk();

        $this->assertFalse($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testATamperedTokenDoesNothing(): void
    {
        $token = UnsubscribeToken::issue($this->subscriber->getId(), $this->tenant->getId());
        $other = $this->createUser();
        $forged = $other->getId() . substr($token, strpos($token, '.'));

        $this->get('/notifications/unsubscribe/' . $forged)->assertNotFound();
        $this->post('/notifications/unsubscribe/' . $token . 'ff')->assertNotFound();
        $this->get('/notifications/unsubscribe/garbage')->assertNotFound();

        $this->assertTrue($other->isNotificationSettingEnable($this->marketing, $this->tenant));
        $this->assertTrue($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testATokenRetargetedAtAnotherAppDoesNothing(): void
    {
        $token = UnsubscribeToken::issue($this->subscriber->getId(), $this->tenant->getId());
        $retargeted = preg_replace('/^(\d+)\.(\d+)\./', '$1.' . ($this->tenant->getId() + 1) . '.', $token);

        $this->get('/notifications/unsubscribe/' . $retargeted)->assertNotFound();
        $this->assertTrue($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));
    }

    public function testRotationKeepsOldLinksWorkingButSignsOnlyWithTheNewSecret(): void
    {
        $oldLink = $this->unsubscribePath();

        config(['campaigns.signing_secret' => 'rotated-secret', 'campaigns.previous_signing_secret' => 'current-secret']);

        $this->post($oldLink)->assertOk();
        $this->assertFalse($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));

        $signature = MarketingSigner::sign('unsubscribe', 'x');
        config(['campaigns.signing_secret' => 'current-secret', 'campaigns.previous_signing_secret' => null]);
        $this->assertFalse(MarketingSigner::verify('unsubscribe', 'x', $signature));
    }

    public function testWithTheSecretUnsetNothingIsSignedOrAccepted(): void
    {
        $link = $this->unsubscribePath();
        config(['campaigns.signing_secret' => null, 'campaigns.previous_signing_secret' => 'current-secret']);

        $this->assertFalse(MarketingSigner::isConfigured());
        $this->post($link)->assertStatus(503);
        $this->assertTrue($this->subscriber->isNotificationSettingEnable($this->marketing, $this->tenant));

        $this->expectException(SigningSecretNotConfigured::class);
        UnsubscribeToken::issue($this->subscriber->getId(), $this->tenant->getId());
    }

    private function unsubscribePath(): string
    {
        return '/notifications/unsubscribe/' . UnsubscribeToken::issue(
            $this->subscriber->getId(),
            $this->tenant->getId()
        );
    }
}
