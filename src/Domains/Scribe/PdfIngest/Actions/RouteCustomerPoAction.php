<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\PdfIngest\DataTransferObject\PdfIngestInput;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A customer PO from the PO inbox becomes its sales order (ReceiveCustomerPoAction), and the log says how it
 * went: the sales order it made, the one already registered under that PO number, or why a person has to look.
 * A PDF arrives already read by the classifier; a spreadsheet is read by the intake's column map. A file of
 * several POs waits for a person while any of them made no order.
 */
class RouteCustomerPoAction
{
    public const string LINKED_ENTITY_TYPE = 'sales_order';
    public const string OTHER_ORDERS = 'other_sales_orders';

    /**
     * @param array<string, mixed>|null $extracted the classifier's reading; null for a spreadsheet
     */
    public function __construct(
        private readonly PdfIngestLog $log,
        private readonly PdfIngestInput $input,
        private readonly ?array $extracted,
        private readonly ?UserInterface $user,
    ) {
    }

    public function execute(): void
    {
        try {
            $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
                app: $this->input->app,
                seller: $this->input->company,
                submittedBy: $this->submitter(),
                source: 'email',
                file: $this->input->pdf,
                senderEmail: self::emailAddress($this->input->fromEmail),
                sourceReference: $this->input->messageId,
                extracted: $this->extracted,
                notify: $this->input->notifyUser,
                contentHash: $this->log->content_sha256,
            ))->execute();
        } catch (Throwable $e) {
            report($e);
            $this->log->status = PdfIngestStatusEnum::FAILED;
            $this->log->rejected_reason = implode(' ', CustomerPoIntakeResult::failed($e)->problems);

            return;
        }

        $this->record($result);
    }

    private function record(CustomerPoIntakeResult $result): void
    {
        $results = $result->all();
        $outcomes = array_column($results, 'outcome');
        $made = array_values(array_filter(
            $results,
            static fn (CustomerPoIntakeResult $each): bool => $each->salesOrder !== null
        ));
        $waits = in_array(CustomerPoIntakeResult::NEEDS_ATTENTION, $outcomes, true);
        $created = array_find(
            $made,
            static fn (CustomerPoIntakeResult $each): bool => $each->outcome === CustomerPoIntakeResult::CREATED
        );
        $linked = $waits ? null : ($created ?? $made[0] ?? null);
        $problems = array_values(array_unique(array_merge(...array_column($results, 'problems'))));

        // While the file waits, the orders it did make are named too.
        $existing = $waits ? $made : array_filter(
            $made,
            static fn (CustomerPoIntakeResult $each): bool => $each->outcome === CustomerPoIntakeResult::DUPLICATE
        );

        if ($existing !== []) {
            $numbers = array_map(
                static fn (CustomerPoIntakeResult $each): string => $each->salesOrder->order_number,
                $existing
            );
            $problems[] = 'Already a sales order: ' . implode(', ', $numbers) . '.';
        }

        $this->log->linked_entity_type = $linked !== null ? self::LINKED_ENTITY_TYPE : null;
        $this->log->linked_entity_id = $linked?->salesOrder->getId();
        $this->log->status = match (true) {
            $waits => PdfIngestStatusEnum::NEEDS_REVIEW,
            $created !== null => PdfIngestStatusEnum::ENTITY_CREATED,
            default => PdfIngestStatusEnum::IGNORED_DUPLICATE,
        };
        $this->log->rejected_reason = $problems === [] ? null : implode(' ', $problems);

        $unlinked = array_values(array_filter(
            $results,
            static fn (CustomerPoIntakeResult $each): bool => $each !== $linked
        ));

        if ($unlinked !== []) {
            $this->log->inbound_metadata = [
                ...(array) $this->log->inbound_metadata,
                self::OTHER_ORDERS => array_map(
                    static fn (CustomerPoIntakeResult $each): array => $each->salesOrder === null ? [
                        'po_number' => $each->parsed?->poNumber,
                        'outcome' => $each->outcome,
                        'problems' => $each->problems,
                    ] : [
                        'sales_order_id' => $each->salesOrder->getId(),
                        'outcome' => $each->outcome,
                    ],
                    $unlinked
                ),
            ];
        }
    }

    /**
     * "Julie Lynn <julie@artsupplydepo.test>" or a bare address, as Mailgun hands the sender.
     */
    public static function emailAddress(?string $from): ?string
    {
        $from = Str::trimToNull($from);

        if ($from !== null && preg_match('/<([^>]+)>/', $from, $match) === 1) {
            return Str::trimToNull($match[1]);
        }

        return $from;
    }

    private function submitter(): Users
    {
        $user = $this->user instanceof Users ? $this->user : ($this->input->notifyUser ?? $this->input->company->user);

        return $user ?? throw new ValidationException('The company has no owner to file the PO as.');
    }
}
