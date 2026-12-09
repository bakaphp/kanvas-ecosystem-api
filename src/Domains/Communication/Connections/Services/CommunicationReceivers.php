<?php

declare(strict_types=1);

namespace Kanvas\Communication\Connections\Services;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Support\ProviderRegistry;
use Kanvas\Communication\Webhooks\ProcessCommunicationWebhookJob;
use Kanvas\Companies\Models\Companies;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Services\WorkflowActionCatalog;

/**
 * One receiver per provider per tenant — or per app, for a provider that shares one across the app
 * — all running the one communication webhook job, which reads the provider from the receiver. Still
 * one per provider because each vendor is given its own URL, and Twilio signs over that exact URL.
 * Shared by every connection behind it: routing to a connection happens on the payload's verified
 * identity, never on the receiver.
 */
class CommunicationReceivers
{
    public function __construct(
        protected WorkflowActionCatalog $catalog = new WorkflowActionCatalog(),
        protected ProviderRegistry $registry = new ProviderRegistry()
    ) {
    }

    /**
     * Holds the settings of an endpoint every app shares, which no receiver of its own can name.
     */
    public static function platformApp(): Apps
    {
        return Apps::getByUuid((string) config('kanvas.app.id'));
    }

    /**
     * $company owns the receiver row. For an app-wide provider that is only whoever set it up first:
     * the messages it takes are filed for the workspace that claims each number.
     */
    public function ensure(AppInterface $app, Companies $company, string $provider): ReceiverWebhook
    {
        $receiver = $this->find($app, $company, $provider);

        if ($receiver === null) {
            $action = $this->catalog->register(ProcessCommunicationWebhookJob::class);

            return ReceiverWebhook::query()->create([
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'action_id' => $action->getId(),
                'users_id' => $company->users_id,
                'name' => $action->name . ': ' . $provider,
                'description' => 'Created by Communication setup.',
                // `provider` is what the job dispatches on; `managed` marks the receivers this
                // domain created, the only ones it may ever switch off.
                'configuration' => ['communication' => ['provider' => $provider, 'managed' => true]],
                'is_active' => true,
            ]);
        }

        if (! $receiver->is_active) {
            $receiver->forceFill(['is_active' => true])->saveOrFail();
        }

        return $receiver;
    }

    public function find(AppInterface $app, Companies $company, string $provider): ?ReceiverWebhook
    {
        return ReceiverWebhook::query()
            ->fromApp($app)
            ->when(! $this->sharesAppReceiver($provider), fn (Builder $query) => $query->fromCompany($company->getId()))
            ->notDeleted()
            ->where('configuration->communication->provider', $provider)
            ->whereHas('action', fn (Builder $query) => $query->where('model_name', ProcessCommunicationWebhookJob::class))
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->first();
    }

    /**
     * Where a provider is told to report an outbound message's fate: the receiver that takes the
     * company's inbound too. Null while it has none, and the message then goes out untracked.
     */
    public function activeUrl(AppInterface $app, Companies $company, string $provider): ?string
    {
        $receiver = $this->find($app, $company, $provider);

        return $receiver?->is_active ? $receiver->getUrl() : null;
    }

    /**
     * A provider no longer registered keeps the per-tenant behaviour it was created with.
     */
    public function sharesAppReceiver(string $provider): bool
    {
        try {
            return $this->registry->provider($provider)::sharesAppReceiver();
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
