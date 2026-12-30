<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Contracts\DefaultRule;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Activities\PushContactActivity;
use Kanvas\Connectors\HubSpot\Activities\PushContactDeleteActivity;
use Kanvas\Connectors\HubSpot\Activities\PushDealActivity;
use Kanvas\Connectors\HubSpot\Activities\PushDealDeleteActivity;
use Kanvas\Connectors\HubSpot\Activities\PushNoteActivity;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Importers\HubSpotCompaniesImporter;
use Kanvas\Connectors\HubSpot\Importers\HubSpotContactsImporter;
use Kanvas\Connectors\HubSpot\Importers\HubSpotDealsImporter;
use Kanvas\Connectors\HubSpot\Importers\HubSpotUsersImporter;
use Kanvas\Connectors\HubSpot\OAuth\HubSpotOAuthProvider;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotCredentials;
use Kanvas\Connectors\HubSpot\Support\HubSpotOAuth;
use Kanvas\Connectors\HubSpot\Support\HubSpotTokenStore;
use Kanvas\Connectors\Internal\Actions\EnsureOAuthReceiverAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Integrations\Imports\DataTransferObject\Importable;
use Kanvas\Workflow\Integrations\Imports\DataTransferObject\ImportOption;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOptionTypeEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\KanvasActivity;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Rules\DataTransferObject\RuleConditionData;
use Kanvas\Workflow\Rules\Enums\RuleConditionOperatorEnum;
use Override;
use Throwable;

/**
 * Saving HubSpot does not connect it: it prepares the consent receiver whose URL (`oauth_url`) opens
 * HubSpot's consent screen. The row stays OFFLINE until the consent and the setup job finish
 * (`sync_state`), so nothing that needs the connection runs before it exists.
 */
class HubSpotHandler extends BaseIntegration
{
    private ?ReceiverWebhook $receiver = null;

    #[Override]
    public function setup(): bool
    {
        $user = auth()->user();

        if (! $user instanceof Users) {
            throw new ValidationException('A user is required to connect HubSpot.');
        }

        new HubSpotCredentials($this->app)->assertConfigured();

        $this->receiver = new EnsureOAuthReceiverAction(
            app: $this->app,
            company: $this->company,
            user: $user,
            provider: HubSpotOAuthProvider::PROVIDER,
            name: 'HubSpot OAuth · ' . $this->company->name,
            description: 'Connects the company\'s HubSpot account.',
            refresh: [
                'redirect_url' => EnsureOAuthReceiverAction::returnUrl(
                    $this->data['redirect_url'] ?? $this->app->get(ConfigurationEnum::OAUTH_RETURN_URL->value)
                ),
            ],
        )->execute();

        return true;
    }

    #[Override]
    public function statusAfterSetup(): StatusEnum
    {
        return $this->existingConfig()[ConnectionConfigEnum::SYNC_STATE->value] === SyncStateEnum::SYNCED->value
            ? StatusEnum::ACTIVE
            : StatusEnum::OFFLINE;
    }

    /**
     * A save replaces the row's whole config, so what the connection learned after consent is carried
     * over: without the account id, routing would stop the moment someone clicked Connect again.
     */
    #[Override]
    public function persistedConfig(): array
    {
        return [
            ...$this->existingConfig(),
            IntegrationsCompany::OAUTH_RECEIVER => $this->receiver?->uuid,
        ];
    }

    /**
     * Uninstalls the app from the HubSpot account before teardown() drops the tokens. Best effort: a
     * HubSpot that cannot be reached must not keep the company from disconnecting.
     */
    #[Override]
    public function removing(IntegrationsCompany $integrationCompany): void
    {
        $store = new HubSpotTokenStore($this->company, $this->app);

        if ($store->hasConnection()) {
            try {
                HubSpotOAuth::uninstall($store->accessToken());
            } catch (Throwable $e) {
                report($e);
            }
        }

        $integrationCompany->getOAuthReceiver()?->softDelete();
    }

    /**
     * Created when the setup job activates the connection (the row is ACTIVE only then), removed on
     * disconnect. Deletes run synchronously so they read the HubSpot link before the delete wipes it.
     */
    #[Override]
    public function defaultRules(): array
    {
        $notesType = MessageTypeService::getOrCreate($this->app, LeadMessageTypeEnum::NOTES->value);

        return [
            ...$this->pushRules(Lead::class, PushDealActivity::class, 'deal'),
            new DefaultRule(
                trigger: WorkflowEnum::DELETED,
                model: Lead::class,
                activity: PushDealDeleteActivity::class,
                name: 'HubSpot delete deal',
            ),
            ...$this->pushRules(People::class, PushContactActivity::class, 'contact'),
            new DefaultRule(
                trigger: WorkflowEnum::DELETED,
                model: People::class,
                activity: PushContactDeleteActivity::class,
                name: 'HubSpot delete contact',
            ),
            new DefaultRule(
                trigger: WorkflowEnum::CREATED,
                model: Message::class,
                activity: PushNoteActivity::class,
                name: 'HubSpot push lead note',
                isAsync: true,
                conditions: [
                    new RuleConditionData(
                        attribute_name: 'message_types_id',
                        operator: RuleConditionOperatorEnum::EQUAL,
                        value: (string) $notesType->getId(),
                    ),
                ],
            ),
        ];
    }

    #[Override]
    public function importables(): array
    {
        return [
            new Importable(
                entity: 'deals',
                label: 'Deals',
                importer: HubSpotDealsImporter::class,
                options: [
                    new ImportOption(
                        name: 'then_contacts',
                        type: ImportOptionTypeEnum::BOOLEAN,
                        label: 'Import contacts when the deals finish',
                    ),
                ],
            ),
            new Importable(
                entity: 'contacts',
                label: 'Contacts',
                importer: HubSpotContactsImporter::class,
            ),
            new Importable(
                entity: 'companies',
                label: 'Companies',
                importer: HubSpotCompaniesImporter::class,
            ),
            new Importable(
                entity: 'users',
                label: 'Users',
                importer: HubSpotUsersImporter::class,
            ),
        ];
    }

    /**
     * @param class-string<Model> $model
     * @param class-string<KanvasActivity> $activity
     * @return list<DefaultRule>
     */
    private function pushRules(string $model, string $activity, string $label): array
    {
        return array_map(fn (WorkflowEnum $trigger): DefaultRule => new DefaultRule(
            trigger: $trigger,
            model: $model,
            activity: $activity,
            name: sprintf('HubSpot push %s on %s', $label, $trigger->value),
            isAsync: true,
        ), [WorkflowEnum::CREATED, WorkflowEnum::UPDATED]);
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return ConfigurationEnum::companyKeys();
    }

    /**
     * What the connection learned after consent (ConnectionConfigEnum), from the row as it is now.
     *
     * @return array<string, mixed>
     */
    private function existingConfig(): array
    {
        $config = HubSpotConnections::forCompany($this->app, $this->company)?->config;
        $config = is_array($config) ? $config : [];
        $learned = [];

        foreach (ConnectionConfigEnum::cases() as $key) {
            if (array_key_exists($key->value, $config)) {
                $learned[$key->value] = $config[$key->value];
            }
        }

        $learned[ConnectionConfigEnum::SYNC_STATE->value] ??= SyncStateEnum::AWAITING_CONSENT->value;

        return $learned;
    }
}
