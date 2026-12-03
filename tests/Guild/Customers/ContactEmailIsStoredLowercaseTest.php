<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Actions\LowercaseContactEmailsAction;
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

    public function test_the_cleanup_lowercases_old_rows_and_folds_the_ones_that_become_duplicates(): void
    {
        $people = $this->seedPeople();
        $email = $this->typeId(ContactTypeEnum::EMAIL);

        // Written past the observer, the way rows stored before it look.
        $legacy = fn (string $value, int $optOut = 0): int => DB::connection('crm')->table('peoples_contacts')->insertGetId([
            'peoples_id' => $people->getId(),
            'contacts_types_id' => $email,
            'value' => $value,
            'is_opt_out' => $optOut,
            'weight' => 0,
            'is_deleted' => 0,
            'created_at' => now(),
        ]);
        $alone = $legacy('JUAN@EMPRESA.DO');
        $kept = $legacy('ana@empresa.do');
        $folded = $legacy('Ana@Empresa.DO', optOut: 1);

        $action = fn (bool $apply) => new LowercaseContactEmailsAction(
            app(Apps::class),
            static::$cachedUser->getCurrentCompany(),
            $apply
        )->execute();

        $this->assertSame(['found' => 2, 'lowercased' => 1, 'duplicates_removed' => 1], $action(false));
        $this->assertSame('JUAN@EMPRESA.DO', Contact::find($alone)->value, 'a dry run writes nothing');

        $action(true);

        $this->assertSame('juan@empresa.do', Contact::find($alone)->value);
        $this->assertNull(Contact::find($folded), 'the duplicate is removed');
        $this->assertTrue(Contact::find($kept)->isOptedOut(), 'its opt-out moves to the contact that stays');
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
