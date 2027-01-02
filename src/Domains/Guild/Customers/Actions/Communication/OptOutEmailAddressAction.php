<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions\Communication;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Models\Lead;

final class OptOutEmailAddressAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly string $email,
        private readonly string $reason,
        private readonly ?Lead $lead = null,
    ) {
    }

    public function execute(): void
    {
        $people = PeoplesRepository::getByAnyContact(
            app: $this->app,
            company: $this->company,
            emails: [$this->email],
        )->get();

        foreach ($people as $person) {
            /** @var People $person */
            new OptOutContactAction(
                people: $person,
                contacts: $person->contactsMatching($this->email, Contact::EMAIL_TYPES),
                sourceChannel: LeadCommunicationChannelEnum::EMAIL->value,
                lead: $this->lead?->peoples_id === $person->getId() ? $this->lead : null,
                reason: $this->reason,
            )->execute();
        }
    }
}
