<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Scribe\PaymentReceipts\Actions\CreatePaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\DataTransferObject\PaymentReceipt as PaymentReceiptData;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\PaymentReceipts\Services\PaymentReceiptPdfService;
use Kanvas\Scribe\Payments\Models\Payment;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Generate Payment Receipt', category: 'accounting')]
class GeneratePaymentReceiptTool extends Tool
{
    use FindsTenantRecordForTool;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'generate_payment_receipt';

    protected ?string $description = 'Issues the payment receipt for a customer payment that is confirmed and applied to '
        . 'invoices, and returns it as a PDF. One receipt covers every invoice the payment paid; asking again for the '
        . 'same payment returns the same receipt. Call it right after apply_ar_payment, with the payment_id it returned. '
        . 'Before calling it, ask the person which bank received the money (BHD is the usual one) and who is '
        . 'receiving it, for a transfer whether it was national or international, and for a transfer or cheque the '
        . 'bank\'s reference or the cheque number. It refuses a payment that is not confirmed, a receipt with no '
        . 'receiving bank, and a bank transfer with no national or international.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'payment_id',
                type: PropertyType::INTEGER,
                description: 'The Kanvas payment_id returned by apply_ar_payment. Never guess it.',
                required: true,
            ),
            new ToolProperty(
                name: 'receiving_bank',
                type: PropertyType::STRING,
                description: 'The bank the money went into, as the person told you (BHD is the usual one). Ask for '
                    . 'it; never assume it.',
                required: false,
            ),
            new ToolProperty(
                name: 'transfer_scope',
                type: PropertyType::STRING,
                description: 'For a bank transfer: "national" or "international", as the person told you. Ask for '
                    . 'it; leave it out for a cheque, cash or card.',
                required: false,
            ),
            new ToolProperty(
                name: 'received_by',
                type: PropertyType::STRING,
                description: 'Who receives the money, printed under Recibido por. Ask the person; leave it out only '
                    . 'to use the company\'s configured name.',
                required: false,
            ),
            new ToolProperty(
                name: 'payer_bank',
                type: PropertyType::STRING,
                description: 'The customer\'s bank, only when the payment or remittance names it.',
                required: false,
            ),
            new ToolProperty(
                name: 'instrument_number',
                type: PropertyType::STRING,
                description: 'The bank\'s transfer reference or the cheque number, as the payment or the person '
                    . 'gives it.',
                required: false,
            ),
            new ToolProperty(
                name: 'instrument_date',
                type: PropertyType::STRING,
                description: 'The date on the cheque or transfer as YYYY-MM-DD, only when it names one.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $payment_id,
        ?string $receiving_bank = null,
        ?string $transfer_scope = null,
        ?string $received_by = null,
        ?string $payer_bank = null,
        ?string $instrument_number = null,
        ?string $instrument_date = null,
    ): array {
        $user = $this->contextUser();

        if ($user === null) {
            return $this->failure(
                'no_user_context',
                'No acting user in scope, so the receipt cannot be stored against this company.'
            );
        }

        $payment = $this->findTenantRecordById(Payment::class, $payment_id);

        if ($payment === null) {
            return $this->failure(
                'payment_not_found',
                "No payment {$payment_id} for this company. Use the payment_id apply_ar_payment returned."
            );
        }

        try {
            $instrumentDate = $instrument_date === null ? null : Carbon::parse($instrument_date);
        } catch (InvalidFormatException) {
            return $this->failure(
                'invalid_instrument_date',
                "\"{$instrument_date}\" is not a date. Pass instrument_date as YYYY-MM-DD, or leave it out."
            );
        }

        $transferScope = $transfer_scope === null
            ? null
            : TransferScopeEnum::tryFrom(strtolower(trim($transfer_scope)));

        if ($transfer_scope !== null && $transferScope === null) {
            return $this->failure(
                'invalid_transfer_scope',
                "\"{$transfer_scope}\" is not a transfer type. Pass transfer_scope as national or international."
            );
        }

        try {
            $receipt = new CreatePaymentReceiptAction(
                new PaymentReceiptData(
                    app: $this->app,
                    company: $this->company,
                    user: $user,
                    payment: $payment,
                    receivingBank: $receiving_bank,
                    transferScope: $transferScope,
                    payerBank: $payer_bank,
                    instrumentNumber: $instrument_number,
                    instrumentDate: $instrumentDate,
                    receivedBy: $received_by,
                )
            )->execute();

            $file = new PaymentReceiptPdfService($receipt)->existingOrGenerate($user);
        } catch (ValidationException $e) {
            return $this->failure('not_receivable', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->failure(
                'receipt_failed',
                'Could not produce the receipt: ' . $e->getMessage()
                . ' Asking again for the same payment is safe; its number is not spent twice.'
            );
        }

        return [
            'generated' => true,
            'receipt_id' => $receipt->getId(),
            'receipt_number' => $receipt->receipt_number,
            'customer' => $receipt->customer_name,
            'amount' => $receipt->amount,
            'currency' => $receipt->currency,
            'invoices' => array_column($receipt->invoices, 'invoice_number'),
            'filesystem_id' => $file->getId(),
            'file_url' => $file->url,
            'file_name' => $file->name,
            'message' => 'Receipt issued and its PDF stored. Hand the person a link with get_file_link, never the '
                . 'raw id.',
        ];
    }

    /**
     * @return array{generated: false, reason: string, message: string}
     */
    private function failure(string $reason, string $message): array
    {
        return ['generated' => false, 'reason' => $reason, 'message' => $message];
    }
}
