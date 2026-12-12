<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Twilio;

use Baka\Support\Str;
use Kanvas\Communication\Channels\Sms\Rules\BodyLength;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Contracts\Transport;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\ConversationRef;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\OperationKindEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Enums\MessageTypeEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Connectors\Twilio\Services\LineMemoryService;
use Kanvas\Connectors\Twilio\Services\MessageErrorClassifierService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Messages\Models\Message;
use Override;
use Twilio\Exceptions\RestException;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client as TwilioClient;

/**
 * SMS and MMS over Twilio: the same Messages API call, with or without media.
 */
class SmsTransport implements Transport
{
    /**
     * Twilio's documented cap on media per message.
     */
    public const int MAX_MEDIA = 10;

    public const string MESSAGE_VERB = MessageTypeEnum::SMS->value;

    #[Override]
    public function send(Delivery $delivery, Content $content): TransportResult
    {
        $company = $delivery->company;
        $configuredLimit = (int) $company->get(ConfigurationEnum::TWILIO_MAX_MESSAGE_BODY_LENGTH->value);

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

        $to = (string) $delivery->to_address;

        if (Str::toE164((string) $delivery->connection->account_key) === Str::toE164($to)) {
            return TransportResult::failed('same_number', 'A text cannot be sent to the number it leaves from.');
        }

        // Someone who texted us is reachable on that number by definition; a number we are about to
        // text unprompted is checked first.
        // Nothing has left yet, so a failure here is one that can be sent again, never an outcome
        // that was lost.
        try {
            $refusal = $delivery->request?->kind !== OperationKindEnum::REPLY
                ? $this->refusalForLine($delivery, $to)
                : null;
            $client = $this->client($delivery);
        } catch (ValidationException $exception) {
            return TransportResult::failed('missing_credentials', $exception->getMessage());
        } catch (TwilioException $exception) {
            return TransportResult::failed('lookup_failed', $exception->getMessage());
        }

        if ($refusal !== null) {
            return $refusal;
        }

        $payload = $this->senderRoute($delivery->connection) + array_filter([
            'body' => $content->text,
            'mediaUrl' => $media,
            'statusCallback' => TwilioInbound::statusCallbackUrl($delivery->app, $company),
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        try {
            $message = $client->messages->create($to, $payload);
        } catch (RestException $exception) {
            // Twilio answered, so the outcome is known: it refused. Anything else — a timeout, a
            // dropped connection — is left to bubble, and is recorded as unknown.
            $classification = MessageErrorClassifierService::classify($exception);

            // `opted_out` is Twilio's 21610: the recipient texted STOP to Twilio, which unsubscribed
            // them itself and refuses the send.
            $optedOut = $classification === 'opted_out';

            // With a person the ledger opts their phone out; with none the number is only remembered.
            if ($optedOut && $delivery->request?->people_id === null) {
                LineMemoryService::blockOnCarrierFailure($company, $to, (string) $exception->getCode());
            }

            return TransportResult::failed(
                (string) $exception->getCode(),
                $classification . ': ' . $exception->getMessage(),
                $optedOut
            );
        }

        return TransportResult::accepted((string) $message->sid, $warnings);
    }

    #[Override]
    public function lookup(Delivery $delivery): ?TransportResult
    {
        $message = $this->client($delivery)->messages((string) $delivery->external_id)->fetch();
        $status = StatusMap::toDeliveryStatus((string) $message->status);

        if ($status === null) {
            return null;
        }

        return TransportResult::observed(
            $status,
            strtolower((string) $message->status),
            (string) $message->sid,
            $message->errorCode !== null ? (string) $message->errorCode : null,
            $message->errorMessage
        );
    }

    #[Override]
    public function conversation(Connection $connection, string $address): ConversationRef
    {
        return self::conversationBetween($connection->account_key, $address);
    }

    /**
     * An inbound text carries both ends: `To` is our number, `From` is theirs.
     */
    #[Override]
    public function conversationOf(Message $message): ?ConversationRef
    {
        $raw = $message->message['raw_data'] ?? null;

        $isInboundText = $message->messageType?->verb === self::MESSAGE_VERB
            && is_array($raw)
            && ! empty($raw['To'])
            && ! empty($raw['From'])
            && $raw['To'] !== $raw['From'];

        return $isInboundText ? self::conversationBetween($raw['To'], $raw['From']) : null;
    }

    /**
     * The slug the inbound webhook has always filed texts under, so what a company sends lands in
     * the conversation its customer's texts are already in.
     */
    public static function channelSlug(string $theirNumber): string
    {
        return SessionChannelService::createChannelSlug('sms', $theirNumber);
    }

    /**
     * The rule itself is `LineVerdict`. What is already known about the number is asked first — a
     * contact marked invalid, a line an earlier lookup called a landline or a nonFixedVoip without
     * texting (kept on the person) — so none of them pays for another lookup.
     */
    private function refusalForLine(Delivery $delivery, string $to): ?TransportResult
    {
        $people = $delivery->request?->people;

        if ($people === null) {
            return $this->refusalWithoutPerson($delivery, $to);
        }

        if ($people->isPhoneUndeliverable($to)) {
            return TransportResult::failed(
                'undeliverable_number',
                $to . ' is marked invalid; no further texts are sent to it.'
            );
        }

        if ($people->isPhoneNonFixedVoip($to)) {
            return self::refused(LineVerdict::nonFixedVoip());
        }

        if ($people->isPhoneLandline($to)) {
            return TransportResult::failed(
                'not_mobile',
                $to . ' is a landline; texts only go to mobile and VoIP numbers.'
            );
        }

        $verdict = LineVerdict::fromLookup($this->lineOf($delivery, $to), $to);

        if ($verdict->lineType !== '') {
            $people->setPhoneLandline($to, $verdict->isLandline());
        }

        if ($verdict->code === LineVerdict::NON_FIXED_VOIP_CODE) {
            $people->markPhoneNonFixedVoip($to);
        }

        return self::refused($verdict);
    }

    /**
     * A number on no person's contacts, such as the colleague's phone a notification texts, has no
     * contact to keep a mark on: what is known about it is in `LineMemoryService`.
     */
    private function refusalWithoutPerson(Delivery $delivery, string $to): ?TransportResult
    {
        if (LineMemoryService::isBlocked($delivery->company, $to)) {
            return TransportResult::failed(
                LineMemoryService::BLOCKED_NUMBER,
                $to . ' failed at the carrier or unsubscribed; no further texts are sent to it for now.'
            );
        }

        $verdict = LineMemoryService::verdictOf($to);

        if ($verdict === null) {
            $verdict = LineVerdict::fromLookup($this->lineOf($delivery, $to), $to);
            LineMemoryService::remember($to, $verdict);
        }

        return self::refused($verdict);
    }

    private static function refused(LineVerdict $verdict): ?TransportResult
    {
        return $verdict->isRefused()
            ? TransportResult::failed((string) $verdict->code, (string) $verdict->reason)
            : null;
    }

    protected function lineOf(Delivery $delivery, string $number): object
    {
        return $this->client($delivery)
            ->lookups
            ->v2
            ->phoneNumbers($number)
            ->fetch(['fields' => LineVerdict::LOOKUP_FIELDS]);
    }

    protected function client(Delivery $delivery): TwilioClient
    {
        return Client::getInstanceByCompanyOrApp($delivery->company, $delivery->app);
    }

    /**
     * @return array{messagingServiceSid: string}|array{from: string}
     */
    private function senderRoute(Connection $connection): array
    {
        $messagingServiceSid = Str::trimToNull($connection->config['messaging_service_sid'] ?? null);

        return $messagingServiceSid !== null
            ? ['messagingServiceSid' => $messagingServiceSid]
            : ['from' => $connection->account_key];
    }

    private static function conversationBetween(string $ourNumber, string $theirNumber): ConversationRef
    {
        return new ConversationRef(
            channel: ChannelTypeEnum::SMS,
            provider: TwilioHandlers::slug(),
            accountKey: Str::toE164($ourNumber),
            thread: Str::toE164($theirNumber),
            channelSlug: self::channelSlug($theirNumber),
            messageVerb: self::MESSAGE_VERB
        );
    }
}
