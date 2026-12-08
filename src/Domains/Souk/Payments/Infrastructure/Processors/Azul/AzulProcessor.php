<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Infrastructure\Processors\Azul;

use Baka\Support\IPInfo;
use Baka\Users\Contracts\UserInterface;
use Carbon\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Azul\DataTransferObject\AzulPaymentRequest;
use Kanvas\Connectors\Azul\DataTransferObject\AzulPaymentResponse;
use Kanvas\Connectors\Azul\Enums\ConfigurationEnum;
use Kanvas\Connectors\Azul\Enums\CustomFieldEnum;
use Kanvas\Connectors\Azul\Enums\TransactionTypeEnum;
use Kanvas\Connectors\Azul\Exceptions\AzulException;
use Kanvas\Connectors\Azul\Services\AzulService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Payments\DataTransferObjet\PaymentMethod;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Contracts\PaymentProcessorInterface;
use Kanvas\Souk\Payments\Contracts\ReleasesHoldInterface;
use Kanvas\Souk\Payments\Contracts\ThreeDSProcessorInterface;
use Kanvas\Souk\Payments\Contracts\TokenizationProcessorInterface;
use Kanvas\Souk\Payments\DataTransferObject\AuthorizeResult;
use Kanvas\Souk\Payments\DataTransferObject\CaptureResult;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\RefundResult;
use Kanvas\Souk\Payments\DataTransferObject\ThreeDSResult;
use Kanvas\Souk\Payments\DataTransferObject\TokenizeResult;
use Kanvas\Souk\Payments\DataTransferObject\VerifyResult;
use Kanvas\Souk\Payments\DataTransferObject\VoidResult;
use Kanvas\Souk\Payments\Enums\CurrencyEnum;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Infrastructure\Processors\Concerns\OpensProcessorRefunds;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Souk\Payments\Support\AutoSubmitChallengeForm;
use Throwable;

/**
 * Azul payment processor (Banco Popular, Dominican Republic).
 *
 * Capabilities:
 *   - PaymentProcessorInterface  : authorize (Sale or Hold), capture (Post), refund, void (cancels a Hold)
 *   - TokenizationProcessorInterface : tokenize via DataVault, deleteToken
 *
 * Flow modes (controlled by AZUL_USE_HOLD app config):
 *   - Sale mode (default): authorize() = immediate charge; capture() is a no-op.
 *   - Hold mode           : authorize() = pre-authorization (AUTHORIZED status);
 *                           capture()   = Post to settle funds (PAID status);
 *                           void()      = cancels the hold (CANCELLED status).
 *
 * Implements ThreeDSProcessorInterface:
 *   - startChallenge()    : sends a 3DS-enabled Sale/Hold; returns challenge URL data if Azul requires it,
 *                           or marks the payment as PAID immediately if the card is not enrolled.
 *   - finalizeChallenge() : called after the cardholder completes the browser challenge; uses
 *                           VerifyPayment to confirm the final status.
 */
class AzulProcessor implements PaymentProcessorInterface, ReleasesHoldInterface, TokenizationProcessorInterface, ThreeDSProcessorInterface
{
    use OpensProcessorRefunds;

    private const string THREE_DS_HOLD_KEY = 'three_ds_use_hold';
    private const string METHOD_NOTIFICATION_NOT_RECEIVED = 'EXPECTED_BUT_NOT_RECEIVED';

    protected AzulService $service;

    public function __construct(
        protected Apps $app,
        protected Companies $company,
        ?AzulService $service = null,
    ) {
        $this->service = $service ?? new AzulService($app, $company);
    }

    public function name(): string
    {
        return 'azul';
    }

    // -------------------------------------------------------------------------
    // PaymentProcessorInterface
    // -------------------------------------------------------------------------

    /**
     * Authorize the payment.
     *
     * Sale mode (default): immediate charge — payment moves to PAID.
     * Hold mode: pre-authorization — funds reserved, payment moves to AUTHORIZED.
     *            Call capture() within 7 days to settle, or void() to release.
     *
     * Mode resolution (first match wins):
     *   1. Order type processor_use_hold (cannot be overridden by the caller)
     *   2. $context['use_hold'] (per-transaction override)
     *   3. Payment metadata use_hold
     *   4. AZUL_USE_HOLD app config (default for all transactions in the app)
     */
    public function authorize(Payments $payment, Order $order, array $context = []): AuthorizeResult
    {
        $this->assertSupportedCurrency($order);

        $useHold = $this->resolveHold($payment, $order, $context);
        $request = $this->buildSaleRequest($payment, $order);
        $start = hrtime(true);

        try {
            $response = $useHold
                ? $this->service->hold($request)
                : $this->service->sale($request);

            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $order->set(CustomFieldEnum::AZUL_ORDER_ID->value, $response->azulOrderId);
            $order->set(CustomFieldEnum::AZUL_AUTHORIZATION_CODE->value, $response->authorizationCode);
            $order->set(CustomFieldEnum::AZUL_TICKET->value, $response->ticket);
            $order->set(CustomFieldEnum::AZUL_RRN->value, $response->rrn);
            $order->set(CustomFieldEnum::AZUL_LOT_NUMBER->value, $response->lotNumber);

            $paymentMethod = $payment->paymentMethod;
            $existingToken = $paymentMethod->getMetadata(CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value);

            if ($response->dataVaultToken && ! $existingToken) {
                $paymentMethod->metadata = array_merge(
                    $paymentMethod->metadata ?? [],
                    [CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value => $response->dataVaultToken]
                );
                $paymentMethod->save();
            }

            $payment->processor = $this->name();
            $payment->payment_intent_id = $response->azulOrderId;
            $payment->authorization_code = $response->authorizationCode;
            $payment->number = $response->ticket;

            if (! empty($response->dateTime)) {
                $payment->payment_date = Carbon::createFromFormat('YmdHis', $response->dateTime)->toDateString();
            }

            $responseData = [
                'data' => [
                    'azul_order_id' => $response->azulOrderId,
                    'authorization_code' => $response->authorizationCode,
                    'response_message' => $response->responseMessage,
                    'response_code' => $response->responseCode,
                    'iso_code' => $response->isoCode,
                    'ticket' => $response->ticket,
                    'rrn' => $response->rrn,
                    'lot_number' => $response->lotNumber,
                    'datetime' => $response->dateTime,
                    'masked_card_number' => $response->maskedCardNumber,
                ],
            ];

            $paymentStatus = $this->settleApproval($payment, $responseData, $useHold);

            $payment->addLog($useHold ? 'hold_success' : 'authorize_success', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'azul_order_id' => $response->azulOrderId,
                'authorization_code' => $response->authorizationCode,
                'amount' => $order->getTotalDueAmount(),
                'response_time_ms' => $responseTimeMs,
                'request' => $this->sanitizeRequest($request->toArray()),
                'response' => $response->toArray(),
            ]);

            return new AuthorizeResult(
                success: true,
                message: $response->responseMessage,
                transactionId: $response->azulOrderId,
                paymentStatus: $paymentStatus,
                raw: $response->raw,
            );
        } catch (AzulException $e) {
            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $payment->update(['status' => PaymentStatusEnum::FAILED->value]);
            $payment->addMetadata(['data' => ['error' => $e->getMessage(), 'azul_error_body' => $e->getErrorBody()]]);

            $payment->addLog('authorize_failed', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
                'response_time_ms' => $responseTimeMs,
                'request' => $this->sanitizeRequest($request->toArray()),
            ], failure: $e->toPaymentFailure());

            return new AuthorizeResult(
                success: false,
                message: $this->failureMessage($e),
                transactionId: '',
                paymentStatus: PaymentStatusEnum::FAILED,
                raw: $e->getErrorBody(),
            );
        }
    }

    /**
     * Post (capture) a previously held transaction.
     * No-op when the payment was charged immediately (Sale) — Azul already settled those funds.
     * In Hold mode, settles the reserved funds (Post transaction). Must be called within 7 days of Hold.
     * Amount may be equal, less, or up to 15% greater than the original Hold amount.
     */
    public function capture(Payments $payment, Order $order, ?float $amount = null, array $context = []): CaptureResult
    {
        $azulOrderId = (string) ($payment->payment_intent_id ?? '');

        // If the payment was not put on hold, funds were already captured at authorize time.
        if ($payment->status !== PaymentStatusEnum::AUTHORIZED->value) {
            return new CaptureResult(
                success: true,
                message: 'Payment was not pre-authorized (Hold); no separate capture step needed.',
                transactionId: $azulOrderId,
            );
        }

        if (empty($azulOrderId)) {
            return new CaptureResult(
                success: false,
                message: 'AzulOrderId not found on payment. Cannot capture.',
                transactionId: '',
            );
        }

        if (! $payment->claimForSettlement()) {
            return new CaptureResult(
                success: false,
                message: 'Payment is already being captured or settled.',
                transactionId: '',
                skipped: true,
            );
        }

        $captureAmount = $amount ?? $order->getTotalDueAmount();
        $request = $this->buildCaptureRequest($azulOrderId, $captureAmount, $order);
        $start = hrtime(true);

        try {
            $response = $this->service->capture($request);
        } catch (AzulException $e) {
            $payment->releaseSettlementClaim();
            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $payment->addLog('capture_failed', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
                'response_time_ms' => $responseTimeMs,
                'request' => $request->toArray(),
            ], failure: $e->toPaymentFailure());

            return new CaptureResult(
                success: false,
                message: $e->getMessage(),
                transactionId: '',
                raw: $e->getErrorBody(),
                retryable: $e->getErrorBody() === [],
            );
        } catch (Throwable $e) {
            $payment->releaseSettlementClaim();

            throw $e;
        }

        $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

        $payment->addLog('capture_success', [
            'processor' => $this->name(),
            'order_id' => $order->id,
            'hold_azul_order_id' => $azulOrderId,
            'capture_azul_order_id' => $response->azulOrderId,
            'amount' => $captureAmount,
            'response_time_ms' => $responseTimeMs,
            'request' => $request->toArray(),
            'response' => $response->toArray(),
        ]);

        $payment->authorization_code = $response->authorizationCode;
        $payment->number = $response->ticket;
        $payment->captured_amount = $captureAmount;

        if (! empty($response->dateTime)) {
            $payment->payment_date = rescue(
                fn () => Carbon::createFromFormat('YmdHis', $response->dateTime)->toDateString(),
                $payment->payment_date
            );
        }

        $payment->markAsCaptured([
            'data' => [
                'capture_azul_order_id' => $response->azulOrderId,
                'authorization_code' => $response->authorizationCode,
                'response_message' => $response->responseMessage,
                'response_code' => $response->responseCode,
                'iso_code' => $response->isoCode,
                'ticket' => $response->ticket,
                'rrn' => $response->rrn,
                'lot_number' => $response->lotNumber,
                'datetime' => $response->dateTime,
            ],
        ]);

        return new CaptureResult(
            success: true,
            message: $response->responseMessage,
            transactionId: $response->azulOrderId,
            raw: $response->raw,
        );
    }

    public function refund(Payments $payment, Order $order, ?float $amount = null, array $context = []): RefundResult
    {
        $azulOrderId = (string) ($payment->payment_intent_id ?? '');

        if (empty($azulOrderId)) {
            return new RefundResult(
                success: false,
                message: 'AzulOrderId not found on payment. Cannot process refund.',
                transactionId: '',
            );
        }

        $refund = $this->openRefund($payment, $amount, $context);

        if ($refund instanceof RefundResult) {
            return $refund;
        }

        $request = $this->buildRefundRequest($azulOrderId, (float) $refund->amount, $order);
        $start = hrtime(true);

        try {
            $response = $this->service->refund($request);
            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $refund->processor_refund_id = $response->azulOrderId ?: null;
            $refund->markAsCompleted([
                'refund_azul_order_id' => $response->azulOrderId,
                'refund_ticket' => $response->ticket,
                'response_message' => $response->responseMessage,
            ]);

            $payment->addLog('refund_success', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'refund_id' => $refund->getId(),
                'amount' => (float) $refund->amount,
                'original_azul_order_id' => $azulOrderId,
                'refund_azul_order_id' => $response->azulOrderId,
                'response_time_ms' => $responseTimeMs,
                'request' => $request->toArray(),
                'response' => $response->toArray(),
            ], actor: $refund->user);

            return new RefundResult(
                success: true,
                message: $response->responseMessage,
                transactionId: $response->azulOrderId,
                raw: $response->raw,
            );
        } catch (AzulException $e) {
            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $refund->markAsFailed([
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
            ]);

            $payment->addLog('refund_failed', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'refund_id' => $refund->getId(),
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
                'response_time_ms' => $responseTimeMs,
                'request' => $request->toArray(),
            ], actor: $refund->user, failure: $e->toPaymentFailure());

            return new RefundResult(
                success: false,
                message: $e->getMessage(),
                transactionId: '',
                raw: $e->getErrorBody(),
            );
        }
    }

    /**
     * Void a transaction, releasing the reserved or charged funds back to the cardholder.
     * - Hold (AUTHORIZED): no time limit.
     * - Sale or Post (PAID): within 20 minutes of approval only (Azul enforces this window).
     */
    public function releaseHold(
        Payments $payment,
        Order $order,
        float $amount,
        string $reason
    ): VoidResult {
        return $this->void($payment, $order, ['reason' => $reason]);
    }

    public function void(Payments $payment, Order $order, array $context = []): VoidResult
    {
        $azulOrderId = (string) ($payment->payment_intent_id ?? '');

        if (empty($azulOrderId)) {
            return new VoidResult(
                success: false,
                message: 'AzulOrderId not found on payment. Cannot void.',
                transactionId: '',
            );
        }

        $releasesHold = $payment->status === PaymentStatusEnum::AUTHORIZED->value;

        if ($releasesHold && ! $payment->claimForSettlement()) {
            return new VoidResult(
                success: false,
                message: 'Payment is already being captured or settled.',
                transactionId: '',
                skipped: true,
            );
        }

        $request = $this->buildVoidRequest($azulOrderId);
        $start = hrtime(true);

        try {
            $response = $this->service->void($request);
            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $payment->update(['status' => PaymentStatusEnum::CANCELLED->value]);
            $payment->addMetadata([
                'data' => [
                    'void_azul_order_id' => $response->azulOrderId,
                    'void_ticket' => $response->ticket,
                    'response_message' => $response->responseMessage,
                ],
            ]);

            $payment->addLog('void_success', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'original_azul_order_id' => $azulOrderId,
                'void_azul_order_id' => $response->azulOrderId,
                'response_time_ms' => $responseTimeMs,
                'request' => $request->toArray(),
                'response' => $response->toArray(),
            ]);

            return new VoidResult(
                success: true,
                message: $response->responseMessage,
                transactionId: $response->azulOrderId,
                raw: $response->raw,
            );
        } catch (AzulException $e) {
            if ($releasesHold) {
                $payment->releaseSettlementClaim();
            }

            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $payment->addLog('void_failed', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
                'response_time_ms' => $responseTimeMs,
                'request' => $request->toArray(),
            ], failure: $e->toPaymentFailure());

            return new VoidResult(
                success: false,
                message: $e->getMessage(),
                transactionId: '',
                raw: $e->getErrorBody(),
            );
        } catch (Throwable $e) {
            if ($releasesHold) {
                $payment->releaseSettlementClaim();
            }

            throw $e;
        }
    }

    /**
     * Verify a payment's current status via Azul's VerifyPayment endpoint.
     * Use this to reconcile payments when a sale response was lost or ambiguous.
     * If Azul confirms the payment was approved and the local status is not yet PAID,
     * the payment and order are marked as paid automatically.
     */
    public function verify(Payments $payment, Order $order): VerifyResult
    {
        $customOrderId = (string) $order->id;

        if (empty($customOrderId)) {
            return new VerifyResult(
                success: false,
                message: 'Order ID is required for VerifyPayment.',
                transactionId: '',
                isoCode: '',
                responseCode: '',
            );
        }

        try {
            $response = $this->service->verifyPayment($customOrderId);

            $responseData = [
                'data' => [
                    'azul_order_id' => $response->azulOrderId,
                    'authorization_code' => $response->authorizationCode,
                    'response_message' => $response->responseMessage,
                    'response_code' => $response->responseCode,
                    'iso_code' => $response->isoCode,
                    'ticket' => $response->ticket,
                    'rrn' => $response->rrn,
                ],
            ];

            if ($response->isoCode === '00' && $payment->status !== PaymentStatusEnum::PAID->value) {
                $payment->markAsPaid($responseData);
            }

            $payment->addLog('verify_payment', $responseData);

            return new VerifyResult(
                success: true,
                message: $response->responseMessage,
                transactionId: $response->azulOrderId,
                isoCode: $response->isoCode,
                responseCode: $response->responseCode,
                raw: $response->raw,
            );
        } catch (AzulException $e) {
            $payment->addLog('verify_payment_failed', [
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
            ], failure: $e->toPaymentFailure());

            return new VerifyResult(
                success: false,
                message: $e->getMessage(),
                transactionId: '',
                isoCode: '',
                responseCode: '',
                raw: $e->getErrorBody(),
            );
        }
    }

    // -------------------------------------------------------------------------
    // ThreeDSProcessorInterface
    // -------------------------------------------------------------------------

    /**
     * Initiate a 3DS-enabled payment.
     *
     * - If the card is NOT enrolled in 3DS, Azul approves immediately (IsoCode=00)
     *   and the payment is marked PAID (AUTHORIZED when held) — no challenge needed.
     * - If a challenge IS required, Azul returns the ACS URL and PAReq.
     *   The payment is set to PENDING_AUTHORIZATION and the caller must
     *   redirect the cardholder to `data['acs_url']` with `data['pa_req']`.
     *
     * Context keys:
     *   - use_hold (bool)                     : use Hold instead of Sale (ignored when the order type forces Hold; default: payment metadata use_hold, then AZUL_USE_HOLD config)
     *   - requestor_challenge_indicator (string): Azul challenge preference (default: '01' = no preference)
     *   - card_holder_info (array)             : optional CardHolderInfo block (billing/shipping/contact)
     */
    public function startChallenge(Payments $payment, Order $order, array $context = []): ThreeDSResult
    {
        $this->assertSupportedCurrency($order);

        $useHold = $this->resolveHold($payment, $order, $context);
        $payment->addMetadata(['data' => [self::THREE_DS_HOLD_KEY => $useHold]]);

        $request = $this->build3DSSaleRequest($payment, $order, $context);
        $start = hrtime(true);

        try {
            $response = $useHold
                ? $this->service->hold3DS($request)
                : $this->service->sale3DS($request);

            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            // Store the AzulOrderId immediately so finalizeChallenge / verify can use it
            $payment->payment_intent_id = $response->azulOrderId;
            $payment->authorization_code = $response->authorizationCode;

            if ($response->is3DSMethod()) {
                // 3DS v2 method step — browser fingerprinting required before challenge
                $payment->update(['status' => PaymentStatusEnum::WAITING_DEVICE_DATA->value]);

                $payment->addLog('3ds_method_required', [
                    'processor' => $this->name(),
                    'order_id' => $order->id,
                    'azul_order_id' => $response->azulOrderId,
                    'response_time_ms' => $responseTimeMs,
                ]);

                return new ThreeDSResult(
                    success: true,
                    message: '3DS method data collection required — render method_form in hidden iFrame, then retry',
                    status: PaymentStatusEnum::WAITING_DEVICE_DATA->value,
                    data: [
                        'azul_order_id' => $response->azulOrderId,
                        'method_form' => $response->methodForm,
                    ],
                    raw: $response->raw,
                );
            }

            if ($response->isApproved()) {
                // Card not enrolled — direct approval, no challenge needed
                $responseData = [
                    'data' => [
                        'azul_order_id' => $response->azulOrderId,
                        'authorization_code' => $response->authorizationCode,
                        'response_message' => $response->responseMessage,
                        'iso_code' => $response->isoCode,
                    ],
                ];

                if (! empty($response->dateTime)) {
                    $payment->payment_date = Carbon::createFromFormat('YmdHis', $response->dateTime)->toDateString();
                }

                $payment->number = $response->ticket;
                $settledStatus = $this->settleApproval($payment, $responseData, $useHold);

                $this->persistVaultToken($payment, $response);

                $payment->addLog('3ds_direct_approval', [
                    'processor' => $this->name(),
                    'order_id' => $order->id,
                    'azul_order_id' => $response->azulOrderId,
                    'response_time_ms' => $responseTimeMs,
                ]);

                return new ThreeDSResult(
                    success: true,
                    message: $response->responseMessage,
                    status: $settledStatus->value,
                    data: [
                        'azul_order_id' => $response->azulOrderId,
                        'vault_token_data' => $this->buildVaultTokenData($response),
                    ],
                    raw: $response->raw,
                );
            }

            if ($response->is3DSChallenge()) {
                return $this->challengeRequired($payment, $order, $response, ['response_time_ms' => $responseTimeMs]);
            }

            // Unrecognized response — treat as failure
            $payment->update(['status' => PaymentStatusEnum::FAILED->value]);
            $payment->addLog('3ds_unrecognized_response', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'iso_code' => $response->isoCode,
                'response_message' => $response->responseMessage,
                'response_time_ms' => $responseTimeMs,
            ], failure: new PaymentFailure(
                code: 'UNRECOGNIZED_3DS_RESPONSE',
                message: $response->responseMessage,
                processorResponseCode: $response->isoCode
            ));

            return new ThreeDSResult(
                success: false,
                message: $response->responseMessage ?: 'Unrecognized 3DS response (IsoCode: ' . $response->isoCode . ')',
                status: PaymentStatusEnum::FAILED->value,
                raw: $response->raw,
            );
        } catch (AzulException $e) {
            $responseTimeMs = (int) round((hrtime(true) - $start) / 1e6);

            $payment->update(['status' => PaymentStatusEnum::FAILED->value]);
            $payment->addLog('3ds_challenge_failed', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
                'response_time_ms' => $responseTimeMs,
                'request' => $this->sanitizeRequest($request->toArray()),
            ], failure: $e->toPaymentFailure());

            return new ThreeDSResult(
                success: false,
                message: $this->failureMessage($e),
                status: PaymentStatusEnum::FAILED->value,
                raw: $e->getErrorBody(),
            );
        }
    }

    private function challengeRequired(
        Payments $payment,
        Order $order,
        AzulPaymentResponse $response,
        array $logContext
    ): ThreeDSResult {
        $payment->update(['status' => PaymentStatusEnum::PENDING_AUTHORIZATION->value]);

        $payment->addLog('3ds_challenge_initiated', [
            'processor' => $this->name(),
            'order_id' => $order->id,
            'azul_order_id' => $response->azulOrderId,
            'acs_url' => $response->acsUrl,
            ...$logContext,
        ]);

        $termUrl = $this->termUrl($payment);

        return new ThreeDSResult(
            success: true,
            message: '3DS challenge required — redirect cardholder to acs_url',
            status: PaymentStatusEnum::PENDING_AUTHORIZATION->value,
            data: [
                'azul_order_id' => $response->azulOrderId,
                'acs_url' => $response->acsUrl,
                'pa_req' => $response->paReq,
                'term_url' => $termUrl,
                'three_ds_trans_id' => $response->threeDSTransId,
                'challenge_form' => AutoSubmitChallengeForm::render(
                    $response->acsUrl,
                    ['creq' => $response->paReq, 'TermUrl' => $termUrl]
                ),
            ],
            raw: $response->raw,
        );
    }

    private function termUrl(Payments $payment): string
    {
        $baseTermUrl = (string) ($this->app->get(ConfigurationEnum::AZUL_3DS_TERM_URL->value) ?? '');

        return $baseTermUrl
            ? $baseTermUrl . (str_contains($baseTermUrl, '?') ? '&' : '?') . 'payment_id=' . $payment->id
            : '';
    }

    private function resolveHold(Payments $payment, Order $order, array $context): bool
    {
        if ($order->orderType?->forcesProcessorHold()) {
            return true;
        }

        if (array_key_exists('use_hold', $context)) {
            return (bool) $context['use_hold'];
        }

        if (isset($payment->metadata['use_hold'])) {
            return (bool) $payment->metadata['use_hold'];
        }

        return (bool) $this->app->get(ConfigurationEnum::AZUL_USE_HOLD->value);
    }

    private function settleApproval(Payments $payment, array $responseData, bool $useHold): PaymentStatusEnum
    {
        if (! $useHold) {
            $payment->markAsPaid($responseData);

            return PaymentStatusEnum::PAID;
        }

        // Funds reserved, not captured: the order's payment_status stays unchanged.
        $payment->status = PaymentStatusEnum::AUTHORIZED->value;
        $payment->addMetadata($responseData);
        $payment->save();

        return PaymentStatusEnum::AUTHORIZED;
    }

    /**
     * Finalize a 3DS challenge after the cardholder completes browser authentication.
     * Uses VerifyPayment to check Azul's final decision and marks the payment accordingly.
     */
    public function finalizeChallenge(Payments $payment, Order $order, array $context = []): ThreeDSResult
    {
        $azulOrderId = $payment->payment_intent_id ?? '';
        $cRes = $payment->getMetadata('3ds_pa_res') ?? '';
        $sessionData = $payment->getMetadata('3ds_session_data');

        if (empty($azulOrderId)) {
            return new ThreeDSResult(
                success: false,
                message: 'Missing AzulOrderId — challenge was never initiated for this payment',
                status: PaymentStatusEnum::FAILED->value,
            );
        }

        $methodNotificationStatus = $payment->getMetadata('3ds_method_notification_status');

        if (empty($methodNotificationStatus)
            && $payment->status === PaymentStatusEnum::WAITING_DEVICE_DATA->value
            && ($context['method_notification_status'] ?? null) === self::METHOD_NOTIFICATION_NOT_RECEIVED
        ) {
            $methodNotificationStatus = self::METHOD_NOTIFICATION_NOT_RECEIVED;
        }

        if (empty($cRes) && empty($methodNotificationStatus)) {
            return new ThreeDSResult(
                success: false,
                message: 'Missing cRes — TermUrl callback has not been received yet',
                status: PaymentStatusEnum::PENDING_AUTHORIZATION->value,
            );
        }

        $requestData = [
            'azul_order_id' => $azulOrderId,
            'method_notification_status' => $methodNotificationStatus,
        ];

        try {
            $response = $this->service->processThreeDSMethod(
                azulOrderId: $azulOrderId,
                methodNotificationStatus: $methodNotificationStatus,
                cRes: $cRes,
            );

            if ($response->is3DSChallenge()) {
                return $this->challengeRequired($payment, $order, $response, ['request' => $requestData]);
            }

            $responseData = [
                'data' => [
                    'azul_order_id' => $response->azulOrderId,
                    'authorization_code' => $response->authorizationCode,
                    'response_message' => $response->responseMessage,
                    'iso_code' => $response->isoCode,
                    'ticket' => $response->ticket,
                    'rrn' => $response->rrn,
                ],
            ];

            if (! empty($response->dateTime)) {
                $payment->payment_date = Carbon::createFromFormat('YmdHis', $response->dateTime)->toDateString();
            }

            $payment->number = $response->ticket;
            $payment->authorization_code = $response->authorizationCode;
            $settledStatus = $this->settleApproval(
                $payment,
                $responseData,
                (bool) $payment->getMetadata(self::THREE_DS_HOLD_KEY)
            );

            $this->persistVaultToken($payment, $response);

            $payment->addLog('3ds_finalize_success', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'azul_order_id' => $response->azulOrderId,
                'request' => $requestData,
            ]);

            return new ThreeDSResult(
                success: true,
                message: $response->responseMessage,
                status: $settledStatus->value,
                data: [
                    'azul_order_id' => $response->azulOrderId,
                    'vault_token_data' => $this->buildVaultTokenData($response),
                ],
                raw: $response->raw,
            );
        } catch (AzulException $e) {
            $payment->update(['status' => PaymentStatusEnum::FAILED->value]);
            $payment->addLog('3ds_finalize_failed', [
                'processor' => $this->name(),
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'error_body' => $e->getErrorBody(),
                'request' => $requestData,
            ], failure: $e->toPaymentFailure());

            return new ThreeDSResult(
                success: false,
                message: $this->failureMessage($e),
                status: PaymentStatusEnum::FAILED->value,
                raw: $e->getErrorBody(),
            );
        }
    }

    private function failureMessage(AzulException $e): string
    {
        $errorBody = $e->getErrorBody();
        $detail = $errorBody['ErrorDescription'] ?? $errorBody['error_description'] ?? null;

        return $detail && $detail !== $e->getMessage()
            ? $e->getMessage() . ' | ' . $detail
            : $e->getMessage();
    }

    // -------------------------------------------------------------------------
    // TokenizationProcessorInterface
    // -------------------------------------------------------------------------

    /**
     * Store card details in Azul DataVault via a $0 hold and return the vault token.
     * The token is saved on the PaymentMethod metadata for future charges.
     */
    public function tokenize(array $cardDetails, UserInterface $user): TokenizeResult
    {
        try {
            $expiration = $this->normalizeExpiration(
                $cardDetails['expiration_date'] ?? $cardDetails['expiration'] ?? ''
            );

            $response = $this->service->processDataVault(
                cardNumber: preg_replace('/\s+/', '', $cardDetails['number'] ?? ''),
                expiration: $expiration,
                cvc: $cardDetails['cvv'] ?? $cardDetails['cvc'] ?? null,
            );

            return new TokenizeResult(
                success: true,
                message: 'Card tokenized successfully.',
                token: $response->dataVaultToken ?? '',
                lastFour: substr(preg_replace('/\s+/', '', $cardDetails['number'] ?? ''), -4),
                brand: strtolower($response->brand ?: ($cardDetails['brand'] ?? '')),
                raw: array_merge($response->toArray(), [
                    CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value => $response->dataVaultToken,
                    'cardExpiration' => $expiration,
                ]),
            );
        } catch (AzulException $e) {
            return new TokenizeResult(
                success: false,
                message: $this->failureMessage($e),
                token: '',
                lastFour: '',
                brand: '',
                raw: $e->getErrorBody(),
            );
        }
    }

    /**
     * Convert MM/YY or MMYY expiration to YYYYMM format expected by Azul API.
     */
    private function normalizeExpiration(string $expiration): string
    {
        $clean = str_replace(['/', '-', ' '], '', $expiration);

        if (strlen($clean) === 4) {
            // MMYY → YYYYMM
            return '20' . substr($clean, 2, 2) . substr($clean, 0, 2);
        }

        // Already YYYYMM or other format — return as-is
        return $clean;
    }

    public function updateToken(PaymentMethod $paymentMethod, array $request): PaymentMethod
    {
        $oldToken = $paymentMethod->metadata[CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value]
            ?? $paymentMethod->stripe_card_id;

        if ($oldToken) {
            $this->deleteToken($oldToken);
        }

        $tokenizeResult = $this->tokenize(
            array_merge($request, [
                'brand' => $request['brand'] ?? $paymentMethod->payment_methods_brand,
            ]),
            $paymentMethod->user,
        );

        if (! $tokenizeResult->success) {
            throw new AzulException($tokenizeResult->message);
        }

        return new PaymentMethod(
            app: $paymentMethod->app,
            user: $paymentMethod->user,
            company: $paymentMethod->company,
            payment_ending_numbers: $tokenizeResult->lastFour,
            payment_methods_brand: $tokenizeResult->brand,
            stripe_card_id: $tokenizeResult->token,
            expiration_date: $request['expiration_date'] ?? $paymentMethod->expiration_date,
            zip_code: $request['zip_code'] ?? $paymentMethod->zip_code,
            processor: $paymentMethod->processor,
            metadata: array_merge($tokenizeResult->raw, [
                'country' => $request['country'] ?? null,
                'city' => $request['city'] ?? null,
                'address' => $request['address'] ?? null,
                'phone' => $request['phone'] ?? null,
                'zip_code' => $request['zip_code'] ?? null,
                'state' => $request['state'] ?? null,
                'firstname' => $request['firstname'] ?? null,
                'lastname' => $request['lastname'] ?? null,
            ]),
        );
    }

    public function deleteToken(string $token): bool
    {
        try {
            $this->service->deleteDataVault($token);

            return true;
        } catch (AzulException) {
            return false;
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function buildCaptureRequest(string $azulOrderId, float $captureAmount, Order $order): AzulPaymentRequest
    {
        return new AzulPaymentRequest(
            channel: (string) ($this->app->get(ConfigurationEnum::AZUL_CHANNEL->value) ?? 'EC'),
            store: (string) ($this->app->get(ConfigurationEnum::AZUL_STORE->value) ?? ''),
            trxType: TransactionTypeEnum::POST,
            amount: $this->toCents($captureAmount),
            itbis: $this->toCents($order->getTotalTaxAmount()),
            customOrderId: (string) $order->id,
            azulOrderId: $azulOrderId,
        );
    }

    private function buildVoidRequest(string $azulOrderId): AzulPaymentRequest
    {
        return new AzulPaymentRequest(
            channel: (string) ($this->app->get(ConfigurationEnum::AZUL_CHANNEL->value) ?? 'EC'),
            store: (string) ($this->app->get(ConfigurationEnum::AZUL_STORE->value) ?? ''),
            trxType: TransactionTypeEnum::VOID,
            amount: '000',
            itbis: '000',
            azulOrderId: $azulOrderId,
        );
    }

    private function buildRefundRequest(string $azulOrderId, float $refundAmount, Order $order): AzulPaymentRequest
    {
        return new AzulPaymentRequest(
            channel: (string) ($this->app->get(ConfigurationEnum::AZUL_CHANNEL->value) ?? 'EC'),
            store: (string) ($this->app->get(ConfigurationEnum::AZUL_STORE->value) ?? ''),
            trxType: TransactionTypeEnum::REFUND,
            amount: $this->toCents($refundAmount),
            itbis: $this->toCents($order->getTotalTaxAmount()),
            customOrderId: (string) $order->id,
            azulOrderId: $azulOrderId,
        );
    }

    private function build3DSSaleRequest(Payments $payment, Order $order, array $context = []): AzulPaymentRequest
    {
        $paymentMethod = $payment->paymentMethod;
        $dataVaultToken = $paymentMethod->getMetadata(CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value);

        // Context card data (from startPaymentChallengeWithCard) takes priority — never stored in DB.
        // Fallback to saved PaymentMethod metadata for stored-card flows.
        $cardNumber = $context['card_number'] ?? ($dataVaultToken ? null : $paymentMethod->getMetadata('card_number'));
        $cvc = $context['cvc'] ?? ($dataVaultToken ? null : $paymentMethod->getMetadata('cvc'));

        $expiration = $dataVaultToken ? null : (
            $paymentMethod->getMetadata('expiration')
            ?? $this->normalizeExpiration($paymentMethod->expiration_date ?? '')
        );

        $termUrl = $this->termUrl($payment);
        $baseMethodUrl = (string) ($this->app->get(ConfigurationEnum::AZUL_3DS_METHOD_NOTIFICATION_URL->value) ?? '');
        $methodUrl = $baseMethodUrl
            ? $baseMethodUrl . (str_contains($baseMethodUrl, '?') ? '&' : '?') . 'payment_id=' . $payment->id
            : '';

        $threeDSAuth = [
            'TermUrl' => $termUrl,
            'MethodNotificationUrl' => $methodUrl,
            'RequestorChallengeIndicator' => $context['requestor_challenge_indicator'] ?? '01',
        ];

        // On retry (after the 3DS method iframe step), the payment already has the azulOrderId stored.
        $azulOrderId = $payment->payment_intent_id ?: null;

        $browserInfo = $this->buildBrowserInfo($context['browser_info'] ?? []);

        return new AzulPaymentRequest(
            channel: (string) ($this->app->get(ConfigurationEnum::AZUL_CHANNEL->value) ?? 'EC'),
            store: (string) ($this->app->get(ConfigurationEnum::AZUL_STORE->value) ?? ''),
            cardNumber: $cardNumber,
            expiration: $expiration ?? '',
            cvc: $cvc,
            posInputMode: 'E-Commerce',
            trxType: TransactionTypeEnum::SALE,
            amount: $this->toCents($order->getTotalDueAmount()),
            itbis: $this->toCents($order->getTotalTaxAmount()),
            orderNumber: (string) $order->order_number,
            customOrderId: (string) $order->id,
            dataVaultToken: $dataVaultToken,
            saveToDataVault: $dataVaultToken ? '0' : '1',
            forceNo3DS: '',
            azulOrderId: $azulOrderId,
            threeDSAuth: $threeDSAuth,
            cardHolderInfo: $context['card_holder_info'] ?? $this->buildCardHolderInfo($payment, $order),
            browserInfo: $browserInfo,
        );
    }

    private function buildBrowserInfo(array $input): array
    {
        $request = request();

        return array_filter([
            'AcceptHeader' => $input['accept_header'] ?? $request->header('Accept') ?? '*/*',
            'IPAddress' => $input['ip_address'] ?? IPInfo::getClientIp($request),
            'Language' => $input['language'] ?? $request->header('Accept-Language') ?? 'en-US',
            'ColorDepth' => $input['color_depth'] ?? '24',
            'ScreenWidth' => $input['screen_width'] ?? '1920',
            'ScreenHeight' => $input['screen_height'] ?? '1080',
            'TimeZone' => $input['time_zone'] ?? '0',
            'UserAgent' => $input['user_agent'] ?? $request->userAgent() ?? '',
            'JavaScriptEnabled' => $input['javascript_enabled'] ?? 'true',
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function buildCardHolderInfo(Payments $payment, Order $order): ?array
    {
        $meta = $payment->paymentMethod->metadata ?? [];

        $city = $meta['city'] ?? null;
        $state = $meta['state'] ?? null;
        $country = $meta['country'] ?? null;
        $zip = $meta['zip_code'] ?? null;
        $address = $meta['address'] ?? null;
        $address2 = $meta['address2'] ?? null;
        $address3 = $meta['address3'] ?? null;
        $name = trim(($meta['firstname'] ?? '') . ' ' . ($meta['lastname'] ?? ''));
        $phoneMobile = $meta['phone'] ?? $meta['phone_mobile'] ?? null;
        $phoneHome = $meta['phone_home'] ?? null;
        $phoneWork = $meta['phone_work'] ?? null;
        $email = $meta['email'] ?? $order->user_email ?? null;

        if (! $city && ! $address && ! $name && ! $email) {
            return null;
        }

        $info = [];

        if ($name) {
            $info['Name'] = $name;
        }
        if ($email) {
            $info['Email'] = $email;
        }
        if ($phoneMobile) {
            $info['PhoneMobile'] = $phoneMobile;
        }
        if ($phoneHome) {
            $info['PhoneHome'] = $phoneHome;
        }
        if ($phoneWork) {
            $info['PhoneWork'] = $phoneWork;
        }
        if ($address) {
            $info['BillingAddressLine1'] = $address;
        }
        if ($address2) {
            $info['BillingAddressLine2'] = $address2;
        }
        if ($address3) {
            $info['BillingAddressLine3'] = $address3;
        }
        if ($city) {
            $info['BillingAddressCity'] = $city;
        }
        if ($state) {
            $info['BillingAddressState'] = $state;
        }
        if ($country) {
            $info['BillingAddressCountry'] = $country;
        }
        if ($zip) {
            $info['BillingAddressZip'] = $zip;
        }

        // Mirror billing → shipping when no separate shipping address is provided
        if ($address) {
            $info['ShippingAddressLine1'] = $address;
        }
        if ($address2) {
            $info['ShippingAddressLine2'] = $address2;
        }
        if ($address3) {
            $info['ShippingAddressLine3'] = $address3;
        }
        if ($city) {
            $info['ShippingAddressCity'] = $city;
        }
        if ($state) {
            $info['ShippingAddressState'] = $state;
        }
        if ($country) {
            $info['ShippingAddressCountry'] = $country;
        }
        if ($zip) {
            $info['ShippingAddressZip'] = $zip;
        }

        return $info;
    }

    private function assertSupportedCurrency(Order $order): void
    {
        if (strtoupper(trim((string) $order->currency)) !== CurrencyEnum::DOP->value) {
            throw new ValidationException(
                'Azul only supports ' . CurrencyEnum::DOP->value . ' currency; order ' . $order->getId() . ' has currency ' . $order->currency
            );
        }
    }

    private function buildSaleRequest(Payments $payment, Order $order): AzulPaymentRequest
    {
        $paymentMethod = $payment->paymentMethod;
        $dataVaultToken = $paymentMethod->getMetadata(CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value);

        // When using DataVaultToken, Azul docs say NOT to send CardNumber or Expiration.
        // Only compute expiration for raw-card (non-token) flows.
        $expiration = $dataVaultToken ? null : (
            $paymentMethod->getMetadata('expiration')
            ?? $this->normalizeExpiration($paymentMethod->expiration_date ?? '')
        );

        return new AzulPaymentRequest(
            channel: (string) ($this->app->get(ConfigurationEnum::AZUL_CHANNEL->value) ?? 'EC'),
            store: (string) ($this->app->get(ConfigurationEnum::AZUL_STORE->value) ?? ''),
            cardNumber: $dataVaultToken ? null : $paymentMethod->getMetadata('card_number'),
            expiration: $expiration ?? '',
            cvc: $dataVaultToken ? null : $paymentMethod->getMetadata('cvc'),
            posInputMode: 'E-Commerce',
            trxType: TransactionTypeEnum::SALE,
            amount: $this->toCents($order->getTotalDueAmount()),
            itbis: $this->toCents($order->getTotalTaxAmount()),
            orderNumber: (string) $order->order_number,
            customOrderId: (string) $order->id,
            dataVaultToken: $dataVaultToken,
            saveToDataVault: $dataVaultToken ? '0' : '1',
        );
    }

    /**
     * Remove sensitive card fields before logging per PCI DSS and Azul requirements.
     * Card numbers are masked; CVC/CVV are removed entirely.
     */
    private function sanitizeRequest(array $request): array
    {
        unset($request['CVC'], $request['CVV']);

        if (isset($request['CardNumber'])) {
            $request['CardNumber'] = '****' . substr((string) $request['CardNumber'], -4);
        }

        return $request;
    }

    private function toCents(float $amount): string
    {
        return str_pad((string) (int) round($amount * 100), 3, '0', STR_PAD_LEFT);
    }

    /**
     * When Azul returns a DataVaultToken (SaveToDataVault=1), persist it on the
     * PaymentMethod so future charges can use the token instead of raw card data.
     */
    private function persistVaultToken(Payments $payment, AzulPaymentResponse $response): void
    {
        $brand = $response->brand ?: null;
        $lastFour = ! empty($response->maskedCardNumber) ? substr($response->maskedCardNumber, -4) : null;

        if ($brand && empty($payment->payment_method_brand)) {
            $payment->payment_method_brand = $brand;
        }
        if ($lastFour && empty($payment->payment_method_last_four)) {
            $payment->payment_method_last_four = $lastFour;
        }
        if ($payment->isDirty(['payment_method_brand', 'payment_method_last_four'])) {
            $payment->save();
        }

        if (empty($response->dataVaultToken) || ! $payment->paymentMethod) {
            return;
        }

        $paymentMethod = $payment->paymentMethod;

        $paymentMethod->stripe_card_id = $response->dataVaultToken;
        $paymentMethod->payment_methods_brand = $brand ?: $paymentMethod->payment_methods_brand;

        if ($lastFour) {
            $paymentMethod->payment_ending_numbers = $lastFour;
        }

        if (! empty($response->expiration)) {
            $paymentMethod->expiration_date = $response->expiration;
        }

        $paymentMethod->metadata = array_merge(
            $paymentMethod->metadata ?? [],
            [
                CustomFieldEnum::AZUL_DATA_VAULT_TOKEN->value => $response->dataVaultToken,
                'brand' => $brand ?: ($paymentMethod->metadata['brand'] ?? null),
                'masked_card_number' => $response->maskedCardNumber ?: null,
                'expiration' => $response->expiration ?: ($paymentMethod->metadata['expiration'] ?? null),
            ]
        );

        $paymentMethod->save();
    }

    /**
     * Build the vault token data block returned to the caller so they can save
     * a new PaymentMethod from it.
     */
    private function buildVaultTokenData(AzulPaymentResponse $response): ?array
    {
        if (empty($response->dataVaultToken)) {
            return null;
        }

        return [
            'token' => $response->dataVaultToken,
            'brand' => $response->brand,
            'last_four' => substr($response->maskedCardNumber, -4),
            'expiration' => $response->expiration,
        ];
    }
}
