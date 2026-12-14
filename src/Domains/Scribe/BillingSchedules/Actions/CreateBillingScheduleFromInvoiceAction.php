<?php

declare(strict_types=1);

namespace Kanvas\Scribe\BillingSchedules\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\BillingSchedules\DataTransferObject\BillingSchedule as BillingScheduleData;
use Kanvas\Scribe\BillingSchedules\DataTransferObject\BillingScheduleLine as BillingScheduleLineData;
use Kanvas\Scribe\BillingSchedules\Enums\BillingCadenceEnum;
use Kanvas\Scribe\BillingSchedules\Models\BillingSchedule;
use Kanvas\Scribe\BillingSchedules\Models\BillingScheduleRun;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoiceLine;

class CreateBillingScheduleFromInvoiceAction
{
    /**
     * @param array<string, mixed> $input
     */
    public function __construct(
        public readonly Invoice $invoice,
        public readonly array $input,
        public readonly ?UserInterface $user = null,
    ) {
    }

    public function execute(): BillingSchedule
    {
        return DB::connection('accounting')->transaction(function (): BillingSchedule {
            // A locking read: getByIdFromCompanyApp() cannot lock, and two requests must not both create.
            $invoice = Invoice::query()
                ->whereKey($this->invoice->getId())
                ->fromApp($this->invoice->apps_id)
                ->fromCompany($this->invoice->companies_id)
                ->notDeleted()
                ->lockForUpdate()
                ->firstOrFail();

            // withTrashed: source_invoice_id is unique, so a deleted schedule still holds the invoice.
            $existing = BillingSchedule::withTrashed()
                ->fromApp($invoice->apps_id)
                ->fromCompany($invoice->companies_id)
                ->where('source_invoice_id', $invoice->getId())
                ->first();

            if ($existing !== null) {
                if ($existing->is_deleted) {
                    throw new ValidationException(
                        'The billing schedule for this invoice was deleted. Create a new schedule instead.'
                    );
                }

                return $existing;
            }

            if (BillingScheduleRun::query()->where('invoice_id', $invoice->getId())->exists()) {
                throw new ValidationException(
                    'This invoice already belongs to a billing schedule. Update that schedule instead.'
                );
            }

            if ($invoice->document_type !== DocumentTypeEnum::INVOICE
                || $invoice->document_status === InvoiceDocumentStatusEnum::VOIDED) {
                throw new ValidationException('Only a non-voided invoice can become recurring.');
            }

            if ($invoice->customer_organization_id === null) {
                throw new ValidationException('Assign a customer before making this invoice recurring.');
            }

            $cadence = BillingCadenceEnum::from(
                (string) ($this->input['cadence'] ?? BillingCadenceEnum::MONTHLY->value)
            );
            if ($cadence === BillingCadenceEnum::ONCE) {
                throw new ValidationException('A recurring invoice needs a monthly, quarterly or yearly cadence.');
            }

            $anchorDay = isset($this->input['anchor_day']) ? (int) $this->input['anchor_day'] : null;
            // With no start date the first new invoice is one period after the original, so it is never billed twice.
            $startDate = isset($this->input['start_date'])
                ? Carbon::parse((string) $this->input['start_date'])->startOfDay()
                : $cadence->nextPeriod(($invoice->issued_date ?? Carbon::today())->copy()->startOfDay(), $anchorDay);
            if ($invoice->issued_date !== null && $startDate->lte($invoice->issued_date)) {
                throw new ValidationException(
                    'The first recurring billing date must be after the original invoice date.'
                );
            }

            $lines = BillingScheduleLineData::forTenant(
                $invoice->lines->map(static fn (InvoiceLine $line): array => [
                    'description' => $line->description,
                    'quantity' => (float) $line->quantity,
                    'unit_price' => (float) $line->unit_price_native,
                    'discount_amount' => (float) $line->discount_amount_native,
                    'tax_amount' => (float) $line->tax_amount_native,
                    'tax_rate' => $line->tax_rate,
                    'item_id' => $line->item_id,
                ])->all(),
                $invoice->app,
                $invoice->company,
            );

            return new CreateBillingScheduleAction(
                data: new BillingScheduleData(
                    app: $invoice->app,
                    company: $invoice->company,
                    customer: Organization::getByIdFromCompanyApp(
                        $invoice->customer_organization_id,
                        $invoice->company,
                        $invoice->app,
                    ),
                    currency: strtoupper($invoice->currency),
                    lines: $lines,
                    cadence: $cadence,
                    start_date: $startDate,
                    end_date: isset($this->input['end_date'])
                        ? Carbon::parse((string) $this->input['end_date'])->startOfDay()
                        : null,
                    anchor_day: $anchorDay,
                    name: Str::trimToNull($this->input['name'] ?? null),
                    net_terms_days: $invoice->net_terms_days,
                    notes: $invoice->notes,
                    sourceInvoice: $invoice,
                ),
                user: $this->user,
            )->execute();
        });
    }
}
