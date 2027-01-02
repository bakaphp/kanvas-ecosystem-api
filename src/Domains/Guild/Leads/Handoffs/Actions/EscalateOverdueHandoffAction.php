<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Actions;

use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Notifications\HandoffOverdueNotification;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffSettingService;
use Kanvas\Notifications\Services\CompanyNameNotificationService;
use Kanvas\Notifications\Support\NotificationRecipients;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A handoff still open past its time: the managers on it are alerted, once. The handoff stays open
 * and keeps being followed until it is resolved or cancelled.
 */
class EscalateOverdueHandoffAction
{
    public const string OVERDUE_EVENT = 'lead.handoff.overdue';

    /** `0` on the company keeps the alert from going out; the handoff is still marked overdue. */
    public const string ALERT_SETTING = 'handoff_overdue_alert';

    public function __construct(
        protected readonly Handoff $handoff,
    ) {
    }

    /**
     * @return bool false when it was not overdue, or another run had already escalated it
     */
    public function execute(): bool
    {
        $now = now();

        // Claimed in one statement: two overlapping runs must not alert the managers twice.
        $claimed = Handoff::query()
            ->whereKey($this->handoff->getKey())
            ->whereNotNull('open_key')
            ->whereNull('escalated_at')
            ->where('due_at', '<', $now)
            ->update(['escalated_at' => $now]);

        if ($claimed === 0) {
            return false;
        }

        $this->handoff->refresh();
        $lead = $this->handoff->lead;
        $alerted = $this->alertsAreOn()
            ? $this->handoff->managers()->filter(
                fn (Users $manager): bool => NotificationRecipients::canReceive($manager, $lead->app)
            )
            : collect();

        // The handoff is already claimed, so an alert that fails is reported and left out of the
        // record instead of stopping the alerts after it.
        $alerted = $alerted->filter(fn (Users $manager): bool => $this->alert($manager))->values();

        if ($alerted->isNotEmpty()) {
            $this->handoff->managers_alerted_at = $now;
            $this->handoff->saveOrFail();
        }

        $lead->emitLedgerEvent(
            self::OVERDUE_EVENT,
            payload: [
                'handoff_id' => $this->handoff->getKey(),
                'need' => $this->handoff->need,
                'urgency' => $this->handoff->urgency->value,
                'due_at' => $this->handoff->due_at?->toIso8601String(),
                'overdue_minutes' => (int) $this->handoff->due_at?->diffInMinutes($now),
                'alerted_user_ids' => $alerted->map(fn (Users $user): int => (int) $user->getId())->values()->all(),
            ],
            actorType: 'System',
        );

        return true;
    }

    private function alert(Users $manager): bool
    {
        $lead = $this->handoff->lead;

        try {
            $notification = new HandoffOverdueNotification($this->handoff, $manager);

            // They turned off every channel this alert goes out on, so nothing would reach them.
            if ($notification->via($manager) === []) {
                return false;
            }

            new CompanyNameNotificationService($lead->company, $lead->app)->send(
                collect([$manager]),
                $notification,
                fn (string $fromCompany) => $notification->getSubject() . $fromCompany
            );
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    private function alertsAreOn(): bool
    {
        return HandoffSettingService::isOn($this->handoff->lead, self::ALERT_SETTING, default: true);
    }
}
