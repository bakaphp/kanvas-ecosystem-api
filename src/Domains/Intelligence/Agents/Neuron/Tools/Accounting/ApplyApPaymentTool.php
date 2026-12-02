<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Scribe\Payments\Actions\RecordBillPaymentAction;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentRecordedViaEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Override;

/** Applies a disbursement to an existing AP bill in the Kanvas ledger. */
#[AgentTool(name: 'Apply AP Payment', category: 'accounting')]
class ApplyApPaymentTool extends AbstractApplyPaymentTool
{
    protected string $name = 'apply_ap_payment';

    protected ?string $description = 'Applies a disbursement to an existing AP bill (partial or full) in Kanvas. '
        . 'Only call when the user '
        . 'explicitly asks to record a real vendor payment against a bill — never on a whim.';

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $bill_id,
        float $amount,
        string $reference,
        ?string $method = null
    ): array {
        return $this->applyPayment(
            $bill_id,
            $amount,
            $reference,
            $method
        );
    }

    #[Override]
    protected function noun(): string
    {
        return 'bill';
    }

    #[Override]
    protected function resolveDocument(int $id): ?BaseModel
    {
        return $this->findTenantRecordById(Bill::class, $id);
    }

    #[Override]
    protected function allocatePayment(
        BaseModel $document,
        float $amount,
        string $reference,
        PaymentMethodEnum $method,
        array $options = []
    ): Payment {
        /** @var Bill $document */
        return new RecordBillPaymentAction(
            bill: $document,
            amountNative: $amount,
            recordedVia: PaymentRecordedViaEnum::AGENT,
            reference: $reference,
            method: $method,
            user: $this->user,
        )->execute()->payment;
    }
}
