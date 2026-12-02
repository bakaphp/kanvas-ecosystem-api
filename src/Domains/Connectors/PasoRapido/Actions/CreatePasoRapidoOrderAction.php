<?php

namespace Kanvas\Connectors\PasoRapido\Actions;

use Baka\Support\Str;
use Exception;
use GuzzleHttp\Exception\RequestException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\EchoPay\Enums\CustomFieldEnum as EchoPayCustomFieldEnum;
use Kanvas\Connectors\PasoRapido\DataTransferObject\PaymentConfirmData;
use Kanvas\Connectors\PasoRapido\Enums\CustomFieldEnum;
use Kanvas\Connectors\PasoRapido\Jobs\StorePasoRapidoInvoicePdfJob;
use Kanvas\Connectors\PasoRapido\Services\PasoRapidoService;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Throwable;

class CreatePasoRapidoOrderAction
{
    public function __construct(
        protected Apps $app,
        protected Order $order,
        protected ?PasoRapidoService $pasoRapidoService = null,
        protected ?string $bankTransaction = null,
    ) {
    }

    public function execute(): array
    {
        if (($this->order->metadata['data']['is_bulk_recharge'] ?? false) === true) {
            $this->order->set(EchoPayCustomFieldEnum::ECHO_PAY_SHOULD_CAPTURE->value, 0);

            return [
                'status' => 'error',
                'message' => 'Bulk recharge orders must be paid from wallet, not card.',
                'data' => ['order' => $this->order->getId()],
            ];
        }

        if (! isset($this->order->metadata['data']['paso_rapido_tag'])) {
            return [
                'order' => $this->order->getId(),
                'status' => 'error',
                'message' => 'Paso Rapido tag not found',
            ];
        }

        if ($this->order->get(CustomFieldEnum::PASO_RAPIDO_PAYMENT_STATUS->value) === PaymentStatusEnum::PAID->value) {
            return [
                'status' => 'success',
                'message' => 'Payment already confirmed',
                'data' => [
                    'order' => $this->order->getId(),
                ],
            ];
        }

        $tag = $this->order->metadata['data']['paso_rapido_tag'];

        $company = $this->order->company;

        // corporate purchases are invoiced to the provider company, not the branch one
        $fiscalCompany = $this->order->providerCompanies
            ->first(fn (Companies $providerCompany) => (bool) $providerCompany->get('is_corporate'))
            ?? $company;

        $rnc = (bool) $fiscalCompany->get('is_corporate')
            ? trim((string) ($fiscalCompany->get('rnc') ?? ''))
            : '';

        if ($rnc === '') {
            $rnc = trim((string) ($this->order->metadata['data']['rnc'] ?? ''));
        }

        // having a RNC (corporate or on the order) means fiscal credit is wanted; a cedula does not
        $fiscalCredit = $rnc !== '' || (bool) ($this->order->metadata['data']['fiscal_credit'] ?? false);
        $dni = $rnc !== ''
            ? $rnc
            : trim((string) ($this->order->get(CustomFieldEnum::PASO_RAPIDO_DNI->value) ?? ''));

        try {
            $pasoRapidoService = $this->pasoRapidoService ?? new PasoRapidoService($this->app, $company);
            $bankTransaction = $this->bankTransaction();
            $confirmPaymentResponse = $pasoRapidoService->confirmPayment(new PaymentConfirmData(
                reference: $tag,
                bankTransaction: $bankTransaction,
                amount: $this->order->getTotalAmount(),
                fiscalCredit: $fiscalCredit,
                dni: $dni,
            ));

            if ($confirmPaymentResponse->tag) {
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_PAYMENT_STATUS->value, PaymentStatusEnum::PAID->value);
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_PAYMENT_RESPONSE->value, json_encode($confirmPaymentResponse->toArray()));
                $this->order->set(EchoPayCustomFieldEnum::ECHO_PAY_SHOULD_CAPTURE->value, 1);

                $invoice = $confirmPaymentResponse->invoiceDetails;
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_INVOICE_COMMERCIAL_NAME->value, $invoice->commercialName);
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_INVOICE_DOCUMENT->value, $invoice->document);
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_INVOICE_FISCAL_CREDIT->value, $invoice->fiscalCredit ? '1' : '0');
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_INVOICE_NCF->value, $invoice->invoice);
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_INVOICE_PDF->value, $invoice->pdf);
                $this->order->set(CustomFieldEnum::PASO_RAPIDO_INVOICE_REFERENCE->value, $invoice->reference);

                $this->order->metadata = [
                    ...$this->order->metadata ?? [],
                    'data' => [
                        ...$this->order->metadata['data'] ?? [],
                        'invoice' => $invoice->toArray(),
                    ],
                ];
                $this->order->saveQuietly();

                $this->dispatchInvoicePdfStorage($invoice->pdf);

                return [
                    'status' => 'success',
                    'message' => 'Payment confirmed',
                    'data' => [
                        'order' => $this->order->getId(),
                        'tag' => $tag,
                    ],
                ];
            }

            // If no tag returned, treat as failure
            throw new Exception('No tag returned from payment confirmation');
        } catch (Throwable $e) {
            if ($e instanceof RequestException) {
                if ($e->hasResponse()) {
                    $response = $e->getResponse();
                    $errorMessage = Str::trimToNull(json_decode((string) $response->getBody())?->descripcionMensaje ?? null) ?? $e->getMessage();
                } else {
                    $errorMessage = $e->getMessage();
                }
            } else {
                $errorMessage = $e->getMessage();
            }

            $this->order->set(CustomFieldEnum::PASO_RAPIDO_PAYMENT_STATUS->value, PaymentStatusEnum::FAILED->value);
            $this->order->set(CustomFieldEnum::PASO_RAPIDO_PAYMENT_RESPONSE->value, json_encode([
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]));
            $this->order->set(EchoPayCustomFieldEnum::ECHO_PAY_SHOULD_CAPTURE->value, 0);

            return [
                'status' => 'error',
                'message' => $errorMessage,
                'data' => [
                    'tag' => $tag,
                    'order' => $this->order->getId(),
                    'report' => 'fail',
                    'trace' => $e->getTraceAsString(),
                ],
            ];
        }
    }

    private function dispatchInvoicePdfStorage(string $pdf): void
    {
        if (Str::trimToNull($pdf) === null) {
            return;
        }

        try {
            StorePasoRapidoInvoicePdfJob::dispatch($this->order);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function bankTransaction(): string
    {
        $bankTransaction = Str::trimToNull($this->bankTransaction)
            ?? Str::trimToNull(explode(':', (string) $this->order->get(EchoPayCustomFieldEnum::ECHO_PAY_PAYMENT_INTENT_ID->value))[1] ?? null);

        return $bankTransaction ?? throw new Exception('No bank transaction for the authorized card payment');
    }
}
