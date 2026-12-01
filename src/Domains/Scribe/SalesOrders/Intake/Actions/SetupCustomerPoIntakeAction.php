<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Mailgun\Actions\EnsureAccountingInboxAction;
use Kanvas\Connectors\Mailgun\Enums\ScribeInboxEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Turns the customer PO intake on for a seller: the PO mailbox (a second receiver on the accounting inbox job,
 * owned by the person who hears about every PO) and the ERP it prices and quotes through, the one given or else
 * the one the company has connected. Run by the onboarding card (CustomerPoOnboardingSetupHook) and safe to run
 * again: the mailbox and its route are reused, and no ERP found leaves the company's choice as it was.
 */
class SetupCustomerPoIntakeAction
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $seller,
        private readonly Users $owner,
        private readonly ?string $erp = null,
    ) {
    }

    /**
     * @return array{erp: ?string, inbox: ?array<string, mixed>, inbox_error: ?string}
     */
    public function execute(): array
    {
        if ($this->erp !== null && config('scribe.customer_po_erp_catalogs.' . $this->erp) === null) {
            throw new ValidationException("No PO intake is built for the ERP '{$this->erp}'.");
        }

        $erp = $this->erp ?? CustomerPoErpCatalogs::connectedKey($this->app, $this->seller);

        if ($erp !== null) {
            $this->seller->set(CustomerPoConfigurationEnum::ERP->value, $erp);
        }

        $inbox = null;

        try {
            $inbox = new EnsureAccountingInboxAction(
                $this->app,
                $this->seller,
                $this->owner,
                ScribeInboxEnum::CUSTOMER_PO,
            )->execute();
            $inboxError = $inbox['route_error'];
        } catch (Throwable $e) {
            report($e);
            $inboxError = $e->getMessage();
        }

        return [
            'erp' => CustomerPoErpCatalogs::keyFor($this->app, $this->seller),
            'inbox' => $inbox,
            'inbox_error' => $inboxError,
        ];
    }
}
