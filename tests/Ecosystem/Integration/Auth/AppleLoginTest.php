<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Auth;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\SocialLoginAction;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Auth\Socialite\Decoders\ASDecoder;
use Kanvas\Auth\Socialite\Drivers\AppleDriver;
use Kanvas\Enums\SourceEnum;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AppleLoginTest extends TestCase
{
    private const string CLIENT_ID = 'dev.kanvas.test';

    private OpenSSLAsymmetricKey $appleKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appleKey = $this->newKey();
        $rsa = openssl_pkey_get_details($this->appleKey)['rsa'];

        Http::fake(['appleid.apple.com/auth/keys' => Http::response(['keys' => [[
            'kty' => 'RSA',
            'kid' => 'apple-key',
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]])]);
    }

    public function testATokenFromAppleLogsIn(): void
    {
        $email = 'apple-' . Str::uuid() . '@kanvas.dev';
        $user = $this->driver()->getUserFromToken($this->token(['email' => $email]));

        $this->assertSame($email, $user->email);

        $tokens = new SocialLoginAction($user, SourceEnum::APPLE->value, app(Apps::class))
            ->execute()
            ->createToken(name: 'test-login-apple')
            ->toArray();

        $this->assertArrayHasKey('token', $tokens);
        $this->assertArrayHasKey('refresh_token', $tokens);
    }

    public function testATokenSignedByAnotherKeyIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->driver()->getUserFromToken($this->token(key: $this->newKey()));
    }

    #[DataProvider('refusedClaimsProvider')]
    public function testATokenThatDoesNotMatchIsRefused(array $claims): void
    {
        $this->expectException(AuthenticationException::class);
        $this->driver()->getUserFromToken($this->token($claims));
    }

    public static function refusedClaimsProvider(): array
    {
        return [
            'expired' => [['exp' => 1]],
            'another issuer' => [['iss' => 'https://example.com']],
            'another app' => [['aud' => 'dev.kanvas.other']],
            'no email' => [['email' => null]],
            'unverified email' => [['email_verified' => 'false']],
        ];
    }

    public function testEveryConfiguredClientIdIsAccepted(): void
    {
        $user = $this->driver(['dev.kanvas.web', self::CLIENT_ID])->getUserFromToken($this->token());

        $this->assertSame('apple-user', $user->id);
    }

    public function testTheClientIdIsOptional(): void
    {
        $this->assertSame('apple-user', $this->driver(null)->getUserFromToken($this->token())->id);
    }

    private function driver(string|array|null $clientId = self::CLIENT_ID): AppleDriver
    {
        return new AppleDriver($clientId === null ? [] : ['client_id' => $clientId]);
    }

    private function token(array $claims = [], ?OpenSSLAsymmetricKey $key = null): string
    {
        $payload = [
            'iss' => ASDecoder::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'apple-user',
            'email' => 'apple-user@kanvas.dev',
            'email_verified' => true,
            'exp' => time() + 300,
            ...$claims,
        ];

        return JWT::encode(
            $payload,
            $key ?? $this->appleKey,
            'RS256',
            'apple-key'
        );
    }

    private function newKey(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }
}
