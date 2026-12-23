<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Models\Channel;
use Throwable;

/**
 * A conversation channel is one per company and address, whoever it is filed on. It is hidden once
 * no live contact in the company has that address, and shown again as soon as one does. Hidden,
 * never deleted: the history stays readable.
 */
class SyncContactChannelsVisibilityAction
{
    public function __construct(
        private readonly People $people,
        private readonly int $contactsTypesId,
        private readonly string $value,
    ) {
    }

    public function execute(): void
    {
        $slugs = self::channelSlugs($this->contactsTypesId, $this->value);

        if ($slugs === []) {
            return;
        }

        // Runs from the contact observer, so it must never block the save that triggered it.
        try {
            $channels = Channel::query()
                ->fromApp((int) $this->people->apps_id)
                ->fromCompany((int) $this->people->companies_id)
                ->whereIn('slug', $slugs)
                ->notDeleted()
                ->get();

            if ($channels->isEmpty()) {
                return;
            }

            $isPublic = $this->addressIsInUse($slugs);

            foreach ($channels as $channel) {
                if ($channel->is_public === $isPublic) {
                    continue;
                }

                $channel->is_public = $isPublic;
                $channel->saveOrFail();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Every conversation channel an address can have. A phone has one per messaging provider.
     *
     * @return list<string>
     */
    public static function channelSlugs(int $contactsTypesId, string $value): array
    {
        if (Str::trimToNull($value) === null) {
            return [];
        }

        if (Contact::isEmailType($contactsTypesId)) {
            return [SessionChannelService::createChannelSlug('email', Str::lowerTrim($value))];
        }

        if (! Contact::isPhoneType($contactsTypesId)) {
            return [];
        }

        $phone = Contact::cleanPhone($value);
        $slugs = [];

        // A slug made from an E.164 number keeps the plus sign when the number is outside +1.
        foreach ([$phone, '+' . $phone] as $number) {
            foreach (['sms', 'whatsapp', 'respondio'] as $medium) {
                $slugs[] = SessionChannelService::createChannelSlug($medium, $number);
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * @param list<string> $slugs
     */
    private function addressIsInUse(array $slugs): bool
    {
        // The person's own contacts first: it answers every added or restored contact without
        // the company-wide lookup, which reads `peoples_contacts.value` with no index behind it.
        foreach ($this->people->contacts()->get(['contacts_types_id', 'value']) as $contact) {
            $contactSlugs = self::channelSlugs((int) $contact->contacts_types_id, (string) $contact->value);

            if (array_intersect($slugs, $contactSlugs) !== []) {
                return true;
            }
        }

        $app = $this->people->app;
        $company = $this->people->company;

        if ($app === null || $company === null) {
            return true;
        }

        return PeoplesRepository::getByAnyContact(
            app: $app,
            company: $company,
            emails: $this->emailsToMatch(),
            phones: $this->phonesToMatch(),
        )->exists();
    }

    /**
     * @return list<string>
     */
    private function emailsToMatch(): array
    {
        return Contact::isEmailType($this->contactsTypesId) ? [$this->value] : [];
    }

    /**
     * The stored forms that share this number's channel: with and without the leading 1.
     *
     * @return list<string>
     */
    private function phonesToMatch(): array
    {
        if (! Contact::isPhoneType($this->contactsTypesId)) {
            return [];
        }

        $phone = Contact::cleanPhone($this->value);
        $national = Str::normalizePhoneNumber($phone);

        return array_values(array_unique([$phone, $national, '1' . $national]));
    }
}
