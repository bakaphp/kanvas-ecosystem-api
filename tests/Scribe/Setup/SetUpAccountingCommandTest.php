<?php

declare(strict_types=1);

namespace Tests\Scribe\Setup;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Enums\ScribeInboxEnum;
use Kanvas\Connectors\Mailgun\Services\AccountingInboxService;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\Scribe\ScribeTestCase;
use Tests\Scribe\Setup\Concerns\UsesFreshAccountingCompany;

final class SetUpAccountingCommandTest extends ScribeTestCase
{
    use UsesFreshAccountingCompany;

    protected array $connectionsToTransact = [
        'mysql',
        'ecosystem',
        'accounting',
        'intelligence',
        'crm',
        'workflow',
        'action_engine',
    ];

    protected function afterScribeSetUp(): void
    {
        config()->set('services.mailgun.domain', 'mg.kanvas.test');
        config()->set('services.mailgun.accounting_inbox_domain', null);
    }

    public function test_the_setup_alone_creates_the_accounting_inbox_and_no_po_mailbox(): void
    {
        $company = $this->freshCompany();

        $this->artisan('kanvas-scribe:setup-accounting', $this->arguments($company))
            ->doesntExpectOutputToContain('Customer PO')
            ->assertSuccessful();

        $this->assertNotNull($this->inbox($company, ScribeInboxEnum::ACCOUNTING));
        $this->assertNull($this->inbox($company, ScribeInboxEnum::CUSTOMER_PO));
    }

    public function test_customer_po_adds_the_second_mailbox_owned_by_the_approver(): void
    {
        $company = $this->freshCompany();

        $this->artisan('kanvas-scribe:setup-accounting', [...$this->arguments($company), '--customer-po' => true])
            ->expectsOutputToContain('Customer PO mailbox orders-')
            ->expectsOutputToContain('Customer PO intake:')
            ->assertSuccessful();

        $accounting = $this->inbox($company, ScribeInboxEnum::ACCOUNTING);
        $orders = $this->inbox($company, ScribeInboxEnum::CUSTOMER_PO);

        $this->assertNotNull($orders);
        $this->assertNotSame($accounting->getId(), $orders->getId());
        $this->assertSame(static::$cachedUser->getId(), (int) $orders->users_id);
        $this->assertMatchesRegularExpression(
            '/^orders-[a-z0-9-]+@mg\.kanvas\.test$/',
            (string) AccountingInboxService::addressOn($orders)
        );
    }

    public function test_check_with_customer_po_prints_its_readiness_and_creates_nothing(): void
    {
        $company = $this->freshCompany();

        $this->artisan(
            'kanvas-scribe:setup-accounting',
            [...$this->arguments($company), '--customer-po' => true, '--check' => true]
        )
            ->expectsOutputToContain('Customer PO intake:')
            ->assertSuccessful();

        $this->assertNull($this->inbox($company, ScribeInboxEnum::ACCOUNTING));
        $this->assertNull($this->inbox($company, ScribeInboxEnum::CUSTOMER_PO));
    }

    /**
     * @return array{app_id: int, company_id: int, --approver: int}
     */
    private function arguments(Companies $company): array
    {
        return [
            'app_id' => $this->kanvasApp->getId(),
            'company_id' => $company->getId(),
            '--approver' => static::$cachedUser->getId(),
        ];
    }

    private function inbox(Companies $company, ScribeInboxEnum $inbox): ?ReceiverWebhook
    {
        return new AccountingInboxService()->receiverFor($this->kanvasApp, $company, $inbox);
    }
}
