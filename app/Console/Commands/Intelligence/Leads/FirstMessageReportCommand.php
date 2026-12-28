<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Leads;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Leads\Actions\SendFirstMessageReportAction;
use Kanvas\Intelligence\Leads\DataTransferObject\RunningResponseClock;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessageReport;
use Kanvas\Intelligence\Leads\Services\UnsentFirstMessageService;

class FirstMessageReportCommand extends Command
{
    use KanvasJobsTrait;

    private const int CELL_WIDTH = 22;

    protected $signature = 'kanvas:intelligence:first-message-report
                            {app_id : The app}
                            {--company_id= : Only this dealer}
                            {--days=2 : How many days back to look}
                            {--email= : Also email it: alone, to the saved recipients; with addresses (a@x.com,b@y.com), only to those}';

    protected $description = 'List the internet leads that got no first message, or whose CRM clock was not stopped, and why';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $company = $this->option('company_id') ? Companies::getById((int) $this->option('company_id')) : null;
        $report = new UnsentFirstMessageService($app)->report(
            days: max(1, (int) $this->option('days')),
            company: $company,
            onlyAiActive: true,
        );

        $this->printReport($report);

        // `--email` alone and no `--email` both read as null.
        if (! $this->input->hasParameterOption('--email')) {
            return self::SUCCESS;
        }

        $typed = Str::trimToNull($this->option('email'));
        $sent = new SendFirstMessageReportAction($app, $report, $company)->execute(
            $typed === null ? null : Str::commaList($typed)
        );

        $this->info($sent === []
            ? 'Email not sent: no lead to report or no recipient that can get it.'
            : 'Emailed to: ' . implode(', ', $sent));

        return self::SUCCESS;
    }

    private function printReport(UnsentFirstMessageReport $report): void
    {
        $notActive = $report->notActiveByStatus();

        $this->info(sprintf(
            'Active internet leads, last %d days: %d | sent: %d | NOT sent: %d | to review: %d',
            $report->days,
            $report->totalSent() + $report->unsent->count(),
            $report->totalSent(),
            $report->unsent->count(),
            $report->totalToReview()
        ));
        $this->info(sprintf(
            'CRM clock, on leads that got a message from the AI or a salesperson: stopped: %d | NOT stopped: %d',
            $report->totalClocksStopped(),
            $report->clocksRunning->count()
        ));
        $this->line(sprintf(
            'Left out, not active: %d (%s)',
            array_sum($notActive),
            implode(', ', array_map(
                fn (string $status, int $count): string => $status . ' ' . $count,
                array_map('strval', array_keys($notActive)),
                $notActive
            ))
        ));

        $this->newLine();
        $this->table(['Leads', 'Reason', 'Came by', 'Old in CRM', 'CRM date unknown'], $report->byReason());
        $this->table(['Dealer', 'Not sent', 'Total', 'Top reason', 'Clock not stopped'], $report->byDealer());
        $this->line('❌ No first message from the AI:');
        $this->table(
            ['Message', 'Lead', 'Name', 'Dealer', 'Source', 'In Kanvas', 'In CRM', 'Came by', 'Status',
                'Reach-out', 'Email', 'Cell', 'Channel', 'Salesperson', 'Follow-up', 'AI on arrival', 'Reason', 'Review'],
            $report->rows()->map(fn (UnsentFirstMessage $row): array => $this->cells($row))->all()
        );

        if ($report->clocksRunning->isNotEmpty()) {
            $this->line('✅ First message sent, ❌ CRM clock not stopped:');
            $this->table(
                ['Message', 'Clock', 'Lead', 'Name', 'Dealer', 'First message', 'Sent by', 'Why not stopped'],
                $report->clocksRunning
                    ->map(fn (RunningResponseClock $row): array => [
                        'message' => '✅ sent',
                        'clock' => '❌ not stopped',
                        ...$this->shorten($row->toArray(), ['name', 'dealer']),
                    ])
                    ->all()
            );
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    private function cells(UnsentFirstMessage $row): array
    {
        return [
            'message' => '❌ not sent',
            ...$this->shorten($row->toArray(), ['name', 'dealer', 'source', 'status']),
            'needs_review' => $row->needsReview ? 'YES' : '-',
        ];
    }

    /**
     * @param array<string, int|string|null> $cells
     * @param list<string> $columns
     * @return array<string, int|string|null>
     */
    private function shorten(array $cells, array $columns): array
    {
        foreach ($columns as $column) {
            $cells[$column] = mb_strimwidth((string) $cells[$column], 0, self::CELL_WIDTH);
        }

        return $cells;
    }
}
