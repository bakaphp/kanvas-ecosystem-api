<?php

declare(strict_types=1);

namespace App\Console\Commands\Scribe;

use Baka\Support\Money;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Scribe\Invoices\Actions\RepairInvoiceFxRateAction;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceFxRepair;
use Kanvas\Scribe\Invoices\Services\MisbookedInvoiceFxRateService;
use Kanvas\Scribe\Ledger\Services\AccountResolverService;
use Throwable;

/**
 * Lists, and with --apply books again, the invoices of one company that were booked at a rate of 1 in a ledger of
 * another currency. Without --apply nothing is written.
 */
class RepairInvoiceFxRatesCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'scribe:repair-invoice-fx-rates {app_id} {company_id}
        {--apply : Book them again; without it nothing changes}';

    protected $description = 'Book again at the right rate the invoices booked at 1 in a ledger of another currency';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);
        $company = Companies::getById((int) $this->argument('company_id'));
        $ledger = (string) new AccountResolverService()->ledgerCurrency($app, $company);
        $apply = (bool) $this->option('apply');

        $plan = new MisbookedInvoiceFxRateService()->plan($app, $company);
        if ($plan === []) {
            $this->info("No invoice of company {$company->getId()} is booked at 1 in a ledger of another currency.");

            return self::SUCCESS;
        }

        $this->table(
            ['Invoice', 'Number', 'Status', 'Total', 'Rate', 'From', "Now ({$ledger})", "After ({$ledger})", 'Action'],
            array_map(fn (InvoiceFxRepair $row): array => $this->row($row, $ledger), $plan)
        );

        $repairable = array_values(array_filter($plan, fn (InvoiceFxRepair $row): bool => $row->repairable()));
        $left = count($plan) - count($repairable);
        $this->line(sprintf('%d to book again, %d left for a person.', count($repairable), $left));

        if (! $apply) {
            $this->warn('Dry run: nothing was changed. Run again with --apply to book them again.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($repairable as $row) {
            try {
                new RepairInvoiceFxRateAction(invoice: $row->invoice, rate: (float) $row->rate)->execute();
                $this->info("Invoice {$row->invoice->getId()} booked again at {$row->rate}.");
            } catch (Throwable $e) {
                $failed++;
                $this->error("Invoice {$row->invoice->getId()} not changed: {$e->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function row(InvoiceFxRepair $row, string $ledger): array
    {
        $invoice = $row->invoice;

        return [
            (string) $invoice->getId(),
            (string) $invoice->invoice_number,
            $invoice->document_status->value,
            Money::format((float) $invoice->total_native, $invoice->currency),
            $row->rate !== null ? (string) $row->rate : '—',
            (string) $row->rateSource,
            Money::format($row->totalBaseNow, $ledger),
            $row->totalBaseAfter !== null ? Money::format($row->totalBaseAfter, $ledger) : '—',
            $row->repairable() ? 'book again' : 'skip: ' . $row->skipReason,
        ];
    }
}
