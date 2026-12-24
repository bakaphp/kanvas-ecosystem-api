<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\PushPeopleAction;
use Kanvas\Connectors\VinSolution\DataTransferObject\People as VinPeople;
use Kanvas\Connectors\VinSolution\Enums\SmsSubscriberStatusEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact as VinContact;
use Kanvas\Guild\Customers\Actions\Communication\ProcessInboundConsentAction;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAction;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Tests\TestCase;

final class PeopleOptOutSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const string PHONE = '8095550141';
    private const string OTHER_PHONE = '8095550142';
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

    public function test_a_number_opted_out_of_texts_in_the_crm_is_the_only_one_opted_out(): void
    {
        $people = $this->seedPeople();
        $people->addContact(ContactTypeEnum::CELLPHONE->getName(), self::OTHER_PHONE);

        $this->pull($people, doNotCall: false, smsPreferences: [
            $this->smsPreference('(809) 555-0141', SmsSubscriberStatusEnum::OPTED_OUT->value),
            $this->smsPreference(self::OTHER_PHONE, 'Pending'),
        ]);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::OTHER_PHONE, false));
    }

    public function test_a_push_opts_out_the_stopped_number_and_leaves_do_not_call_alone(): void
    {
        $people = $this->seedPeople();
        $people->addContact(ContactTypeEnum::CELLPHONE->getName(), self::OTHER_PHONE);
        $people->setPhoneOptOut(self::PHONE);
        $contact = $this->vinContact(false, [
            $this->smsPreference(self::PHONE, 'OptIn'),
            $this->smsPreference(self::OTHER_PHONE, 'OptIn'),
        ]);

        $this->applyTextOptOuts($contact, $people);
        $payload = $contact->buildUpdatePayload(1, 2);

        $this->assertFalse($payload['ContactInformation']['DoNotCall']);
        $this->assertSame(
            [self::PHONE => SmsSubscriberStatusEnum::OPTED_OUT->value, self::OTHER_PHONE => 'OptIn'],
            array_column($payload['SmsPreferences'], 'SubscriberStatus', 'PhoneNumber')
        );
    }

    public function test_a_number_listed_twice_in_the_crm_is_opted_out_when_either_entry_is(): void
    {
        $contact = $this->vinContact(false, [
            $this->smsPreference(self::PHONE, 'OptIn'),
            $this->smsPreference('+1' . self::PHONE, SmsSubscriberStatusEnum::OPTED_OUT->value),
        ]);

        $this->assertTrue($contact->hasOptedOutOfTexts(self::PHONE));

        $contact->optOutOfTexts(self::PHONE);

        $this->assertSame(
            [SmsSubscriberStatusEnum::OPTED_OUT->value, SmsSubscriberStatusEnum::OPTED_OUT->value],
            array_column($contact->buildUpdatePayload(1, 2)['SmsPreferences'], 'SubscriberStatus')
        );
    }

    public function test_a_push_with_nothing_new_to_opt_out_sends_no_text_preferences(): void
    {
        $people = $this->seedPeople();
        $people->setPhoneOptOut(self::PHONE);
        $contact = $this->vinContact(false, [
            $this->smsPreference(self::PHONE, SmsSubscriberStatusEnum::OPTED_OUT->value),
        ]);

        $this->applyTextOptOuts($contact, $people);

        $this->assertArrayNotHasKey('SmsPreferences', $contact->buildUpdatePayload(1, 2));
    }

    private function applyTextOptOuts(VinContact $contact, People $people): void
    {
        // The parent constructor resolves live VinSolutions credentials.
        new class ($people) extends PushPeopleAction {
            public function __construct(People $people)
            {
                $this->people = $people;
            }

            public function apply(VinContact $contact): void
            {
                $this->applyTextOptOuts($contact, $this->people);
            }
        }->apply($contact);
    }

    private function smsPreference(string $number, string $status): array
    {
        return ['PhoneNumber' => $number, 'PhoneType' => 'Cell', 'SubscriberStatus' => $status];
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

    private function pull(People $people, bool $doNotCall, array $smsPreferences = []): void
    {
        new UpdatePeopleAction($people, VinPeople::fromContact(
            $this->vinContact($doNotCall, $smsPreferences),
            app(Apps::class),
            static::$cachedUser->getCurrentCompany(),
            static::$cachedUser
        ))->execute();
    }

    private function vinContact(bool $doNotCall, array $smsPreferences): VinContact
    {
        return new VinContact([
            'ContactId' => 1,
            'ContactInformation' => [
                'FirstName' => 'Pulled',
                'LastName' => 'Tester',
                'DoNotEmail' => false,
                'DoNotCall' => $doNotCall,
                'Emails' => [['EmailAddress' => self::EMAIL, 'EmailType' => 'Primary']],
                'Phones' => [
                    ['Number' => self::PHONE, 'PhoneType' => 'Cell', 'PhoneId' => 1],
                    ...($smsPreferences === [] ? [] : [
                        ['Number' => self::OTHER_PHONE, 'PhoneType' => 'Cell', 'PhoneId' => 2],
                    ]),
                ],
            ],
            'SmsPreferences' => $smsPreferences,
        ]);
    }
}
