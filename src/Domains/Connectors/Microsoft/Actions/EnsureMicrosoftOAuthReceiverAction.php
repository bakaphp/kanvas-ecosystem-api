<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Internal\Actions\EnsureOAuthReceiverAction;
use Kanvas\Connectors\Microsoft\Support\MicrosoftTokenStore;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * The receiver a Microsoft consent starts from: one per company for its own connection, and one for
 * the app's shared OneDrive on the company its owner saved from.
 */
class EnsureMicrosoftOAuthReceiverAction
{
    private const string PROVIDER = 'microsoft';

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly Users $user,
        private readonly MicrosoftTokenStore $store,
        private readonly ?string $redirectUrl = null,
    ) {
    }

    public function execute(): ReceiverWebhook
    {
        $connection = $this->store->receiverConnection();

        return new EnsureOAuthReceiverAction(
            app: $this->app,
            company: $this->company,
            user: $this->user,
            provider: self::PROVIDER,
            name: $connection === null
                ? 'Microsoft OAuth · ' . $this->company->name
                : 'OneDrive OAuth · ' . $this->app->name,
            description: $connection === null
                ? 'Connects the company\'s Microsoft account: its Outlook and its own OneDrive.'
                : 'Connects the OneDrive every company of the app shares.',
            identity: [MicrosoftTokenStore::RECEIVER_CONNECTION => $connection],
            refresh: ['redirect_url' => $this->redirectUrl],
        )->execute();
    }
}
