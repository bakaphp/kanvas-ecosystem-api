<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Money;
use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesFilesystemForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\PdfIngest\Actions\RouteCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoClientResolver;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoParser;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Internal agents only: it reads any file of the company by id.
 */
#[AgentTool(name: 'Submit Customer PO', category: 'commerce')]
class SubmitCustomerPoTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesFilesystemForTool;
    use TrackByInputs;

    protected string $name = 'submit_customer_po';

    protected ?string $description = 'Turns a purchase order a CUSTOMER sent (PDF, photo, CSV, Excel, or typed in a '
        . 'message) into a sales order in Kanvas: read, matched to our catalog, priced for that customer and checked '
        . 'for stock. Give the file (filesystem_id), the inbound message (message_id) to take its attachments, or the '
        . 'PO text (po_text). It answers with the sales order and what is left to settle before it can be confirmed '
        . '(resolve_customer_po_line for a line, confirm_customer_order once nothing is open), or with what it needs '
        . 'from the person (which customer, which column is which). Never invent a customer, a quantity or a price.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'filesystem_id',
                type: PropertyType::INTEGER,
                description: 'The PO file the person sent or dropped.',
                required: false,
            ),
            new ToolProperty(
                name: 'message_id',
                type: PropertyType::INTEGER,
                description: 'The inbound email the PO came in; its attached files are read.',
                required: false,
            ),
            new ToolProperty(
                name: 'po_text',
                type: PropertyType::STRING,
                description: 'The PO when it is typed in the message instead of attached.',
                required: false,
            ),
            new ToolProperty(
                name: 'customer_organization_id',
                type: PropertyType::INTEGER,
                description: 'The customer (an organization), only when the person said which one it is.',
                required: false,
            ),
            new ToolProperty(
                name: 'po_number',
                type: PropertyType::STRING,
                description: 'With customer_organization_id, for a file whose POs are of different customers: '
                    . 'the PO number that client is for.',
                required: false,
            ),
            new ToolProperty(
                name: 'notes',
                type: PropertyType::STRING,
                description: 'Instructions from the email body, word for word (backorders, delivery, rep notes).',
                required: false,
            ),
            new ToolProperty(
                name: 'sender_email',
                type: PropertyType::STRING,
                description: 'Who sent the email the PO came in.',
                required: false,
            ),
            new ToolProperty(
                name: 'column_map',
                type: PropertyType::STRING,
                description: 'Only when the person corrected which column is which: a JSON object of field → '
                    . 'column header, fields: ' . implode(', ', CustomerPoParser::FIELDS) . '.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?int $filesystem_id = null,
        ?int $message_id = null,
        ?string $po_text = null,
        ?int $customer_organization_id = null,
        ?string $notes = null,
        ?string $sender_email = null,
        ?string $column_map = null,
        ?string $po_number = null,
    ): array {
        if (! $this->hasTenantContext() || $this->contextUser() === null) {
            return $this->tenantContextMissingError('submit a customer PO');
        }

        $client = null;
        if ($customer_organization_id !== null) {
            $client = new CustomerPoClientResolver($this->app, $this->company)
                ->customers()
                ->whereKey($customer_organization_id)
                ->first();

            if ($client === null) {
                return $this->denied(
                    "Organization {$customer_organization_id} is not one of this company's customers.",
                    guidance: 'Ask the person which client the PO is from; never pick one yourself.'
                );
            }
        }

        $files = $this->poFiles($filesystem_id, $message_id);
        if (is_string($files)) {
            return $this->notFound(['message' => $files]);
        }

        $text = Str::trimToNull($po_text);
        if ($files === [] && $text === null) {
            return $this->invalidArgs(
                'Give the PO file (filesystem_id), the email it came in (message_id) or its text (po_text).'
            );
        }

        $columnMap = $column_map !== null ? json_decode($column_map, true) : null;
        $results = [];

        foreach ($files === [] ? [null] : $files as $file) {
            array_push($results, ...$this->submit(new CustomerPoSubmission(
                app: $this->app,
                seller: $this->company,
                submittedBy: $this->contextUser(),
                source: $message_id !== null ? 'email' : 'chat',
                file: $file,
                text: $file === null ? $text : null,
                client: $client,
                notes: Str::trimToNull($notes),
                senderEmail: RouteCustomerPoAction::emailAddress($sender_email),
                sourceReference: $message_id !== null ? (string) $message_id : null,
                columnMap: is_array($columnMap) ? $columnMap : null,
                notify: $this->contextUser(),
                clientPoNumber: Str::trimToNull($po_number),
            )));
        }

        return count($results) === 1 ? $results[0] : $this->together($results);
    }

    /**
     * A file with no sales order is easy to miss inside the list, so the answer for the whole email says it too.
     *
     * @param list<array<string, mixed>> $results
     * @return array<string, mixed>
     */
    private function together(array $results): array
    {
        $unmade = array_filter($results, fn (array $result): bool => ! isset($result['sales_order_id']));

        if (count($unmade) === count($results)) {
            return $this->denied('None of the PO files became a sales order.', ['pos' => $results]);
        }

        $names = implode(', ', array_unique(array_map(
            static fn (array $result): string => trim(
                ($result['file'] ?? '') . (isset($result['po_number']) ? " PO {$result['po_number']}" : '')
            ),
            $unmade
        )));

        return $this->ok(
            ['pos' => $results],
            $unmade === [] ? null : "No sales order was created for: {$names}. Tell the person which and why."
        );
    }

    /**
     * A PO the sales order refuses is an answer for the person, and must not lose the other files of the email.
     *
     * @return list<array<string, mixed>> one per PO the file holds
     */
    private function submit(CustomerPoSubmission $submission): array
    {
        $source = $submission->file === null ? [] : [
            'file' => $submission->file->name,
            'filesystem_id' => $submission->file->getId(),
        ];

        try {
            return array_map(
                fn (CustomerPoIntakeResult $result): array => [...$source, ...$this->describe($result)],
                new ReceiveCustomerPoAction($submission)->execute()->all()
            );
        } catch (ValidationException $e) {
            return [$this->refused($e->getMessage(), $source)];
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function refused(string $why, array $payload): array
    {
        return $this->denied($why, $payload, 'No sales order was created. Tell the person what the PO needs.');
    }

    /**
     * @return list<Filesystem>|string the files, or why they cannot be read
     */
    private function poFiles(?int $filesystemId, ?int $messageId): array|string
    {
        if ($filesystemId !== null) {
            $file = $this->findTenantFile($filesystemId);

            return $file === null ? "File {$filesystemId} is not a file of this company." : [$file];
        }

        if ($messageId === null) {
            return [];
        }

        $message = Message::query()
            ->where('id', $messageId)
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->first();

        if ($message === null) {
            return "Message {$messageId} is not a message of this company.";
        }

        // The link says the file is on the message, not that this company owns it.
        $files = $message->files()
            ->get()
            ->map(fn (Filesystem $file): ?Filesystem => $this->findTenantFile($file->getId()))
            ->filter()
            ->values()
            ->all();

        return $files === []
            ? "Message {$messageId} has no attachments of this company; pass the PO text as po_text."
            : $files;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(CustomerPoIntakeResult $result): array
    {
        $salesOrder = $result->salesOrder;

        if ($result->error !== null) {
            $why = implode(' ', $result->problems);
            $po = ['po_number' => $result->parsed?->poNumber];

            return $result->error instanceof ValidationException
                ? $this->refused($why, $po)
                : $this->failed($why, $po, 'No sales order was created for this PO. Tell the person why.');
        }

        if ($salesOrder === null) {
            return $this->noop(
                [
                    'needs' => $result->problems,
                    'po_number' => $result->parsed?->poNumber,
                    'column_map_read' => $result->parsed?->columnMap,
                ],
                'No sales order was created. Ask the person about: ' . implode(' ', $result->problems)
            );
        }

        $open = $salesOrder->openDifferences();
        $payload = [
            'sales_order_id' => $salesOrder->getId(),
            'order_number' => $salesOrder->order_number,
            'po_number' => $salesOrder->customer_po_number,
            'customer' => $salesOrder->customer?->name,
            'lines' => $salesOrder->lines()->count(),
            'total' => Money::format($salesOrder->order_total, $salesOrder->currency),
            'open_differences' => CustomerPoReviewService::forReader($open),
            'review_url' => CustomerPoConfigurationEnum::reviewUrlFor($salesOrder),
        ];

        if ($result->outcome === CustomerPoIntakeResult::DUPLICATE) {
            return $this->noop(
                $payload,
                'This PO was already received; nothing new was created. Point the person to it.'
            );
        }

        return $this->ok(
            $payload,
            'The sales order is waiting for review; nothing was sent to the client or the ERP. '
                . ($open !== []
                    ? 'Settle each open difference before confirming: resolve_customer_po_line for a line the '
                        . 'catalog could not match or read, resolve_po_difference for a price or quantity the person '
                        . 'clarified. If lines are short of stock, tell the person which and ask whether to go on.'
                    : 'Nothing is open: confirm it with confirm_customer_order when the person says so.')
        );
    }
}
