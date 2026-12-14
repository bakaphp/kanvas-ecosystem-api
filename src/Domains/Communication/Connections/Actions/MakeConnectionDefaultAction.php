<?php

declare(strict_types=1);

namespace Kanvas\Communication\Connections\Actions;

use Kanvas\Communication\Connections\Models\ChannelDefault;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Exceptions\ValidationException;

/**
 * How a company moves its new sends from one provider to another serving the same channel (SMS on
 * Twilio or on Telnyx). Setup only ever sets a default a channel does not have yet, so this is the
 * one thing that moves it. Replies stay on the conversation's own connection either way.
 */
final class MakeConnectionDefaultAction
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    /**
     * @return list<string> every channel the connection carries, now all defaulting to it
     */
    public function execute(): array
    {
        $unavailable = $this->connection->unavailableReason();

        if ($unavailable !== null) {
            throw new ValidationException('This connection cannot send right now (' . $unavailable . ').');
        }

        $channels = $this->connection->carriedChannels();

        if ($channels === []) {
            throw new ValidationException('This connection\'s provider is no longer registered.');
        }

        foreach ($channels as $channel) {
            ChannelDefault::query()->updateOrCreate(
                [
                    'apps_id' => $this->connection->apps_id,
                    'companies_id' => $this->connection->companies_id,
                    'channel' => $channel,
                ],
                ['connection_id' => $this->connection->getId()]
            );
        }

        return $channels;
    }
}
