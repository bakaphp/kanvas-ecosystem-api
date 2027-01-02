<?php

declare(strict_types=1);

namespace Tests\Baka\Unit;

use Baka\Support\SecretSetting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretSettingTest extends TestCase
{
    #[DataProvider('credentials')]
    public function testACredentialIsHiddenEvenWhenPublic(string $name, mixed $value = 'value'): void
    {
        $this->assertTrue(SecretSetting::isCredential($name, $value));
        $this->assertTrue(SecretSetting::isHidden($name, $value, isPublic: true));
    }

    public static function credentials(): array
    {
        return [
            ['STRIPE_SECRET_KEY'],
            ['smtp_password'],
            ['shopify-api-secret'],
            ['shopify-access-token-12'],
            ['mcp_credentials_4'],
            ['clientSecret'],
            ['tokenAcceso'],
            ['MAILGUN_WEBHOOK_SIGNING_KEY'],
            ['hermes_ssh_private_key'],
            ['VIN_SOLUTION_SESSION_COOKIES'],
            ['service-account-file', ['key' => 'a', 'secret' => 'b', 'region' => 'c']],
            ['cloud-storage', ['key' => 'a', 'secret' => 'b', 'region' => 'c']],
            ['google', ['web' => ['client_id' => 'a', 'client_secret' => 'b']]],
        ];
    }

    #[DataProvider('keys')]
    public function testAKeyIsHiddenUnlessPublic(string $name): void
    {
        $this->assertTrue(SecretSetting::isHidden($name, 'value', isPublic: false));
        $this->assertFalse(SecretSetting::isHidden($name, 'value', isPublic: true));
    }

    public static function keys(): array
    {
        return [['google_maps_api_key'], ['AZUL_KEY'], ['AZUL_AUTH1'], ['AZUL_CERT'], ['roadside_assistance_pin']];
    }

    #[DataProvider('ordinary')]
    public function testAnOrdinarySettingIsNeverHidden(string $name, mixed $value = 'value'): void
    {
        $this->assertFalse(SecretSetting::isHidden($name, $value, isPublic: false));
    }

    public static function ordinary(): array
    {
        return [
            ['logo'],
            ['cookie_policy'],
            ['keyword'],
            ['OPERATIONAL_COUNTRIES', ['US', 'DO']],
            ['stripe_publishable_key'],
            ['mapbox_public_token'],
            ['hubspot_access_token_expires_at'],
            ['reset_password_url'],
            ['resetPassword', 'screen'],
            ['agent_max_output_tokens', 4096],
            ['shopify-use-access-token', 1],
            ['BRUSHCRAZY_NEEDS_PASSWORD', 'true'],
            ['theme', ['colors' => ['primary' => '#fff']]],
        ];
    }
}
