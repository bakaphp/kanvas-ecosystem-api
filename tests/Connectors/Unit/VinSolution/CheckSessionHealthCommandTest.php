<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\PendingCommand;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Notifications\SessionExpiredNotification;
use Kanvas\Connectors\VinSolution\Session\SessionClient;
use Kanvas\Exceptions\ValidationException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

final class CheckSessionHealthCommandTest extends TestCase
{
    use DatabaseTransactions;
    use MockeryPHPUnitIntegration;

    protected array $connectionsToTransact = ['mysql', 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['kanvas.capability_gap.alert_emails' => 'ops@example.com']);
        $this->company = auth()->user()->getCurrentCompany();
    }

    protected function tearDown(): void
    {
        $this->company->del(ConfigurationEnum::SESSION_COOKIES->value);
        Redis::del('vinSolutionSessionAlerted-' . $this->company->getId());

        parent::tearDown();
    }

    public function testAnExpiredSessionIsReportedOnceAcrossRuns(): void
    {
        $this->company->set(ConfigurationEnum::SESSION_COOKIES->value, 'ASP.NET_SessionId=dead');
        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->twice()->with('ASP.NET_SessionId=dead')
            ->andThrow(new ValidationException('VinSolutions session is not authenticated'));
        $this->instance(SessionClient::class, $client);

        $this->runCheck()->expectsOutputToContain('session expired');
        $this->runCheck();

        Notification::assertSentOnDemandTimes(SessionExpiredNotification::class, 1);
    }

    public function testARecoveredSessionAlertsAgainOnTheNextOutage(): void
    {
        $this->company->set(ConfigurationEnum::SESSION_COOKIES->value, 'ASP.NET_SessionId=flaky');
        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->times(3)->andReturnUsing(
            function (): array {
                static $calls = 0;

                if (++$calls === 2) {
                    return ['accessToken' => 'jwt', 'expiresIn' => '3599', 'selectedILMUserID' => '1'];
                }

                throw new ValidationException('VinSolutions session is not authenticated');
            }
        );
        $this->instance(SessionClient::class, $client);

        $this->runCheck();
        $this->runCheck()->expectsOutputToContain('session ok');
        $this->runCheck();

        Notification::assertSentOnDemandTimes(SessionExpiredNotification::class, 2);
    }

    public function testACompanyWithNoStoredSessionIsNotChecked(): void
    {
        $this->company->set(ConfigurationEnum::SESSION_COOKIES->value, '');
        $client = Mockery::mock(SessionClient::class);
        $client->shouldNotReceive('getToken');
        $this->instance(SessionClient::class, $client);

        $this->runCheck();

        Notification::assertNothingSent();
    }

    private function runCheck(): PendingCommand
    {
        return $this->artisan('kanvas:vinsolution-session-health', ['company_ids' => (string) $this->company->getId()]);
    }
}
