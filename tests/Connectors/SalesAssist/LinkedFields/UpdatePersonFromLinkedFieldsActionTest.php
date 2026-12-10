<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\UpdatePersonFromLinkedFieldsAction;
use Tests\Connectors\SalesAssist\LinkedFields\Concerns\BuildsLinkedFieldsLead;
use Tests\TestCase;

final class UpdatePersonFromLinkedFieldsActionTest extends TestCase
{
    use BuildsLinkedFieldsLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    public function testTheEditorsContactCorrectionsReplaceThePersonsOwnValues(): void
    {
        $people = $this->makeLead()->people;

        new UpdatePersonFromLinkedFieldsAction($people, [
            'contact.name' => 'Ana Maria Diaz',
            'contact.phone' => '3055550199',
            'contact.email' => 'ana.maria@example.com',
            'contact.address.address' => '200 Collins Ave',
            'contact.address.address_2' => '',
            'contact.address.city' => 'Miami Beach',
            'contact.address.state' => 'Florida',
            'contact.address.zip' => '33140',
        ])->execute();

        $people->refresh();
        $address = $people->getDefaultAddress();

        $this->assertSame('Ana Maria Diaz', $people->name);
        $this->assertSame(['3055550199'], $people->getCellPhones()->pluck('value')->all());
        $this->assertSame(['ana.maria@example.com'], $people->getEmails()->pluck('value')->all());
        $this->assertSame(1, $people->address()->count());
        $this->assertSame('200 Collins Ave', $address->address);
        $this->assertSame('Miami Beach', $address->city);
        $this->assertSame('FL', $address->state);
        $this->assertSame('33140', $address->zip);
    }

    public function testEmptyEditorValuesLeaveThePersonAlone(): void
    {
        $people = $this->makeLead()->people;

        new UpdatePersonFromLinkedFieldsAction($people, [
            'contact.name' => '',
            'contact.phone' => null,
            'contact.address.address' => '  ',
        ])->execute();

        $people->refresh();

        $this->assertSame('Ana Diaz', $people->name);
        $this->assertSame(['3055550100'], $people->getCellPhones()->pluck('value')->all());
        $this->assertSame('100 Ocean Dr', $people->getDefaultAddress()->address);
    }

    public function testAPersonWithNoPhoneEmailOrAddressGetsThem(): void
    {
        $people = $this->makePerson('Luis', 'Gomez');

        new UpdatePersonFromLinkedFieldsAction($people, [
            'contact.phone' => '3055550142',
            'contact.email' => 'luis@example.com',
            'contact.address.address' => '9 Bay Rd',
            'contact.address.city' => 'Tampa',
            'contact.address.state' => 'FL',
            'contact.address.zip' => '33602',
        ])->execute();

        $this->assertSame(['3055550142'], $people->getCellPhones()->pluck('value')->all());
        $this->assertSame(['luis@example.com'], $people->getEmails()->pluck('value')->all());
        $this->assertSame('9 Bay Rd', $people->getDefaultAddress()?->address);
        $this->assertSame('FL', $people->getDefaultAddress()?->state);
    }
}
