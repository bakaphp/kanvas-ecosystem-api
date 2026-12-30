<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Auth;

use Baka\Support\IPInfo;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LoginAttemptsTest extends TestCase
{
    private const string LOGIN = 'login(data: { email: "nobody@kanvas.dev", password: "wrong" }) { token }';

    public function testARequestLogsInOnce(): void
    {
        $login = ['query' => 'mutation { ' . self::LOGIN . ' }'];

        $this->postGraphQL([$login, $login])
            ->assertJsonPath('0.errors.0.message', 'Invalid email or password.')
            ->assertJsonPath('1.errors.0.message', 'Only one login is allowed per request.');
    }

    public function testEveryRequestStartsClean(): void
    {
        foreach ([1, 2] as $_) {
            $this->graphQL('mutation { ' . self::LOGIN . ' }')
                ->assertJsonPath('errors.0.message', 'Invalid email or password.');
        }
    }

    #[DataProvider('forwardedForProvider')]
    public function testTheClientIpIsTheOneOurProxiesSaw(int $hops, string $forwardedFor, string $expected): void
    {
        config(['kanvas.trusted_proxy_hops' => $hops]);
        $request = Request::create('/');
        $request->headers->set('X-Forwarded-For', $forwardedFor);

        $this->assertSame($expected, IPInfo::getClientIp($request));
    }

    public static function forwardedForProvider(): array
    {
        return [
            'not configured' => [0, '203.0.113.9, 10.0.0.1', '203.0.113.9'],
            'balancer and nginx' => [2, '203.0.113.9, 10.0.0.1', '203.0.113.9'],
            'sent by the client' => [2, '1.1.1.1, 203.0.113.9, 10.0.0.1', '203.0.113.9'],
            'shorter chain' => [2, '203.0.113.9', '203.0.113.9'],
        ];
    }
}
