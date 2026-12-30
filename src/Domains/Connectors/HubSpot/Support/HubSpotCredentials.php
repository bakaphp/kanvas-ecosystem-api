<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;

/**
 * The HubSpot app a Kanvas app connects through: the app's own settings when it has its own HubSpot
 * app, else Kanvas's shared one from the server's `.env` (`services.hubspot`).
 */
final readonly class HubSpotCredentials
{
    public function __construct(
        private AppInterface $app,
    ) {
    }

    public function clientId(): string
    {
        return $this->required(ConfigurationEnum::CLIENT_ID);
    }

    public function clientSecret(): string
    {
        return $this->required(ConfigurationEnum::CLIENT_SECRET);
    }

    public function scopes(): string
    {
        return $this->required(ConfigurationEnum::APP_SCOPES);
    }

    /**
     * Scopes the consent asks for without requiring them; null when there are none.
     */
    public function optionalScopes(): ?string
    {
        return $this->value(ConfigurationEnum::APP_OPTIONAL_SCOPES);
    }

    /**
     * Only used to recognise the events our own writes cause, so it may be missing.
     */
    public function appId(): ?string
    {
        return $this->value(ConfigurationEnum::APP_ID);
    }

    /**
     * The secret HubSpot signs this app's events with, or null when none is set.
     */
    public function signingSecret(): ?string
    {
        return $this->value(ConfigurationEnum::CLIENT_SECRET);
    }

    /**
     * The server's shared HubSpot app (`services.hubspot`), for what no Kanvas app owns yet.
     */
    public static function shared(ConfigurationEnum $setting): ?string
    {
        return Str::trimToNull((string) config('services.hubspot.' . $setting->serverKey()));
    }

    public function assertConfigured(): void
    {
        $this->clientId();
        $this->clientSecret();
    }

    private function required(ConfigurationEnum $setting): string
    {
        return $this->value($setting) ?? throw new ValidationException(sprintf(
            'HubSpot is not configured for this app: set the app setting %s or services.hubspot.%s on the server.',
            $setting->value,
            $setting->serverKey()
        ));
    }

    private function value(ConfigurationEnum $setting): ?string
    {
        return Str::trimToNull((string) $this->app->get($setting->value)) ?? self::shared($setting);
    }
}
