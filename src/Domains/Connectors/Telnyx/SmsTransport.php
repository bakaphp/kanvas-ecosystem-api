<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx;

use Baka\Support\Str;
use Kanvas\Communication\Channels\Sms\Rules\BodyLength;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Contracts\Transport;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\ConversationRef;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Telnyx\Enums\ConfigurationEnum;
use Kanvas\Connectors\Telnyx\Exceptions\TelnyxRefusedException;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Messages\Models\Message;
use Override;

/**
 * SMS and MMS over Telnyx: one Messages API call, with or without media.
 */
class SmsTransport implements Transport
{
    /**
     * Telnyx's cap on media per message.
     */
    public const int MAX_MEDIA = 10;

    public const string MESSAGE_VERB = 'telnyx-sms';

    #[Override]
    public function send(Delivery $delivery, Content $content): TransportResult
    {
        $company = $delivery->company;
        $configuredLimit = (int) $company->get(ConfigurationEnum::MAX_MESSAGE_BODY_LENGTH->value);

        if (BodyLength::exceeds($content->text, $configuredLimit)) {
            return TransportResult::failed(
                'content_too_long',
                'The text exceeds ' . BodyLength::limit($configuredLimit) . ' characters.'
            );
        }

        $media = array_map(fn (Attachment $attachment): string => $attachment->url, $content->attachments);
        $warnings = [];

        if (count($media) > self::MAX_MEDIA) {
            if ($content->attachmentsRequired) {
                return TransportResult::failed(
                    'too_many_attachments',
                    'A text carries at most ' . self::MAX_MEDIA . ' attachments.'
                );
            }

            $warnings[] = 'attachments_truncated';
            $media = array_slice($media, 0, self::MAX_MEDIA);
        }

        $to = Str::toE164((string) $delivery->to_address);
        $from = Str::toE164((string) $delivery->connection->account_key);

        if ($from === $to) {
            return TransportResult::failed('same_number', 'A text cannot be sent to the number it leaves from.');
        }

        // A permanent failure is known without asking Telnyx, and is never paid for twice.
        if ($delivery->request?->people?->isPhoneUndeliverable($to) === true) {
            return TransportResult::failed(
                'undeliverable_number',
                $to . ' is marked invalid; no further texts are sent to it.'
            );
        }

        try {
            $client = $this->client($delivery);
        } catch (ValidationException $exception) {
            return TransportResult::failed('missing_credentials', $exception->getMessage());
        }

        $payload = array_filter([
            'from' => $from,
            'to' => $to,
            'text' => $content->text,
            'media_urls' => $media,
            'webhook_url' => TelnyxInbound::statusWebhookUrl($delivery->app, $company),
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        try {
            $message = $client->sendMessage($payload);
        } catch (TelnyxRefusedException $refused) {
            // Telnyx answered, so the outcome is known: it refused. A timeout or a 5xx bubbles and
            // is recorded as unknown.
            return TransportResult::failed($refused->telnyxCode, $refused->getMessage(), $refused->isOptOut());
        }

        return TransportResult::accepted((string) $message['id'], $warnings);
    }

    #[Override]
    public function lookup(Delivery $delivery): ?TransportResult
    {
        $message = $this->client($delivery)->message((string) $delivery->external_id);
        $recipient = $message['to'][0] ?? [];
        $providerStatus = strtolower((string) ($recipient['status'] ?? ''));
        $status = StatusMap::toDeliveryStatus($providerStatus);

        if ($status === null) {
            return null;
        }

        $error = $message['errors'][0] ?? null;

        return TransportResult::observed(
            $status,
            $providerStatus,
            (string) $message['id'],
            isset($error['code']) ? (string) $error['code'] : null,
            $error['detail'] ?? $error['title'] ?? null
        );
    }

    #[Override]
    public function conversation(Connection $connection, string $address): ConversationRef
    {
        return self::conversationBetween($connection->account_key, $address);
    }

    #[Override]
    public function conversationOf(Message $message): ?ConversationRef
    {
        $raw = $message->message['raw_data'] ?? null;
        $ours = $raw['to'][0]['phone_number'] ?? null;
        $theirs = $raw['from']['phone_number'] ?? null;

        $isInboundText = $message->messageType?->verb === self::MESSAGE_VERB
            && is_string($ours)
            && is_string($theirs)
            && $ours !== $theirs;

        return $isInboundText ? self::conversationBetween($ours, $theirs) : null;
    }

    /**
     * The same slug as every other SMS conversation, so a company that moves from Twilio keeps each
     * customer's history in one conversation.
     */
    public static function channelSlug(string $theirNumber): string
    {
        return SessionChannelService::createChannelSlug('sms', $theirNumber);
    }

    private function client(Delivery $delivery): Client
    {
        return Client::forCompany($delivery->company, $delivery->app);
    }

    private static function conversationBetween(string $ourNumber, string $theirNumber): ConversationRef
    {
        return new ConversationRef(
            channel: ChannelTypeEnum::SMS,
            provider: TelnyxHandler::slug(),
            accountKey: Str::toE164($ourNumber),
            thread: Str::toE164($theirNumber),
            channelSlug: self::channelSlug($theirNumber),
            messageVerb: self::MESSAGE_VERB
        );
    }
}
