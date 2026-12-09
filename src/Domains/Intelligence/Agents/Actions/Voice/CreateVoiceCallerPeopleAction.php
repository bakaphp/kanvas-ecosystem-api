<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Voice;

use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleDto;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;

/**
 * A new person for a phone number nobody in the agent's company has yet: the number as a
 * placeholder name until the caller gives one, tagged `voice-agent`. Capture creates one on a
 * caller's first call; the transcript does too when capture didn't get to it, so a call is never
 * lost for want of someone to file it on.
 */
class CreateVoiceCallerPeopleAction
{
    public function __construct(
        private readonly Agent $agent,
        private readonly string $phone,
        private readonly Users $user,
    ) {
    }

    public function execute(): People
    {
        $company = $this->agent->company;

        $contactData = [[
            'value' => $this->phone,
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'weight' => 100,
        ]];

        $dto = new PeopleDto(
            app: $this->agent->app,
            branch: $company->defaultBranch,
            user: $this->user,
            firstname: $this->phone, // placeholder until we learn a real name
            contacts: Contact::collect($contactData, DataCollection::class),
            address: Address::collect([], DataCollection::class),
            lastname: '',
            tags: ['voice-agent'],
        );

        return new CreatePeopleAction($dto)->execute();
    }
}
