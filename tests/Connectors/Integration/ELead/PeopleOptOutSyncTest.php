<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\ELead;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Elead\DataTransferObject\Customer as CustomerData;
use Kanvas\Connectors\Elead\DataTransferObject\Lead as LeadData;
use Kanvas\Connectors\Elead\Entities\Customer;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\Elead\Services\ConsentSyncService;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAction;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PeopleOptOutSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const string CUSTOMER_ID = 'consent-sync-test-customer';
    private const string PHONE = '8095550151';
    private const string EMAIL = 'elead-consent@example.com';

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence', 'social'];

    public static function addresses(): array
    {
        return [
            'phone' => [self::PHONE, false],
            'email' => [self::EMAIL, true],
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_mark_the_dealer_set_closes_the_address_on_a_pull(string $address, bool $isEmail): void
    {
        $people = $this->seedPeople();

        $this->pull($people, closed: true);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, $address, $isEmail));
    }

    #[DataProvider('addresses')]
    public function test_a_mark_the_dealer_set_is_not_erased_by_pushes_that_run_before_a_pull(
        string $address,
        bool $isEmail
    ): void {
        $people = $this->seedPeople();

        foreach (['first push', 'second push'] as $push) {
            $this->assertMarks(true, $this->push($people, closed: true), $push);
            $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, $address, $isEmail), $push);
        }
    }

    #[DataProvider('addresses')]
    public function test_a_reps_opt_in_in_the_crm_reopens_the_address(string $address, bool $isEmail): void
    {
        $pulled = $this->stoppedAndSynced();
        $this->pull($pulled, closed: false);
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($pulled, $address, $isEmail));
        $pulled->del(CustomFieldEnum::CUSTOMER_ID->value);

        $pushed = $this->stoppedAndSynced();
        $this->assertMarks(false, $this->push($pushed, closed: false));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($pushed, $address, $isEmail));
    }

    #[DataProvider('addresses')]
    public function test_a_stop_not_pushed_yet_stays_closed(string $address, bool $isEmail): void
    {
        $people = $this->seedPeople();
        $this->pull($people, closed: false);
        $this->stop($people);

        $this->pull($people, closed: false);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, $address, $isEmail));
        $this->assertMarks(true, $this->push($people, closed: false));
    }

    #[DataProvider('addresses')]
    public function test_an_opt_in_here_survives_a_pull_and_is_pushed(string $address, bool $isEmail): void
    {
        $people = $this->stoppedAndSynced();
        $people->optInAddress(self::PHONE, Contact::PHONE_TYPES);
        $people->optInAddress(self::EMAIL, Contact::EMAIL_TYPES);

        $this->pull($people, closed: true);

        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, $address, $isEmail));
        $this->assertMarks(false, $this->push($people, closed: true));
    }

    public function test_a_do_not_contact_person_is_not_reopened_from_the_crm(): void
    {
        $people = $this->stoppedAndSynced();
        $people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 1);

        $this->assertMarks(true, $this->push($people, closed: false));
        $this->pull($people, closed: false);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_a_customer_without_marks_changes_nothing(): void
    {
        $people = $this->stoppedAndSynced();

        $this->pull($people, closed: null);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
        $this->assertTrue($people->get(CustomFieldEnum::CONSENT_LAST_SEEN->value)[self::PHONE]);
    }

    public function test_only_what_the_crm_took_is_remembered(): void
    {
        $people = $this->stoppedAndSynced();
        $consent = new ConsentSyncService($people);
        $pushed = ['emails' => $this->emails(true), 'phones' => $this->phones(true)];

        $this->assertFalse($consent->holds($pushed, $this->emails(false), $this->phones(false)));
        $this->assertTrue($consent->confirmed($pushed, $this->emails(false), $this->phones(false))[self::PHONE]);
    }

    private function push(People $people, bool $closed): array
    {
        $consent = new ConsentSyncService($people);
        $payload = $consent->settle(
            CustomerData::fromPeople($people)->toArray(),
            $this->emails($closed),
            $this->phones($closed)
        );
        $people->set(
            CustomFieldEnum::CONSENT_LAST_SEEN->value,
            $consent->confirmed($payload, $payload['emails'], $payload['phones'])
        );

        return $payload;
    }

    private function pull(People $people, ?bool $closed): void
    {
        $customer = new Customer();
        $customer->id = self::CUSTOMER_ID;
        $customer->app = app(Apps::class);
        $customer->company = static::$cachedUser->getCurrentCompany();
        $customer->firstName = 'Pulled';
        $customer->lastName = 'Tester';
        $customer->emails = $this->emails($closed);
        $customer->phones = $this->phones($closed);

        $data = LeadData::peopleFromCustomer($customer, static::$cachedUser);
        $data->mergeContacts = true;

        $update = new UpdatePeopleAction($people, $data);
        $update->runWorkflow = false;
        $update->execute();
    }

    private function assertMarks(bool $closed, array $payload, string $message = ''): void
    {
        $this->assertSame($closed, $payload['phones'][0]['doNotText'], $message);
        $this->assertSame($closed, $payload['emails'][0]['doNotEmail'], $message);
    }

    private function emails(?bool $closed): array
    {
        return [['address' => self::EMAIL, 'emailType' => 'Personal', 'doNotEmail' => $closed]];
    }

    private function phones(?bool $closed): array
    {
        return [['number' => '(809) 555-0151', 'phoneType' => 'Cellular', 'doNotText' => $closed]];
    }

    private function stop(People $people): void
    {
        $people->setPhoneOptOut(self::PHONE);
        $people->optOutEmailContacts();
    }

    private function stoppedAndSynced(): People
    {
        $people = $this->seedPeople();
        $this->stop($people);
        $this->pull($people, closed: true);

        return $people;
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
        $people->set(CustomFieldEnum::CUSTOMER_ID->value, self::CUSTOMER_ID);

        return $people;
    }
}
