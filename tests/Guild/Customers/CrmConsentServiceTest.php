<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\CrmConsentService;
use Tests\TestCase;

final class CrmConsentServiceTest extends TestCase
{
    use DatabaseTransactions;

    private const string FIELD = 'TEST_CRM_CONSENT_LAST_READ';
    private const string PHONE = '8095550161';

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence', 'social'];

    public function test_one_opt_out_among_two_entries_of_an_address_closes_it(): void
    {
        $marks = CrmConsentService::marks([
            ['+1 (809) 555-0161', false, true],
            [self::PHONE, false, false],
            ['Someone@Example.com ', true, false],
            ['silent@example.com', true, null],
            ['', false, true],
        ]);

        $this->assertSame([self::PHONE => true, 'someone@example.com' => false], $marks);
        $this->assertTrue(CrmConsentService::markFor($marks, '1' . self::PHONE, false));
        $this->assertNull(CrmConsentService::markFor($marks, 'silent@example.com', true));
    }

    public function test_only_what_the_crm_holds_as_pushed_is_remembered(): void
    {
        $people = $this->seedPeople();
        $people->set(self::FIELD, [self::PHONE => true, 'other@example.com' => true]);

        $this->assertFalse(CrmConsentService::holds([self::PHONE => false], [self::PHONE => true]));

        $this->service($people)->remember([self::PHONE => false], [self::PHONE => true]);
        $this->assertEquals([self::PHONE => true, 'other@example.com' => true], $people->get(self::FIELD));

        $this->service($people)->remember([self::PHONE => false], [self::PHONE => false]);
        $this->assertEquals([self::PHONE => false, 'other@example.com' => true], $people->get(self::FIELD));
    }

    public function test_a_stop_after_an_opt_in_that_could_not_be_read_back_stays_closed(): void
    {
        $people = $this->seedPeople();
        $people->set(self::FIELD, [self::PHONE => true]);
        $this->assertFalse($this->service($people)->settleForPush(self::PHONE, false, closedThere: true));

        $this->service($people)->remember([self::PHONE => false], null);
        $people->setPhoneOptOut(self::PHONE);

        $this->assertNull($this->service($people)->optOutToPull(self::PHONE, false, closedThere: false));
        $this->assertTrue($this->service($people)->settleForPush(self::PHONE, false, closedThere: false));
    }

    public function test_an_opt_out_that_could_not_be_read_back_is_not_remembered(): void
    {
        $people = $this->seedPeople();
        $people->set(self::FIELD, [self::PHONE => false]);

        $this->service($people)->remember([self::PHONE => true], null);

        $this->assertEquals([self::PHONE => false], $people->get(self::FIELD));
    }

    public function test_an_open_address_never_seen_closed_does_not_reopen_a_stop(): void
    {
        $people = $this->seedPeople();
        $people->setPhoneOptOut(self::PHONE);

        $this->assertNull($this->service($people)->optOutToPull(self::PHONE, false, closedThere: false));
        $this->assertTrue($this->service($people)->settleForPush(self::PHONE, false, closedThere: false));
    }

    public function test_a_customer_not_here_yet_takes_the_opt_out_of_the_crm(): void
    {
        $service = $this->service(null);

        $this->assertSame(1, $service->optOutToPull(self::PHONE, false, closedThere: true));
        $this->assertNull($service->optOutToPull(self::PHONE, false, closedThere: false));
        $this->assertNull($service->optOutToPull(self::PHONE, false, closedThere: null));
    }

    private function service(?People $people): CrmConsentService
    {
        return new CrmConsentService($people, self::FIELD);
    }

    private function seedPeople(): People
    {
        $people = People::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => static::$cachedUser->getCurrentCompany()->getId(),
            'users_id' => static::$cachedUser->getId(),
            'firstname' => 'Consent',
            'lastname' => 'Tester',
            'name' => 'Consent Tester',
        ]);
        $people->addContact(ContactTypeEnum::CELLPHONE->getName(), self::PHONE);

        return $people;
    }
}
