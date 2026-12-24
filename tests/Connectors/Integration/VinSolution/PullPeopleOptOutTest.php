<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\DataTransferObject\People as VinPeople;
use Kanvas\Connectors\VinSolution\Leads\Contact as VinContact;
use Kanvas\Guild\Customers\Actions\Communication\ProcessInboundConsentAction;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAction;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Tests\TestCase;

final class PullPeopleOptOutTest extends TestCase
{
    use DatabaseTransactions;

    private const string PHONE = '8095550141';
    private const string EMAIL = 'pulled@example.com';

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    public function test_a_pull_does_not_reopen_the_number_that_stopped(): void
    {
        $people = $this->seedPeople();

        new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'STOP',
            contactValue: '+1' . self::PHONE,
        )->execute();

        $this->pull($people, doNotCall: false);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::EMAIL, true));
    }

    public function test_a_do_not_call_in_the_crm_still_opts_the_phone_out(): void
    {
        $people = $this->seedPeople();

        $this->pull($people, doNotCall: true);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::EMAIL, true));
    }

    private function seedPeople(): People
    {
        $people = People::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => static::$cachedUser->getCurrentCompany()->getId(),
            'users_id' => static::$cachedUser->getId(),
            'firstname' => 'Pulled',
            'lastname' => 'Tester',
            'name' => 'Pulled Tester',
        ]);
        $people->addContact(ContactTypeEnum::CELLPHONE->getName(), self::PHONE);
        $people->addEmail(self::EMAIL);

        return $people;
    }

    private function pull(People $people, bool $doNotCall): void
    {
        $contact = new VinContact([
            'ContactId' => 1,
            'ContactInformation' => [
                'FirstName' => 'Pulled',
                'LastName' => 'Tester',
                'DoNotEmail' => false,
                'DoNotCall' => $doNotCall,
                'Emails' => [['EmailAddress' => self::EMAIL, 'EmailType' => 'Primary']],
                'Phones' => [['Number' => self::PHONE, 'PhoneType' => 'Cell', 'PhoneId' => 1]],
            ],
        ]);

        new UpdatePeopleAction($people, VinPeople::fromContact(
            $contact,
            app(Apps::class),
            static::$cachedUser->getCurrentCompany(),
            static::$cachedUser
        ))->execute();
    }
}
