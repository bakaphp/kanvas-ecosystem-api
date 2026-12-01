<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Stripe\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Contracts\HashTableInterface;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Connectors\Stripe\Enums\StripeWebhookEnum;
use Kanvas\Connectors\Stripe\Support\StripeAccount;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;
use Stripe\StripeClient;
use Throwable;

/**
 * One receiver and one Stripe endpoint per Stripe account, not per company: Stripe caps an account
 * at 16 endpoints, and every company on the app-level key shares that account. A shared receiver is
 * flagged so the webhook resolves the company from the paying record instead of the receiver.
 */
class RegisterStripeWebhookAction
{
    protected StripeAccount $account;
    protected StripeClient $stripe;

    public function __construct(
        protected StripeWebhookEnum $webhook,
        protected AppInterface $app,
        protected ?Companies $company = null,
        ?StripeClient $stripe = null
    ) {
        $this->account = StripeAccount::resolve($app, $webhook->onAppAccount() ? null : $company);
        $this->stripe = $stripe ?? $this->account->client();
    }

    public function execute(): ReceiverWebhook
    {
        $receiver = $this->registeredReceiver() ?? Cache::lock($this->lockKey(), 30)->block(
            10,
            fn () => $this->registeredReceiver() ?? $this->register()
        );

        return $this->subscribeToEvents($receiver);
    }

    protected function register(): ReceiverWebhook
    {
        $receiverCompany = $this->receiverCompany();

        $receiver = ReceiverWebhook::create([
            'apps_id' => $this->app->getId(),
            'companies_id' => $receiverCompany->getId(),
            'users_id' => $receiverCompany->user->getId(),
            'action_id' => $this->workflowAction()->getId(),
            'name' => $this->webhook->receiverName(),
            'description' => $this->webhook->receiverDescription(),
            'is_active' => true,
        ]);

        try {
            $endpoint = $this->stripe->webhookEndpoints->create(array_filter([
                'url' => $receiver->getUrl(),
                'enabled_events' => $this->webhook->events(),
                'api_version' => $this->webhook->apiVersion(),
                'description' => $this->webhook->endpointDescription(),
                'metadata' => [
                    'kanvas_receiver_uuid' => (string) $receiver->uuid,
                    'apps_id' => $this->app->getId(),
                ],
            ]));
        } catch (Throwable $e) {
            $receiver->softDelete();

            throw $e;
        }

        $configuration = [
            ConfigurationEnum::STRIPE_WEBHOOK_ENDPOINT_ID->value => $endpoint->id,
            ConfigurationEnum::STRIPE_SHARED_APP_ACCOUNT->value => $this->account->sharedAppAccount,
            ConfigurationEnum::STRIPE_WEBHOOK_EVENTS->value => $this->webhook->events(),
        ];

        // Stripe returns the signing secret on create only. App billing is verified against the app's own
        // secret (CashierStripeWebhookJob), never a receiver's configuration.
        if ($this->webhook->onAppAccount()) {
            $this->accountOwner()->set(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value, $endpoint->secret);
        } else {
            $configuration[ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value] = $endpoint->secret;
        }

        $receiver->configuration = $configuration;
        $receiver->saveOrFail();

        $this->accountOwner()->set($this->webhook->receiverIdKey()->value, $receiver->getId());

        return $receiver;
    }

    /**
     * An endpoint keeps the events it was created with, so re-running the command is how an existing one
     * picks up a new event. Updating in place keeps the signing secret, which Stripe only returns on create.
     */
    protected function subscribeToEvents(ReceiverWebhook $receiver): ReceiverWebhook
    {
        $events = $this->webhook->events();
        $configuration = $receiver->configuration ?? [];
        $endpointId = $configuration[ConfigurationEnum::STRIPE_WEBHOOK_ENDPOINT_ID->value] ?? null;
        $subscribed = ($configuration[ConfigurationEnum::STRIPE_WEBHOOK_EVENTS->value] ?? []) === $events;

        if ($endpointId === null || $subscribed) {
            return $receiver;
        }

        $this->stripe->webhookEndpoints->update($endpointId, ['enabled_events' => $events]);

        $configuration[ConfigurationEnum::STRIPE_WEBHOOK_EVENTS->value] = $events;
        $receiver->configuration = $configuration;
        $receiver->saveOrFail();

        return $receiver;
    }

    protected function registeredReceiver(): ?ReceiverWebhook
    {
        $receiverId = $this->accountOwner()->get($this->webhook->receiverIdKey()->value);

        $receiver = $receiverId
            ? ReceiverWebhook::where('id', (int) $receiverId)->notDeleted()->first()
            : null;

        return $receiver ?? ($this->webhook->onAppAccount() ? $this->adoptHandMadeReceiver() : null);
    }

    /**
     * An app-account endpoint is one per app, and an app may already have one made by hand in the Stripe
     * dashboard. Registering another would deliver every event twice. It is adopted as it is: with no
     * endpoint id on it, its events are left to whoever made it. An inactive receiver answers nothing, so
     * it does not count.
     */
    protected function adoptHandMadeReceiver(): ?ReceiverWebhook
    {
        $receiver = ReceiverWebhook::query()
            ->fromApp($this->app->getId())
            ->whereIn('action_id', WorkflowAction::where('model_name', $this->webhook->jobClass())->pluck('id'))
            ->where('is_active', true)
            ->notDeleted()
            ->oldest('id')
            ->first();

        if ($receiver !== null) {
            $this->accountOwner()->set($this->webhook->receiverIdKey()->value, $receiver->getId());
        }

        return $receiver;
    }

    protected function workflowAction(): WorkflowAction
    {
        return WorkflowAction::where('model_name', $this->webhook->jobClass())->firstOrFail();
    }

    /**
     * A shared receiver only anchors on a company — the webhook resolves the real one from the record it
     * is paid for — so any company will do, and not every app has a main company configured.
     */
    protected function receiverCompany(): CompanyInterface
    {
        return $this->company ?? $this->app->getAppCompany();
    }

    protected function accountOwner(): HashTableInterface
    {
        return $this->account->sharedAppAccount ? $this->app : $this->company;
    }

    protected function lockKey(): string
    {
        return 'stripe-webhook:' . $this->webhook->value . ':' . ($this->account->sharedAppAccount
            ? 'app-' . $this->app->getId()
            : 'company-' . $this->company->getId());
    }
}
