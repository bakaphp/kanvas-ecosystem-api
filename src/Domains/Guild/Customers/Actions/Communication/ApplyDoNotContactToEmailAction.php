<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions\Communication;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Models\Lead;

final class ApplyDoNotContactToEmailAction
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
            new ApplyDoNotContactAction(
                people: $person,
                sourceChannel: LeadCommunicationChannelEnum::EMAIL->value,
                lead: $this->lead?->peoples_id === $person->getId() ? $this->lead : null,
                reason: $this->reason,
            )->execute();
        }
    }
}
