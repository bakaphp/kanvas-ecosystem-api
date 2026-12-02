<?php

declare(strict_types=1);

namespace Tests\Workflow\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Kanvas\Apps\Models\Apps;
use Kanvas\Workflow\Actions\ProcessWebhookAttemptAction;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\TestCase;

/**
 * The raw body is kept for webhooks signed over it (JSON, XML). An upload's body is binary files: storing it
 * failed the whole call on a strict database, so it is left out.
 */
class ProcessWebhookAttemptRawPayloadTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'workflow'];

    public function testAnUploadWithBinaryBytesIsRecordedWithoutItsRawBody(): void
    {
        $boundary = 'kanvas-test-boundary';
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"sender\"\r\n\r\nbuyer@client.test\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"attachment-1\"; filename=\"po.xlsx\"\r\n\r\n"
            . "PK\x03\x04\x9E\xFF\xFE\x00binary\r\n--{$boundary}--\r\n";

        $call = new ProcessWebhookAttemptAction($this->receiver(), Request::create(
            'https://localhost/v1/receiver/test',
            'POST',
            ['sender' => 'buyer@client.test'],
            server: ['CONTENT_TYPE' => "multipart/form-data; boundary={$boundary}"],
            content: $body,
        ))->execute();

        $this->assertNull($call->fresh()->raw_payload);
        $this->assertSame('buyer@client.test', $call->payload['sender']);
    }

    public function testARawJsonBodyIsStillKeptByteForByte(): void
    {
        $body = '{"id": "evt_1",  "type":"invoice.paid"}';

        $call = new ProcessWebhookAttemptAction($this->receiver(), Request::create(
            'https://localhost/v1/receiver/test',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body,
        ))->execute();

        $this->assertSame($body, $call->fresh()->raw_payload);
    }

    private function receiver(): ReceiverWebhook
    {
        $user = auth()->user();

        return ReceiverWebhook::factory()
            ->app(app(Apps::class)->getId())
            ->user($user->getId())
            ->company($user->getCurrentCompany()->getId())
            ->create();
    }
}
