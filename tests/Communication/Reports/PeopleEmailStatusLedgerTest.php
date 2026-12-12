<?php

declare(strict_types=1);

namespace Tests\Communication\Reports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Tests\TestCase;

final class PeopleEmailStatusLedgerTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'intelligence'];

    public function testAnEmailStatusChangeIsOnThePersonsLedgerOnce(): void
    {
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create();
        $email = 'ledger-' . uniqid() . '@example.com';
        $contact = $person->addEmail($email);

        $this->assertSame(1, $person->markEmailVerified($email));
        $this->assertSame(0, $person->markEmailVerified($email), 'already verified, nothing changed');
        $this->assertSame(1, $person->markEmailBounced($email));
        $this->assertSame(1, $person->markEmailBounced($email), 'a second bounce moves the date');

        $events = Event::query()
            ->where('source_entity_type', People::class)
            ->where('source_entity_id', $person->getId())
            ->where('event_type', 'guild.people.email_status')
            ->orderBy('id')
            ->get();

        $this->assertSame(['verified', 'bounced'], $events->pluck('payload.status')->all(), 'one entry per change');
        $this->assertSame([$contact->getId()], $events->first()->payload['contact_ids']);
    }
}
