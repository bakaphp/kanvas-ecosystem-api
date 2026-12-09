<?php

declare(strict_types=1);

namespace Kanvas\Communication\Channels\Sms\Rules;

use Baka\Support\Str;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Models\Delivery;

/**
 * What a text must pass before any SMS provider is asked to send it. Every provider's transport
 * runs this one copy, so a text refused on one is refused the same way on the other.
 */
final class OutboundText
{
    /**
     * @param list<string> $media    the attachment URLs that fit in one message
     * @param list<string> $warnings
     */
    private function __construct(
        public readonly ?TransportResult $refusal = null,
        public readonly array $media = [],
        public readonly array $warnings = []
    ) {
    }

    /**
     * @param int $configuredLimit the tenant's own body limit, 0 when it has none
     * @param int $maxMedia        the provider's cap on media per message
     */
    public static function check(
        Delivery $delivery,
        Content $content,
        int $configuredLimit,
        int $maxMedia
    ): self {
        if (BodyLength::exceeds($content->text, $configuredLimit)) {
            return new self(TransportResult::failed(
                'content_too_long',
                'The text exceeds ' . BodyLength::limit($configuredLimit) . ' characters.'
            ));
        }

        $media = array_map(fn (Attachment $attachment): string => $attachment->url, $content->attachments);
        $warnings = [];

        if (count($media) > $maxMedia) {
            if ($content->attachmentsRequired) {
                return new self(TransportResult::failed(
                    'too_many_attachments',
                    'A text carries at most ' . $maxMedia . ' attachments.'
                ));
            }

            $warnings[] = 'attachments_truncated';
            $media = array_slice($media, 0, $maxMedia);
        }

        $from = Str::toE164((string) $delivery->connection->account_key);

        if ($from === Str::toE164((string) $delivery->to_address)) {
            return new self(TransportResult::failed(
                'same_number',
                'A text cannot be sent to the number it leaves from.'
            ));
        }

        return new self(media: $media, warnings: $warnings);
    }
}
