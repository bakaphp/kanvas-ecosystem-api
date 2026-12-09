<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx;

use Baka\Contracts\AppInterface;
use Baka\Http\SafeUrlFetcher;
use Baka\Support\Str;
use Illuminate\Http\Request;
use Kanvas\Communication\Connections\Services\CommunicationReceivers;
use Kanvas\Communication\Contracts\Concerns\HasInboundDefaults;
use Kanvas\Communication\Contracts\InboundSource;
use Kanvas\Communication\Messages\Actions\StoreInboundFileAction;
use Kanvas\Communication\Messages\DataTransferObject\InboundAttachment;
use Kanvas\Communication\Messages\DataTransferObject\InboundMessage;
use Kanvas\Communication\Messages\DataTransferObject\InboundSenderPolicy;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Telnyx\Actions\RecordMessageStatusAction;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Customers\Enums\ConsentSignalEnum;
use Kanvas\Social\Messages\DataTransferObject\BurstPolicy;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;
use SodiumException;

/**
 * Telnyx's side of the communication webhook. The messaging profile posts inbound texts here, and
 * every send names this URL for its own status events, so one receiver takes both.
 */
class TelnyxInbound implements InboundSource
{
    use HasInboundDefaults;

    public const string EVENT_RECEIVED = 'message.received';

    /** @var list<string> */
    public const array STATUS_EVENTS = ['message.sent', 'message.finalized'];

    /**
     * Telnyx's own advice: a signature older than five minutes is a replay.
     */
    private const int SIGNATURE_TOLERANCE_SECONDS = 300;

    /**
     * Same as Twilio's: it has to exceed the gap between two texts a person sends back to back.
     */
    private const int BURST_IDLE_SECONDS = 15;

    public static function statusWebhookUrl(AppInterface $app, Companies $company): ?string
    {
        return new CommunicationReceivers()->activeUrl($app, $company, TelnyxHandler::slug());
    }

    /**
     * @return string|null the raw Ed25519 key, or null when the value is not one
     */
    public static function publicKeyBytes(?string $publicKey): ?string
    {
        $decoded = base64_decode((string) $publicKey, true);

        return $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $decoded : null;
    }

    /**
     * Ed25519 over `timestamp|raw body`, with the public key of the account the company texts
     * through. The body is checked as received: re-encoding the JSON would change the bytes.
     */
    #[Override]
    public function authenticate(Request $request, ReceiverWebhook $receiver): bool
    {
        $signature = base64_decode((string) $request->header('telnyx-signature-ed25519', ''), true);
        $timestamp = (string) $request->header('telnyx-timestamp', '');
        $publicKey = self::publicKeyBytes(Client::publicKey($receiver->company, $receiver->app));

        if ($signature === false || $signature === '' || $publicKey === null || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached(
                $signature,
                $timestamp . '|' . $request->getContent(),
                $publicKey
            );
        } catch (SodiumException) {
            return false;
        }
    }

    #[Override]
    public function messages(array $payload, ReceiverWebhook $receiver): array
    {
        return self::eventType($payload) === self::EVENT_RECEIVED
            ? [$this->parse($payload['data']['payload'])]
            : [];
    }

    #[Override]
    public function recordStatuses(array $payload, ReceiverWebhook $receiver): ?array
    {
        return in_array(self::eventType($payload), self::STATUS_EVENTS, true)
            ? new RecordMessageStatusAction($receiver, $payload['data'])->execute()
            : null;
    }

    /**
     * Telnyx hosts inbound media on public, expiring links, so the download carries no key.
     */
    #[Override]
    public function downloadAttachment(Message $message, InboundAttachment $attachment): Filesystem
    {
        return new StoreInboundFileAction(
            $message,
            SafeUrlFetcher::fetch($attachment->url),
            $attachment->contentType,
            TelnyxHandler::slug()
        )->execute();
    }

    /**
     * Keyed on the sender's number like Twilio's, so a burst is the same whichever provider carries it.
     */
    #[Override]
    public function burstPolicy(InboundMessage $inbound, Companies $company): BurstPolicy
    {
        return BurstPolicy::fromCompanySettings(
            company: $company,
            prefix: TelnyxHandler::slug(),
            correlationKeys: ['sms:' . Str::normalizePhoneNumber($inbound->from)],
            idleSeconds: self::BURST_IDLE_SECONDS,
            maxSeconds: 90,
            jitterSeconds: 0,
        );
    }

    private static function eventType(array $payload): ?string
    {
        $type = $payload['data']['event_type'] ?? null;

        return is_string($type) && is_array($payload['data']['payload'] ?? null) ? $type : null;
    }

    private function parse(array $message): InboundMessage
    {
        $from = Str::toE164((string) ($message['from']['phone_number'] ?? ''));
        $to = Str::toE164((string) ($message['to'][0]['phone_number'] ?? ''));
        $id = (string) ($message['id'] ?? '');

        $attachments = [];

        foreach ((array) ($message['media'] ?? []) as $media) {
            if (is_array($media) && ! empty($media['url'])) {
                $attachments[] = new InboundAttachment((string) $media['url'], (string) ($media['content_type'] ?? ''));
            }
        }

        return new InboundMessage(
            provider: TelnyxHandler::slug(),
            channel: ChannelTypeEnum::SMS,
            inboundIdentity: $to,
            from: $from,
            providerMessageId: $id,
            conversationSlug: SmsTransport::channelSlug($from),
            messageVerb: SmsTransport::MESSAGE_VERB,
            messageSlug: 'telnyx-' . Str::slug($id),
            text: $message['text'] ?? null,
            fromUs: $from === $to,
            raw: $message,
            // Set on a keyword message Telnyx acted on itself (it blocks the number on STOP).
            consentSignal: ConsentSignalEnum::tryFrom(strtolower(trim((string) ($message['autoresponse_type'] ?? '')))),
            attachments: $attachments,
            personTags: ['sms', TelnyxHandler::slug()],
            senderPolicy: InboundSenderPolicy::customers()
        );
    }
}
