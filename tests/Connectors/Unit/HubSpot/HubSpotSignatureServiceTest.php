<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\HubSpot;

use Kanvas\Connectors\HubSpot\Services\HubSpotSignatureService;
use Tests\TestCase;

final class HubSpotSignatureServiceTest extends TestCase
{
    public function testItAuthenticatesAContactWebhookPayload(): void
    {
        $method = 'POST';
        $uri = 'https://api.example.test/v1/receiver/abc%2F123?source=hubspot';
        $body = '[{"subscriptionType":"contact.creation","objectId":"123"}]';
        $timestamp = (string) time();
        $signature = $this->signature($method, rawurldecode($uri), $body, $timestamp, 'test-app-secret');

        $this->assertTrue(HubSpotSignatureService::isValid(
            $method,
            $uri,
            $body,
            $timestamp,
            $signature,
            'test-app-secret',
        ));
    }

    public function testItRejectsChangedPayloadsAndInvalidSignatures(): void
    {
        $timestamp = (string) time();
        $signature = $this->signature('POST', 'https://api.example.test/hook', '[]', $timestamp, 'test-app-secret');

        $this->assertFalse(HubSpotSignatureService::isValid(
            'POST',
            'https://api.example.test/hook',
            '[{"subscriptionType":"contact.deletion"}]',
            $timestamp,
            $signature,
            'test-app-secret',
        ));
    }

    public function testItRejectsStaleWebhookTimestamps(): void
    {
        $timestamp = (string) (time() - 301);
        $signature = $this->signature('POST', 'https://api.example.test/hook', '[]', $timestamp, 'test-app-secret');

        $this->assertFalse(HubSpotSignatureService::isValid(
            'POST',
            'https://api.example.test/hook',
            '[]',
            $timestamp,
            $signature,
            'test-app-secret',
        ));
    }

    private function signature(string $method, string $uri, string $body, string $timestamp, string $secret): string
    {
        return base64_encode(hash_hmac('sha256', $method . $uri . $body . $timestamp, $secret, true));
    }
}
