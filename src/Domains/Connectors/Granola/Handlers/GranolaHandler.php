<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Granola\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Support\Str;
use Illuminate\Http\Client\RequestException;
use Kanvas\Connectors\Granola\Enums\ConfigurationEnum;
use Kanvas\Connectors\Granola\GranolaSignalAdapter;
use Kanvas\Connectors\Granola\Services\GranolaService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Actions\EnsureCompanyOrchestratorAgentAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Concerns\SwitchesMeetingRouting;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;
use Throwable;

/**
 * Takes a Granola API key, workspace or personal, and registers Granola's webhook on the company's
 * orchestrator receiver, which decides where each meeting goes. Granola returns the signing secret only
 * when the endpoint is created, so an endpoint already registered with the same key is never registered
 * again: a second one would deliver every note twice.
 */
class GranolaHandler extends BaseIntegration
{
    use SwitchesMeetingRouting;

    #[Override]
    public function setup(): bool
    {
        $apiKey = Str::trimToNull((string) ($this->data['api_key'] ?? ''));

        if ($apiKey === null) {
            throw new ValidationException('The Granola API key is required.');
        }

        $currentKey = $this->setting(ConfigurationEnum::API_KEY);
        $currentEndpointId = $this->setting(ConfigurationEnum::WEBHOOK_ENDPOINT_ID);

        if ($currentEndpointId !== null && $currentKey === $apiKey) {
            return true;
        }

        $endpoint = $this->registerEndpoint(new GranolaService($apiKey));

        // The key last: it marks the endpoint as registered, so a write that fails before it registers again.
        $this->company->setEncrypted(ConfigurationEnum::SIGNING_SECRET->value, $endpoint['signing_secret']);
        $this->company->set(ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value, $endpoint['id']);
        $this->company->set(ConfigurationEnum::WEBHOOK_SCOPES->value, implode(',', $endpoint['scopes']));
        $this->company->setEncrypted(ConfigurationEnum::API_KEY->value, $apiKey);

        // Only now: deleting first would leave nothing registered if Granola refused the new key.
        if ($currentKey !== null && $currentEndpointId !== null) {
            $this->deleteEndpoint(new GranolaService($currentKey), $currentEndpointId);
        }

        return true;
    }

    #[Override]
    public function removing(IntegrationsCompany $integrationCompany): void
    {
        $service = GranolaService::forCompany($this->company);
        $endpointId = $this->setting(ConfigurationEnum::WEBHOOK_ENDPOINT_ID);

        if ($service !== null && $endpointId !== null) {
            $this->deleteEndpoint($service, $endpointId);
        }
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::API_KEY->value,
            ConfigurationEnum::SIGNING_SECRET->value,
            ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value,
            ConfigurationEnum::WEBHOOK_SCOPES->value,
        ];
    }

    /**
     * @return array{id: string, signing_secret: string, scopes: list<string>}
     */
    private function registerEndpoint(GranolaService $service): array
    {
        try {
            $endpoint = $service->createWebhookEndpoint(
                url: $this->orchestratorReceiver()->getUrl(),
                events: GranolaSignalAdapter::ROUTED_EVENTS,
            );
        } catch (RequestException $e) {
            $reason = $e->response->json('message') ?? $e->getMessage();

            throw new ValidationException("Granola refused the webhook: {$reason}");
        }

        if ($endpoint['id'] === '' || $endpoint['signing_secret'] === '') {
            throw new ValidationException(
                'Granola created the webhook but returned no signing secret. Delete it in Granola and connect again.'
            );
        }

        return $endpoint;
    }

    private function orchestratorReceiver(): ReceiverWebhook
    {
        $receiver = $this->findOrchestratorReceiver();

        if ($receiver === null) {
            new EnsureCompanyOrchestratorAgentAction($this->app, $this->company, SignalSourceEnum::GRANOLA)->execute();
            $receiver = $this->findOrchestratorReceiver();
        }

        return $receiver
            ?? throw new ValidationException('The company orchestrator has no receiver to point Granola at.');
    }

    private function findOrchestratorReceiver(): ?ReceiverWebhook
    {
        return ReceiverWebhook::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->forJob(ProcessOrchestratorSignalJob::class)
            ->first();
    }

    /**
     * A failed delete leaves a stale endpoint at Granola whose deliveries now fail the signature check;
     * Granola disables it after four days. Not worth failing the connect or the disconnect over.
     */
    private function deleteEndpoint(GranolaService $service, string $endpointId): void
    {
        try {
            $service->deleteWebhookEndpoint($endpointId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function setting(ConfigurationEnum $key): ?string
    {
        return Str::trimToNull((string) $this->company->get($key->value));
    }
}
