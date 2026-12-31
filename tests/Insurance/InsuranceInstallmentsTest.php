<?php

declare(strict_types=1);

namespace Tests\Insurance;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\UniversalSeguros\Providers\UniversalSegurosProvider;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Insurance\Actions\RecordInsuranceStatusAction;
use Kanvas\Insurance\Enums\InsuranceCustomFieldEnum;
use Kanvas\Insurance\Enums\InsuranceInstallmentStatusEnum;
use Kanvas\Insurance\Enums\InsuranceOrderStatusEnum;
use Kanvas\Insurance\Enums\InsuranceStatusEnum;
use Kanvas\Insurance\Models\InsuranceInstallment;
use Kanvas\Insurance\Notifications\InsuranceInstallmentReminderNotification;
use Kanvas\Insurance\Notifications\InsuranceInstallmentUnreportedNotification;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderStatus;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Contracts\PaymentProcessorInterface;
use Kanvas\Souk\Payments\Contracts\ThreeDSProcessorInterface;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Users\Models\Users;
use Mockery;
use RuntimeException;
use Tests\Concerns\CreatesOtherApp;
use Tests\Insurance\Concerns\SeedsInsuranceOrderPipeline;
use Tests\Insurance\Fakes\FakeUniversalServer;
use Tests\TestCase;

final class InsuranceInstallmentsTest extends TestCase
{
    use CreatesOtherApp;
    use DatabaseTransactions;
    use SeedsInsuranceOrderPipeline;

    protected $connectionsToTransact = [null, 'commerce', 'insurance', 'crm', 'ecosystem', 'social', 'workflow'];

    private const float AMOUNT = 1250.50;

    private const string START = '2026-10-23';

    private Apps $kanvasApp;

    private Users $kanvasUser;

    private OrderTypes $orderType;

    private FakeUniversalServer $universal;

    private array $charges = [];

    private array $refunds = [];

    private bool $challengeFirst = false;

    private bool $declineNext = false;

    private bool $azulDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->kanvasUser = auth()->user();
        $this->orderType = $this->seedInsuranceOrderPipeline();

        $server = $this->universal = new FakeUniversalServer();
        $this->app->bind(
            'insurance_provider.' . UniversalSegurosProvider::NAME,
            fn ($app, array $params): UniversalSegurosProvider => new UniversalSegurosProvider(
                app: $params['app'],
                company: $params['company'],
                service: $server,
            )
        );
        $this->fakeAzul();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testAMonthlyPolicyGetsElevenMoreInstallmentsFromThePolicyStart(): void
    {
        $order = $this->emittedOrder('monthly');

        new RecordInsuranceStatusAction($order, InsuranceStatusEnum::POLICY_ACTIVE)->execute();

        $installments = $this->installments($order);
        $this->assertSame(range(2, 12), $installments->pluck('number')->all());
        $this->assertSame([12], $installments->pluck('total_installments')->unique()->values()->all());
        $this->assertSame(
            collect(range(1, 11))->map(fn (int $n): string => Carbon::parse(self::START)->addMonthsNoOverflow($n)->toDateString())->all(),
            $installments->map(fn (InsuranceInstallment $row): string => $row->due_date->toDateString())->all()
        );
        $this->assertSame([self::AMOUNT], $installments->pluck('amount')->unique()->values()->all());
        $this->assertSame(['pending'], $installments->pluck('status')->unique()->values()->all());
        $this->assertSame('DOP', $installments->first()->currency);
    }

    public function testAFourPaymentPolicyGetsThreeMoreInstallmentsOneMonthApart(): void
    {
        $order = $this->emittedOrder('four_monthly');

        new RecordInsuranceStatusAction($order, InsuranceStatusEnum::POLICY_ACTIVE)->execute();

        $installments = $this->installments($order);
        $this->assertSame([2, 3, 4], $installments->pluck('number')->all());
        $this->assertSame(
            ['2026-11-23', '2026-12-23', '2027-01-23'],
            $installments->map(fn (InsuranceInstallment $row): string => $row->due_date->toDateString())->all()
        );
    }

    public function testAnAnnualPolicyHasNoScheduleAndRepeatingActivationNeverDuplicatesOne(): void
    {
        $annual = $this->emittedOrder('annual');
        $untermed = $this->emittedOrder(null);
        $monthly = $this->emittedOrder('monthly');

        foreach ([$annual, $untermed, $monthly, $monthly] as $order) {
            new RecordInsuranceStatusAction($order, InsuranceStatusEnum::POLICY_ACTIVE)->execute();
        }

        $this->assertCount(0, $this->installments($annual));
        $this->assertCount(0, $this->installments($untermed));
        $this->assertCount(11, $this->installments($monthly));
    }

    public function testRemindersGoOutFiveDaysBeforeOnTheDueDateAndThreeDaysAfterExactlyOnce(): void
    {
        $today = Carbon::parse('2026-11-10');
        $order = $this->scheduledOrder();
        [$before, $due, $after, $unrelated, $paid] = $this->installments($order)->take(5)->values()->all();
        $before->update(['due_date' => $today->copy()->addDays(5)->toDateString()]);
        $due->update(['due_date' => $today->toDateString()]);
        $after->update(['due_date' => $today->copy()->subDays(3)->toDateString()]);
        $unrelated->update(['due_date' => $today->copy()->addDays(4)->toDateString()]);
        $paid->update(['due_date' => $today->toDateString(), 'status' => InsuranceInstallmentStatusEnum::PAID->value]);
        Notification::fake();

        $this->runReminders($today);

        $sent = Notification::sent($order->user, InsuranceInstallmentReminderNotification::class);
        $this->assertSame(
            [[$before->number, 5], [$due->number, 0], [$after->number, -3]],
            $sent->map(fn (InsuranceInstallmentReminderNotification $n): array => [$n->data['installmentNumber'], $n->daysUntilDue])->all()
        );
        Notification::assertSentTo(
            $order->user,
            InsuranceInstallmentReminderNotification::class,
            fn (InsuranceInstallmentReminderNotification $n): bool => $n->daysUntilDue === 0
                && $n->channels() === ['mail', 'push', 'database']
                && str_contains($n->getEmailContent(), 'vence hoy')
                && str_contains($n->getEmailContent(), '1250.50')
                && ! str_contains($n->getEmailContent(), '{%')
        );

        $this->runReminders($today);
        $this->assertCount(3, Notification::sent($order->user, InsuranceInstallmentReminderNotification::class));

        $this->runReminders($today->copy()->addDay());
        $this->assertCount(3, Notification::sent($order->user, InsuranceInstallmentReminderNotification::class));
        $this->assertSame(
            [$due->due_date->toDateString() . ':0'],
            $due->fresh()->reminders_sent
        );
    }

    public function testNoRemindersForAnOrderWhosePolicyIsNoLongerActive(): void
    {
        $order = $this->scheduledOrder();
        $this->installments($order)->first()->update(['due_date' => '2026-11-10']);
        $order->update(['order_status_id' => $this->pipelineStatus(InsuranceOrderStatusEnum::CANCELLED)->getId()]);
        Notification::fake();

        $this->runReminders(Carbon::parse('2026-11-10'));

        Notification::assertNothingSent();
    }

    public function testPayingTheNextInstallmentChargesASaleAndReportsItWithTheExactAmountAndAuthorization(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $method = $this->cardFor($this->kanvasUser);

        $response = $this->pay($second, $method);

        $this->assertTrue($response->json('data.payInsuranceInstallment.success'), json_encode($response->json()));
        $this->assertSame('paid', $response->json('data.payInsuranceInstallment.status'));
        $this->assertCount(1, $this->charges);
        $this->assertFalse($this->charges[0]['use_hold']);
        $this->assertEqualsWithDelta(self::AMOUNT, $this->charges[0]['amount'], 0.001);

        $this->assertCount(1, $this->universal->invoices);
        $invoice = $this->universal->invoices[0];
        $this->assertEqualsWithDelta(self::AMOUNT, $invoice['amount'], 0.001);
        $this->assertSame(FakeUniversalServer::POLICY, $invoice['noPoliza']);
        $this->assertSame('AUTH-1', $invoice['authorizationCode']);
        $this->assertSame('2026-12-18T14:30:00.000Z', $invoice['dateTime']);

        $second = $second->fresh();
        $this->assertSame(InsuranceInstallmentStatusEnum::PAID->value, $second->status);
        $this->assertNotNull($second->paid_at);
        $this->assertNotNull($second->reported_at);
        $this->assertSame(PaymentStatusEnum::PAID->value, $second->payment->status);
        $this->assertSame(Order::class, $second->payment->payable_type);
        $this->assertSame([], $this->refunds);

        $listed = $this->installmentList($order)->json('data.insuranceInstallments');
        $this->assertSame(['PAID', 'PENDING'], [$listed[0]['status'], $listed[1]['status']]);
        $this->assertSame(2, $listed[0]['number']);

        $repeat = $this->pay($second, $method);
        $this->assertStringContainsString('already paid', (string) $repeat->json('errors.0.message'));
        $this->assertCount(1, $this->universal->invoices);
    }

    public function testAnInstallmentCannotBePaidOutOfOrder(): void
    {
        $order = $this->scheduledOrder();
        $third = $this->installments($order)->get(1);

        $response = $this->pay($third, $this->cardFor($this->kanvasUser));

        $this->assertStringContainsString('Earlier installments must be paid first', (string) $response->json('errors.0.message'));
        $this->assertCount(0, $this->charges);
        $this->assertSame([], $this->universal->invoices);
        $this->assertSame(0, Payments::query()->where('payable_id', $order->getId())->count());
    }

    public function testTheAmountMustMatchTheInstallment(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();

        $response = $this->pay($second, $this->cardFor($this->kanvasUser), amount: '10.00');

        $this->assertStringContainsString('does not match', (string) $response->json('errors.0.message'));
        $this->assertCount(0, $this->charges);

        $order->update(['total_net_amount' => self::AMOUNT + 5]);
        $drifted = $this->pay($second, $this->cardFor($this->kanvasUser));
        $this->assertStringContainsString('cannot be charged right now', (string) $drifted->json('errors.0.message'));
        $this->assertCount(0, $this->charges);
    }

    public function testAnInsurerFailureKeepsTheMoneyFlagsTheInstallmentAndEmailsTheCompanyOwner(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $this->universal->refuseInvoicing = true;
        Notification::fake();

        $response = $this->pay($second, $this->cardFor($this->kanvasUser));

        $this->assertTrue($response->json('data.payInsuranceInstallment.success'), json_encode($response->json()));
        $second = $second->fresh();
        $this->assertSame(InsuranceInstallmentStatusEnum::PAID_UNREPORTED->value, $second->status);
        $this->assertNull($second->reported_at);
        $this->assertNotEmpty($second->report_error);
        $this->assertNotNull($second->paid_at);
        $this->assertSame(PaymentStatusEnum::PAID->value, $second->payment->status);
        $this->assertSame([], $this->refunds);

        Notification::assertSentTo(
            $order->company->user,
            InsuranceInstallmentUnreportedNotification::class,
            fn (InsuranceInstallmentUnreportedNotification $n): bool => $n->channels() === ['mail']
                && $n->data['authorizationCode'] === 'AUTH-1'
                && $n->data['policyNumber'] === FakeUniversalServer::POLICY
                && str_contains($n->getEmailContent(), 'AUTH-1')
        );

        $listed = $this->installmentList($order)->json('data.insuranceInstallments');
        $this->assertSame('PAID', $listed[0]['status']);

        $next = $this->pay($this->installments($order)->get(1), $this->cardFor($this->kanvasUser));
        $this->assertTrue($next->json('data.payInsuranceInstallment.success'));
    }

    public function testAChallengedCardReusesTheSamePaymentAndIsReportedOnFinalize(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $method = $this->cardFor($this->kanvasUser);
        $this->challengeFirst = true;

        $started = $this->pay($second, $method);
        $this->assertSame('waiting_device_data', $started->json('data.payInsuranceInstallment.status'));
        $this->assertSame([], $this->universal->invoices);
        $this->assertSame(InsuranceInstallmentStatusEnum::PENDING->value, $second->fresh()->status);

        $again = $this->pay($second, $method);
        $this->assertSame(
            $started->json('data.payInsuranceInstallment.data.payment_id'),
            $again->json('data.payInsuranceInstallment.data.payment_id')
        );
        $this->assertSame(1, Payments::query()->where('payable_id', $order->getId())->count());

        $finalized = $this->graphQL(
            'mutation($id: ID!) { finalizeInsuranceInstallmentPayment(installment_id: $id) { success status } }',
            ['id' => $second->getId()]
        );

        $this->assertSame('paid', $finalized->json('data.finalizeInsuranceInstallmentPayment.status'), json_encode($finalized->json()));
        $this->assertCount(1, $this->universal->invoices);
        $this->assertNotNull($second->fresh()->reported_at);

        $this->graphQL(
            'mutation($id: ID!) { finalizeInsuranceInstallmentPayment(installment_id: $id) { success status } }',
            ['id' => $second->getId()]
        );
        $this->assertCount(1, $this->universal->invoices);
    }

    public function testADeclinedSaleLeavesTheInstallmentPendingAndTheNextAttemptOpensANewPayment(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $method = $this->cardFor($this->kanvasUser);
        $this->declineNext = true;

        $declined = $this->pay($second, $method);

        $this->assertFalse($declined->json('data.payInsuranceInstallment.success'));
        $this->assertSame('failed', $declined->json('data.payInsuranceInstallment.status'));
        $this->assertSame(InsuranceInstallmentStatusEnum::PENDING->value, $second->fresh()->status);
        $this->assertNull($second->fresh()->paid_at);
        $this->assertSame(PaymentStatusEnum::FAILED->value, $second->fresh()->payment->status);
        $this->assertSame([], $this->universal->invoices);
        $this->assertSame([], $this->refunds);
        $failedPaymentId = $second->fresh()->payments_id;

        $retry = $this->pay($second, $method);

        $this->assertTrue($retry->json('data.payInsuranceInstallment.success'), json_encode($retry->json()));
        $this->assertSame('paid', $retry->json('data.payInsuranceInstallment.status'));
        $this->assertNotSame($failedPaymentId, $second->fresh()->payments_id);
        $this->assertSame(2, Payments::query()->where('payable_id', $order->getId())->count());
        $this->assertCount(1, $this->universal->invoices);
        $this->assertSame('AUTH-2', $this->universal->invoices[0]['authorizationCode']);
    }

    public function testAnAzulOutageIsAFailedAttemptAndTheSamePaymentIsRetried(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $method = $this->cardFor($this->kanvasUser);
        $this->azulDown = true;

        $failed = $this->pay($second, $method);

        $this->assertFalse($failed->json('data.payInsuranceInstallment.success'));
        $this->assertSame('failed', $failed->json('data.payInsuranceInstallment.status'));
        $this->assertSame('Azul did not answer', $failed->json('data.payInsuranceInstallment.message'));
        $this->assertSame(InsuranceInstallmentStatusEnum::PENDING->value, $second->fresh()->status);
        $this->assertSame(PaymentStatusEnum::PENDING->value, $second->fresh()->payment->status);
        $this->assertSame([], $this->charges);
        $this->assertSame([], $this->universal->invoices);
        $pendingPaymentId = $second->fresh()->payments_id;

        $retry = $this->pay($second, $method);

        $this->assertSame('paid', $retry->json('data.payInsuranceInstallment.status'), json_encode($retry->json()));
        $this->assertSame($pendingPaymentId, $second->fresh()->payments_id);
        $this->assertSame(1, Payments::query()->where('payable_id', $order->getId())->count());
        $this->assertCount(1, $this->universal->invoices);
    }

    public function testTheDailyCommandSettlesAPaidChargeWhoseResponseNeverReachedUs(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $second->update(['payments_id' => $this->paidPayment($order)->getId()]);

        $this->runReminders(Carbon::parse('2026-11-01'));

        $second = $second->fresh();
        $this->assertSame(InsuranceInstallmentStatusEnum::PAID->value, $second->status);
        $this->assertNotNull($second->reported_at);
        $this->assertSame('AUTH-9', $this->universal->invoices[0]['authorizationCode']);
    }

    public function testAPendingInstallmentWhosePaymentIsAlreadyPaidIsSettledAndNeverChargedAgain(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $second->update(['payments_id' => $this->paidPayment($order)->getId()]);

        $response = $this->pay($second, $this->cardFor($this->kanvasUser));

        $this->assertSame('paid', $response->json('data.payInsuranceInstallment.status'), json_encode($response->json()));
        $this->assertSame([], $this->charges);
        $this->assertSame(1, Payments::query()->where('payable_id', $order->getId())->count());
        $this->assertSame(InsuranceInstallmentStatusEnum::PAID->value, $second->fresh()->status);
        $this->assertCount(1, $this->universal->invoices);
        $this->assertSame('AUTH-9', $this->universal->invoices[0]['authorizationCode']);
    }

    public function testASecondChargeAttemptIsRefusedWhileOneIsInProgress(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $method = $this->cardFor($this->kanvasUser);
        $inProgress = Cache::lock('insurance:installment:' . $second->getId() . ':charge', 30);
        $this->assertTrue($inProgress->get());

        try {
            $response = $this->pay($second, $method);
        } finally {
            $inProgress->release();
        }

        $this->assertStringContainsString('already being processed', (string) $response->json('errors.0.message'));
        $this->assertSame([], $this->charges);
        $this->assertSame(0, Payments::query()->where('payable_id', $order->getId())->count());

        $retry = $this->pay($second, $method);
        $this->assertSame('paid', $retry->json('data.payInsuranceInstallment.status'), json_encode($retry->json()));
        $this->assertCount(1, $this->charges);
    }

    public function testTheDailyCommandFlagsAReportThatWasInterruptedInsteadOfSendingItAgain(): void
    {
        $order = $this->scheduledOrder();
        [$interrupted, $inFlight] = $this->installments($order)->take(2)->values()->all();
        $claimed = [
            'status' => InsuranceInstallmentStatusEnum::PAID->value,
            'payments_id' => $this->paidPayment($order)->getId(),
        ];
        $interrupted->update([...$claimed, 'paid_at' => now()->subHours(2)]);
        $inFlight->update([...$claimed, 'paid_at' => now()]);
        Notification::fake();

        $this->runReminders(Carbon::parse('2026-11-01'));
        $this->runReminders(Carbon::parse('2026-11-01'));

        $interrupted = $interrupted->fresh();
        $this->assertSame(InsuranceInstallmentStatusEnum::PAID_UNREPORTED->value, $interrupted->status);
        $this->assertStringContainsString('interrupted', $interrupted->report_error);
        $this->assertNull($interrupted->reported_at);
        $this->assertSame(InsuranceInstallmentStatusEnum::PAID->value, $inFlight->fresh()->status);
        $this->assertSame([], $this->universal->invoices);
        Notification::assertSentToTimes($order->company->user, InsuranceInstallmentUnreportedNotification::class, 1);
    }

    public function testAnOrderTypeWhoseAppIsGoneIsSkippedByTheDailyCommand(): void
    {
        // Marking the real app deleted would leave "not found" in the Apps model cache after the rollback.
        $goneAppId = (int) Apps::query()->max('id') + 1000;
        OrderTypes::query()->insert([
            'apps_id' => $goneAppId,
            'companies_id' => 0,
            'name' => $this->orderType->name,
            'created_at' => now(),
        ]);

        $exitCode = Artisan::call('kanvas:insurance-send-installment-reminders', [
            '--app' => $goneAppId,
            '--date' => '2026-11-23',
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertSame('', trim(Artisan::output()));
    }

    public function testOnlyTheOrderOwnerInTheSameAppSeesOrPaysInstallments(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();
        $method = $this->cardFor($this->kanvasUser);

        $order->update(['users_id' => Users::factory()->create()->getId()]);

        $list = $this->installmentList($order);
        $this->assertStringContainsString('Order not found', (string) $list->json('errors.0.message'));
        $this->assertNull($list->json('data.insuranceInstallments'));

        $pay = $this->pay($second, $method);
        $this->assertStringContainsString('Installment not found', (string) $pay->json('errors.0.message'));

        $order->update(['users_id' => $this->kanvasUser->getId()]);
        $otherApp = $this->otherApp();
        $second->update(['apps_id' => $otherApp->getId()]);

        $crossApp = $this->pay($second, $method);
        $this->assertStringContainsString('Installment not found', (string) $crossApp->json('errors.0.message'));
        $this->assertCount(10, $this->installmentList($order)->json('data.insuranceInstallments'));
        $this->assertCount(0, $this->charges);
    }

    public function testAPaymentMethodOfAnotherUserIsRefused(): void
    {
        $order = $this->scheduledOrder();
        $second = $this->installments($order)->first();

        $response = $this->pay($second, $this->cardFor(Users::factory()->create()));

        $this->assertStringContainsString('Payment method not found', (string) $response->json('errors.0.message'));
        $this->assertCount(0, $this->charges);
    }

    private function emittedOrder(?string $term): Order
    {
        $people = People::factory()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->kanvasUser->getCurrentCompany()->getId(),
            'users_id' => $this->kanvasUser->getId(),
        ]);
        $data = ['start_at' => self::START, 'end_at' => '2027-10-23'];

        if ($term !== null) {
            $data['payment_term'] = $term;
        }

        $order = Order::withoutEvents(fn () => Order::factory()
            ->withCompanyId($this->kanvasUser->getCurrentCompany()->getId())
            ->withUserId($this->kanvasUser->getId())
            ->withPeopleId($people->getId())
            ->completed()
            ->create([
                'uuid' => (string) Str::uuid(),
                'order_types_id' => $this->orderType->getId(),
                'order_status_id' => $this->pipelineStatus(InsuranceOrderStatusEnum::EMITTED)->getId(),
                'total_net_amount' => self::AMOUNT,
                'total_gross_amount' => self::AMOUNT,
                'currency' => 'DOP',
                'metadata' => ['data' => $data],
            ]));

        $order->set(InsuranceCustomFieldEnum::PROVIDER->value, UniversalSegurosProvider::NAME);
        $order->set(InsuranceCustomFieldEnum::QUOTE_NUMBER->value, '355898');
        $order->set(InsuranceCustomFieldEnum::POLICY_NUMBER->value, FakeUniversalServer::POLICY);
        $order->set(InsuranceCustomFieldEnum::TAX->value, '190.50');

        return $order->fresh();
    }

    private function paidPayment(Order $order): Payments
    {
        return $order->payments()->create([
            'amount' => self::AMOUNT,
            'payment_date' => '2026-12-18',
            'concept' => 'x',
            'idempotency_key' => (string) Str::uuid(),
            'users_id' => $this->kanvasUser->getId(),
            'companies_id' => $order->companies_id,
            'status' => PaymentStatusEnum::PAID->value,
            'authorization_code' => 'AUTH-9',
            'metadata' => ['data' => ['datetime' => '20261218103000']],
        ]);
    }

    private function scheduledOrder(): Order
    {
        $order = $this->emittedOrder('monthly');
        new RecordInsuranceStatusAction($order, InsuranceStatusEnum::POLICY_ACTIVE)->execute();

        return $order->fresh();
    }

    private function pipelineStatus(InsuranceOrderStatusEnum $status): OrderStatus
    {
        return OrderStatus::query()
            ->where('order_types_id', $this->orderType->getId())
            ->where('slug', $status->value)
            ->firstOrFail();
    }

    private function installments(Order $order)
    {
        return InsuranceInstallment::query()->where('orders_id', $order->getId())->orderBy('number')->get();
    }

    private function runReminders(Carbon $date): void
    {
        Artisan::call('kanvas:insurance-send-installment-reminders', [
            '--app' => $this->kanvasApp->getId(),
            '--date' => $date->toDateString(),
        ]);
    }

    private function cardFor(Users $user): PaymentMethods
    {
        return PaymentMethods::query()->create([
            'users_id' => $user->getId(),
            'companies_groups_id' => 0,
            'apps_id' => $this->kanvasApp->getId(),
            'payment_methods_id' => 0,
            'payment_ending_numbers' => '1111',
            'payment_methods_brand' => 'visa',
            'expiration_date' => '2030-12',
            'processor' => 'azul',
            'is_default' => false,
        ]);
    }

    private function pay(InsuranceInstallment $installment, PaymentMethods $method, ?string $amount = null)
    {
        return $this->graphQL(
            'mutation($id: ID!, $method: ID!, $amount: Money) {
                payInsuranceInstallment(installment_id: $id, payment_methods_id: $method, amount: $amount) {
                    success message status data
                }
            }',
            ['id' => $installment->getId(), 'method' => $method->getId(), 'amount' => $amount]
        );
    }

    private function installmentList(Order $order)
    {
        return $this->graphQL(
            'query($id: ID!) {
                insuranceInstallments(order_id: $id) { id number total_installments amount currency due_date status paid_at }
            }',
            ['id' => $order->getId()]
        );
    }

    private function fakeAzul(): void
    {
        $processor = Mockery::mock(ThreeDSProcessorInterface::class, PaymentProcessorInterface::class);
        $processor->shouldReceive('startChallenge')->andReturnUsing(
            function (Payments $payment, Order $order, array $context): ThreeDSResult {
                if ($this->azulDown) {
                    $this->azulDown = false;

                    throw new RuntimeException('Azul did not answer');
                }

                $this->charges[] = ['amount' => $order->getTotalDueAmount(), 'use_hold' => $context['use_hold']];

                if ($this->declineNext) {
                    $this->declineNext = false;
                    $payment->update(['status' => PaymentStatusEnum::FAILED->value]);

                    return new ThreeDSResult(false, 'DECLINADA', PaymentStatusEnum::FAILED->value);
                }

                if ($this->challengeFirst) {
                    $payment->update(['status' => PaymentStatusEnum::WAITING_DEVICE_DATA->value, 'payment_intent_id' => 'AZ-1']);

                    return new ThreeDSResult(true, 'method', PaymentStatusEnum::WAITING_DEVICE_DATA->value);
                }

                return $this->approve($payment);
            }
        );
        $processor->shouldReceive('finalizeChallenge')->andReturnUsing(
            fn (Payments $payment): ThreeDSResult => $this->approve($payment)
        );
        $processor->shouldReceive('refund')->andReturnUsing(function (): void {
            $this->refunds[] = true;
        });
        $processor->shouldReceive('void')->andReturnUsing(function (): void {
            $this->refunds[] = true;
        });

        $this->app->bind('payment_processor.azul', fn () => $processor);
    }

    private function approve(Payments $payment): ThreeDSResult
    {
        $payment->payment_intent_id = 'AZ-' . $payment->getId();
        $payment->authorization_code = 'AUTH-' . (count($this->charges));
        $payment->number = 'T-' . $payment->getId();
        $payment->markAsPaid(['data' => [
            'iso_code' => '00',
            'response_code' => 'ISO8583',
            'response_message' => 'APROBADA',
            'datetime' => '20261218103000',
            'rrn' => '123456789012',
            'lot_number' => '1',
        ]]);

        return new ThreeDSResult(true, 'APROBADA', PaymentStatusEnum::PAID->value);
    }
}
