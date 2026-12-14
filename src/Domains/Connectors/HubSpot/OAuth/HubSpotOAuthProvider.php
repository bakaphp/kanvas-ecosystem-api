<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\OAuth;

use Illuminate\Http\Request;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Contracts\OAuthProviderInterface;
use Kanvas\Connectors\HubSpot\Actions\UpdateHubSpotConnectionAction;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Jobs\ProvisionHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotOAuth;
use Kanvas\Connectors\HubSpot\Support\HubSpotTokenStore;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;

class HubSpotOAuthProvider implements OAuthProviderInterface
{
    public const string PROVIDER = 'hubspot';

    #[Override]
    public function getAuthorizationUrl(
        ReceiverWebhook $receiver,
        Apps $app,
        Request $request,
        string $nonce
    ): string {
        return new HubSpotOAuth($app)->authorizationUrl($nonce);
    }

    /**
     * Stores the tokens and hands the rest of the setup to a job: the person waiting on the consent
     * screen gets an answer, and setup retries on its own if HubSpot is briefly unavailable.
     */
    #[Override]
    public function handleCallback(
        ReceiverWebhook $receiver,
        Apps $app,
        Request $request
    ): array {
        $code = (string) $request->input('code');

        if ($code === '') {
            $error = (string) ($request->input('error_description') ?? $request->input('error') ?? 'no code returned');

            throw new ValidationException('HubSpot authorization failed: ' . $error);
        }

        $integrationCompany = HubSpotConnections::forCompany($app, $receiver->company)
            ?? throw new ValidationException('HubSpot is not set up for this company. Connect it from the integrations page.');

        $tokens = new HubSpotOAuth($app)->exchangeCode($code);

        if ($tokens->hubId === null) {
            throw new ValidationException('HubSpot did not say which account was connected.');
        }

        if (HubSpotConnections::claimingHub($tokens->hubId, $integrationCompany) !== null) {
            throw new ValidationException('This HubSpot account is already connected to another Kanvas company. Disconnect it there first.');
        }

        new HubSpotTokenStore($receiver->company, $app)->store($tokens);

        new UpdateHubSpotConnectionAction(
            $integrationCompany,
            [ConnectionConfigEnum::SYNC_STATE->value => SyncStateEnum::SETTING_UP->value],
        )->execute();

        ProvisionHubSpotConnectionJob::dispatch(
            $integrationCompany,
            $app,
            $receiver->user,
            $tokens->hubId
        );

        return [
            'message' => 'HubSpot connected. Setting up the sync.',
            'hub_id' => $tokens->hubId,
        ];
    }

    #[Override]
    public function getStateKeyPrefix(): string
    {
        return 'hubspot_oauth';
    }
}
