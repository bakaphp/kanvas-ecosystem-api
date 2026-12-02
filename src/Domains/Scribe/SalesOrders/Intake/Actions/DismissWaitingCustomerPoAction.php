<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;

/**
 * A person takes a customer PO off the waiting list: it was not a PO, or the customer will send it again.
 * Nothing is deleted and nobody is written to. The row keeps what it was waiting for, and the same file sent
 * again is read again, because a dismissed row is never a duplicate.
 */
class DismissWaitingCustomerPoAction
{
    public function __construct(
        private readonly PdfIngestLog $log,
        private readonly UserInterface $dismissedBy,
        private readonly ?string $reason = null,
    ) {
    }

    public function execute(): PdfIngestLog
    {
        $stillWaiting = PdfIngestLog::query()
            ->whereKey($this->log->getKey())
            ->waitingCustomerPo()
            ->exists();

        if (! $stillWaiting) {
            throw new ValidationException('This PO is not waiting for a person any more: there is nothing to dismiss.');
        }

        $reason = Str::trimToNull($this->reason);

        $this->log->inbound_metadata = [
            ...(array) $this->log->inbound_metadata,
            'dismissed' => [
                'at' => Carbon::now()->toIso8601String(),
                'users_id' => $this->dismissedBy->getId(),
                'reason' => $reason,
                'waited_for' => $this->log->rejected_reason,
            ],
        ];
        $this->log->status = PdfIngestStatusEnum::DISMISSED;
        $this->log->rejected_reason = $reason !== null ? "Dismissed: {$reason}" : 'Dismissed.';
        $this->log->saveOrFail();

        return $this->log;
    }
}
