<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Support;

use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Channels\Models\Channel;

/** The plan or project whose board a channel is, when it is one. */
final class ChannelBoard
{
    public static function of(?Channel $channel): Plan|Project|null
    {
        $class = $channel?->entity_namespace;

        if ($class !== Plan::class && $class !== Project::class) {
            return null;
        }

        return $class::query()
            ->whereKey((int) $channel->entity_id)
            ->fromApp($channel->app)
            ->fromCompany($channel->company)
            ->notDeleted()
            ->first();
    }
}
