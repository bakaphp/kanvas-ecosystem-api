<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\DataTransferObject;

use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Messages\Models\Message;

/**
 * Where a message written to a person has to go: the medium and which of their contacts. It is
 * stored on the message (`recipient`), so whatever delivers it (the rule behind every vendor) reads
 * the destination off the message instead of guessing it from the channel it was written on.
 */
final readonly class MessageRecipient
{
    public const string KEY = 'recipient';

    private const array CHANNELS = [
        ChannelTypeEnum::SMS,
        ChannelTypeEnum::WHATSAPP,
        ChannelTypeEnum::EMAIL,
    ];

    private function __construct(
        public ChannelTypeEnum $channel,
        public Contact $contact
    ) {
    }

    /**
     * Only a contact of this person, of the kind the medium is addressed by: an id from the caller
     * is not trusted to be theirs.
     */
    public static function for(People $people, ChannelTypeEnum $channel, int $contactId): self
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new ValidationException('A person cannot be written to on ' . $channel->value);
        }

        $contact = $people->contacts()->whereKey($contactId)->first();

        if (! $contact instanceof Contact) {
            throw new ValidationException('The contact does not belong to this person');
        }

        $kind = (int) $contact->contacts_types_id;
        $fitsChannel = $channel === ChannelTypeEnum::EMAIL
            ? Contact::isEmailType($kind)
            : Contact::isPhoneType($kind);

        if (! $fitsChannel) {
            throw new ValidationException('The contact cannot receive a message on ' . $channel->value);
        }

        return new self($channel, $contact);
    }

    public static function isOn(Message $message): bool
    {
        return isset($message->message[self::KEY]['contact_id'], $message->message[self::KEY]['channel']);
    }

    /**
     * Null when the message names nobody, and also when the contact it names is gone or no longer
     * this person's. The caller tells the two apart with isOn(): the second one must not be sent
     * to another address.
     */
    public static function fromMessage(Message $message, People $people): ?self
    {
        if (! self::isOn($message)) {
            return null;
        }

        $channel = ChannelTypeEnum::tryFrom((string) $message->message[self::KEY]['channel']);

        if ($channel === null) {
            return null;
        }

        try {
            return self::for($people, $channel, (int) $message->message[self::KEY]['contact_id']);
        } catch (ValidationException) {
            return null;
        }
    }

    public function address(): string
    {
        return trim((string) $this->contact->value);
    }

    /**
     * @return array{channel: string, contact_id: int}
     */
    public function toArray(): array
    {
        return [
            'channel' => $this->channel->value,
            'contact_id' => (int) $this->contact->getId(),
        ];
    }
}
