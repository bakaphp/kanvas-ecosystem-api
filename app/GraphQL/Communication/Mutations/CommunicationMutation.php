<?php

declare(strict_types=1);

namespace App\GraphQL\Communication\Mutations;

use App\GraphQL\Communication\Presenters\CommunicationPresenter;
use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Connections\Actions\MakeConnectionDefaultAction;
use Kanvas\Communication\Connections\Actions\SetConnectionEnabledAction;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\Actions\RetryDeliveryAction;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\People;

class CommunicationMutation
{
    use ResolvesActingContext;

    public function send(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        $people = People::getByIdFromCompanyApp((int) $input['people_id'], $ctx->company, $ctx->app);

        $content = Content::text((string) $input['content']['text']);
        $content = isset($input['content']['subject']) ? $content->withSubject((string) $input['content']['subject']) : $content;
        $content = $content->withAttachments(
            $input['content']['attachments'] ?? [],
            required: (bool) ($input['content']['attachments_required'] ?? false)
        );

        $channels = $input['channels'] === ['all'] ? 'all' : $input['channels'];

        return CommunicationPresenter::operation(
            Communication::for($ctx->app, $ctx->company)->send(
                $people,
                $content,
                channels: $channels,
                from: Sender::user($ctx->user),
                idempotencyKey: $input['idempotency_key'] ?? null,
                tag: $input['tag'] ?? null
            )
        );
    }

    /**
     * Only a failed delivery is sent again; anything else comes back unchanged, so the caller sees
     * why nothing happened.
     */
    public function retryDelivery(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();

        $delivery = Delivery::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        new RetryDeliveryAction($delivery)->execute();

        return CommunicationPresenter::delivery($delivery->refresh());
    }

    public function connectionEnabled(mixed $root, array $request): array
    {
        $connection = $this->liveConnection((int) $request['id']);

        return CommunicationPresenter::connection(
            new SetConnectionEnabledAction($connection, (bool) $request['enabled'])->execute()
        );
    }

    public function connectionDefault(mixed $root, array $request): array
    {
        $connection = $this->liveConnection((int) $request['id']);

        new MakeConnectionDefaultAction($connection)->execute();

        return CommunicationPresenter::connection($connection);
    }

    /**
     * Disconnected rows are history, not something to switch on or off or send through.
     */
    private function liveConnection(int $id): Connection
    {
        $ctx = $this->actingContext();

        $connection = Connection::getByIdFromCompanyApp($id, $ctx->company, $ctx->app);

        if (! $connection->isLive()) {
            throw new ModelNotFoundException('Connection not found for this company.');
        }

        return $connection;
    }
}
