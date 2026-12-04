<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\ContactType;
use Kanvas\Guild\Customers\Models\People;
use Tests\TestCase;

/**
 * An email typed in capitals used to be stored, exported and sent exactly as typed; the UI only
 * displayed it lowercased.
 */
final class ContactEmailIsStoredLowercaseTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem'];

    public function test_every_email_type_is_stored_lowercase_and_trimmed_on_create_and_update(): void
    {
        $people = $this->seedPeople();

        foreach ([ContactTypeEnum::EMAIL, ContactTypeEnum::PRIMARY_EMAIL, ContactTypeEnum::SECONDARY_EMAIL] as $type) {
            $contact = Contact::create([
                'peoples_id' => $people->getId(),
                'contacts_types_id' => $this->typeId($type),
                'value' => '  Ana.Perez@Example.COM ',
            ]);

            $this->assertSame('ana.perez@example.com', $contact->refresh()->value, $type->name);

            $contact->update(['value' => 'ANA@EMPRESA.DO']);

            $this->assertSame('ana@empresa.do', $contact->refresh()->value, $type->name);
        }
    }

    public function test_a_phone_is_still_stored_as_digits(): void
    {
        $contact = Contact::create([
            'peoples_id' => $this->seedPeople()->getId(),
            'contacts_types_id' => $this->typeId(ContactTypeEnum::CELLPHONE),
            'value' => '+1 (809) 555-0101',
        ]);

        $this->assertSame('18095550101', $contact->refresh()->value);
    }

    private function seedPeople(): People
    {
        $app = app(Apps::class);

        return People::create([
            'apps_id' => $app->getId(),
            'companies_id' => static::$cachedUser->getCurrentCompany()->getId(),
            'users_id' => static::$cachedUser->getId(),
            'firstname' => 'Ana',
            'lastname' => 'Perez',
            'name' => 'Ana Perez',
        ]);
    }

    private function typeId(ContactTypeEnum $type): int
    {
        return ContactType::getByName($type->getName())->getId();
    }
}
