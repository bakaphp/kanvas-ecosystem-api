<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Tests\Guild\Concerns\OpensConversationChannels;
use Tests\TestCase;

final class ContactChannelVisibilityTest extends TestCase
{
    use OpensConversationChannels;

    public function testAChannelIsVisibleUntilSomethingHidesIt(): void
    {
        $people = $this->createPerson();
        $channel = $this->openConversationChannel($people, 'email', $this->uniqueEmail());

        $this->assertTrue($channel->is_public, 'a row not re-read from the database yet is visible');
        $this->assertTrue($channel->fresh()->is_public);
    }

    public function testRemovingAnEmailHidesItsChannelAndKeepsTheRow(): void
    {
        $people = $this->createPerson();
        $email = $this->uniqueEmail();
        $contact = $people->addEmail($email);
        $channel = $this->openConversationChannel($people, 'email', $email);
        $otherAddress = $this->openConversationChannel($people, 'email', $this->uniqueEmail());

        $contact->delete();

        $channel->refresh();
        $this->assertFalse($channel->is_public);
        $this->assertSame(0, (int) $channel->is_deleted, 'hidden, never deleted: the history stays');
        $this->assertTrue($otherAddress->fresh()->is_public, 'only the removed address is hidden');
    }

    public function testTheSameAddressInAnotherCompanyKeepsItsChannel(): void
    {
        $people = $this->createPerson();
        $email = $this->uniqueEmail();
        $contact = $people->addEmail($email);
        $this->openConversationChannel($people, 'email', $email);
        $otherCompany = $this->openConversationChannel($people, 'email', $email);
        $otherCompany->companies_id = (int) $people->companies_id + 900000;
        $otherCompany->saveOrFail();

        $contact->delete();

        $this->assertTrue($otherCompany->fresh()->is_public);
    }

    public function testAnAddressThatComesBackShowsItsChannelAgain(): void
    {
        $people = $this->createPerson();
        $email = $this->uniqueEmail();
        $contact = $people->addEmail($email);
        $channel = $this->openConversationChannel($people, 'email', $email);

        $contact->delete();
        $this->assertFalse($channel->fresh()->is_public);

        // What a sync does when a value it has seen before returns: the row is restored in place.
        $contact->is_deleted = 0;
        $contact->saveOrFail();
        $this->assertTrue($channel->fresh()->is_public);

        $contact->delete();
        $this->assertFalse($channel->fresh()->is_public);

        $people->addEmail($email);
        $this->assertTrue($channel->fresh()->is_public, 'a new contact row with the address shows it too');
    }

    public function testRemovingAPhoneHidesEveryChannelOfThatNumber(): void
    {
        $people = $this->createPerson();
        $phone = $this->uniquePhone();
        // Stored with the country code, while the channel slug carries the national number.
        $contact = $people->addCellPhone('1' . $phone);
        $sms = $this->openConversationChannel($people, 'sms', $phone);
        $whatsApp = $this->openConversationChannel($people, 'whatsapp', $phone);

        $contact->delete();

        $this->assertFalse($sms->fresh()->is_public);
        $this->assertFalse($whatsApp->fresh()->is_public);
    }

    public function testRemovingAPhoneOutsideNorthAmericaHidesItsChannelAndAddingItBackShowsIt(): void
    {
        $people = $this->createPerson();
        $phone = '+4420' . random_int(10000000, 99999999);
        $contact = $people->addCellPhone($phone);
        $sms = $this->openConversationChannel($people, 'sms', $phone);
        $this->assertSame('twilio-' . $phone, $sms->slug, 'the slug keeps the plus sign a carrier sends');

        $contact->delete();
        $this->assertFalse($sms->fresh()->is_public);

        $people->addCellPhone($phone);
        $this->assertTrue($sms->fresh()->is_public);
    }

    public function testAChannelStaysVisibleWhileAnyoneInTheCompanyHasTheAddress(): void
    {
        $people = $this->createPerson();
        $relative = $this->createPerson();
        $phone = $this->uniquePhone();
        $contact = $people->addCellPhone($phone);
        $relativeContact = $relative->addPhone('1' . $phone);
        $channel = $this->openConversationChannel($people, 'sms', $phone);

        $contact->delete();
        $this->assertTrue($channel->fresh()->is_public, 'the relative still answers on that number');

        $relativeContact->delete();
        $this->assertFalse($channel->fresh()->is_public);
    }

    public function testEditingAnAddressHidesTheChannelOfTheOneItLeft(): void
    {
        $people = $this->createPerson();
        $oldEmail = $this->uniqueEmail();
        $newEmail = $this->uniqueEmail();
        $contact = $people->addEmail($oldEmail);
        $oldChannel = $this->openConversationChannel($people, 'email', $oldEmail);
        $newChannel = $this->openConversationChannel($people, 'email', $newEmail);
        $newChannel->is_public = false;
        $newChannel->saveOrFail();

        $contact->value = $newEmail;
        $contact->saveOrFail();

        $this->assertFalse($oldChannel->fresh()->is_public);
        $this->assertTrue($newChannel->fresh()->is_public);
    }

    private function createPerson(): People
    {
        $user = auth()->user();

        /** @var People $people */
        $people = PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();

        return $people->fresh();
    }

    private function uniqueEmail(): string
    {
        return 'channel-visibility-' . bin2hex(random_bytes(6)) . '@example.com';
    }

    private function uniquePhone(): string
    {
        return '202' . random_int(2000000, 9999999);
    }
}
