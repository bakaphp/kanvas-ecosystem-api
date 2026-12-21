<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Notifications\SessionExpiredNotification;
use Kanvas\Connectors\VinSolution\Session\SessionClient;
use Kanvas\Connectors\VinSolution\Session\SessionHealthService;
use Kanvas\Exceptions\ValidationException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

final class SessionHealthServiceTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const string ALERTED_KEY = 'vinSolutionSessionAlerted-9';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['kanvas.capability_gap.alert_emails' => 'ops@example.com, owner@example.com']);
    }

    public function testALiveSessionSendsNothingAndClearsAPastAlert(): void
    {
        Redis::shouldReceive('del')->once()->with(self::ALERTED_KEY);

        $this->assertTrue($this->service($this->liveClient())->check());
        Notification::assertNothingSent();
    }

    public function testAnExpiredSessionEmailsThePlatformOwners(): void
    {
        Redis::shouldReceive('setnx')->once()->with(self::ALERTED_KEY, Mockery::type('string'))->andReturn(true);

        $this->assertFalse($this->service($this->deadClient())->check());

        Notification::assertSentOnDemand(
            SessionExpiredNotification::class,
            fn (SessionExpiredNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool =>
                $notifiable->routes['mail'] === ['ops@example.com', 'owner@example.com']
                && str_contains($notification->toMail($notifiable)->subject, 'Test Motors (9)')
        );
    }

    public function testAnOutageAlreadyReportedIsNotEmailedAgain(): void
    {
        Redis::shouldReceive('setnx')->once()->andReturn(false);

        $this->assertFalse($this->service($this->deadClient())->check());
        Notification::assertNothingSent();
    }

    public function testAnAlertThatFailsToSendIsOwedAgainOnTheNextCheck(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));
        Redis::shouldReceive('setnx')->once()->andReturn(true);
        Redis::shouldReceive('del')->once()->with(self::ALERTED_KEY);

        $this->expectExceptionMessage('queue down');
        $this->service($this->deadClient())->check();
    }

    public function testWithNoRecipientsTheOutageStaysUnflaggedForWhenOneIsConfigured(): void
    {
        config(['kanvas.capability_gap.alert_emails' => '']);
        Redis::shouldReceive('setnx')->never();

        $this->assertFalse($this->service($this->deadClient())->check());
        Notification::assertNothingSent();
    }

    private function service(SessionClient $client): SessionHealthService
    {
        return new SessionHealthService($this->company(), $client);
    }

    private function company(): MockInterface&Companies
    {
        $company = Mockery::mock(Companies::class);
        $company->shouldReceive('getId')->andReturn(9);
        $company->shouldReceive('getAttribute')->with('name')->andReturn('Test Motors');
        $company->shouldReceive('get')->with(ConfigurationEnum::SESSION_COOKIES->value)->andReturn('c=1');

        return $company;
    }

    private function liveClient(): SessionClient
    {
        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->with('c=1')
            ->andReturn(['accessToken' => 'jwt', 'expiresIn' => '3599', 'selectedILMUserID' => '1']);

        return $client;
    }

    private function deadClient(): SessionClient
    {
        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->with('c=1')
            ->andThrow(new ValidationException('VinSolutions session is not authenticated'));

        return $client;
    }
}
