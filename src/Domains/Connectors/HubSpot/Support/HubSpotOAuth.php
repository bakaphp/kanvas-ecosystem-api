<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Support\Str;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\HubSpot\DataTransferObject\HubSpotTokens;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotConnectionLostException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * HubSpot's OAuth endpoints, with Kanvas's own app credentials (`services.hubspot`).
 */
final class HubSpotOAuth
{
    public const string API_URL = 'https://api.hubapi.com';

    private const string AUTHORIZE_URL = 'https://app.hubspot.com/oauth/authorize';

    private const string TOKEN_PATH = '/oauth/2026-09/token';

    private const string UNINSTALL_PATH = '/appinstalls/2026-09/external-install';

    private const int TIMEOUT_SECONDS = 20;

    public static function assertConfigured(): void
    {
        self::credential('client_id');
        self::credential('client_secret');
    }

    public static function authorizationUrl(string $state): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => self::credential('client_id'),
            'scope' => self::credential('scopes'),
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
        ]);
    }

    public static function exchangeCode(string $code): HubSpotTokens
    {
        $response = Http::asForm()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(self::API_URL . self::TOKEN_PATH, [
                'grant_type' => 'authorization_code',
                'client_id' => self::credential('client_id'),
                'client_secret' => self::credential('client_secret'),
                'redirect_uri' => self::redirectUri(),
                'code' => $code,
            ]);

        if ($response->failed()) {
            throw new ValidationException('HubSpot did not accept the authorization: ' . self::reason($response->json()));
        }

        return HubSpotTokens::fromResponse((array) $response->json());
    }

    /**
     * @throws HubSpotConnectionLostException when HubSpot no longer honours the refresh token
     */
    public static function refresh(string $refreshToken): HubSpotTokens
    {
        $response = Http::asForm()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(self::API_URL . self::TOKEN_PATH, [
                'grant_type' => 'refresh_token',
                'client_id' => self::credential('client_id'),
                'client_secret' => self::credential('client_secret'),
                'refresh_token' => $refreshToken,
            ]);

        $body = (array) $response->json();

        if (($body['status'] ?? null) === 'BAD_REFRESH_TOKEN' || ($body['error'] ?? null) === 'invalid_grant') {
            throw new HubSpotConnectionLostException('HubSpot rejected the refresh token: ' . self::reason($body));
        }

        $response->throw();

        return HubSpotTokens::fromResponse($body);
    }

    public static function uninstall(string $accessToken): void
    {
        Http::withToken($accessToken)
            ->timeout(self::TIMEOUT_SECONDS)
            ->delete(self::API_URL . self::UNINSTALL_PATH)
            ->throw();
    }

    /**
     * HubSpot accepts only a redirect URI registered on the app, so every consent returns to the one
     * shared callback, which finds the receiver from `state`.
     */
    private static function redirectUri(): string
    {
        return Str::trimToNull((string) config('services.hubspot.redirect_uri'))
            ?? ReceiverWebhook::sharedOAuthCallbackUrl();
    }

    private static function credential(string $key): string
    {
        return Str::trimToNull((string) config('services.hubspot.' . $key))
            ?? throw new ValidationException('HubSpot is not configured on this server: services.hubspot.' . $key . ' is missing.');
    }

    private static function reason(mixed $body): string
    {
        $body = is_array($body) ? $body : [];

        return (string) ($body['message'] ?? $body['error_description'] ?? $body['error'] ?? 'no reason given');
    }
}
