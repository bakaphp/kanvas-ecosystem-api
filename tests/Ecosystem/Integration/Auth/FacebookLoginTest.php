<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Auth;

use Illuminate\Support\Facades\Http;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Auth\Socialite\DataTransferObject\User;
use Kanvas\Auth\Socialite\Drivers\FacebookDriver;
use Tests\TestCase;

final class FacebookLoginTest extends TestCase
{
    private const string CLIENT_ID = '1234567890';

    public function testATokenOfThisAppLogsIn(): void
    {
        $this->assertSame('ana@kanvas.dev', $this->login(self::CLIENT_ID, ['email' => 'ana@kanvas.dev'])->email);
    }

    public function testATokenOfAnotherAppIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->login('999', ['email' => 'ana@kanvas.dev']);
    }

    public function testTwoPeopleWithTheSameNameAndNoEmailStaySeparate(): void
    {
        $this->assertSame('ana-perez-55@social-facebook.com', $this->login(self::CLIENT_ID)->email);
    }

    private function login(string $tokenAppId, array $profile = []): User
    {
        Http::fake([
            'graph.facebook.com/app*' => Http::response(['id' => $tokenAppId]),
            'graph.facebook.com/me*' => Http::response([
                'id' => '55',
                'name' => 'Ana Perez',
                'first_name' => 'Ana',
                ...$profile,
            ]),
        ]);

        return new FacebookDriver(['client_id' => self::CLIENT_ID])->getUserFromClassicToken('token');
    }
}
