<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Organizations\Actions\LinkOrganizationToCompanyAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPo;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoParseStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoClientResolver;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\Scribe\SalesOrders\Intake\Concerns\CreatesCustomerPeople;
use Tests\TestCase;

/**
 * A customer is known by its people as much as by its own name and address: the PO is printed with the email
 * of whoever placed it, and an organization has several of them.
 */
class CustomerPoClientResolverTest extends TestCase
{
    use CreatesCustomerPeople;
    use DatabaseTransactions;
    use HasThrowawayCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm'];

    private Companies $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seller = $this->freshCompany();
    }

    public function testACustomerIsFoundByTheEmailOfAnyOfItsPeople(): void
    {
        $customer = $this->customerOrganization($this->seller, 'Corner Art Shop');
        $owner = $this->buyerEmail();
        $buyer = $this->buyerEmail();
        $this->personOf($customer, $this->seller, $owner);
        $this->personOf($customer, $this->seller, $buyer);

        $printedOnThePo = $this->resolver()->resolve(
            $this->po(buyerName: 'Corner Art Shop Downtown', buyerEmail: strtoupper($buyer))
        );
        $sentByIt = $this->resolver()->resolve($this->po(buyerName: 'Corner Art Shop Downtown'), $owner);

        $this->assertSame($customer->getId(), $printedOnThePo?->getId(), 'The name differs, the buyer is on file.');
        $this->assertSame($customer->getId(), $sentByIt?->getId());
    }

    public function testAPortalClientIsFoundByOneOfItsPeople(): void
    {
        $client = new LinkOrganizationToCompanyAction(
            $this->customerOrganization($this->seller, 'Linked Art Shop'),
            $this->freshCompany()
        )->execute();
        $buyer = $this->buyerEmail();
        $this->personOf($client, $this->seller, $buyer);

        $found = $this->resolver()->resolve($this->po(buyerEmail: $buyer));

        $this->assertSame($client->getId(), $found?->getId());
    }

    public function testAPersonOfTwoCustomersNamesNeither(): void
    {
        $first = $this->customerOrganization($this->seller, 'First Art Shop');
        $second = $this->customerOrganization($this->seller, 'Second Art Shop');
        $buyer = $this->buyerEmail();
        $second->addPeople($this->personOf($first, $this->seller, $buyer));

        $this->assertNull($this->resolver()->resolve($this->po(buyerEmail: $buyer)));
    }

    public function testOnlyTheSellersOwnPeopleAndCustomersCount(): void
    {
        $other = $this->freshCompany();
        $theirs = $this->buyerEmail();
        $crossLinked = $this->buyerEmail();
        $this->personOf($this->customerOrganization($other, 'Their Art Shop'), $other, $theirs);
        $this->personOf($this->customerOrganization($this->seller, 'Our Art Shop'), $other, $crossLinked);

        $this->assertNull($this->resolver()->resolve($this->po(buyerEmail: $theirs)));
        $this->assertNull($this->resolver()->resolve($this->po(buyerEmail: $crossLinked)));
    }

    public function testAPersonNoLongerOnFileNamesNoOne(): void
    {
        $customer = $this->customerOrganization($this->seller, 'Corner Art Shop');
        $buyer = $this->buyerEmail();
        $this->personOf($customer, $this->seller, $buyer)->softDelete();

        $this->assertNull($this->resolver()->resolve($this->po(buyerEmail: $buyer)));
    }

    public function testAPoSentByOneOfTheCustomersPeopleCameFromTheClient(): void
    {
        $customer = $this->customerOrganization($this->seller, 'Corner Art Shop');
        $buyer = $this->buyerEmail();
        $this->personOf($customer, $this->seller, $buyer);

        $this->assertTrue($this->resolver()->sentByClient($customer, $buyer));
        $this->assertFalse($this->resolver()->sentByClient($customer, $this->buyerEmail()));
    }

    public function testANameThatIsObviouslyTheSameFindsTheCustomer(): void
    {
        $plain = $this->customerNamed('SLX ARTS');
        $dotted = $this->customerNamed('R.A.M. Studio');
        $accented = $this->customerNamed('Librairie Étoile-Nord');

        $this->assertSame($plain->getId(), $this->foundByName('SLX Arts, Inc.'));
        $this->assertSame($plain->getId(), $this->foundByName('The SLX Arts'));
        $this->assertSame($plain->getId(), $this->foundByName('S L X ARTS, INC.'));
        $this->assertNull($this->foundByName('S & L & X Arts'));
        $this->assertSame($dotted->getId(), $this->foundByName('RAM Studio LLC'));
        $this->assertSame($accented->getId(), $this->foundByName('Librairie Etoile Nord Ltd.'));

        $initials = $this->customerNamed('QXZ');
        $this->assertSame($initials->getId(), $this->foundByName('Q X Z, Inc.'));
    }

    public function testANameWithOneWordMoreOrLessFindsNoOne(): void
    {
        $this->customerNamed('SLX Arts Supply');

        $this->assertNull($this->foundByName('SLX Arts'));
        $this->assertNull($this->foundByName('SLX Arts Supply Depot'));
    }

    public function testTwoCustomersWithTheSameObviousNameLeaveThePoWaiting(): void
    {
        $this->customerNamed('Corner Art Shop');
        $this->customerNamed('The Corner Art Shop');

        $this->assertNull($this->foundByName('Corner Art Shop, Inc.'));
    }

    public function testALetterWrittenAsTwoStillCounts(): void
    {
        $sharp = $this->customerNamed('Straße Kunst');
        $joined = $this->customerNamed('Atelier Œuvre');

        $this->assertSame($sharp->getId(), $this->foundByName('Strasse Kunst, Inc.'));
        $this->assertSame($joined->getId(), $this->foundByName('Atelier Oeuvre Ltd.'));

        $this->customerNamed('Strasse Kunst');

        $this->assertNull($this->foundByName('Strasse Kunst, Inc.'));
    }

    public function testAnExactNameWinsOverAnObviousOne(): void
    {
        $this->customerNamed('Corner Art Shop');
        $exact = $this->customerNamed('The Corner Art Shop');

        $this->assertSame($exact->getId(), $this->foundByName('The Corner Art Shop'));
    }

    private function foundByName(string $name): ?int
    {
        return $this->resolver()->resolve($this->po(buyerName: $name))?->getId();
    }

    private function customerNamed(string $name): Organization
    {
        $customer = $this->customerOrganization($this->seller, $name);
        $customer->update(['name' => $name]);

        return $customer;
    }

    private function resolver(): CustomerPoClientResolver
    {
        return new CustomerPoClientResolver(app(Apps::class), $this->seller);
    }

    private function po(?string $buyerName = null, ?string $buyerEmail = null): ParsedCustomerPo
    {
        return new ParsedCustomerPo(
            status: CustomerPoParseStatusEnum::PARSED,
            format: 'csv',
            buyerName: $buyerName,
            buyerEmail: $buyerEmail,
        );
    }
}
