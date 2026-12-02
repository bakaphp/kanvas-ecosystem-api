<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Onboarding;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Onboarding\DataTransferObject\SectionConfig;
use Kanvas\Companies\Onboarding\Jobs\ProvisionOnboardingItemsJob;
use Kanvas\Companies\Onboarding\Models\CompanyOnboarding;
use Kanvas\Companies\Onboarding\Models\OnboardingSection;
use Kanvas\Companies\Onboarding\Services\OnboardingProvisioningItemsService;
use Kanvas\Companies\Onboarding\Services\OnboardingStateService;
use Kanvas\Connectors\Mailgun\Enums\ScribeInboxEnum;
use Kanvas\Connectors\Mailgun\Services\AccountingInboxService;
use Kanvas\Connectors\NetSuite\Handlers\NetSuiteHandler;
use Kanvas\NervousSystem\Plan\Actions\CreatePlanAction;
use Kanvas\NervousSystem\Plan\DataTransferObject\Plan as PlanData;
use Kanvas\NervousSystem\Plan\DataTransferObject\Task as TaskData;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\SetupCustomerPoIntakeAction;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoErpCatalogs;
use Kanvas\Scribe\Setup\Actions\SyncAccountingSetupPlanAction;
use Kanvas\Scribe\Setup\Onboarding\CustomerPoOnboardingSetupHook;
use Kanvas\Scribe\Setup\Services\AccountingReadinessService;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;

/**
 * Picking the customer purchase orders card sets the PO mailbox up as the run's last item, owned by the admin who
 * completes onboarding, and its setup tasks close on the card's own readiness keys, never the AP/AR ones.
 */
final class CustomerPoOnboardingSetupTest extends TestCase
{
    use DatabaseTransactions;
    use HasIntegrationCompany;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'accounting', 'workflow', 'crm', 'action_engine'];

    private string $prefix;
    private Apps $kanvasApp;
    private Users $user;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mailgun.domain', 'mg.kanvas.test');
        config()->set('services.mailgun.accounting_inbox_domain', null);
        $this->prefix = 'po' . substr(uniqid(), -6) . '_';
        $this->kanvasApp = app(Apps::class);
        $this->user = auth()->user();

        OnboardingSection::query()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'slug' => $this->prefix . 'pos',
            'label' => 'Customer purchase orders',
            'title' => 'Turn POs into orders',
            'description' => 'Description',
            'is_available' => true,
            'display_order' => 1,
            'is_active' => true,
            'config' => [
                'agents' => [],
                'modules' => [['slug' => $this->prefix . 'intake', 'name' => 'Intake', 'description' => 'x', 'requirements' => [$this->prefix . 'inbox']]],
                'requirements' => [[
                    'slug' => $this->prefix . 'inbox',
                    'label' => 'Inbox',
                    'options' => [['label' => 'Kanvas email', 'mode' => 'kanvas_provided', 'address_from' => 'customer_po_inbox']],
                ]],
                'capabilities' => [],
                'setup_steps' => [
                    ['title' => $this->prefix . 'Send POs to the orders address', 'readiness' => 'po_inbox'],
                    ['title' => $this->prefix . 'Connect your ERP', 'readiness' => 'po_erp'],
                    $this->prefix . 'Go live',
                ],
                'setup' => CustomerPoOnboardingSetupHook::KEY,
            ],
        ]);
    }

    public function test_the_po_mailbox_is_set_up_as_the_last_item_and_shown_on_the_card(): void
    {
        $company = $this->company();
        $row = $this->select($company);

        $items = new OnboardingProvisioningItemsService()->forRow($row);
        $this->assertSame('setup_customer_po', end($items)['slug']);
        $this->assertSame('Customer po setup', end($items)['name']);

        new ProvisionOnboardingItemsJob($this->kanvasApp, $company, $this->user)->handle();

        $row->refresh();
        $this->assertSame('ready', $row->dataGet('provisioning.setup_customer_po.status'), (string) $row->dataGet('provisioning.setup_customer_po.error'));

        $receiver = new AccountingInboxService()->receiverFor($this->kanvasApp, $company, ScribeInboxEnum::CUSTOMER_PO);
        $this->assertNotNull($receiver);
        $this->assertSame($this->user->getId(), (int) $receiver->users_id, 'The admin who completed onboarding owns the PO mailbox.');
        $this->assertNull(new AccountingInboxService()->receiverFor($this->kanvasApp, $company), 'No accounting inbox comes with the PO card.');

        $address = (string) array_column(new OnboardingStateService()->state($row)->requirements, null, 'slug')[$this->prefix . 'inbox']['inbound_address'];
        $this->assertStringStartsWith('orders-', $address);
        $this->assertStringEndsWith('@mg.kanvas.test', $address);
    }

    public function test_the_erp_step_closes_on_the_cards_own_readiness(): void
    {
        $company = $this->company();
        $row = $this->select($company);
        $plan = new CreatePlanAction(
            new PlanData(
                app: $this->kanvasApp,
                company: $company,
                title: 'Set up customer POs',
                planType: 'onboarding',
                user: $this->user,
                status: PlanStatusEnum::ACTIVE,
            ),
            [
                new TaskData(plan: null, title: $this->prefix . 'Connect your ERP', sequence: 1),
                new TaskData(plan: null, title: $this->prefix . 'Go live', sequence: 2),
            ],
        )->execute();
        $row->dataSet('setup_plan_id', $plan->getId());

        $sync = new SyncAccountingSetupPlanAction($row, setup: CustomerPoOnboardingSetupHook::KEY);
        $this->assertSame(0, $sync->execute());

        $company->set(CustomerPoConfigurationEnum::ERP->value, 'netsuite');
        $this->assertSame(1, $sync->execute());

        $statuses = $plan->tasks()->get()->mapWithKeys(fn ($task): array => [$task->title => $task->status instanceof TaskStatusEnum ? $task->status->value : $task->status]);
        $this->assertSame('done', $statuses[$this->prefix . 'Connect your ERP']);
        $this->assertNotSame('done', $statuses[$this->prefix . 'Go live']);
    }

    public function test_the_erp_is_the_one_the_company_has_connected_and_only_for_that_company(): void
    {
        $company = $this->company();
        $other = $this->company();
        $this->setIntegration(
            $this->kanvasApp,
            IntegrationsEnum::NETSUITE,
            NetSuiteHandler::class,
            $company,
            $this->user
        );

        $state = new SetupCustomerPoIntakeAction($this->kanvasApp, $company, $this->user)->execute();

        $this->assertSame('netsuite', $state['erp']);
        $this->assertSame('netsuite', CustomerPoErpCatalogs::keyFor($this->kanvasApp, $company));
        $this->assertNull(CustomerPoErpCatalogs::keyFor($this->kanvasApp, $other), 'One company\'s setup is not the app\'s.');
        $this->assertTrue(
            new AccountingReadinessService()->customerPoIntake($this->kanvasApp, $company)['po_erp']->isReady()
        );
    }

    public function test_the_shipped_card_validates(): void
    {
        $catalog = json_decode((string) file_get_contents(base_path('database/seeders/data/onboarding/global.json')), true);
        $section = array_column($catalog['sections'], null, 'slug')['customer_purchase_orders'];
        $config = SectionConfig::fromArray($section['config']);

        $this->assertSame(CustomerPoOnboardingSetupHook::KEY, $config->setup);
        $this->assertContains('customer_po_inbox', $section['config']['modules'][0]['requirements']);
        $this->assertSame('customer_po_inbox', $config->requirementBySlug('customer_po_inbox')['options'][0]['address_from']);
    }

    private function company(): Companies
    {
        $company = Companies::factory()->create([
            'users_id' => $this->user->getId(),
            'is_active' => 1,
            'country_code' => 'US',
            'name' => 'Onboarded ' . Str::random(8),
        ]);
        $company->associateApp($this->kanvasApp);

        return $company;
    }

    private function select(Companies $company): CompanyOnboarding
    {
        $row = new OnboardingStateService()->forCompany($this->kanvasApp, $company, $this->user);
        $row->dataSet('areas_selected', [['slug' => $this->prefix . 'pos']]);

        return $row;
    }
}
