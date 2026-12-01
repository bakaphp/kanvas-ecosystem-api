<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Connectors\Mailgun\Client;
use Kanvas\Connectors\Mailgun\Enums\ConfigurationEnum;
use Kanvas\Connectors\Mailgun\Enums\ReceiverConfigurationEnum;
use Kanvas\Connectors\Mailgun\Enums\ScribeInboxEnum;
use Kanvas\Connectors\Mailgun\Services\AccountingInboxService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Actions\CreateReceiverWebhookAction;
use Kanvas\Workflow\DataTransferObject\ReceiverWebhook as ReceiverWebhookData;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Throwable;

/**
 * A company inbox, created once: a ScribePdfInboundWebhookJob receiver flagged with its gate (the accounting
 * inbox by default, or the customer PO inbox), the address stored on it, and a Mailgun route forwarding that
 * address to it.
 *
 * Idempotent: the receiver and its address are reused, the route is repointed (or adopted when one
 * already matches the address) instead of stacked. Without Mailgun credentials the receiver and the
 * address still exist; the route is reported missing and the next run creates it.
 */
class EnsureAccountingInboxAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly Users $owner,
        private readonly ScribeInboxEnum $inbox = ScribeInboxEnum::ACCOUNTING,
    ) {
    }

    /**
     * @return array{address: string, receiver_id: int, receiver_url: string, route_id: ?string, route_error: ?string}
     */
    public function execute(): array
    {
        $inboxes = new AccountingInboxService();
        $receiver = $inboxes->receiverFor($this->app, $this->company, $this->inbox);
        // The address before the receiver: with no domain to receive on there is no inbox to create.
        $address = ($receiver !== null ? AccountingInboxService::addressOn($receiver) : null)
            ?? $inboxes->proposedAddressFor($this->app, $this->company, $this->inbox);
        $receiver ??= $this->createReceiver($inboxes);

        $routeId = AccountingInboxService::routeOn($receiver);
        $routeError = null;

        try {
            $routeId = $this->ensureRoute($receiver, $address, $routeId);
        } catch (Throwable $e) {
            $routeError = $e->getMessage();
        }

        $receiver->configuration = [
            ...(array) $receiver->configuration,
            $this->inbox->gate()->value => true,
            ReceiverConfigurationEnum::CAPTURE_FILES->value => true,
            ReceiverConfigurationEnum::INBOX_ADDRESS->value => $address,
            ReceiverConfigurationEnum::ROUTE_ID->value => $routeId,
        ];
        $receiver->is_active = true;
        $receiver->saveOrFail();

        return [
            'address' => $address,
            'receiver_id' => (int) $receiver->getId(),
            'receiver_url' => $receiver->getUrl(),
            'route_id' => $routeId,
            'route_error' => $routeError,
        ];
    }

    private function createReceiver(AccountingInboxService $inboxes): ReceiverWebhook
    {
        $action = $inboxes->workflowAction()
            ?? throw new ValidationException(
                'The Mailgun Accounting PDF Inbox workflow action is not registered. Run kanvas:workflow-sync-actions.'
            );

        return new CreateReceiverWebhookAction(
            new ReceiverWebhookData(
                app: $this->app,
                company: $this->company,
                user: $this->owner,
                action: $action,
                name: $this->inbox->receiverName(),
                description: $this->inbox->receiverDescription(),
                configuration: [
                    $this->inbox->gate()->value => true,
                    ReceiverConfigurationEnum::CAPTURE_FILES->value => true,
                ],
                is_active: true,
                run_async: true,
            ),
        )->execute();
    }

    private function ensureRoute(ReceiverWebhook $receiver, string $address, ?string $routeId): string
    {
        if (Client::apiKeyFor($this->app) === '') {
            throw new ValidationException('No Mailgun API key is configured, so the route forwarding ' . $address . ' was not created.');
        }

        if (ConfigurationEnum::signingKeyFor($this->app, $this->company) === '') {
            throw new ValidationException('No Mailgun webhook signing key is configured, so forwarded email would be refused.');
        }

        $client = new Client($this->app);
        $description = 'Kanvas ' . strtolower($this->inbox->receiverName()) . ' — company ' . $this->company->getId();
        $existing = $routeId === null ? $client->findRouteByRecipient($address) : null;
        $targetId = $routeId ?? ($existing !== null ? (string) $existing['id'] : null);

        $route = $targetId !== null
            ? $client->updateRoute(
                $targetId,
                $address,
                $receiver->getUrl(),
                $description
            )
            : $client->createRoute($address, $receiver->getUrl(), $description);

        return (string) ($route['id'] ?? $targetId);
    }
}
