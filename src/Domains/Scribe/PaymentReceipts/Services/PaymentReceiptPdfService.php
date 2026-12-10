<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PaymentReceipts\Services;

use Baka\Support\AmountInWords;
use Baka\Support\Money;
use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Scribe\Documents\Concerns\AttachesRenderedPdf;
use Kanvas\Scribe\Documents\Services\DocumentIssuerBlock;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Scribe\PaymentReceipts\Enums\ConfigurationEnum;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Templates\Actions\RenderTemplateAction;
use Kanvas\Users\Models\Users;

/**
 * Renders a payment receipt as a one-page Spanish document and attaches the PDF to it.
 *
 * The layout is the `scribe-payment-receipt` Twig row (company, then app, then platform), so a tenant restyles it
 * without code; the packaged file is the fallback.
 */
final class PaymentReceiptPdfService
{
    use AttachesRenderedPdf;

    public const string TEMPLATE_NAME = 'scribe-payment-receipt';
    public const string PACKAGED_TEMPLATE = 'views/pdf/scribe-payment-receipt.twig';
    public const string FIELD_NAME = 'payment_receipt_pdf';

    private const array CURRENCY_LABELS = ['DOP' => 'RD$', 'USD' => 'US$'];
    private const array CURRENCY_NAMES = ['DOP' => 'pesos', 'USD' => 'dólares'];

    public function __construct(private readonly PaymentReceipt $receipt)
    {
    }

    public function existingOrGenerate(Users $user): Filesystem
    {
        return $this->receipt->getFileByName(self::FIELD_NAME)?->filesystem ?? $this->generate($user);
    }

    protected function pdfDocument(): BaseModel
    {
        return $this->receipt;
    }

    public function render(): string
    {
        $renderer = new RenderTemplateAction($this->receipt->app, $this->receipt->company);

        return $renderer->renderNamedOrPackaged(
            self::TEMPLATE_NAME,
            array_merge(['entity' => $this->receipt], $this->viewData()),
            self::PACKAGED_TEMPLATE,
        );
    }

    public function fileName(): string
    {
        $number = (string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->receipt->receipt_number);

        return "recibo-de-pago-{$number}.pdf";
    }

    /**
     * @return array<string, mixed>
     */
    public function viewData(): array
    {
        $receipt = $this->receipt;

        return [
            'number' => $receipt->receipt_number,
            'issued_date' => $this->longDate($receipt->issued_at),
            'customer_name' => $receipt->customer_name,
            'amount' => $this->currencyLabel($receipt->currency) . Money::format($receipt->amount),
            'amount_words' => AmountInWords::spanish(
                $receipt->amount,
                self::CURRENCY_NAMES[$receipt->currency] ?? $receipt->currency
            ),
            'concept' => $this->concept(),
            'payment' => $this->paymentBreakdown(),
            'received_by' => $receipt->received_by,
            'signature' => $this->companyImage(ConfigurationEnum::SIGNATURE_FILE),
            'seal' => $this->companyImage(ConfigurationEnum::SEAL_FILE),
            'issuer' => DocumentIssuerBlock::for($receipt->company),
        ];
    }

    private function companyImage(ConfigurationEnum $file): ?string
    {
        return DocumentIssuerBlock::imageDataUri(
            $this->receipt->company->getFileByName($file->value)?->filesystem?->url
        );
    }

    private function currencyLabel(string $currency): string
    {
        return self::CURRENCY_LABELS[$currency] ?? $currency . ' ';
    }

    private function concept(): string
    {
        $numbers = array_map(
            static fn (array $invoice): string => $invoice['invoice_number'] ?? '#' . $invoice['invoice_id'],
            $this->receipt->invoices
        );

        $concept = (count($numbers) === 1 ? 'Pago fact. No. ' : 'Pago facts. No. ') . implode(', ', $numbers);
        $withheld = Money::sum(0, ...array_map(
            static fn (array $invoice): float => (float) ($invoice['withheld'] ?? 0),
            $this->receipt->invoices
        ));

        // The sum received is the net: without this line it would not add up to the invoices it names.
        return $withheld->isPositive()
            ? $concept . '. Retenciones: ' . $this->currencyLabel($this->receipt->currency) . Money::format($withheld)
            : $concept;
    }

    /**
     * @return array{
     *     receiving_bank: ?string,
     *     method: string,
     *     number_label: ?string,
     *     number: ?string,
     *     date: ?string,
     *     bank: ?string
     * }
     */
    private function paymentBreakdown(): array
    {
        $payment = $this->receipt->payment;

        [$method, $numberLabel] = match ($payment->method) {
            PaymentMethodEnum::WIRE, PaymentMethodEnum::ACH => [
                $this->receipt->transfer_scope?->label() ?? 'Transferencia',
                'Número de referencia',
            ],
            PaymentMethodEnum::CHECK => ['Cheque', 'Cheque No.'],
            PaymentMethodEnum::CASH => ['Efectivo', null],
            PaymentMethodEnum::CARD, PaymentMethodEnum::STRIPE => ['Tarjeta', 'Número de referencia'],
            default => ['Otro', 'Número de referencia'],
        };

        return [
            'receiving_bank' => $this->receipt->receiving_bank,
            'method' => $method,
            'number_label' => $numberLabel,
            'number' => $numberLabel === null
                ? null
                : $this->receipt->instrument_number ?? Str::trimToNull($payment->reference),
            'date' => $this->longDate($this->receipt->instrument_date ?? $payment->payment_date),
            'bank' => $this->receipt->payer_bank,
        ];
    }

    private function longDate(Carbon $date): string
    {
        return $date->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }
}
