<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Setup\Onboarding;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Onboarding\Contracts\OnboardingSetupHookInterface;
use Kanvas\Companies\Onboarding\Models\CompanyOnboarding;
use Kanvas\Scribe\SalesOrders\Intake\Actions\SetupCustomerPoIntakeAction;
use Kanvas\Scribe\Setup\Actions\SyncAccountingSetupPlanAction;
use Kanvas\Users\Models\Users;

/**
 * `config.setup: "customer_po"` on the customer purchase orders card. The admin who completes onboarding owns the
 * PO mailbox (the one told about every PO); the ERP is the one the company has connected. A company with no ERP
 * still gets its mailbox, and the card's ERP step stays open. A mailbox whose Mailgun route could not be made yet
 * is not a failure here, as for the accounting inbox: its readiness step stays open and says why.
 */
final class CustomerPoOnboardingSetupHook implements OnboardingSetupHookInterface
{
    public const string KEY = 'customer_po';

    public function run(Apps $app, Companies $company, Users $user): ?string
    {
        $state = new SetupCustomerPoIntakeAction($app, $company, $user)->execute();

        return $state['inbox'] !== null ? null : 'Customer PO inbox not created: ' . $state['inbox_error'];
    }

    public function syncSetupPlan(CompanyOnboarding $row): int
    {
        return new SyncAccountingSetupPlanAction($row, setup: self::KEY)->execute();
    }
}
