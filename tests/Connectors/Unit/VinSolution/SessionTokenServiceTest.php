<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\VinSolution;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Redis;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Session\SessionClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Exceptions\ValidationException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Tests\TestCase;

final class SessionTokenServiceTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testReturnsTheCachedTokenWithoutCallingAuth(): void
    {
        Redis::shouldReceive('get')->once()->with($this->key('c=1'))->andReturn('cached-jwt');

        $client = Mockery::mock(SessionClient::class);
        $client->shouldNotReceive('getToken');

        $this->assertSame('cached-jwt', $this->service('c=1', $client)->getAccessToken());
    }

    public function testCachesTheTokenForItsOwnLifeLessAMargin(): void
    {
        Redis::shouldReceive('get')->once()->with($this->key('c=1'))->andReturn(null);
        Redis::shouldReceive('set')->once()->with($this->key('c=1'), 'fresh-jwt', 'EX', 813);

        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->with('c=1')->andReturn($this->token('fresh-jwt', '933.3717292'));

        $this->assertSame('fresh-jwt', $this->service('c=1', $client)->getAccessToken());
    }

    public function testATokenAboutToExpireIsUsedButNotCached(): void
    {
        Redis::shouldReceive('get')->once()->andReturn(null);
        Redis::shouldReceive('set')->never();

        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->andReturn($this->token('last-jwt', '90'));

        $this->assertSame('last-jwt', $this->service('c=1', $client)->getAccessToken());
    }

    public function testANewSessionIsNotServedTheOldSessionsToken(): void
    {
        $this->assertNotSame($this->key('c=1'), $this->key('c=2'));

        Redis::shouldReceive('get')->once()->with($this->key('c=2'))->andReturn(null);
        Redis::shouldReceive('set')->once()->with($this->key('c=2'), 'new-jwt', 'EX', 3479);

        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->with('c=2')->andReturn($this->token('new-jwt', '3599'));

        $this->assertSame('new-jwt', $this->service('c=2', $client)->getAccessToken());
    }

    public function testThrowsWhenTheCompanyHasNoCookiesStored(): void
    {
        Redis::shouldReceive('get')->never();

        $client = Mockery::mock(SessionClient::class);
        $client->shouldNotReceive('getToken');

        $this->expectException(ValidationException::class);
        $this->service(null, $client)->getAccessToken();
    }

    public function testARefusedTokenIsDroppedAndTheCallRunsOnceMoreOnAFreshOne(): void
    {
        Redis::shouldReceive('get')->once()->with($this->key('c=1'))->andReturn('dead-jwt');
        Redis::shouldReceive('del')->once()->with($this->key('c=1'));
        Redis::shouldReceive('set')->once()->with($this->key('c=1'), 'fresh-jwt', 'EX', 3479);

        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->with('c=1')->andReturn($this->token('fresh-jwt', '3599'));

        $tokensUsed = [];
        $result = $this->service('c=1', $client)->withAccessToken(function (string $token) use (&$tokensUsed): string {
            $tokensUsed[] = $token;

            if ($token === 'dead-jwt') {
                throw $this->clientError(401);
            }

            return 'booked';
        });

        $this->assertSame('booked', $result);
        $this->assertSame(['dead-jwt', 'fresh-jwt'], $tokensUsed);
    }

    public function testASecondRefusalFailsTheCall(): void
    {
        Redis::shouldReceive('get')->once()->andReturn('dead-jwt');
        Redis::shouldReceive('del')->once();
        Redis::shouldReceive('set')->once();

        $client = Mockery::mock(SessionClient::class);
        $client->shouldReceive('getToken')->once()->andReturn($this->token('also-refused', '3599'));

        $calls = 0;

        try {
            $this->service('c=1', $client)->withAccessToken(function () use (&$calls): void {
                $calls++;

                throw $this->clientError(401);
            });
            $this->fail('A second 401 must fail the call');
        } catch (ClientException $e) {
            $this->assertSame(401, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(2, $calls);
    }

    public function testAnErrorThatIsNotARefusalIsNotRetried(): void
    {
        Redis::shouldReceive('get')->once()->andReturn('live-jwt');
        Redis::shouldReceive('del')->never();

        $client = Mockery::mock(SessionClient::class);
        $client->shouldNotReceive('getToken');

        $this->expectException(ClientException::class);

        $this->service('c=1', $client)->withAccessToken(function (): void {
            throw $this->clientError(404);
        });
    }

    private function service(?string $cookies, SessionClient $client): SessionTokenService
    {
        $app = Mockery::mock(Apps::class);
        $app->shouldReceive('getId')->andReturn(7);

        return new SessionTokenService($app, $this->company($cookies), $client);
    }

    private function company(?string $cookies): MockInterface&Companies
    {
        $company = Mockery::mock(Companies::class);
        $company->shouldReceive('getId')->andReturn(9);
        $company->shouldReceive('get')->with(ConfigurationEnum::SESSION_COOKIES->value)->andReturn($cookies);

        return $company;
    }

    private function key(string $cookies): string
    {
        return 'vinSolutionSessionToken-7-9-' . substr(sha1($cookies), 0, 16);
    }

    /**
     * @return array{accessToken: string, expiresIn: string, selectedILMUserID: string}
     */
    private function token(string $accessToken, string $expiresIn): array
    {
        return ['accessToken' => $accessToken, 'expiresIn' => $expiresIn, 'selectedILMUserID' => '1'];
    }

    private function clientError(int $status): ClientException
    {
        return new ClientException(
            'refused',
            new Request('GET', 'https://crsb.vinsolutions.com/activities/phonecall'),
            new Response($status)
        );
    }
}
