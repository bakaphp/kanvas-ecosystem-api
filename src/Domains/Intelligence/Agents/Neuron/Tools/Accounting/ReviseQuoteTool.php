<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesScribeQuoteForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Quotes\Actions\AdjustQuoteLinesAction;
use Kanvas\Scribe\Quotes\Actions\UpdateQuoteNotesAction;
use Kanvas\Scribe\Quotes\Exceptions\InvalidQuoteTransitionException;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\Quotes\Sow\DataTransferObject\StatementOfWork;
use Kanvas\Scribe\Quotes\Sow\Services\SowConsistencyService;
use Kanvas\Scribe\Support\DataTransferObject\DocumentLineChange;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\ObjectProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * Corrects a quote that is not accepted yet, through the same actions the quote screen uses. A line
 * change is never written onto the quote: it becomes its next revision, a new quote with a new id.
 */
#[AgentTool(name: 'Revise Quote', category: 'accounting')]
class ReviseQuoteTool extends Tool
{
    use ReportsToolOutcome;
    use ResolvesScribeQuoteForTool;
    use TrackByInputs;

    private const string NOTHING_CHANGED = 'Nothing was changed.';

    protected string $name = 'revise_quote';

    protected ?string $description = 'Corrects a DRAFT quote, or a sent one the customer has not answered: add a line, '
        . 'change a line\'s quantity, price or tax rate, remove a line, and replace the notes printed on it. This is '
        . 'how a quote is corrected: never create a second quote in its place. Give only the changes; the other lines '
        . 'stay. All changes apply or none. A line change does not rewrite the quote: it makes its next revision, '
        . 'a DRAFT with a NEW quote_id and new quote_line_ids that replaces the old quote, and the reply gives them. '
        . 'Customer, contact, terms and dates carry over. A Statement of Work carries over too but was written for '
        . 'the old lines: write it again with generate_quote_sow before the revision is sent. Notes alone can only '
        . 'be changed on a draft. An accepted, rejected or expired quote is not revised: create a new one.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'quote_id',
                type: PropertyType::INTEGER,
                description: 'The Kanvas quote id (from create_quote or find_quote).',
                required: true,
            ),
            new ArrayProperty(
                name: 'changes',
                description: 'The line changes, in order. Leave empty when only the notes change.',
                required: false,
                items: new ObjectProperty(
                    name: 'change',
                    description: 'One line change.',
                    properties: [
                        new ToolProperty(
                            name: 'op',
                            type: PropertyType::STRING,
                            description: 'add, update or remove.',
                            required: true,
                            enum: array_column(LineOperationEnum::cases(), 'value'),
                        ),
                        new ToolProperty(
                            name: 'quote_line_id',
                            type: PropertyType::INTEGER,
                            description: 'The line to update or remove (find_quote lists the quote_line_ids).',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'description',
                            type: PropertyType::STRING,
                            description: 'For add: what the line is for. A line is reworded by removing it and '
                                . 'adding it again.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'unit_price',
                            type: PropertyType::NUMBER,
                            description: 'For add (required) and update: price for ONE unit, before tax.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'quantity',
                            type: PropertyType::NUMBER,
                            description: 'For add (1 when left out) and update.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'tax_rate',
                            type: PropertyType::NUMBER,
                            description: 'For add and update: 18 and 0.18 both mean 18%. Left out, an added line '
                                . 'has no tax and an updated one keeps its rate.',
                            required: false,
                        ),
                    ],
                ),
            ),
            new ToolProperty(
                name: 'notes',
                type: PropertyType::STRING,
                description: 'The whole text that prints on the quote afterwards. Leave it out to keep the notes '
                    . 'it has.',
                required: false,
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why the lines change, in a few words; kept in the quote\'s change history.',
                required: false,
            ),
        ];
    }

    /**
     * @param array<int, mixed>|null $changes
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        int $quote_id,
        ?array $changes = null,
        ?string $notes = null,
        ?string $reason = null,
    ): array {
        $quote = $this->resolveQuote($quote_id);

        if (is_array($quote)) {
            return $this->notFound($quote, 'Nothing was changed. Confirm the id with find_quote.');
        }

        $user = $this->contextUser();

        if ($user === null) {
            return $this->denied(
                'No acting user in scope, so the change cannot be recorded for this company.',
                ['reason' => 'no_user_context'],
                self::NOTHING_CHANGED
            );
        }

        $lineChanges = $this->lineChanges($changes ?? []);

        if ($lineChanges === null) {
            return $this->invalidArgs('Every change needs op: add, update or remove. ' . self::NOTHING_CHANGED);
        }

        if ($lineChanges === [] && $notes === null) {
            return $this->invalidArgs('Give at least one line change, or the new notes. ' . self::NOTHING_CHANGED);
        }

        $replaced = $lineChanges !== [] ? $quote : null;
        $revised = $quote;

        // Lines first: the revision they make is a draft, the only status whose notes may be written.
        try {
            if ($replaced !== null) {
                $revised = new AdjustQuoteLinesAction(
                    quote: $quote,
                    user: $user,
                    changes: $lineChanges,
                    reason: $reason,
                )->execute();
            }

            if ($notes !== null) {
                $revised = new UpdateQuoteNotesAction($revised, ['notes' => $notes])->execute();
            }
        } catch (ValidationException | InvalidQuoteTransitionException $e) {
            return $this->denied($e->getMessage(), guidance: self::NOTHING_CHANGED);
        }

        $sowProblems = $this->sowProblems($revised);

        return $this->ok(
            [
                'quote_id' => $revised->getId(),
                'replaces_quote_id' => $replaced?->getId(),
                'revision_number' => (int) $revised->revision_number,
                'status' => $revised->status->value,
                'currency' => $revised->currency,
                'subtotal' => $revised->subtotal_native,
                'tax' => $revised->tax_native,
                'total' => $revised->total_native,
                'notes' => $revised->notes,
                'lines' => $revised->lineSummaries(),
                'has_sow' => $revised->sow_message_id !== null,
                'sow_problems' => $sowProblems,
            ],
            $this->guidance($revised, $replaced, $sowProblems)
        );
    }

    /**
     * @param array<int, mixed> $changes
     *
     * @return list<DocumentLineChange>|null null when a change names no known operation
     */
    private function lineChanges(array $changes): ?array
    {
        $number = static fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        $lineChanges = [];

        foreach ($changes as $change) {
            $operation = is_array($change)
                ? LineOperationEnum::tryFrom(strtolower(trim((string) ($change['op'] ?? ''))))
                : null;

            if ($operation === null) {
                return null;
            }

            $lineChanges[] = new DocumentLineChange(
                operation: $operation,
                lineId: is_numeric($change['quote_line_id'] ?? null) ? (int) $change['quote_line_id'] : null,
                description: Str::trimToNull((string) ($change['description'] ?? '')),
                quantity: $number($change['quantity'] ?? null),
                unitPrice: $number($change['unit_price'] ?? null),
                taxRate: $number($change['tax_rate'] ?? null),
            );
        }

        return $lineChanges;
    }

    /**
     * A revision keeps the SOW of the quote it replaces, and nothing checks it again before a send.
     *
     * @return list<string>
     */
    private function sowProblems(Quote $quote): array
    {
        $message = $quote->sowMessage;

        return $message === null
            ? []
            : new SowConsistencyService()->problems(StatementOfWork::fromMessage($message), $quote);
    }

    /**
     * @param list<string> $sowProblems
     */
    private function guidance(Quote $revised, ?Quote $replaced, array $sowProblems): string
    {
        $guidance = $replaced === null
            ? "The notes of quote_id {$revised->getId()} were replaced; its lines are as they were."
            : "The quote was not rewritten: quote_id {$revised->getId()} is its next revision and replaces "
                . "quote_id {$replaced->getId()}, which is superseded. Use quote_id {$revised->getId()} and its "
                . 'new quote_line_ids from now on, and tell the user the id changed.';

        $guidance .= ' It is a draft: nothing was numbered or sent.';

        if ($replaced === null || $revised->sow_message_id === null) {
            return $guidance;
        }

        return $guidance . ' Its Statement of Work was written for the old lines'
            . ($sowProblems === [] ? '' : ' and no longer matches them (sow_problems)')
            . ": write it again with generate_quote_sow for quote_id {$revised->getId()} before it is sent.";
    }
}
