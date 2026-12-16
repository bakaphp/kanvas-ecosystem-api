<?php

declare(strict_types=1);

namespace Kanvas\Guild\Concerns;

use Baka\Support\Str;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * The channel an entity is given when it is created, the one its page reads reports and files from.
 * Its slug is the entity's uuid. Contact channels belong to the same entity and can be older, so
 * "the entity's first channel" is not a way to find it.
 *
 * `self::class` inside a trait resolves to the using model, so each one owns its own channel.
 */
trait HasDefaultChannel
{
    /**
     * Readers and writers both come through here, so a report is never filed where the page does not
     * look. An entity kept from the legacy app has its channel under app 0, hence no app filter.
     */
    public function findDefaultChannel(): ?Channel
    {
        return $this->socialChannels()
            ->where('slug', (string) $this->uuid)
            ->oldest('id')
            ->first();
    }

    public function findOrCreateDefaultChannel(): Channel
    {
        $channel = $this->findDefaultChannel() ?? new CreateChannelAction(new ChannelDto(
            apps: $this->app,
            companies: $this->company,
            users: $this->user ?? $this->company->getAiAgentUserOrFail(),
            entity_id: (string) $this->getKey(),
            entity_namespace: self::class,
            name: ChannelNameEnum::DEFAULT->value,
            description: Str::trimToNull($this->description) ?? (string) $this->uuid,
            slug: (string) $this->uuid,
        ))->execute();

        // CreateChannelAction matches a soft-deleted channel too, the state a restored entity is left in.
        if ($channel->is_deleted) {
            $channel->restoreRecord();
        }

        return $channel;
    }

    public function addToDefaultChannel(Message $message, ?Users $user = null): Channel
    {
        $channel = $this->findOrCreateDefaultChannel();
        $channel->addMessage($message, $user);

        return $channel;
    }
}
