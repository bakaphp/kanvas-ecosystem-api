<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\HubSpot\Actions\UpdateHubSpotConnectionAction;
use Kanvas\Connectors\HubSpot\DataTransferObject\HubSpotTokens;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotConnectionLostException;
use Kanvas\Connectors\HubSpot\Notifications\HubSpotDisconnectedNotification;
use Kanvas\Workflow\Enums\StatusEnum;

/**
 * A company's HubSpot tokens. Access tokens live 30 minutes and HubSpot says a 401 is no reliable
 * sign to refresh, so the token is refreshed on its expiry, by one process at a time.
 */
final class HubSpotTokenStore
{
    private const int REFRESH_MARGIN_SECONDS = 300;

    private const int LOCK_SECONDS = 30;

    public function __construct(
        private readonly CompanyInterface $company,
        private readonly AppInterface $app,
    ) {
    }

    public function store(HubSpotTokens $tokens): void
    {
        $this->company->setEncrypted(ConfigurationEnum::ACCESS_TOKEN->value, $tokens->accessToken);
        $this->company->set(ConfigurationEnum::TOKEN_EXPIRES_AT->value, (string) (time() + $tokens->expiresIn));

        if ($tokens->refreshToken !== null) {
            $this->company->setEncrypted(ConfigurationEnum::REFRESH_TOKEN->value, $tokens->refreshToken);
        }

        if ($tokens->scopes !== []) {
            $this->company->set(ConfigurationEnum::SCOPES->value, implode(' ', $tokens->scopes));
        }
    }

    public function hasConnection(): bool
    {
        return $this->get(ConfigurationEnum::REFRESH_TOKEN) !== '';
    }

    /**
     * @throws HubSpotConnectionLostException when HubSpot rejects the refresh; every HubSpot row of the
     *                                        company is then marked as needing a reconnect
     */
    public function accessToken(): string
    {
        if ($this->isFresh()) {
            return $this->get(ConfigurationEnum::ACCESS_TOKEN);
        }

        return Cache::lock('hubspot-token:' . $this->company->getId(), self::LOCK_SECONDS)
            ->block(self::LOCK_SECONDS + 5, fn (): string => $this->isFresh()
                ? $this->get(ConfigurationEnum::ACCESS_TOKEN)
                : $this->refresh());
    }

    private function refresh(): string
    {
        $refreshToken = $this->get(ConfigurationEnum::REFRESH_TOKEN);

        if ($refreshToken === '') {
            throw new HubSpotConnectionLostException('HubSpot is not connected for this company.');
        }

        try {
            $tokens = new HubSpotOAuth($this->app)->refresh($refreshToken);
        } catch (HubSpotConnectionLostException $e) {
            $this->markConnectionLost();

            throw $e;
        }

        $this->store($tokens);

        return $tokens->accessToken;
    }

    /**
     * Whoever connected HubSpot is told once, when the row first turns `needs_reconnect`.
     */
    private function markConnectionLost(): void
    {
        foreach (HubSpotConnections::allForCompany($this->company) as $row) {
            if ($row->getSyncState() === SyncStateEnum::NEEDS_RECONNECT->value) {
                continue;
            }

            new UpdateHubSpotConnectionAction(
                $row,
                [ConnectionConfigEnum::SYNC_STATE->value => SyncStateEnum::NEEDS_RECONNECT->value],
                StatusEnum::FAILED,
            )->execute();

            $recipient = $row->getOAuthReceiver()?->user ?? $this->company->user;
            $recipient?->notify(new HubSpotDisconnectedNotification($this->company));
        }
    }

    private function isFresh(): bool
    {
        $expiresAt = (int) $this->get(ConfigurationEnum::TOKEN_EXPIRES_AT);

        return $this->get(ConfigurationEnum::ACCESS_TOKEN) !== ''
            && $expiresAt - self::REFRESH_MARGIN_SECONDS > time();
    }

    private function get(ConfigurationEnum $key): string
    {
        return (string) $this->company->get($key->value);
    }
}
