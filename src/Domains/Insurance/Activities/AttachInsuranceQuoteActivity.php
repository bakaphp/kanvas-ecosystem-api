<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Insurance\Actions\AttachQuoteToOrderAction;
use Kanvas\Insurance\Actions\ConfirmQuoteWithInsurerAction;
use Kanvas\Insurance\Actions\PriceInsuranceOrderAction;
use Kanvas\Insurance\Actions\ReadInsuranceOrderAction;
use Kanvas\Insurance\Actions\RecordInsuranceStatusAction;
use Kanvas\Insurance\Actions\StampInsuranceQuoteAction;
use Kanvas\Insurance\Actions\ValidateInsuranceOrderAction;
use Kanvas\Insurance\Concerns\FailsReleasingHeldPayment;
use Kanvas\Insurance\Contracts\CustomerDataProviderInterface;
use Kanvas\Insurance\DataTransferObject\InsuranceOrderData;
use Kanvas\Insurance\DataTransferObject\QuoteResult;
use Kanvas\Insurance\DataTransferObject\VerifiedInsuranceOrder;
use Kanvas\Insurance\Enums\InsuranceCustomFieldEnum;
use Kanvas\Insurance\Enums\InsuranceOrderOriginEnum;
use Kanvas\Insurance\Enums\InsuranceOrderTypeEnum;
use Kanvas\Insurance\Enums\InsuranceStatusEnum;
use Kanvas\Insurance\Exceptions\InsuranceValidationException;
use Kanvas\Insurance\Providers\InsuranceProviderFactory;
use Kanvas\Insurance\Services\InsuranceCommissionCalculator;
use Kanvas\Insurance\Services\InsuranceOrderMetadata;
use Kanvas\Insurance\Services\InsuranceRequestId;
use Kanvas\Insurance\Services\InsuranceStatus;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\KanvasActivity;
use Override;
use Throwable;

#[WorkflowAction(
    name: 'Insurance Attach Quote',
    description: 'Validates a freshly created insurance order and binds its quote with the insurer. Checks the plan, the vehicle, the customer data and that the insurer\'s price still matches, sets that price on the plan line when the order arrived without one, then stamps the quote number, premium, tax and total on the order. '
        . 'Use it on \'Order created\' for the insurance order type, and configure that rule as NOT async so a rejection is known before the buyer pays. '
        . 'It never throws on a bad quote: it marks the order failed (final status), stores a customer-safe reason in insurance_failure_reason and releases any held payment. '
        . 'It skips orders that already carry a quote, orders that are not insurance orders and policies the user registered themselves. '
        . 'It calls the insurer\'s API but does not charge the customer and does not email anyone.',
)]
class AttachInsuranceQuoteActivity extends KanvasActivity implements WorkflowActivityInterface
{
    use FailsReleasingHeldPayment;

    private const string INSURER_REJECTED = 'The insurer could not accept the quote or the customer information, please review it and try again';

    private const string UNAVAILABLE = 'Insurance is not available right now, please try again later';

    #[Override]
    public function execute(Model $order, AppInterface $app, array $params = []): array
    {
        $this->overwriteAppService($app);

        if (InsuranceOrderOriginEnum::isRegistered($order)) {
            return InsuranceOrderOriginEnum::purchaseFlowSkipped($order);
        }

        $isInsuranceOrder = InsuranceOrderTypeEnum::INSURANCE->isTypeOf($order);

        if (! $isInsuranceOrder && ! $this->hasLegacyBlock($order)) {
            return $this->skipped($order, 'Order carries no insurance quote');
        }

        if (InsuranceStatus::hasQuote($order) || InsuranceStatus::of($order) === InsuranceStatusEnum::FAILED) {
            return $this->skipped($order, 'Quote already attached to this order');
        }

        try {
            $data = new ReadInsuranceOrderAction($order)->execute();
        } catch (InsuranceValidationException $e) {
            return $isInsuranceOrder ? $this->failInvalid($order, $e->getMessage()) : $this->skipped($order, 'Order carries no insurance quote');
        } catch (Throwable $e) {
            return $isInsuranceOrder ? $this->failUnexpected($order, $e) : throw $e;
        }

        if ($data->legacy) {
            return $this->attachLegacy(
                $order,
                $app,
                $params,
                $data,
                $isInsuranceOrder
            );
        }

        return $this->validateAndAttach(
            $order,
            $app,
            $params,
            $data
        );
    }

    private function validateAndAttach(
        Model $order,
        AppInterface $app,
        array $params,
        InsuranceOrderData $data
    ): array {
        try {
            return $this->validateAndStamp(
                $order,
                $app,
                $params,
                $data
            );
        } catch (Throwable $e) {
            return $this->failUnexpected($order, $e);
        }
    }

    private function validateAndStamp(
        Model $order,
        AppInterface $app,
        array $params,
        InsuranceOrderData $data
    ): array {
        try {
            $verified = new ValidateInsuranceOrderAction($order, $data)->execute();
        } catch (InsuranceValidationException $e) {
            return $this->failInvalid($order, $e->getMessage());
        }

        try {
            return $this->executeIntegration(
                entity: $order,
                app: $app,
                integration: $verified->provider->integration(),
                additionalParams: $params,
                throwException: true,
                integrationOperation: function ($order, $app, $integrationCompany, $additionalParams) use ($verified, $data) {
                    try {
                        $quote = new ConfirmQuoteWithInsurerAction(
                            $verified->provider,
                            (string) $data->quoteNumber,
                            (string) $verified->plan->external_code,
                            $data->quoteRequest($verified->provider),
                            InsuranceRequestId::for('insurance-order-' . $order->getId())
                        )->execute();
                        $verified->assertPriceMatches($quote);
                    } catch (InsuranceValidationException $e) {
                        return $this->failInvalid($order, $e->getMessage());
                    } catch (ValidationException $e) {
                        return $this->failInvalid($order, self::INSURER_REJECTED, $e->getMessage());
                    }

                    $this->stampValidated(
                        $order,
                        $verified,
                        $data,
                        $quote
                    );

                    return [
                        'order' => $order->getId(),
                        'status' => 'success',
                        'provider' => $verified->provider->name(),
                        'quoteNumber' => $quote->quoteNumber,
                        'total' => $quote->total,
                    ];
                },
                company: $order->company,
            );
        } catch (Throwable $e) {
            return $this->failUnexpected($order, $e, reported: true);
        }
    }

    private function stampValidated(
        Model $order,
        VerifiedInsuranceOrder $verified,
        InsuranceOrderData $data,
        QuoteResult $quote
    ): void {
        new PriceInsuranceOrderAction($order, $verified)->execute();

        new StampInsuranceQuoteAction(
            order: $order,
            providerName: $verified->provider->name(),
            productCode: (string) $verified->plan->external_code,
            quote: $quote,
            commission: InsuranceCommissionCalculator::effective($quote, (float) $verified->plan->commission_rate),
        )->execute();

        $order->set(InsuranceCustomFieldEnum::PLAN_ID->value, (string) $verified->plan->getId());
        $order->metadata = InsuranceOrderMetadata::apply($order->metadata, (string) $data->quoteNumber, $data->customer);
        $order->saveQuietly();
    }

    private function attachLegacy(
        Model $order,
        AppInterface $app,
        array $params,
        InsuranceOrderData $data,
        bool $isInsuranceOrder
    ): array {
        if (! $isInsuranceOrder && ! $data->legacyComplete) {
            return $this->skipped($order, 'Order carries no insurance quote');
        }

        if (! $data->isIdentified()) {
            return $this->failInvalid($order, 'This insurance order has no plan or quote to attach');
        }

        $provider = InsuranceProviderFactory::make((string) $data->provider, $app, $order->company);

        if ($isInsuranceOrder && $provider instanceof CustomerDataProviderInterface && ! $data->hasCustomerData()) {
            return $this->failInvalid($order, 'Customer information is required to contract insurance');
        }

        return $this->executeIntegration(
            entity: $order,
            app: $app,
            integration: $provider->integration(),
            additionalParams: $params,
            integrationOperation: function ($order, $app, $integrationCompany, $additionalParams) use ($data) {
                $quote = new AttachQuoteToOrderAction($order)->execute();

                return [
                    'order' => $order->getId(),
                    'status' => 'success',
                    'provider' => $data->provider,
                    'quoteNumber' => $quote->quoteNumber,
                    'total' => $quote->total,
                ];
            },
            company: $order->company,
        );
    }

    private function hasLegacyBlock(Model $order): bool
    {
        return is_array($order->metadata) && ! empty($order->metadata['insurance']);
    }

    private function failUnexpected(Model $order, Throwable $e, bool $reported = false): array
    {
        if (! $reported) {
            report($e);
        }

        $order->set(InsuranceCustomFieldEnum::FAILURE_REASON->value, self::UNAVAILABLE);
        new RecordInsuranceStatusAction($order, InsuranceStatusEnum::FAILED)->execute();

        return $this->failWorkflow([
            'order' => $order->getId(),
            'message' => $e->getMessage(),
        ]);
    }

    private function skipped(Model $order, string $message): array
    {
        return [
            'order' => $order->getId(),
            'status' => 'skipped',
            'message' => $message,
        ];
    }

    private function failInvalid(Model $order, string $reason, ?string $detail = null): array
    {
        $order->set(InsuranceCustomFieldEnum::FAILURE_REASON->value, $reason);

        return $this->failReleasingHold($order, $detail ?? $reason);
    }
}
