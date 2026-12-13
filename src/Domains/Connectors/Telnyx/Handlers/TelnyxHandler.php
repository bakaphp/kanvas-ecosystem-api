<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Carbon\CarbonInterval;
use Kanvas\Communication\Connections\Concerns\ProvisionsConnections;
use Kanvas\Communication\Connections\DataTransferObject\AccountSelection;
use Kanvas\Communication\Connections\DataTransferObject\Retention;
use Kanvas\Communication\Contracts\CommunicationProvider;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Connectors\Telnyx\Client;
use Kanvas\Connectors\Telnyx\Enums\ConfigurationEnum;
use Kanvas\Connectors\Telnyx\SmsTransport;
use Kanvas\Connectors\Telnyx\StatusMap;
use Kanvas\Connectors\Telnyx\TelnyxInbound;
use Kanvas\Connectors\Telnyx\TelnyxProvisioner;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Override;

/**
 * Telnyx SMS and MMS, interchangeable with Twilio: a company that has both picks which one its new
 * texts leave through with `communicationConnectionDefault`. Credentials and the sending number live
 * on the company, like Twilio's.
 */
class TelnyxHandler extends BaseIntegration implements CommunicationProvider
{
    use ProvisionsConnections;

    #[Override]
    public function setup(): bool
    {
        $apiKey = Str::trimToNull($this->data['api_key'] ?? null)
            ?? throw new ValidationException('The Telnyx API key is required.');
        $publicKey = Str::trimToNull($this->data['public_key'] ?? null)
            ?? throw new ValidationException('The Telnyx public key is required to verify its webhooks.');

        if (TelnyxInbound::publicKeyBytes($publicKey) === null) {
            throw new ValidationException('The Telnyx public key is not a base64 Ed25519 key.');
        }

        $client = new Client($apiKey);

        if (! $client->validateCredentials()) {
            throw new ValidationException('Telnyx rejected the API key.');
        }

        $fromNumber = Str::trimToNull($this->data['from_number'] ?? null);

        if ($fromNumber !== null) {
            $fromNumber = Str::toE164($fromNumber);

            if ($client->numberMessaging($fromNumber) === null) {
                throw new ValidationException("The number {$fromNumber} is not on this Telnyx account.");
            }
        }

        $previousKey = $this->company->get(ConfigurationEnum::API_KEY->value);
        $this->company->set(ConfigurationEnum::API_KEY->value, $apiKey);
        $this->company->set(ConfigurationEnum::PUBLIC_KEY->value, $publicKey);

        // A number left over from another account would make every text fail at Telnyx.
        if ($fromNumber !== null) {
            $this->company->set(ConfigurationEnum::FROM_PHONE_NUMBER->value, $fromNumber);
        } elseif ($previousKey !== null && $previousKey !== $apiKey) {
            $this->company->del(ConfigurationEnum::FROM_PHONE_NUMBER->value);
        }

        return true;
    }

    #[Override]
    public static function slug(): string
    {
        return 'telnyx';
    }

    #[Override]
    public static function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::TELNYX;
    }

    #[Override]
    public static function transports(): array
    {
        return [
            ChannelTypeEnum::SMS->value => SmsTransport::class,
            ChannelTypeEnum::MMS->value => SmsTransport::class,
        ];
    }

    /**
     * The number the company sends from, and every agent number whose `sms_config.provider` is
     * `telnyx`. An agent number naming no provider stays Twilio's, so connecting Telnyx moves no
     * agent by itself.
     */
    #[Override]
    public static function accounts(IntegrationsCompany $integrationCompany): array
    {
        $sendingNumber = Agent::smsNumberForProvider(
            $integrationCompany,
            self::sendingNumber($integrationCompany->company),
            self::slug()
        );
        $accounts = [];

        if ($sendingNumber !== null) {
            $accounts[$sendingNumber] = new AccountSelection(
                key: $sendingNumber,
                label: $sendingNumber,
                isDefault: true
            );
        }

        foreach (Agent::smsNumbersCarriedBy($integrationCompany, self::slug()) as $number => $agent) {
            $accounts[$number] = new AccountSelection(
                key: $number,
                label: $number . ' (' . $agent->name . ')',
                isDefault: $number === $sendingNumber,
                attributes: ['agent_id' => $agent->getId()]
            );
        }

        return array_values($accounts);
    }

    public static function sendingNumber(CompanyInterface $company): ?string
    {
        return Str::trimToNull(Str::toE164((string) $company->get(ConfigurationEnum::FROM_PHONE_NUMBER->value)));
    }

    #[Override]
    public static function onboardable(): bool
    {
        return true;
    }

    /**
     * A message that has not left Telnyx's queue within its validity window (an hour by default) is
     * dropped as `sending_failed`, and a webhook is retried a few times after that.
     */
    #[Override]
    public static function eventRetention(): Retention
    {
        return new Retention(
            window: CarbonInterval::hours((int) config('communication.retention.telnyx', 72)),
            terminalEvents: ['delivered', 'delivery_failed', 'sending_failed', 'expired', 'read']
        );
    }

    #[Override]
    public static function outcomeOf(string $providerStatus): ?DeliveryOutcomeEnum
    {
        return DeliveryOutcomeEnum::fromStatus(StatusMap::toDeliveryStatus($providerStatus));
    }

    /**
     * Telnyx signs with each account's own key, so the receiver names the company before anything
     * is checked.
     */
    #[Override]
    public static function sharesAppReceiver(): bool
    {
        return false;
    }

    #[Override]
    public static function provisioner(): string
    {
        return TelnyxProvisioner::class;
    }

    #[Override]
    public static function inbound(): string
    {
        return TelnyxInbound::class;
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::API_KEY->value,
            ConfigurationEnum::PUBLIC_KEY->value,
            ConfigurationEnum::FROM_PHONE_NUMBER->value,
        ];
    }
}
