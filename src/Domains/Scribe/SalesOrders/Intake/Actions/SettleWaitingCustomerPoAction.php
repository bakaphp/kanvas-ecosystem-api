<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Scribe\PdfIngest\Actions\RouteCustomerPoAction;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Users\Models\Users;

/**
 * A PO the inbox left waiting is done once a sales order exists for it, however that came about: a person told
 * an agent which client it is, or the email was sent again. The waiting rows of that same file are linked to
 * the sales order so the list of POs waiting for a person empties itself.
 *
 * Matched by the file row as well as by content: the inbox and the agent hash a file on their own, and the
 * inbox falls back to another hash when the file cannot be fetched.
 */
class SettleWaitingCustomerPoAction
{
    public function __construct(
        private readonly CustomerPoIntakeResult $result,
        private readonly ?string $contentHash,
        private readonly ?Filesystem $file,
        private readonly Users $settledBy,
    ) {
    }

    public function execute(): int
    {
        $fileId = $this->file?->getKey();

        $primary = $this->result->salesOrder;
        if ($primary === null || ($this->contentHash === null && $fileId === null)) {
            return 0;
        }

        $waiting = PdfIngestLog::query()
            ->fromApp($primary->apps_id)
            ->fromCompany($primary->companies_id)
            ->waitingCustomerPo()
            ->where(
                fn (Builder $sameFile) => $sameFile
                    ->when(
                        $this->contentHash !== null,
                        fn (Builder $query) => $query->where('content_sha256', $this->contentHash)
                    )
                    ->when($fileId !== null, fn (Builder $query) => $query->orWhere('filesystem_id', $fileId))
            )
            ->get();

        $others = [];
        foreach ($this->result->others as $other) {
            $id = $other->salesOrder?->getId();
            if ($id !== null && $id !== $primary->getId()) {
                $others[$id] = ['sales_order_id' => $id, 'outcome' => $other->outcome];
            }
        }

        foreach ($waiting as $log) {
            $log->inbound_metadata = [
                ...(array) $log->inbound_metadata,
                RouteCustomerPoAction::OTHER_ORDERS => array_values($others),
                'settled' => [
                    'at' => Carbon::now()->toIso8601String(),
                    'users_id' => $this->settledBy->getId(),
                    'waited_for' => $log->rejected_reason,
                ],
            ];
            $log->linked_entity_type = RouteCustomerPoAction::LINKED_ENTITY_TYPE;
            $log->linked_entity_id = $primary->getId();
            $log->status = PdfIngestStatusEnum::ENTITY_CREATED;
            $log->rejected_reason = null;
            $log->saveOrFail();
        }

        return $waiting->count();
    }
}
