<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Slack;

use Baka\Http\SafeUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Slack\Enums\ConfigurationEnum;
use Kanvas\Connectors\Slack\Services\SlackMarkdownService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Enums\AgentChannelTokenEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Throwable;

class Client
{
    private const string BASE_URL = 'https://slack.com/api/';
    private const int MAX_TEXT_LENGTH = 3000;
    private const int HISTORY_PAGE_SIZE = 200;

    // A backfill walks history and replies back to back, which is where Slack's Tier 3 limit bites.
    // Slack says how long to wait; past this we would rather fail the job and let the queue retry.
    private const int MAX_RETRY_AFTER_SECONDS = 30;

    // Slack's file download 302-chains through a couple of hosts (workspace host → signed CDN); a
    // handful of hops is plenty, and the cap stops a redirect loop from hanging the worker.
    private const int MAX_DOWNLOAD_REDIRECTS = 5;

    public function __construct(
        private readonly string $botToken
    ) {
    }

    public static function getInstanceByAgent(Agent $agent): self
    {
        $botToken = (string) ($agent->get(AgentChannelTokenEnum::SLACK_BOT_TOKEN->value) ?? '');

        if ($botToken === '') {
            throw new ValidationException(
                'Agent ' . (int) $agent->getId() . ' has no Slack bot token. Connect the agent to Slack first.'
            );
        }

        return new self($botToken);
    }

    /**
     * The listener has no agent to hang a token on, so its credentials live on the receiver.
     */
    public static function getInstanceByReceiver(ReceiverWebhook $receiver): self
    {
        $botToken = (string) ($receiver->configuration[ConfigurationEnum::BOT_TOKEN->value] ?? '');

        if ($botToken === '') {
            throw new ValidationException(
                'Receiver ' . (int) $receiver->getId() . ' has no Slack bot token. Connect the listener first.'
            );
        }

        return new self($botToken);
    }

    /** Returns the message timestamp used to update, delete, or reply to it. */
    public function postMessage(
        string $channel,
        string $text,
        ?string $threadTs = null
    ): string {
        return (string) $this->call('chat.postMessage', array_filter([
            'channel' => $channel,
            'text' => $text,
            'thread_ts' => $threadTs,
        ]))['ts'];
    }

    public function updateMessage(
        string $channel,
        string $ts,
        string $text
    ): void {
        $this->call('chat.update', [
            'channel' => $channel,
            'ts' => $ts,
            'text' => $text,
        ]);
    }

    public function deleteMessage(string $channel, string $ts): void
    {
        $this->call('chat.delete', ['channel' => $channel, 'ts' => $ts]);
    }

    public function postMarkdownMessage(string $channel, string $markdown, ?string $threadTs = null): string
    {
        $firstTs = null;

        foreach (SlackMarkdownService::split($markdown, self::MAX_TEXT_LENGTH) as $chunk) {
            $response = $this->call('chat.postMessage', array_filter([
                'channel' => $channel,
                'markdown_text' => $chunk,
                'thread_ts' => $threadTs ?: $firstTs,
            ], static fn ($value): bool => $value !== null && $value !== ''));

            $firstTs ??= (string) $response['ts'];
        }

        return (string) $firstTs;
    }

    /**
     * Post a new reply to trigger notifications; chat.update does not notify.
     * Delete the placeholder only after every chunk succeeds so failures can still update it.
     */
    public function replacePlaceholderWithReply(
        string $channel,
        string $placeholderTs,
        string $text,
        ?string $threadTs = null
    ): void {
        $this->postMarkdownMessage($channel, $text, $threadTs);

        try {
            $this->deleteMessage($channel, $placeholderTs);
        } catch (Throwable $e) {
            // A cleanup failure must not mark an already-delivered reply as failed.
            report($e);
        }
    }

    /**
     * Split text into Slack-sized chunks by BYTE length (Slack's `msg_too_long` is byte-counted),
     * preferring newline boundaries so mrkdwn formatting isn't cut mid-entity. A single line longer
     * than the limit is hard-split on UTF-8 character boundaries so no multibyte char is severed.
     *
     * @return list<string>
     */
    public static function splitText(string $text, int $limit = self::MAX_TEXT_LENGTH): array
    {
        if (strlen($text) <= $limit) {
            return [$text];
        }

        $chunks = [];
        $current = '';

        foreach (explode("\n", $text) as $line) {
            if (strlen($line) > $limit) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach (self::hardSplitByBytes($line, $limit) as $piece) {
                    $chunks[] = $piece;
                }

                continue;
            }

            $candidate = $current === '' ? $line : $current . "\n" . $line;
            if (strlen($candidate) > $limit) {
                $chunks[] = $current;
                $current = $line;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Hard-split one over-long line into <= $limit BYTE pieces without cutting a multibyte character:
     * accumulate whole UTF-8 characters until the next one would breach the byte budget.
     *
     * @return list<string>
     */
    private static function hardSplitByBytes(string $line, int $limit): array
    {
        $pieces = [];
        $current = '';

        foreach (mb_str_split($line) as $char) {
            if ($current !== '' && strlen($current) + strlen($char) > $limit) {
                $pieces[] = $current;
                $current = '';
            }
            $current .= $char;
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    public function userInfo(string $userId): array
    {
        return $this->call('users.info', ['user' => $userId])['user'] ?? [];
    }

    /**
     * Returns one page and its cursor rather than looping internally: this endpoint is rate-limited
     * hard enough that a full sweep has to be spread over time by the caller.
     *
     * @return array{channels: array, next_cursor: string}
     */
    public function conversationsList(string $cursor = '', string $types = 'public_channel'): array
    {
        $response = $this->call('conversations.list', array_filter([
            'types' => $types,
            'exclude_archived' => 'true',
            'limit' => '200',
            'cursor' => $cursor === '' ? null : $cursor,
        ]));

        return [
            'channels' => (array) ($response['channels'] ?? []),
            'next_cursor' => (string) ($response['response_metadata']['next_cursor'] ?? ''),
        ];
    }

    /**
     * Public channels only — a bot cannot join a private channel, a human has to invite it.
     */
    public function joinConversation(string $channelId): void
    {
        $this->call('conversations.join', ['channel' => $channelId]);
    }

    public function conversationInfo(string $channelId): array
    {
        return $this->call('conversations.info', ['channel' => $channelId])['channel'] ?? [];
    }

    /**
     * One page, newest first, of a room's top-level messages since $oldest (a Slack timestamp).
     * Thread replies are not in it — only their root, with `reply_count` — see conversationsReplies().
     *
     * @return array{messages: array, next_cursor: string}
     */
    public function conversationsHistory(string $channelId, string $oldest, string $cursor = ''): array
    {
        $response = $this->call('conversations.history', array_filter([
            'channel' => $channelId,
            'oldest' => $oldest,
            'limit' => (string) self::HISTORY_PAGE_SIZE,
            'cursor' => $cursor === '' ? null : $cursor,
        ]));

        return [
            'messages' => (array) ($response['messages'] ?? []),
            'next_cursor' => (string) ($response['response_metadata']['next_cursor'] ?? ''),
        ];
    }

    /**
     * One page, oldest first, of a thread. Slack returns the root as the first message of the first
     * page; the caller skips it.
     *
     * @return array{messages: array, next_cursor: string}
     */
    public function conversationsReplies(string $channelId, string $threadTs, string $cursor = ''): array
    {
        $response = $this->call('conversations.replies', array_filter([
            'channel' => $channelId,
            'ts' => $threadTs,
            'limit' => (string) self::HISTORY_PAGE_SIZE,
            'cursor' => $cursor === '' ? null : $cursor,
        ]));

        return [
            'messages' => (array) ($response['messages'] ?? []),
            'next_cursor' => (string) ($response['response_metadata']['next_cursor'] ?? ''),
        ];
    }

    public function lookupUserIdByEmail(string $email): ?string
    {
        try {
            $id = (string) ($this->call('users.lookupByEmail', ['email' => $email])['user']['id'] ?? '');

            return $id === '' ? null : $id;
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * One user opens a DM; several open a group DM (needs the `mpim:write` scope). The bot is a member
     * either way.
     */
    public function openDirectMessageChannel(string ...$userIds): string
    {
        $channel = $this->call('conversations.open', ['users' => implode(',', $userIds)])['channel'] ?? [];

        return (string) (is_array($channel) ? $channel['id'] ?? '' : '');
    }

    /**
     * `granted_scopes` is what the installed app was actually allowed, which Slack sends only as the
     * `x-oauth-scopes` header. Null when the header is absent, so "unknown" never reads as "none".
     */
    public function authTest(): array
    {
        $response = $this->request('auth.test', []);
        $header = trim($response->header('x-oauth-scopes'));

        return [
            ...$response->json(),
            'granted_scopes' => $header === '' ? null : array_map('trim', explode(',', $header)),
        ];
    }

    public function uploadFile(
        string $channel,
        string $filename,
        string $contents,
        ?string $initialComment = null,
        ?string $threadTs = null,
    ): void {
        $this->uploadFiles(
            $channel,
            [['filename' => $filename, 'contents' => $contents]],
            $initialComment,
            $threadTs,
        );
    }

    /**
     * Uploads files into a channel/DM as real Slack attachments on ONE message, via the current
     * external upload flow (the old one-shot files.upload was deprecated): reserve an upload URL per
     * file, POST the bytes to it, then complete them all against the destination channel.
     *
     * @param list<array{filename: string, contents: string}> $files
     */
    public function uploadFiles(
        string $channel,
        array $files,
        ?string $initialComment = null,
        ?string $threadTs = null,
    ): void {
        $uploaded = [];

        foreach ($files as $file) {
            $reservation = $this->call('files.getUploadURLExternal', [
                'filename' => $file['filename'],
                'length' => (string) strlen($file['contents']),
            ]);

            $uploadUrl = (string) ($reservation['upload_url'] ?? '');
            $fileId = (string) ($reservation['file_id'] ?? '');

            if ($uploadUrl === '' || $fileId === '') {
                throw new ValidationException('Slack files.getUploadURLExternal did not return an upload_url/file_id.');
            }

            $response = Http::timeout(30)
                ->withBody($file['contents'], 'application/octet-stream')
                ->post($uploadUrl);

            if (! $response->successful()) {
                throw new ValidationException('Slack file upload failed with HTTP ' . $response->status() . '.');
            }

            $uploaded[] = ['id' => $fileId, 'title' => $file['filename']];
        }

        $this->call('files.completeUploadExternal', array_filter([
            'files' => json_encode($uploaded),
            'channel_id' => $channel,
            'initial_comment' => $initialComment,
            'thread_ts' => $threadTs,
        ]));
    }

    /**
     * Download a Slack-hosted file (url_private / url_private_download). These require the bot token as
     * a bearer header — a plain GET (e.g. SafeUrlFetcher, which sends no auth) gets Slack's HTML login
     * page instead of the bytes.
     *
     * We follow redirects manually because Slack answers files.slack.com with a cross-host 302 (to
     * another *.slack.com host, or a signed CDN URL), and Guzzle strips the Authorization header on any
     * cross-host redirect — the followed request then arrives unauthenticated and Slack serves the HTML
     * login page. So we re-send the bot token to Slack's own hosts across each hop, follow non-Slack
     * (already-signed) redirects WITHOUT the token, and SSRF-guard every hop.
     *
     * The URL comes from the event payload, so the first hop has to be Slack's own host.
     */
    public function downloadFile(string $url): string
    {
        if (! $this->isSlackHost($url)) {
            throw new ValidationException('Slack file URL is not hosted by Slack.');
        }

        $current = $url;

        for ($hop = 0; $hop <= self::MAX_DOWNLOAD_REDIRECTS; $hop++) {
            if (! $this->isHttps($current)) {
                throw new ValidationException('Slack file download needs an https URL.');
            }

            $request = Http::timeout(30)->withOptions([
                'allow_redirects' => false,
                ...SafeUrl::pinnedOptions($current),
            ]);

            // Forward the bot token only to Slack's own hosts; a redirect to a signed CDN/S3 URL must
            // not carry our credentials (it doesn't need them, and leaking them is the SSRF footgun).
            if ($this->isSlackHost($current)) {
                $request = $request->withToken($this->botToken);
            }

            /** @var Response $response */
            $response = $request->get($current);
            $status = $response->status();

            if ($status >= 300 && $status < 400) {
                $location = $response->header('Location');
                if ($location === '') {
                    throw new ValidationException('Slack file download redirected without a Location header.');
                }
                $current = $this->resolveRedirectUrl($current, $location);

                continue;
            }

            if ($status !== 200) {
                throw new ValidationException('Slack file download failed with HTTP ' . $status . '.');
            }

            // An unauthorized url_private answers 200 with the HTML login page, not the file — treat
            // that as a failure so we never persist the login page as though it were the attachment.
            if (str_contains($response->header('Content-Type'), 'text/html')) {
                throw new ValidationException('Slack file download was not authorized (received an HTML page, not file bytes).');
            }

            return $response->body();
        }

        throw new ValidationException('Slack file download exceeded the redirect limit.');
    }

    private function isSlackHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'slack.com' || str_ends_with($host, '.slack.com');
    }

    private function isHttps(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    private function resolveRedirectUrl(string $from, string $location): string
    {
        // Slack sends absolute Location headers, but tolerate a relative one by resolving it against
        // the current host.
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $scheme = (string) parse_url($from, PHP_URL_SCHEME) ?: 'https';
        $host = (string) parse_url($from, PHP_URL_HOST);
        $path = str_starts_with($location, '/') ? $location : '/' . $location;

        return $scheme . '://' . $host . $path;
    }

    private function call(string $method, array $params): array
    {
        return $this->request($method, $params)->json();
    }

    private function request(string $method, array $params, bool $retryOnRateLimit = true): Response
    {
        /** @var Response $response */
        $response = Http::withToken($this->botToken)
            ->asForm()
            ->timeout(30)
            ->post(self::BASE_URL . $method, $params);

        $retryAfter = (int) $response->header('Retry-After');

        if ($response->status() === 429 && $retryOnRateLimit && $retryAfter > 0 && $retryAfter <= self::MAX_RETRY_AFTER_SECONDS) {
            sleep($retryAfter);

            return $this->request($method, $params, retryOnRateLimit: false);
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new ValidationException('Slack ' . $method . ' returned an unreadable response');
        }

        if (($data['ok'] ?? false) !== true) {
            throw new ValidationException(
                'Slack ' . $method . ' failed: ' . (string) ($data['error'] ?? 'unknown')
            );
        }

        return $response;
    }
}
