<?php

declare(strict_types=1);

namespace Tests\GraphQL\Social;

use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\CreatesBareApps;

final class MessageHistoryScopeTest extends TestCase
{
    use CreatesBareApps;

    public function testAPrivateMessageOfAnotherCompanyIsNotReadable(): void
    {
        $message = $this->message($this->createUser(), isPublic: 0);

        $this->assertEmpty($this->history($message)->json('data.viewMessageHistory.data') ?? []);
    }

    public function testAMessageOfAnotherAppIsNotReadable(): void
    {
        $message = $this->message(auth()->user(), isPublic: 1);
        $message->forceFill(['apps_id' => $this->createBareApp()->getId()])->saveQuietly();

        $this->assertEmpty($this->history($message)->json('data.viewMessageHistory.data') ?? []);
    }

    public function testOwnAndPublicMessagesStayReadable(): void
    {
        $messages = [
            $this->message(auth()->user(), isPublic: 0),
            $this->message($this->createUser(), isPublic: 1),
        ];

        foreach ($messages as $message) {
            $this->assertSame(
                [(string) $message->getId()],
                $this->history($message)->assertGraphQLErrorFree()->json('data.viewMessageHistory.data.*.id')
            );
        }
    }

    private function message(Users $user, int $isPublic): Message
    {
        $message = Message::factory()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'users_id' => $user->getId(),
            'message_types_id' => MessageType::factory()->create()->getId(),
        ]);
        $message->forceFill(['is_public' => $isPublic, 'is_locked' => 0])->saveQuietly();

        return $message->refresh();
    }

    private function history(Message $message): TestResponse
    {
        return $this->graphQL(
            /** @lang GraphQL */
            'query ($id: ID!) { viewMessageHistory(message_id: $id, first: 5) { data { id } } }',
            ['id' => $message->getId()]
        );
    }
}
