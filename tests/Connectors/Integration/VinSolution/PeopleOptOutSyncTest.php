<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\PushPeopleAction;
use Kanvas\Connectors\VinSolution\DataTransferObject\People as VinPeople;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Enums\SmsSubscriberStatusEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact as VinContact;
use Kanvas\Guild\Customers\Actions\Communication\ProcessInboundConsentAction;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAction;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Customers\Services\CrmConsentService;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Tests\TestCase;

final class PeopleOptOutSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const int CONTACT_ID = 990014177;
    private const string PHONE = '8095550141';
    private const string OTHER_PHONE = '8095550142';
    private const string EMAIL = 'pulled@example.com';

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence', 'social'];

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

        $this->applyOptOuts($contact, $people);
        $payload = $contact->buildUpdatePayload(1, 2);

        $this->assertFalse($payload['ContactInformation']['DoNotCall']);
        $this->assertSame(
            [self::PHONE => SmsSubscriberStatusEnum::OPTED_OUT->value, self::OTHER_PHONE => 'OptIn'],
            array_column($payload['SmsPreferences'], 'SubscriberStatus', 'PhoneNumber')
        );
    }

    public function test_a_stopped_phone_the_crm_returns_as_a_cell_stays_closed(): void
    {
        $people = $this->seedPeople();
        $people->contacts()->where('contacts_types_id', ContactTypeEnum::CELLPHONE->value)->first()->delete();
        $people->addContact(ContactTypeEnum::PHONE->getName(), self::PHONE);
        $people->setPhoneOptOut(self::PHONE);

        $this->pull($people, doNotCall: false);

        $this->assertSame(
            [ContactTypeEnum::CELLPHONE->value],
            $people->getAllPhones()->pluck('contacts_types_id')->all()
        );
        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_one_stopped_email_of_two_does_not_close_the_customer_in_the_crm(): void
    {
        $people = $this->seedPeople();
        $people->addEmail('second@example.com');
        $people->contactsMatching(self::EMAIL, [ContactTypeEnum::EMAIL->value])->first()->opOut();
        $contact = $this->vinContact(false, []);

        $this->applyOptOuts($contact, $people);
        $this->assertFalse($contact->information['DoNotEmail']);

        $people->optOutEmailContacts();
        $this->applyOptOuts($contact, $people);
        $this->assertTrue($contact->information['DoNotEmail']);
        $this->assertFalse($contact->information['DoNotCall']);
    }

    public function test_a_push_never_clears_a_flag_the_dealer_set(): void
    {
        $contact = $this->vinContact(true, []);
        $contact->information['DoNotEmail'] = true;

        $this->applyOptOuts($contact, $this->seedPeople());

        $this->assertTrue($contact->information['DoNotCall']);
        $this->assertTrue($contact->information['DoNotEmail']);
    }

    public function test_do_not_contact_closes_calls_and_emails_in_the_crm(): void
    {
        $people = $this->seedPeople();
        $people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 1);
        $contact = $this->vinContact(false, []);

        $this->applyOptOuts($contact, $people);

        $this->assertTrue($contact->information['DoNotCall']);
        $this->assertTrue($contact->information['DoNotEmail']);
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

        $this->applyOptOuts($contact, $people);

        $this->assertArrayNotHasKey('SmsPreferences', $contact->buildUpdatePayload(1, 2));
    }

    public function test_a_reps_opt_in_in_the_crm_reopens_the_number_on_a_pull(): void
    {
        $people = $this->stoppedAndSynced();

        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptIn'));

        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_a_reps_opt_in_in_the_crm_is_not_opted_out_again_by_a_push(): void
    {
        $people = $this->stoppedAndSynced();
        $contact = $this->vinContact(false, $this->texts('OptIn'));

        $this->applyOptOuts($contact, $people);

        $this->assertArrayNotHasKey('SmsPreferences', $contact->buildUpdatePayload(1, 2));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_a_new_stop_after_the_reps_opt_in_closes_the_number_again(): void
    {
        $people = $this->stoppedAndSynced();
        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptIn'));

        $people->setPhoneOptOut(self::PHONE);
        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptIn'));
        $contact = $this->vinContact(false, $this->texts('OptIn'));
        $this->applyOptOuts($contact, $people);

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
        $this->assertTrue($contact->hasOptedOutOfTexts(self::PHONE));
    }

    public function test_an_opt_in_here_survives_a_pull_and_is_pushed(): void
    {
        $people = $this->stoppedAndSynced();
        $people->optInAddress(self::PHONE, Contact::PHONE_TYPES);

        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptOut'));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));

        $contact = $this->vinContact(false, $this->texts('OptOut'));
        $this->applyOptOuts($contact, $people);
        $this->assertSame('OptIn', $contact->buildUpdatePayload(1, 2)['SmsPreferences'][0]['SubscriberStatus']);
    }

    public function test_a_do_not_contact_person_is_not_reopened_from_the_crm(): void
    {
        $people = $this->stoppedAndSynced();
        $people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 1);

        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptIn'));

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_an_opt_in_under_a_do_not_call_waits_for_it_to_be_lifted(): void
    {
        $people = $this->stoppedAndSynced();

        $this->pull($people, doNotCall: true, smsPreferences: $this->texts('OptIn'));
        $contact = $this->vinContact(true, $this->texts('OptIn'));
        $this->applyOptOuts($contact, $people);
        $this->assertFalse($contact->hasOptedOutOfTexts(self::PHONE));
        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));

        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptIn'));
        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_a_search_result_without_text_preferences_keeps_what_was_seen(): void
    {
        $people = $this->stoppedAndSynced();

        $this->pull($people, doNotCall: false);
        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptIn'));

        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false));
    }

    public function test_a_rep_clearing_do_not_email_in_the_crm_reopens_the_email(): void
    {
        foreach (['pull', 'push'] as $direction) {
            $people = $this->seedPeople();
            $this->pull($people, doNotCall: false, doNotEmail: true);
            $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::EMAIL, true));

            $contact = $this->vinContact(false, []);
            $direction === 'pull'
                ? $this->pull($people, doNotCall: false)
                : $this->applyOptOuts($contact, $people);

            $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::EMAIL, true), $direction);
            $this->assertFalse($contact->information['DoNotEmail']);
            $people->del(CustomFieldEnum::CONTACT->value);
        }
    }

    public function test_a_contact_without_the_do_not_email_flag_reopens_nothing(): void
    {
        $people = $this->seedPeople();
        $this->pull($people, doNotCall: false, doNotEmail: true);
        $contact = $this->vinContact(false, []);
        unset($contact->information['DoNotEmail']);

        new UpdatePeopleAction($people, VinPeople::fromContact(
            $contact,
            app(Apps::class),
            static::$cachedUser->getCurrentCompany(),
            static::$cachedUser
        ))->execute();

        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::EMAIL, true));
    }

    public function test_clearing_do_not_email_leaves_an_email_the_crm_does_not_have_closed(): void
    {
        $people = $this->seedPeople();
        $this->pull($people, doNotCall: false, doNotEmail: true);
        $people->addEmail('second@example.com');
        $people->optOutEmailContacts();

        $this->applyOptOuts($this->vinContact(false, []), $people);

        $this->assertFalse(ConsentGuard::isDestinationOptedOut($people, self::EMAIL, true));
        $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, 'second@example.com', true));
    }

    public function test_an_opt_out_set_in_the_crm_survives_pushes_that_run_before_a_pull(): void
    {
        $people = $this->seedPeople();

        foreach (['first push', 'second push'] as $push) {
            $contact = $this->vinContact(false, $this->texts('OptOut'));
            $this->applyOptOuts($contact, $people);
            new CrmConsentService($people, CustomFieldEnum::CONSENT_LAST_READ->value)
                ->remember($contact->consentMarks(), $contact->consentMarks());

            $this->assertTrue($contact->hasOptedOutOfTexts(self::PHONE), $push);
            $this->assertTrue(ConsentGuard::isDestinationOptedOut($people, self::PHONE, false), $push);
        }
    }

    /**
     * The customer stopped, VinSolutions was told, and we read its opt-out back.
     */
    private function stoppedAndSynced(): People
    {
        $people = $this->seedPeople();
        $people->setPhoneOptOut(self::PHONE);
        $this->pull($people, doNotCall: false, smsPreferences: $this->texts('OptOut'));

        return $people;
    }

    private function texts(string $status): array
    {
        return [$this->smsPreference(self::PHONE, $status)];
    }

    private function applyOptOuts(VinContact $contact, People $people): void
    {
        // The parent constructor resolves live VinSolutions credentials.
        new class ($people) extends PushPeopleAction {
            public function __construct(People $people)
            {
                $this->people = $people;
            }

            public function apply(VinContact $contact): void
            {
                $this->applyOptOuts($contact, $this->people);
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
        $people->set(CustomFieldEnum::CONTACT->value, self::CONTACT_ID);

        return $people;
    }

    private function pull(
        People $people,
        bool $doNotCall,
        array $smsPreferences = [],
        bool $doNotEmail = false
    ): void {
        new UpdatePeopleAction($people, VinPeople::fromContact(
            $this->vinContact($doNotCall, $smsPreferences, $doNotEmail),
            app(Apps::class),
            static::$cachedUser->getCurrentCompany(),
            static::$cachedUser
        ))->execute();
    }

    private function vinContact(bool $doNotCall, array $smsPreferences, bool $doNotEmail = false): VinContact
    {
        return new VinContact([
            'ContactId' => self::CONTACT_ID,
            'ContactInformation' => [
                'FirstName' => 'Pulled',
                'LastName' => 'Tester',
                'DoNotEmail' => $doNotEmail,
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
