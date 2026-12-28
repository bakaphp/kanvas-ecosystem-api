<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\PromptMine;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Services\ImageFilterService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class ImageLimitDoesNotRefundCreditTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'social', 'ecosystem'];

    public function testBlockedGenerationGrantsNoCredit(): void
    {
        Notification::fake();

        $app = app(Apps::class);
        $previousLimit = $app->get('message-post-limit');
        $app->set('message-post-limit', 0);

        try {
            $model = 'limit-test-model-' . uniqid();

            $prompt = Message::factory()->create();
            $message = Message::factory()->create([
                'parent_id' => $prompt->getId(),
                'message' => [
                    'type' => 'image-format',
                    'prompt' => 'a cat',
                    'ai_model' => ['value' => $model, 'name' => 'Limit Test'],
                ],
            ]);

            $result = new ImageFilterService($app, $message)->validateImageLimit($message, [
                'via' => ['database'],
                'email_template' => 'email-new-message-nugget',
                'push_template' => 'push-new-message-nugget',
            ]);

            $this->assertFalse($result['result']);

            $credits = Users::getById($message->users_id)->get('order_credits', []);
            $this->assertArrayNotHasKey($model, $credits['image'] ?? []);
        } finally {
            $app->set('message-post-limit', $previousLimit);
        }
    }
}
