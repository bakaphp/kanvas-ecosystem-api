<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use Illuminate\Http\Request;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Telnyx\Enums\ConfigurationEnum;

/**
 * A Telnyx account on the company, with a real Ed25519 key pair so webhooks can be signed the way
 * Telnyx signs them.
 */
trait HasTelnyxConfiguration
{
    protected const string TELNYX_API_KEY = 'KEY-telnyx-test';
    protected const string TELNYX_NUMBER = '+18095550700';

    protected string $telnyxSecretKey;

    protected function configureTelnyx(Companies $company): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $this->telnyxSecretKey = sodium_crypto_sign_secretkey($keyPair);

        $company->set(ConfigurationEnum::API_KEY->value, self::TELNYX_API_KEY);
        $company->set(ConfigurationEnum::PUBLIC_KEY->value, base64_encode(sodium_crypto_sign_publickey($keyPair)));
        $company->set(ConfigurationEnum::FROM_PHONE_NUMBER->value, self::TELNYX_NUMBER);
    }

    /**
     * Company settings outlive the test transaction (Redis and the ecosystem connection).
     */
    protected function forgetTelnyx(Companies $company): void
    {
        foreach (ConfigurationEnum::cases() as $key) {
            $company->del($key->value);
        }
    }

    protected function telnyxSignedRequest(
        string $url,
        array $payload,
        ?string $secretKey = null,
        ?int $timestamp = null
    ): Request {
        $body = json_encode($payload);
        $timestamp ??= time();

        $request = Request::create($url, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        $request->headers->set('telnyx-timestamp', (string) $timestamp);
        $request->headers->set('telnyx-signature-ed25519', base64_encode(sodium_crypto_sign_detached(
            $timestamp . '|' . $body,
            $secretKey ?? $this->telnyxSecretKey
        )));

        return $request;
    }

    /**
     * @return array<string, mixed> a webhook envelope as Telnyx posts it
     */
    protected function telnyxEvent(string $type, array $payload): array
    {
        return [
            'data' => [
                'event_type' => $type,
                'id' => uniqid('evt-'),
                'occurred_at' => now()->toIso8601String(),
                'payload' => $payload,
                'record_type' => 'event',
            ],
            'meta' => ['attempt' => 1],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function telnyxInboundText(string $id, string $from, string $text): array
    {
        return $this->telnyxEvent('message.received', [
            'id' => $id,
            'direction' => 'inbound',
            'type' => 'SMS',
            'from' => ['phone_number' => $from],
            'to' => [['phone_number' => self::TELNYX_NUMBER, 'status' => 'webhook_delivered']],
            'text' => $text,
            'media' => [],
        ]);
    }
}
