<?php

declare(strict_types=1);

namespace Kanvas\Auth\Socialite\Drivers;

use Baka\Support\Random;
use Baka\Support\Str;
use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Client;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Kanvas\Auth\Socialite\Contracts\DriverInterface;
use Kanvas\Auth\Socialite\DataTransferObject\User;
use Kanvas\Enums\SourceEnum;
use Override;
use phpseclib4\Crypt\RSA;
use phpseclib4\Math\BigInteger;

/**
 * @todo delegate the implementation of to a package
 */
class FacebookDriver implements DriverInterface
{
    protected Client $client;
    protected string $clientId;

    public function __construct(protected array $config)
    {
        $this->client = new Client();
        $this->clientId = (string) ($config['client_id'] ?? '')
            ?: throw new AuthenticationException('Facebook Client Id configuration is required');
    }

    #[Override]
    public function getUserFromToken(string $token): User
    {
        $kid = json_decode(base64_decode(explode('.', $token)[0]), true)['kid'] ?? null;

        if ($kid === null) {
            return $this->getUserFromClassicToken($token);
        }

        $data = (array) JWT::decode($token, $this->getPublicKeyOfOIDCToken($kid));

        throw_if($data['aud'] !== $this->clientId, new Exception('Token has incorrect audience.'));
        throw_if($data['iss'] !== 'https://www.facebook.com', new Exception('Token has incorrect issuer.'));

        return User::from([
            'id' => $data['sub'],
            'email' => $data['email'],
            'nickname' => Random::generateDisplayName($data['given_name']),
            'name' => $data['name'],
            'token' => $token,
        ]);
    }

    public function getUserFromClassicToken(string $token): User
    {
        $app = $this->graph('app', ['access_token' => $token]);

        if ((string) ($app['id'] ?? '') !== $this->clientId) {
            throw new AuthenticationException('Invalid token for facebook login user');
        }

        $data = $this->graph('me', [
            'access_token' => $token,
            'fields' => 'id,name,email,first_name,last_name',
        ]);

        $email = ! empty($data['email'])
            ? $data['email']
            : $this->generateSocialTemporalEmail($data['name'] . ' ' . $data['id'], SourceEnum::FACEBOOK->value);

        return User::from([
            'id' => $data['id'],
            'email' => $email,
            'nickname' => Random::generateDisplayName($data['first_name']),
            'name' => $data['name'],
            'token' => $token,
        ]);
    }

    private function graph(string $node, array $query): array
    {
        $response = Http::timeout(10)->get('https://graph.facebook.com/' . $node, $query);

        if ($response->failed()) {
            throw new AuthenticationException('Invalid token for facebook login user');
        }

        return (array) $response->json();
    }

    /**
     * from socialite, https://github.com/laravel/socialite/blob/beb3adcff1a6e400955c459d5ad329c0576da3ed/src/Two/FacebookProvider.php#L158
     * cant extend the class because of our current implementation
     */
    protected function getPublicKeyOfOIDCToken(string $kid)
    {
        $response = $this->client->get('https://limited.facebook.com/.well-known/oauth/openid/jwks/');

        $key = Arr::first(json_decode($response->getBody()->getContents(), true)['keys'], function ($key) use ($kid) {
            return $key['kid'] === $kid;
        });

        $key['n'] = new BigInteger(JWT::urlsafeB64Decode($key['n']), 256);
        $key['e'] = new BigInteger(JWT::urlsafeB64Decode($key['e']), 256);

        return new Key((string) RSA::load($key), 'RS256');
    }

    protected function generateSocialTemporalEmail(string $name, string $provider): String
    {
        return Str::slug($name) . '@' . 'social-' . $provider . '.com';
    }
}
