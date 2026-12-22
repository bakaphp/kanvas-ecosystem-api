<?php

declare(strict_types=1);

namespace Tests\Stubs\Workflow;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Social\Messages\Models\Message;
use Override;

/**
 * Records the channels a message is on at the moment its rule runs, read from the database: what a
 * CRM note activity would find if it looked for the message's person through its Notes channel.
 */
class MessageChannelsRecordingActivity extends RecordingActivity
{
    /** @var list<array{entity_id: int, channels: list<string>}> */
    public static array $calls = [];

    #[Override]
    public function execute(Model $entity, AppInterface $app, array $params): array
    {
        static::$calls[] = [
            'entity_id' => (int) $entity->getKey(),
            'channels' => $entity instanceof Message ? $entity->channels()->pluck('slug')->all() : [],
        ];

        return ['recorded' => true];
    }
}
