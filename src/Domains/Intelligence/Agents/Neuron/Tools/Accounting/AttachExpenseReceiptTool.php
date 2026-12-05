<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesExpenseForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesFilesystemForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Expenses\Actions\AttachExpenseReceiptAction;
use Kanvas\Scribe\Expenses\Exceptions\InvalidExpenseTransitionException;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * Adds a receipt to an expense already filed, without editing, voiding or refiling it: the card
 * voucher that follows the itemized bill, a page scanned the next day. Each receipt gets its own file
 * slot, so it lands beside the ones already there.
 *
 * Only on the caller's own expense and only with a person asking: an agent that reads inbound email
 * must not staple whatever it was sent to somebody's expense.
 */
#[AgentTool(name: 'Attach Expense Receipt', category: 'accounting')]
class AttachExpenseReceiptTool extends Tool
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use ResolvesExpenseForTool;
    use ResolvesFilesystemForTool;
    use TrackByInputs;

    protected string $name = 'attach_expense_receipt';

    protected ?string $description = 'Adds another photo or file to an expense that is already filed (a card '
        . 'voucher, a second page, a receipt found later) without changing, voiding or refiling the expense. The '
        . 'file is added beside the receipts already there, never replacing them. Only for an expense YOU filed or '
        . 'paid, and not once it is voided or rejected. Call it once per file.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'expense_id',
                type: PropertyType::INTEGER,
                description: 'The expense to add the file to: the expense_id returned when it was filed.',
                required: true,
            ),
            new ToolProperty(
                name: 'filesystem_id',
                type: PropertyType::INTEGER,
                description: 'The file to add, from an `[Attached file...]` marker on this turn.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $expense_id, int $filesystem_id): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('expense');
        }

        $guidance = 'Say plainly that NOTHING was attached.';
        $user = $this->humanCallerOrDenial('attach a receipt', $guidance);

        if (is_array($user)) {
            return $user;
        }

        $expense = $this->resolveOwnExpenseOrError($expense_id, $user->getId());

        if (is_array($expense)) {
            return $this->denied((string) $expense['message'], ['status' => 'not_yours_or_missing'], $guidance);
        }

        $file = $this->findTenantFile($filesystem_id);

        if ($file === null) {
            return $this->notFound(
                [
                    'status' => 'file_not_found',
                    'message' => "No file with filesystem_id {$filesystem_id} for this company.",
                ],
                guidance: $guidance . ' Use the filesystem_id from the attachment marker on this turn.',
            );
        }

        if ($expense->receipts()->where('filesystem_id', $file->getKey())->exists()) {
            return $this->noop(
                ['status' => 'already_attached', 'expense_id' => $expense->getId()],
                guidance: 'That file is already on this expense. Do not call this again for it.',
            );
        }

        try {
            new AttachExpenseReceiptAction(
                expense: $expense,
                filesystem: $file,
                user: $user,
                metadata: ['attached_via' => 'agent'],
            )->execute();
        } catch (InvalidExpenseTransitionException $e) {
            return $this->denied($e->getMessage(), ['status' => 'expense_closed'], $guidance);
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'I could not attach that file: ' . $e->getMessage(),
                ['status' => 'not_attached'],
                $guidance
            );
        }

        return $this->ok([
            'status' => 'attached',
            'expense_id' => $expense->getId(),
            'expense_number' => $expense->expense_number,
            'receipt_count' => $expense->receipts()->count(),
        ]);
    }
}
