<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Actions;

use Baka\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\DataTransferObject\RunningResponseClock;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessageReport;
use Kanvas\Intelligence\Notifications\Enums\NotificationTemplateEnum;
use Kanvas\Notifications\Support\NotificationRecipients;
use Kanvas\Notifications\Templates\Blank;

/**
 * Emails the report. The app's recipients get every dealer in one email; a dealer's own recipients get
 * their dealer only.
 */
final class SendFirstMessageReportAction
{
    /** The command prints the rest; an email with thousands of rows is clipped by the reader's client. */
    private const int MAX_ROWS = 200;

    /**
     * @param Companies|null $company the only dealer in the report, when it was run for one
     */
    public function __construct(
        private readonly Apps $app,
        private readonly UnsentFirstMessageReport $report,
        private readonly ?Companies $company = null,
    ) {
    }

    /**
     * @param list<string>|null $emails only these addresses, instead of the saved recipients
     * @return list<string> who it was sent to
     */
    public function execute(?array $emails = null): array
    {
        if ($emails !== null) {
            return $this->send($this->report, $emails, $this->company);
        }

        if ($this->company !== null) {
            return $this->send($this->report, $this->savedFor($this->company), $this->company);
        }

        $getEveryDealer = $this->send($this->report, $this->savedFor($this->app));
        $sent = $getEveryDealer;

        foreach ($this->report->companies() as $company) {
            $dealerOnly = array_udiff($this->savedFor($company), $getEveryDealer, strcasecmp(...));

            $sent = [
                ...$sent,
                ...$this->send($this->report->forCompany($company), array_values($dealerOnly), $company),
            ];
        }

        return array_values(array_unique($sent));
    }

    /**
     * @return list<string>
     */
    private function savedFor(Apps|Companies $owner): array
    {
        return Arr::fromSettingList($owner->get(ConfigurationEnum::FIRST_MESSAGE_REPORT_RECIPIENTS->value));
    }

    /**
     * @param list<string> $emails
     * @return list<string>
     */
    private function send(UnsentFirstMessageReport $report, array $emails, ?Companies $company = null): array
    {
        $rows = $report->rows();
        $emails = NotificationRecipients::filterEmails(
            array_values(array_unique(array_filter(
                $emails,
                static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ))),
            $this->app
        );

        $clocks = $report->clocksRunning;

        if (($rows->isEmpty() && $clocks->isEmpty()) || $emails === []) {
            return [];
        }

        $notification = new Blank(
            NotificationTemplateEnum::FIRST_MESSAGE_REPORT->value,
            [
                'app' => $this->app,
                'company' => $company,
                'dealer' => $company?->name,
                'days' => $report->days,
                'sent' => $report->totalSent(),
                'not_sent' => $rows->count(),
                'to_review' => $report->totalToReview(),
                'reasons' => $rows
                    ->countBy(fn (UnsentFirstMessage $row): string => $row->reason)
                    ->sortDesc()
                    ->map(fn (int $count, string $reason): array => [
                        'reason' => $reason,
                        'count' => $count,
                        'needs_review' => $rows->firstWhere('reason', $reason)->needsReview,
                    ])
                    ->values()
                    ->all(),
                'dealers' => $company === null ? $report->byDealer() : [],
                'leads' => $rows
                    ->take(self::MAX_ROWS)
                    ->map(fn (UnsentFirstMessage $row): array => [
                        ...$row->toArray(),
                        'url' => $row->lead->adminUrl(),
                    ])
                    ->all(),
                'more' => max(0, $rows->count() - self::MAX_ROWS),
                'clocks_stopped' => $report->totalClocksStopped(),
                'clocks_not_stopped' => $clocks->count(),
                'clocks' => $clocks
                    ->take(self::MAX_ROWS)
                    ->map(fn (RunningResponseClock $row): array => [
                        ...$row->toArray(),
                        'url' => $row->lead->adminUrl(),
                    ])
                    ->all(),
            ],
            ['mail'],
            $company ?? $report->companies()->first()
        );
        $notification->setSubject(sprintf(
            'Leads with no first message: %d%s in the last %d days, %s',
            $rows->count(),
            $clocks->isEmpty() ? '' : ', CRM clock not stopped: ' . $clocks->count(),
            $report->days,
            $company?->name ?? $this->app->name
        ));

        foreach ($emails as $email) {
            Notification::route('mail', $email)->notify($notification);
        }

        return $emails;
    }
}
