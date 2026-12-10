<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Baka\Contracts\CompanyInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Support\PaymentFailureAccess;
use Kanvas\Users\Models\Users;
use Mockery;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Souk\Payments\Support\CreatesPayments;
use Tests\TestCase;

final class PaymentFailureSummaryTest extends TestCase
{
    use CreatesPayments;
    use DatabaseTransactions;

    private const string REFUSED = 'You are not allowed to see payment failures.';

    protected $connectionsToTransact = [null, 'commerce'];

    public function testSummaryCountsFailedPaymentsOncePerPaymentBySourceAndReason(): void
    {
        $declined = $this->createPayment();
        $declined->addLog(
            '3ds_authorize_declined',
            [],
            new PaymentFailure(code: 'PROCESSOR_DECLINED', processorResponseCode: '51')
        );
        $declined->addLog(
            'payment_authentication_error',
            [],
            new PaymentFailure(code: 'PROCESSOR_DECLINED', processorResponseCode: '51')
        );

        $blocked = $this->createPayment();
        $blocked->addLog('payment_card_velocity_blocked');

        $this->createPayment(status: PaymentStatusEnum::PAID);

        $summary = $this->graphQL('
            query {
                paymentFailureSummary(from: "2000-01-01", to: "2999-12-31") {
                    payments_failed
                    payments_paid
                    customers_tried
                    by_source { source count percentage }
                    by_step { step count percentage }
                    by_reason { source step reason count percentage }
                }
            }
        ')->assertSuccessful()->json('data.paymentFailureSummary');

        $this->assertGreaterThanOrEqual(2, $summary['payments_failed']);
        $this->assertGreaterThanOrEqual(1, $summary['payments_paid']);
        $reasons = collect($summary['by_reason'])->keyBy('reason');
        $this->assertGreaterThanOrEqual(1, $reasons['INSUFFICIENT_FUNDS']['count']);
        $this->assertSame('ISSUER', $reasons['INSUFFICIENT_FUNDS']['source']);
        $this->assertSame('AUTHORIZATION', $reasons['INSUFFICIENT_FUNDS']['step']);
        $this->assertGreaterThanOrEqual(1, $reasons['VELOCITY_LIMIT']['count']);
        $steps = collect($summary['by_step'])->keyBy('step');
        $this->assertGreaterThanOrEqual(2, $steps['AUTHORIZATION']['count']);
    }

    public function testSummaryGroupsByStepAndSkipsUnclassifiedFailures(): void
    {
        $notEnrolled = $this->createPayment();
        $notEnrolled->addLog(
            'payment_authentication_failed',
            ['three_ds' => ['veres_enrolled' => 'N']],
            new PaymentFailure(message: 'not enrolled')
        );
        $held = $this->createPayment();
        $held->addLog(
            '3ds_authorize_declined',
            ['three_ds' => ['decision_status' => 'AUTHORIZED_PENDING_REVIEW']],
            new PaymentFailure(code: 'PENDING_REVIEW')
        );
        $this->createPayment()->addLog('payment_error', [], new PaymentFailure(code: 'BRAND_NEW_CODE'));

        $summary = $this->graphQL('
            query {
                paymentFailureSummary(from: "2000-01-01", to: "2999-12-31", processor: "portal") {
                    by_source { source count }
                    by_step { step count }
                    by_reason { source step reason count }
                }
            }
        ')->assertSuccessful()->json('data.paymentFailureSummary');

        $steps = collect($summary['by_step'])->keyBy('step');
        $this->assertGreaterThanOrEqual(1, $steps['DIRECTORY']['count']);
        $this->assertGreaterThanOrEqual(1, $steps['RISK_DECISION']['count']);
        $sources = collect($summary['by_source'])->keyBy('source');
        $this->assertGreaterThanOrEqual(1, $sources['CARD_NETWORK']['count']);
        $this->assertGreaterThanOrEqual(1, $sources['RISK_RULES']['count']);
        $reasons = collect($summary['by_reason'])->keyBy('reason');
        $this->assertSame('CARD_NETWORK', $reasons['CARD_NOT_ENROLLED']['source']);
        $this->assertSame('DIRECTORY', $reasons['CARD_NOT_ENROLLED']['step']);
        $this->assertSame('HELD_FOR_REVIEW', $reasons['HELD_FOR_REVIEW']['reason']);
        $this->assertNull($reasons['UNCLASSIFIED']['step']);
        $this->assertNotContains(null, array_column($summary['by_step'], 'step'));
    }

    public function testLogExposesTheStepAndTheThreeDsDetailToAdmins(): void
    {
        $payment = $this->createPayment();
        $payment->addLog(
            '3ds_authorize_declined',
            ['three_ds' => [
                'veres_enrolled' => 'Y',
                'pares_status' => 'Y',
                'eci' => '05',
                'decision_status' => 'DECLINED',
                'decision_reason' => 'PROCESSOR_DECLINED',
                'processor_response_code' => '51',
            ]],
            new PaymentFailure(code: 'PROCESSOR_DECLINED', processorResponseCode: '51')
        );
        $payment->addLog('payment_card_velocity_blocked');

        $logs = $this->graphQL('
            query($id: Mixed) {
                payments(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        payment_logs {
                            event_type
                            failure_step
                            three_ds {
                                veres_enrolled directory_error_code directory_error_message pares_status
                                trans_status_reason authentication_result eci decision_status decision_reason
                                processor_response_code
                            }
                        }
                    }
                }
            }
        ', ['id' => $payment->id])->assertSuccessful()->json('data.payments.data.0.payment_logs');

        $logs = collect($logs)->keyBy('event_type');
        $this->assertSame('AUTHORIZATION', $logs['3ds_authorize_declined']['failure_step']);
        $this->assertSame('Y', $logs['3ds_authorize_declined']['three_ds']['veres_enrolled']);
        $this->assertSame('05', $logs['3ds_authorize_declined']['three_ds']['eci']);
        $this->assertSame('51', $logs['3ds_authorize_declined']['three_ds']['processor_response_code']);
        $this->assertNull($logs['3ds_authorize_declined']['three_ds']['trans_status_reason']);
        $this->assertSame('AUTHORIZATION', $logs['payment_card_velocity_blocked']['failure_step']);
        $this->assertNull($logs['payment_card_velocity_blocked']['three_ds']);
    }

    public function testPaymentLastFailureAndLogFieldsAreVisibleToAdmins(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_authorized');

        $response = $this->graphQL('
            query($id: Mixed) {
                payments(where: { column: ID, operator: EQ, value: $id }) {
                    data { id last_failure { failure_source failure_step failure_reason } }
                }
            }
        ', ['id' => $payment->id])->assertSuccessful();

        $failure = $response->json('data.payments.data.0.last_failure');
        $this->assertSame('PLATFORM', $failure['failure_source']);
        $this->assertSame('POST_AUTHORIZATION_ERROR', $failure['failure_reason']);
        $this->assertSame('CAPTURE', $failure['failure_step']);
    }

    public function testAFailureLastLoggedAtInitiationIsASetupFailureNotRecorded(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_initiated');

        $summary = $this->graphQL('
            query {
                paymentFailureSummary(from: "2000-01-01", to: "2999-12-31") {
                    by_reason { source step reason count }
                }
            }
        ')->assertSuccessful()->json('data.paymentFailureSummary');

        $reasons = collect($summary['by_reason'])->keyBy('reason');
        $this->assertGreaterThanOrEqual(1, $reasons['SETUP_NOT_RECORDED']['count']);
        $this->assertSame('UNKNOWN', $reasons['SETUP_NOT_RECORDED']['source']);
        $this->assertSame('SETUP', $reasons['SETUP_NOT_RECORDED']['step']);

        $failure = $this->graphQL('
            query($id: Mixed) {
                payments(where: { column: ID, operator: EQ, value: $id }) {
                    data { last_failure { failure_source failure_step failure_reason } }
                }
            }
        ', ['id' => $payment->id])->assertSuccessful()->json('data.payments.data.0.last_failure');

        $this->assertSame('SETUP_NOT_RECORDED', $failure['failure_reason']);
        $this->assertSame('SETUP', $failure['failure_step']);
    }

    public function testSummaryNeverCountsAnotherCompanysPayments(): void
    {
        $processor = 'leak-' . uniqid();
        $otherCompany = static::$cachedUser->getCurrentCompany()->getId() + 1000000;
        $this->createPayment($processor, companiesId: $otherCompany)
            ->addLog('payment_error', [], new PaymentFailure(code: 'X'));
        $this->createPayment($processor)->addLog('payment_error', [], new PaymentFailure(code: 'X'));

        $summary = $this->graphQL('
            query($processor: String) {
                paymentFailureSummary(from: "2000-01-01", to: "2999-12-31", processor: $processor) {
                    payments_total
                    payments_failed
                    customers_tried
                    by_source { source count }
                }
            }
        ', ['processor' => $processor])->assertSuccessful()->json('data.paymentFailureSummary');

        $this->assertSame(1, $summary['payments_total']);
        $this->assertSame(1, $summary['payments_failed']);
        $this->assertSame(1, $summary['customers_tried']);
        $this->assertSame([['source' => 'UNKNOWN', 'count' => 1]], $summary['by_source']);
    }

    public function testRefusedCallsReturnTheAuthorizationErrorShape(): void
    {
        $this->actingAsNonAdmin();

        $error = $this->graphQL('query { paymentFailureSummary(from: "2000-01-01", to: "2999-12-31") { payments_failed } }')
            ->json('errors.0');
        $this->assertSame(self::REFUSED, $error['message']);
        $this->assertSame(['paymentFailureSummary'], $error['path']);
    }

    public function testSummaryIsRefusedToNonAdmins(): void
    {
        $this->actingAsNonAdmin();

        $this->graphQL('
            query {
                paymentFailureSummary(from: "2000-01-01", to: "2999-12-31") { payments_failed }
            }
        ')->assertGraphQLErrorMessage(
            'You are not allowed to see payment failures.'
        );
    }

    public function testShoppersDoNotSeeFailureFields(): void
    {
        $payment = $this->createPayment();
        $payment->addLog(
            '3ds_authorize_declined',
            ['three_ds' => ['eci' => '05']],
            new PaymentFailure(code: 'PROCESSOR_DECLINED')
        );
        $this->actingAsNonAdmin();

        $response = $this->graphQL('
            query($id: Mixed) {
                payments(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        last_failure { failure_source failure_step three_ds { eci } }
                        payment_logs { failure_source failure_step failure_reason three_ds { eci } }
                    }
                }
            }
        ', ['id' => $payment->id])->assertSuccessful();

        $this->assertNull($response->json('data.payments.data.0.last_failure'));
        $this->assertNull($response->json('data.payments.data.0.payment_logs.0.failure_source'));
        $this->assertNull($response->json('data.payments.data.0.payment_logs.0.failure_step'));
        $this->assertNull($response->json('data.payments.data.0.payment_logs.0.failure_reason'));
        $this->assertNull($response->json('data.payments.data.0.payment_logs.0.three_ds'));
        $this->assertNull($response->json('data.payments.data.0.last_failure'));
    }

    public function testPaymentsAreFilteredByProcessor(): void
    {
        $portal = $this->createPayment('portal');
        $azul = $this->createPayment('azul');

        $ids = $this->paymentIds('where: { column: PROCESSOR, operator: EQ, value: "azul" }');

        $this->assertContains($azul->id, $ids);
        $this->assertNotContains($portal->id, $ids);
    }

    public function testPaymentsAreFilteredByTheLatestFailureSourceStepAndReason(): void
    {
        $notEnrolled = ['three_ds' => ['veres_enrolled' => 'N']];
        $insufficientFunds = new PaymentFailure(code: 'PROCESSOR_DECLINED', processorResponseCode: '51');
        $latestIsFunds = $this->createPayment();
        $latestIsFunds->addLog('payment_authentication_failed', $notEnrolled, new PaymentFailure(message: 'x'));
        $latestIsFunds->addLog('3ds_authorize_declined', [], $insufficientFunds);
        $latestIsNotEnrolled = $this->createPayment();
        $latestIsNotEnrolled->addLog('3ds_authorize_declined', [], $insufficientFunds);
        $latestIsNotEnrolled->addLog('payment_authentication_failed', $notEnrolled, new PaymentFailure(message: 'x'));
        $inferred = $this->createPayment();
        $inferred->addLog('payment_authorized');

        $bySource = $this->paymentIds('failure_source: CARD_NETWORK');
        $byStep = $this->paymentIds('failure_step: AUTHORIZATION');
        $byReason = $this->paymentIds('failure_reason: INSUFFICIENT_FUNDS');

        $this->assertContains($latestIsNotEnrolled->id, $bySource);
        $this->assertNotContains($latestIsFunds->id, $bySource);
        $this->assertContains($latestIsFunds->id, $byStep);
        $this->assertNotContains($latestIsNotEnrolled->id, $byStep);
        $this->assertContains($latestIsFunds->id, $byReason);
        $this->assertNotContains($latestIsNotEnrolled->id, $byReason);
        $this->assertNotContains($inferred->id, $this->paymentIds('failure_source: PLATFORM'));
    }

    public function testFailureFiltersCombineWithTheProcessorFilter(): void
    {
        $payment = $this->createPayment('portal');
        $payment->addLog('payment_card_velocity_blocked');

        $processor = 'failure_reason: VELOCITY_LIMIT, where: { column: PROCESSOR, operator: EQ, value: "%s" }';
        $matching = $this->paymentIds(sprintf($processor, 'portal'));
        $other = $this->paymentIds(sprintf($processor, 'azul'));

        $this->assertContains($payment->id, $matching);
        $this->assertNotContains($payment->id, $other);
    }

    private function paymentIds(string $arguments): array
    {
        $response = $this->graphQL(
            'query { payments(first: 200, ' . $arguments . ', orderBy: [{ column: ID, order: DESC }]) { data { id } } }'
        )->assertSuccessful();

        return array_map('intval', array_column($response->json('data.payments.data'), 'id'));
    }

    public function testACompanyOwnerWithoutTheAdminRoleSeesTheFailureData(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_card_velocity_blocked');
        $owner = Mockery::mock(auth()->user())->makePartial();
        $owner->shouldReceive('isAdmin')->andReturn(false);
        $this->assertTrue($owner->getCurrentCompany()->isOwner($owner));
        $this->actingAs($owner);

        $response = $this->graphQL('
            query($id: Mixed) {
                payments(where: { column: ID, operator: EQ, value: $id }, failure_reason: VELOCITY_LIMIT) {
                    data { id last_failure { failure_reason } payment_logs { failure_step three_ds { eci } } }
                }
            }
        ', ['id' => $payment->id])->assertSuccessful();
        $summary = $this->graphQL('
            query { paymentFailureSummary(from: "2000-01-01", to: "2999-12-31") { payments_failed } }
        ')->assertSuccessful();

        $this->assertSame('VELOCITY_LIMIT', $response->json('data.payments.data.0.last_failure.failure_reason'));
        $this->assertSame('AUTHORIZATION', $response->json('data.payments.data.0.payment_logs.0.failure_step'));
        $this->assertGreaterThanOrEqual(1, $summary->json('data.paymentFailureSummary.payments_failed'));
    }

    public function testAShopperGetsAnAuthorizationErrorOnEachFailureFilter(): void
    {
        $this->actingAsNonAdmin();

        foreach (['failure_source: ISSUER', 'failure_step: AUTHORIZATION', 'failure_reason: CARD_DECLINED'] as $filter) {
            $this->graphQL('query { payments(' . $filter . ') { data { id } } }')
                ->assertGraphQLErrorMessage(self::REFUSED);
        }

        $this->graphQL('query { payments(where: { column: PROCESSOR, operator: EQ, value: "portal" }) { data { id } } }')
            ->assertSuccessful();
    }

    public function testAnotherCompanysOwnerCannotSeeThisCompanysFailures(): void
    {
        $payment = $this->createPayment();
        $payment->addLog('payment_card_velocity_blocked');
        $merchant = static::$cachedUser->getCurrentCompany();
        $this->actingAs($this->registeredShopper());

        $summary = $this->graphQL('
            query { paymentFailureSummary(from: "2000-01-01", to: "2999-12-31") { payments_failed by_reason { reason } } }
        ')->assertSuccessful()->json('data.paymentFailureSummary');
        $ids = $this->paymentIds('failure_reason: VELOCITY_LIMIT');

        $this->assertSame(0, $summary['payments_failed']);
        $this->assertSame([], $summary['by_reason']);
        $this->assertNotContains($payment->id, $ids);
        $this->graphQL(
            'query { payments(failure_reason: VELOCITY_LIMIT) { data { id } } }',
            [],
            [],
            $this->shoppingAt($merchant)
        )->assertGraphQLErrorMessage(self::REFUSED);
    }

    public function testAShopperWhoOwnsTheirOwnCompanyGetsNullsOnTheirPaymentAtTheMerchant(): void
    {
        $shopper = $this->registeredShopper();
        $merchant = static::$cachedUser->getCurrentCompany();
        $this->assertTrue($shopper->getCurrentCompany()->isOwner($shopper));
        $this->assertTrue(PaymentFailureAccess::allows($shopper, $shopper->getCurrentCompany()));
        $this->assertFalse(PaymentFailureAccess::allows($shopper, $merchant));

        $order = $this->orderOf($shopper, $merchant);
        $payment = $this->createPayment(usersId: $shopper->getId(), payableId: $order->getId());
        $payment->addLog(
            '3ds_authorize_declined',
            ['three_ds' => ['eci' => '05']],
            new PaymentFailure(code: 'PROCESSOR_DECLINED', processorResponseCode: '51')
        );
        $fields = '{ failure_source failure_step failure_reason three_ds { eci } }';
        $query = 'query($id: Mixed) {
            orders(where: { column: ID, operator: EQ, value: $id }) {
                data {
                    payments { id last_failure ' . $fields . ' payment_logs ' . $fields . ' }
                    payment_logs ' . $fields . '
                }
            }
        }';

        $this->actingAs($shopper);
        $orders = $this->graphQL($query, ['id' => $order->getId()], [], $this->shoppingAt($merchant))
            ->assertSuccessful()
            ->json('data.orders.data');

        $this->assertCount(1, $orders);
        $this->assertSame((string) $payment->id, $orders[0]['payments'][0]['id']);
        $this->assertNull($orders[0]['payments'][0]['last_failure']);
        $this->assertSame(
            ['failure_source' => null, 'failure_step' => null, 'failure_reason' => null, 'three_ds' => null],
            $orders[0]['payments'][0]['payment_logs'][0]
        );
        $this->assertSame(
            ['failure_source' => null, 'failure_step' => null, 'failure_reason' => null, 'three_ds' => null],
            $orders[0]['payment_logs'][0]
        );

        $this->actingAs(static::$cachedUser);
        $log = $this->graphQL('
            query($id: Mixed) {
                payments(where: { column: ID, operator: EQ, value: $id }) {
                    data { last_failure ' . $fields . ' }
                }
            }
        ', ['id' => $payment->id])->assertSuccessful()->json('data.payments.data.0.last_failure');

        $this->assertSame('ISSUER', $log['failure_source']);
        $this->assertSame('INSUFFICIENT_FUNDS', $log['failure_reason']);
        $this->assertSame('05', $log['three_ds']['eci']);
    }

    private function registeredShopper(): Users
    {
        $shopper = $this->createUser();
        Bouncer::scope()->onceTo(RolesEnums::getScope(app(Apps::class)), function () use ($shopper): void {
            Bouncer::retract(RolesEnums::ADMIN->value)->from($shopper);
            Bouncer::retract(RolesEnums::OWNER->value)->from($shopper);
        });
        Bouncer::refreshFor($shopper);
        $this->assertFalse($shopper->isAdmin());

        return $shopper;
    }

    private function orderOf(Users $shopper, CompanyInterface $merchant): Order
    {
        $app = app(Apps::class);
        $person = People::withoutSyncingToSearch(
            fn () => People::factory()->withAppId($app->getId())->withCompanyId($merchant->getId())->create()
        );

        return Order::withoutSyncingToSearch(
            fn () => Order::factory()
                ->withAppId($app->getId())
                ->withCompanyId($merchant->getId())
                ->withUserId($shopper->getId())
                ->create([
                    'region_id' => Regions::getDefault($merchant, $app)->getId(),
                    'people_id' => $person->getId(),
                ])
        );
    }

    private function shoppingAt(CompanyInterface $merchant): array
    {
        return ['X-Kanvas-Location' => $merchant->branch->uuid];
    }

    public function testGuestPaymentsCountOncePerOrderAndRegisteredUsersOnce(): void
    {
        $processor = 'guests-' . uniqid();
        $this->createPayment($processor);
        $this->createPayment($processor);
        $this->guestPayment($processor, 910001);
        $this->guestPayment($processor, 910001);
        $this->guestPayment($processor, 910002);

        $this->assertSame(3, $this->customersTried($processor));
    }

    private function guestPayment(string $processor, int $orderId): void
    {
        $this->createPayment($processor, usersId: 0, payableId: $orderId);
    }

    private function customersTried(string $processor): int
    {
        return $this->graphQL('
            query($processor: String) {
                paymentFailureSummary(from: "2000-01-01", to: "2999-12-31", processor: $processor) { customers_tried }
            }
        ', ['processor' => $processor])->assertSuccessful()->json('data.paymentFailureSummary.customers_tried');
    }

    private function actingAsNonAdmin(): void
    {
        $shopper = Mockery::mock(auth()->user())->makePartial();
        $company = Mockery::mock($shopper->getCurrentCompany())->makePartial();
        $company->shouldReceive('isOwner')->andReturn(false);
        $shopper->shouldReceive('isAdmin')->andReturn(false);
        $shopper->shouldReceive('getCurrentCompany')->andReturn($company);
        $this->actingAs($shopper);
    }
}
