<?php

declare(strict_types=1);

namespace Tests\Connectors\Stripe;

use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Connectors\Stripe\Services\StripePaymentLinkService;
use PHPUnit\Framework\Attributes\Group;
use Stripe\PaymentLink;
use Tests\Connectors\Stripe\Fakes\FakeStripeClient;
use Tests\Scribe\ScribeTestCase;

/**
 * Serial: it writes a company setting, which goes to Redis and never rolls back.
 */
#[Group('serial')]
final class StripePaymentLinkInvoiceReceiptTest extends ScribeTestCase
{
    private FakeStripeClient $stripe;

    protected function afterScribeSetUp(): void
    {
        $this->stripe = new FakeStripeClient();
    }

    protected function tearDown(): void
    {
        $this->company->del(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value);

        parent::tearDown();
    }

    public function testALinkMakesNoStripeInvoiceUnlessTheCompanyOptsIn(): void
    {
        $this->company->del(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value);

        $params = $this->createLink();

        $this->assertArrayNotHasKey('invoice_creation', $params);
    }

    public function testAnOptedInCompanysLinkMakesAStripeInvoiceCarryingTheLinkMetadata(): void
    {
        $this->company->set(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value, true);

        $params = $this->createLink();

        $this->assertTrue($params['invoice_creation']['enabled']);
        $this->assertSame($params['metadata'], $params['invoice_creation']['invoice_data']['metadata']);
        $this->assertArrayHasKey('invoice_id', $params['invoice_creation']['invoice_data']['metadata']);
    }

    private function createLink(): array
    {
        $this->stripe->getPaymentLinks()->queueResponse('create', PaymentLink::constructFrom([
            'id' => 'plink_receipt',
            'url' => 'https://buy.stripe.com/plink_receipt',
            'active' => true,
        ]));

        new StripePaymentLinkService($this->kanvasApp, $this->company, $this->stripe)
            ->generatePaymentLinkFromInvoice($this->importTestInvoice(120.0));

        return $this->stripe->getPaymentLinks()->getCalls('create')[0]['params'];
    }
}
