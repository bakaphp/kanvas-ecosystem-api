<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Communication\Connections\DataTransferObject\InboundRegistration;
use Kanvas\Communication\Connections\Enums\CleanupTaskStatusEnum;
use Kanvas\Communication\Connections\Exceptions\SetupBlockedException;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Connections\Models\SharedRegistration;
use Kanvas\Communication\Connections\Services\SharedRegistry;
use Kanvas\Communication\Contracts\Concerns\HasProvisionerDefaults;
use Kanvas\Communication\Contracts\Provisioner;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Override;
use RuntimeException;

/**
 * A Telnyx number has no inbound URL of its own: its messaging profile's `webhook_url` takes the
 * texts of every number on the profile. So the profile is a shared resource, like a Twilio
 * Messaging Service, and is only ever set while free or already one of ours.
 */
class TelnyxProvisioner implements Provisioner
{
    use HasProvisionerDefaults;

    public const string MESSAGING_PROFILE = 'messaging_profile';

    /**
     * The event shape `TelnyxInbound` parses.
     */
    private const string WEBHOOK_API_VERSION = '2';

    public function __construct(
        protected SharedRegistry $sharedRegistry = new SharedRegistry()
    ) {
    }

    #[Override]
    public function probe(IntegrationsCompany $integrationCompany, AppInterface $app): ?string
    {
        try {
            $client = $this->client($integrationCompany->company, $app);
        } catch (ValidationException $missing) {
            return $missing->getMessage();
        }

        return $client->validateCredentials() ? null : 'Telnyx rejected the stored API key.';
    }

    #[Override]
    public function registerInbound(Connection $connection, string $inboundUrl): InboundRegistration
    {
        $client = $this->client($connection->company, $connection->app);
        $number = $client->numberMessaging($connection->account_key)
            ?? throw new SetupBlockedException(
                'number_not_on_account',
                $connection->account_key . ' is not a number on this Telnyx account.'
            );
        $profileId = Str::trimToNull($number['messaging_profile_id'] ?? null)
            ?? throw new SetupBlockedException(
                'number_without_messaging_profile',
                $connection->account_key . ' is on no Telnyx messaging profile; assign it to one in Telnyx.'
            );
        $profile = $client->messagingProfile($profileId);

        return new InboundRegistration(shared: $this->sharedRegistry->attach(
            $connection,
            (string) ($profile['organization_id'] ?? $profileId),
            self::MESSAGING_PROFILE,
            $profileId,
            function (?SharedRegistration $active) use ($client, $connection, $profileId, $inboundUrl): string {
                if ($active !== null && self::servesAnotherWorkspace($active, $connection)) {
                    throw new SetupBlockedException(
                        'messaging_profile_shared',
                        'Telnyx messaging profile ' . $profileId . ' already takes another company\'s texts;'
                            . ' give this company\'s numbers a profile of their own.'
                    );
                }

                $profile = $client->messagingProfile($profileId);

                SharedRegistry::assertSettable(
                    $profile['webhook_url'] ?? null,
                    $inboundUrl,
                    'Telnyx messaging profile ' . $profileId
                );

                $isCurrent = ($profile['webhook_url'] ?? null) === $inboundUrl
                    && (string) ($profile['webhook_api_version'] ?? '') === self::WEBHOOK_API_VERSION;

                if (! $isCurrent) {
                    $client->updateMessagingProfile($profileId, [
                        'webhook_url' => $inboundUrl,
                        'webhook_api_version' => self::WEBHOOK_API_VERSION,
                    ]);
                }

                if (($client->messagingProfile($profileId)['webhook_url'] ?? null) !== $inboundUrl) {
                    throw new RuntimeException('Telnyx did not keep the inbound URL on profile ' . $profileId);
                }

                return $inboundUrl;
            }
        ));
    }

    #[Override]
    public function releaseShared(SharedRegistration $registration): CleanupTaskStatusEnum
    {
        $connection = $registration->latestConnection();

        if ($connection === null) {
            return CleanupTaskStatusEnum::SUPERSEDED;
        }

        $client = $this->client($connection->company, $connection->app);
        $current = $client->messagingProfile($registration->resource_key)['webhook_url'] ?? null;

        if ($current !== $registration->registered_value) {
            return CleanupTaskStatusEnum::SUPERSEDED;
        }

        $client->updateMessagingProfile($registration->resource_key, ['webhook_url' => null]);

        return CleanupTaskStatusEnum::DONE;
    }

    /**
     * Each company has its own receiver and a profile has one webhook, so a profile can only ever
     * deliver to one workspace. Taking it over would send the other company's texts here.
     */
    private static function servesAnotherWorkspace(SharedRegistration $registration, Connection $connection): bool
    {
        return $registration->liveDependents()
            ->where(fn (Builder $dependents) => $dependents
                ->where('apps_id', '!=', $connection->apps_id)
                ->orWhere('companies_id', '!=', $connection->companies_id))
            ->exists();
    }

    private function client(Companies $company, AppInterface $app): Client
    {
        return Client::forCompany($company, $app);
    }
}
