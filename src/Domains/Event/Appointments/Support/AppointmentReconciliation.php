<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Support;

use Illuminate\Support\Carbon;
use Kanvas\Event\Appointments\Enums\OutcomeSourceEnum;
use Kanvas\Event\Appointments\Enums\OutreachEnum;
use Kanvas\Event\Events\Models\Event;

/**
 * What reconciliation did with one appointment, kept in a single custom field on its Event. The Event's
 * status carries the outcome (Completed / Missed); this carries the rest, so every step runs once.
 */
final class AppointmentReconciliation
{
    public const string KEY = 'appointment_reconciliation';

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(
        private readonly Event $event,
        private array $data,
    ) {
    }

    public static function of(Event $event): self
    {
        $raw = $event->get(self::KEY);

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        return new self($event, is_array($raw) ? $raw : []);
    }

    public function checkAttempts(): int
    {
        return (int) ($this->data['check_attempts'] ?? 0);
    }

    public function isUnreconcilable(): bool
    {
        return ($this->data['unreconcilable_day'] ?? null) !== null;
    }

    /**
     * Given up on for that day only: an appointment the CRM later moves to another day is checked again.
     */
    public function isUnreconcilableOn(string $day): bool
    {
        return ($this->data['unreconcilable_day'] ?? null) === $day;
    }

    public function ownerNotifiedAt(): ?Carbon
    {
        return isset($this->data['owner_notified_at']) ? Carbon::parse($this->data['owner_notified_at']) : null;
    }

    public function outreach(): ?OutreachEnum
    {
        return OutreachEnum::tryFrom((string) ($this->data['outreach'] ?? ''));
    }

    public function outreachReason(): ?string
    {
        return $this->data['outreach_reason'] ?? null;
    }

    public function outcomeSource(): ?OutcomeSourceEnum
    {
        return OutcomeSourceEnum::tryFrom((string) ($this->data['outcome_source'] ?? ''));
    }

    /**
     * When the appointment started on the day its outcome was decided: the CRM can move the Event later.
     */
    public function decidedFor(): ?Carbon
    {
        return isset($this->data['decided_for']) ? Carbon::parse($this->data['decided_for']) : null;
    }

    public function isWriteBackPending(): bool
    {
        return (bool) ($this->data['write_back_pending'] ?? false);
    }

    public function recordOutcome(OutcomeSourceEnum $source, ?Carbon $decidedFor): void
    {
        $this->record([
            'outcome_source' => $source->value,
            'decided_for' => $decidedFor?->toIso8601String(),
            'reconciled_at' => now()->toIso8601String(),
        ]);
    }

    public function recordCheck(?string $unreconcilableDay = null): void
    {
        $this->record([
            'check_attempts' => $this->checkAttempts() + 1,
            'last_checked_at' => now()->toIso8601String(),
            'unreconcilable_day' => $unreconcilableDay,
        ]);
    }

    public function recordWriteBack(bool $pending): void
    {
        $this->record(['write_back_pending' => $pending]);
    }

    public function recordOwnerNotified(): void
    {
        $this->record(['owner_notified_at' => now()->toIso8601String()]);
    }

    public function recordOutreach(OutreachEnum $outreach, string $reason): void
    {
        $this->record([
            'outreach' => $outreach->value,
            'outreach_reason' => mb_substr($reason, 0, 255),
            'outreach_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function record(array $changes): void
    {
        $this->data = [...$this->data, ...$changes];
        $this->event->set(self::KEY, $this->data);
    }
}
