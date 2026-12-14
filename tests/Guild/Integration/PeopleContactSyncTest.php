<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Illuminate\Support\Facades\Bus;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Concerns\ManagesPeopleContacts;
use Kanvas\Guild\Customers\DataTransferObject\Contact as ContactData;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\NervousSystem\Ledger\Jobs\AppendToLedgerJob;
use Spatie\LaravelData\DataCollection;
use Tests\Guild\Concerns\OpensConversationChannels;
use Tests\TestCase;

final class PeopleContactSyncTest extends TestCase
{
    use OpensConversationChannels;

    /**
     * Third-party syncs send the same phone in a different format every time
     * (country code, punctuation). The contact must be matched on its canonical
     * NANP form (last 10 digits) and updated in place — NOT deleted and recreated
     * with a fresh id on each sync.
     */
    public function testReformattedPhoneDoesNotRecreateContact(): void
    {
        $people = $this->createPersonWithContacts();
        $before = $people->contacts()->orderBy('id')->pluck('id')->all();
        $this->assertCount(3, $before, 'fixture must start with 3 contacts');

        $this->syncWith($people, [
            new ContactData(value: 'test.contact@example.com', contacts_types_id: ContactTypeEnum::EMAIL->value, weight: 100),
            new ContactData(value: '+1 (202) 555-0111', contacts_types_id: ContactTypeEnum::PHONE->value, weight: 100),
            new ContactData(value: '202-555-0122', contacts_types_id: ContactTypeEnum::CELLPHONE->value, weight: 3),
        ]);

        $after = $people->fresh()->contacts()->orderBy('id')->pluck('id')->all();

        $this->assertSame(
            $before,
            $after,
            'contact ids must be preserved when the provider reformats the same phone numbers'
        );
    }

    public function testNormalizeValueCanonicalizesNanpPhone(): void
    {
        $this->assertSame(
            '2025550111',
            Contact::normalizeValue('+1 (202) 555-0111', ContactTypeEnum::PHONE->value),
            'a +1 country code and punctuation must canonicalize to the bare 10-digit number'
        );
        $this->assertSame(
            '2025550111',
            Contact::normalizeValue('2025550111', ContactTypeEnum::CELLPHONE->value),
            'an already-bare number stays unchanged'
        );
    }

    /**
     * A genuinely new contact is added; one absent from the incoming set is removed.
     */
    public function testAddsNewAndRemovesMissingContacts(): void
    {
        $people = $this->createPersonWithContacts();
        $keptEmailId = (int) $people->contacts()
            ->where('contacts_types_id', ContactTypeEnum::EMAIL->value)
            ->value('id');

        $this->syncWith($people, [
            new ContactData(value: 'test.contact@example.com', contacts_types_id: ContactTypeEnum::EMAIL->value, weight: 100),
            new ContactData(value: '2025550133', contacts_types_id: ContactTypeEnum::PHONE->value, weight: 50),
        ]);

        $contacts = $people->fresh()->contacts()->get();

        $this->assertCount(2, $contacts, 'removed contacts must be deleted, new one added');
        $this->assertTrue($contacts->contains('id', $keptEmailId), 'matched email keeps its id');
        $this->assertTrue($contacts->contains('value', '2025550133'), 'new phone is added');
    }

    /**
     * When a value+type that was soft-deleted comes back in a sync (e.g. a number that flipped
     * away and returned), the existing soft-deleted row is restored in place — not duplicated.
     */
    public function testRestoresSoftDeletedContactInsteadOfDuplicating(): void
    {
        $people = $this->createPersonWithContacts();
        $cellId = (int) $people->contacts()
            ->where('contacts_types_id', ContactTypeEnum::CELLPHONE->value)
            ->value('id');

        // The cell was removed by an earlier sync (soft-deleted).
        Contact::withTrashed()->find($cellId)->delete();
        $this->assertSame(1, (int) Contact::withTrashed()->find($cellId)->is_deleted);

        // The same cell number comes back on the next sync.
        $this->syncWith($people, [
            new ContactData(value: 'test.contact@example.com', contacts_types_id: ContactTypeEnum::EMAIL->value, weight: 100),
            new ContactData(value: '2025550111', contacts_types_id: ContactTypeEnum::PHONE->value, weight: 100),
            new ContactData(value: '2025550122', contacts_types_id: ContactTypeEnum::CELLPHONE->value, weight: 3),
        ]);

        $cells = Contact::withTrashed()
            ->where('peoples_id', $people->getKey())
            ->where('contacts_types_id', ContactTypeEnum::CELLPHONE->value)
            ->get();

        $this->assertCount(1, $cells, 'no duplicate cell row — the soft-deleted one is reused');
        $this->assertSame($cellId, (int) $cells->first()->id, 'the original (soft-deleted) row is restored, same id');
        $this->assertSame(0, (int) $cells->first()->is_deleted, 'the restored row is active again');
    }

    /**
     * A webhook only knows the number it came from. In merge mode that single contact must not
     * read as the authoritative list — the person's email and other phones stay put.
     */
    public function testMergeModeKeepsContactsMissingFromThePayload(): void
    {
        $people = $this->createPersonWithContacts();
        $before = $people->contacts()->orderBy('id')->pluck('id')->all();

        $this->syncWith(
            $people,
            [new ContactData(value: '2025550122', contacts_types_id: ContactTypeEnum::CELLPHONE->value, weight: 100)],
            merge: true
        );

        $contacts = $people->fresh()->contacts()->orderBy('id')->get();

        $this->assertSame($before, $contacts->pluck('id')->all(), 'no contact may be removed in merge mode');
        $this->assertTrue(
            $contacts->contains('value', 'test.contact@example.com'),
            'the email must survive a phone-only update'
        );
        $this->assertSame(
            100,
            (int) $contacts->firstWhere('contacts_types_id', ContactTypeEnum::CELLPHONE->value)->weight,
            'the contact present in the payload is still updated'
        );
    }

    public function testMergeModeAddsAContactTheRecordDoesNotHave(): void
    {
        $people = $this->createPersonWithContacts();

        $this->syncWith(
            $people,
            [new ContactData(value: '2025550199', contacts_types_id: ContactTypeEnum::CELLPHONE->value, weight: 100)],
            merge: true
        );

        $contacts = $people->fresh()->contacts()->get();

        $this->assertCount(4, $contacts, 'the new number is appended, nothing is evicted');
        $this->assertTrue($contacts->contains('value', '2025550199'));
    }

    /**
     * A contact row has no app or company of its own, so its ledger events are filed under its
     * person's.
     */
    public function testAContactIsOnTheLedgerUnderItsPersonsAppAndCompany(): void
    {
        $people = $this->createPersonWithContacts();
        Bus::fake([AppendToLedgerJob::class]);

        $contact = $people->addEmail('ledger.' . uniqid() . '@example.com', 0, 50);

        Bus::assertDispatched(
            AppendToLedgerJob::class,
            fn (AppendToLedgerJob $job): bool => $job->eventType === 'created'
                && $job->sourceEntityType === Contact::class
                && $job->sourceEntityId === (int) $contact->getKey()
                && (int) $job->app->getId() === (int) $people->apps_id
                && (int) $job->company?->getId() === (int) $people->companies_id
                && $job->sourceDomain === 'Guild',
        );
    }

    /**
     * A sync that leaves an address out removes it, and the ledger says which one and who ran it.
     */
    public function testASyncThatDropsAContactRecordsTheRemoval(): void
    {
        $people = $this->createPersonWithContacts();
        $email = $people->contacts()
            ->where('contacts_types_id', ContactTypeEnum::EMAIL->value)
            ->firstOrFail();
        Bus::fake([AppendToLedgerJob::class]);

        $this->syncWith($people, [
            new ContactData(value: '2025550111', contacts_types_id: ContactTypeEnum::PHONE->value, weight: 100),
            new ContactData(value: '2025550122', contacts_types_id: ContactTypeEnum::CELLPHONE->value, weight: 3),
        ]);

        $this->assertSame(1, (int) Contact::withTrashed()->findOrFail($email->getKey())->is_deleted);
        Bus::assertDispatched(
            AppendToLedgerJob::class,
            fn (AppendToLedgerJob $job): bool => $job->eventType === 'deleted'
                && $job->sourceEntityType === Contact::class
                && $job->sourceEntityId === (int) $email->getKey()
                && ($job->payload['attributes']['value'] ?? null) === 'test.contact@example.com'
                && $job->actorType === 'User'
                && $job->actorId === (int) auth()->id(),
        );
        Bus::assertNotDispatched(
            AppendToLedgerJob::class,
            fn (AppendToLedgerJob $job): bool => $job->eventType === 'deleted'
                && $job->sourceEntityId !== (int) $email->getKey(),
        );
    }

    /**
     * A CRM update that no longer carries the email removes the contact, and the email channel must
     * stop being offered for a reply while its messages stay.
     */
    public function testASyncThatDropsAnEmailHidesItsChannel(): void
    {
        $people = $this->createPersonWithContacts();
        $email = 'sync-hides-' . bin2hex(random_bytes(6)) . '@example.com';
        $people->addEmail($email, 0, 100);

        $channel = $this->openConversationChannel($people, 'email', $email);

        $this->syncWith($people, [
            new ContactData(value: '2025550111', contacts_types_id: ContactTypeEnum::PHONE->value, weight: 100),
            new ContactData(value: '2025550122', contacts_types_id: ContactTypeEnum::CELLPHONE->value, weight: 3),
        ]);

        $channel->refresh();
        $this->assertFalse($channel->is_public);
        $this->assertSame(0, (int) $channel->is_deleted);

        $this->syncWith($people, [
            new ContactData(value: $email, contacts_types_id: ContactTypeEnum::EMAIL->value, weight: 100),
            new ContactData(value: '2025550111', contacts_types_id: ContactTypeEnum::PHONE->value, weight: 100),
        ]);

        $this->assertTrue($channel->fresh()->is_public, 'the email is back in the next update');
    }

    private function syncWith(People $people, array $contacts, bool $merge = false): void
    {
        $runner = new class () {
            use ManagesPeopleContacts;

            public function run(People $people, DataCollection $contacts, bool $merge): void
            {
                $this->syncContactsForUpdate($people, $contacts, $merge);
            }
        };

        $runner->run($people, new DataCollection(ContactData::class, $contacts), $merge);
    }

    private function createPersonWithContacts(): People
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        /** @var People $people */
        $people = PeopleFactory::new()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withUserId($user->getId())
            ->create();

        $people->contacts()->delete();
        $people->addEmail('test.contact@example.com', 0, 100);
        $people->addPhone('2025550111', 0, 100);
        $people->addCellPhone('2025550122', 0, 3);

        return $people->fresh();
    }
}
