<?php

declare(strict_types=1);

namespace Tests\Connectors\Slack;

use Baka\Http\Exceptions\SsrfException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Slack\Client;
use Kanvas\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientTest extends TestCase
{
    public function test_upload_file_reserves_a_url_uploads_the_bytes_then_completes_the_upload(): void
    {
        Http::fake([
            'slack.com/api/files.getUploadURLExternal' => Http::response([
                'ok' => true,
                'upload_url' => 'https://files.slack.com/upload/v1/abc123',
                'file_id' => 'F123',
            ]),
            'files.slack.com/upload/v1/abc123' => Http::response('', 200),
            'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true]),
        ]);

        new Client('xoxb-test-token')->uploadFile('D123', 'invoice.pdf', '%PDF-1.4 fake bytes', 'Here is the invoice');

        Http::assertSent(
            fn (Request $request): bool => str_contains($request->url(), 'files.getUploadURLExternal')
                && $request['filename'] === 'invoice.pdf'
                && $request['length'] === '19'
        );
        Http::assertSent(
            fn (Request $request): bool => $request->url() === 'https://files.slack.com/upload/v1/abc123'
                && $request->body() === '%PDF-1.4 fake bytes'
        );
        Http::assertSent(
            fn (Request $request): bool => str_contains($request->url(), 'files.completeUploadExternal')
                && $request['channel_id'] === 'D123'
                && $request['initial_comment'] === 'Here is the invoice'
        );
    }

    public function test_upload_file_throws_when_slack_does_not_return_an_upload_url(): void
    {
        Http::fake([
            'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true]),
        ]);

        $this->expectException(ValidationException::class);

        new Client('xoxb-test-token')->uploadFile('D123', 'invoice.pdf', 'bytes');
    }

    public function test_upload_file_throws_when_the_upload_put_fails(): void
    {
        Http::fake([
            'slack.com/api/files.getUploadURLExternal' => Http::response([
                'ok' => true,
                'upload_url' => 'https://files.slack.com/upload/v1/abc123',
                'file_id' => 'F123',
            ]),
            'files.slack.com/upload/v1/abc123' => Http::response('', 500),
        ]);

        $this->expectException(ValidationException::class);

        new Client('xoxb-test-token')->uploadFile('D123', 'invoice.pdf', 'bytes');
    }

    #[DataProvider('urlsNotHostedBySlack')]
    public function test_download_file_only_starts_from_slack(string $url): void
    {
        Http::fake();

        try {
            new Client('xoxb-test-token')->downloadFile($url);
            $this->fail('A URL outside Slack must be refused.');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function urlsNotHostedBySlack(): array
    {
        return [
            'another host' => ['https://8.8.8.8/file.pdf'],
            'slack.com as a prefix' => ['https://slack.com.example.com/file.pdf'],
            'slack.com as a suffix' => ['https://notslack.com/file.pdf'],
            'slack.com as the user name' => ['https://files.slack.com@8.8.8.8/file.pdf'],
            'plain http' => ['http://files.slack.com/file.pdf'],
            'no url' => [''],
        ];
    }

    public function test_download_file_refuses_a_redirect_to_a_private_address(): void
    {
        Http::fake(['files.slack.com/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1:8000/'])]);

        try {
            new Client('xoxb-test-token')->downloadFile('https://files.slack.com/file.pdf');
            $this->fail('A redirect to a private address must be refused.');
        } catch (SsrfException) {
            Http::assertSentCount(1);
        }
    }

    public function test_download_file_connects_only_to_the_checked_address_and_keeps_the_token_with_slack(): void
    {
        $sent = [];
        Http::fake(function (Request $request, array $options) use (&$sent) {
            $sent[] = [
                'resolve' => $options['curl'][CURLOPT_RESOLVE][0] ?? null,
                'token' => $request->hasHeader('Authorization'),
            ];

            return count($sent) === 1
                ? Http::response('', 302, ['Location' => 'https://8.8.8.8/signed'])
                : Http::response('bytes', 200, ['Content-Type' => 'application/pdf']);
        });

        $this->assertSame('bytes', new Client('xoxb-test-token')->downloadFile('https://files.slack.com/file.pdf'));
        $this->assertStringStartsWith('files.slack.com:443:', (string) $sent[0]['resolve']);
        $this->assertTrue($sent[0]['token']);
        $this->assertSame(['resolve' => '8.8.8.8:443:8.8.8.8', 'token' => false], $sent[1]);
    }
}
