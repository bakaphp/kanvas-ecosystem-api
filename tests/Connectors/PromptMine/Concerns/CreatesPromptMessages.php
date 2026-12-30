<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;

trait CreatesPromptMessages
{
    private function createPromptMessage(array $messageData, int $isPublic = 1, ?int $parentId = null): Message
    {
        $app = app(Apps::class);
        $user = auth()->user();

        return Message::create([
            'apps_id' => $app->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'users_id' => $user->getId(),
            'message_types_id' => MessageType::factory()->create()->getId(),
            'message' => $messageData,
            'parent_id' => $parentId,
            'is_public' => $isPublic,
            'total_liked' => 0,
        ]);
    }

    /**
     * What gets published takes one of the app's own types, and a new database has none.
     *
     * @param array<int, string> $verbs
     */
    private function ensureMessageTypes(array $verbs): void
    {
        $app = app(Apps::class);

        foreach ($verbs as $verb) {
            if (! MessageType::fromApp($app)->where('verb', $verb)->exists()) {
                MessageType::factory()->create(['apps_id' => $app->getId(), 'verb' => $verb, 'name' => $verb]);
            }
        }
    }
}
