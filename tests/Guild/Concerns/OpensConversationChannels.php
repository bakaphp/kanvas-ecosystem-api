<?php

declare(strict_types=1);

namespace Tests\Guild\Concerns;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Models\Channel;

trait OpensConversationChannels
{
    /**
     * Written straight to the table: opening one through a contact needs an agent and a lead, and
     * these tests are about the channel row, not about who opens it.
     */
    protected function openConversationChannel(People $people, string $medium, string $address): Channel
    {
        $channel = new Channel();
        $channel->apps_id = $people->apps_id;
        $channel->companies_id = $people->companies_id;
        $channel->users_id = $people->users_id;
        $channel->name = ucfirst($medium) . ' ' . $people->getId();
        $channel->slug = SessionChannelService::createChannelSlug($medium, $address);
        $channel->description = '';
        $channel->entity_namespace = People::class;
        $channel->entity_id = $people->getId();
        $channel->saveOrFail();

        return $channel;
    }
}
