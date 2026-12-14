<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Telnyx\Enums\ConfigurationEnum;
use Kanvas\Connectors\Telnyx\Exceptions\TelnyxRefusedException;
use Kanvas\Exceptions\ValidationException;

/**
 * Telnyx API v2. Built per call and never cached: a long-lived worker must not keep a key the
 * tenant has since rotated.
 */
final class Client
{
    private const string BASE_URL = 'https://api.telnyx.com/v2';

    public function __construct(
        private readonly string $apiKey
    ) {
    }

    /**
     * The company's own account when it has a key, else the app's. Every Telnyx call for a company
     * (sending, the number's profile, the webhook signature) reads it here, so they cannot disagree
     * about which account a number is on.
     */
    public static function forCompany(CompanyInterface $company, AppInterface $app): self
    {
        return new self(self::setting(self::account($company, $app), ConfigurationEnum::API_KEY)
            ?? throw new ValidationException('Telnyx has no API key on the company or the app.'));
    }

    /**
     * From the same account as the key, never mixed: the app's public key cannot verify what the
     * company's own account signed.
     */
    public static function publicKey(CompanyInterface $company, AppInterface $app): ?string
    {
        return self::setting(self::account($company, $app), ConfigurationEnum::PUBLIC_KEY);
    }

    public function validateCredentials(): bool
    {
        return $this->http()->get('/balance')->successful();
    }

    /**
     * @return array<string, mixed> the message as Telnyx took it (`id`, `to[].status`)
     *
     * @throws TelnyxRefusedException
     */
    public function sendMessage(array $payload): array
    {
        return $this->data($this->http()->post('/messages', $payload));
    }

    /**
     * @return array<string, mixed>
     */
    public function message(string $id): array
    {
        return $this->data($this->http()->get('/messages/' . rawurlencode($id)));
    }

    /**
     * @return array<string, mixed>|null the number's messaging settings (`id`, `messaging_profile_id`),
     *                                   or null when it is not on this account
     */
    public function numberMessaging(string $phoneNumber): ?array
    {
        $response = $this->http()->get('/phone_numbers/messaging', [
            'filter[phone_number]' => Str::toE164($phoneNumber),
            'page[size]' => 1,
        ]);

        return $this->data($response)[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function messagingProfile(string $id): array
    {
        return $this->data($this->http()->get('/messaging_profiles/' . rawurlencode($id)));
    }

    /**
     * @return array<string, mixed>
     */
    public function updateMessagingProfile(string $id, array $attributes): array
    {
        return $this->data($this->http()->patch('/messaging_profiles/' . rawurlencode($id), $attributes));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }

    /**
     * A 4xx is Telnyx declining, with its own code; anything else that is not a success is left to
     * throw, because the request may have gone through.
     */
    private function data(Response $response): array
    {
        if ($response->clientError()) {
            $error = $response->json('errors.0') ?? [];

            throw new TelnyxRefusedException(
                (string) ($error['code'] ?? $response->status()),
                implode(': ', array_filter([$error['title'] ?? 'Telnyx refused the request', $error['detail'] ?? null]))
            );
        }

        return (array) $response->throw()->json('data', []);
    }

    private static function account(CompanyInterface $company, AppInterface $app): CompanyInterface|AppInterface
    {
        return self::setting($company, ConfigurationEnum::API_KEY) !== null ? $company : $app;
    }

    private static function setting(CompanyInterface|AppInterface $owner, ConfigurationEnum $key): ?string
    {
        return Str::trimToNull((string) ($owner->get($key->value) ?? ''));
    }
}
