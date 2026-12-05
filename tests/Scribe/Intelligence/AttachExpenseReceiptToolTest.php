<?php

declare(strict_types=1);

namespace Tests\Scribe\Intelligence;

use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AttachExpenseReceiptTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\RecordCompanyCardExpenseTool;
use Kanvas\Scribe\Expenses\Actions\RejectExpenseAction;
use Kanvas\Scribe\Expenses\Enums\ExpenseStatusEnum;
use Kanvas\Scribe\Expenses\Models\Expense;
use Kanvas\Users\Models\Users;
use Tests\Scribe\ScribeTestCase;

final class AttachExpenseReceiptToolTest extends ScribeTestCase
{
    /** The card voucher that follows the itemized bill: both stay on the expense, which is not touched. */
    public function test_adds_a_second_receipt_beside_the_first_without_touching_the_expense(): void
    {
        $employee = $this->seedTestEmployee('attach-receipt');
        $first = $this->createFilesystemRow(extension: 'png', fileType: 'png');
        $expense = $this->fileCardExpense($employee, (int) $first->getKey());
        $second = $this->createFilesystemRow(extension: 'png', fileType: 'png');

        $result = $this->attach($employee, $expense, (int) $second->getKey());

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertSame('attached', $result['status']);
        $this->assertSame(2, $result['receipt_count']);

        $expense->refresh();
        $this->assertSame(ExpenseStatusEnum::PENDING_APPROVAL, $expense->status);
        $this->assertEqualsCanonicalizing(
            [(int) $first->getKey(), (int) $second->getKey()],
            $expense->getFiles()->pluck('filesystem_id')->map(fn ($id): int => (int) $id)->all(),
        );
    }

    public function test_attaching_the_same_file_again_changes_nothing(): void
    {
        $employee = $this->seedTestEmployee('attach-receipt');
        $receipt = $this->createFilesystemRow(extension: 'png', fileType: 'png');
        $expense = $this->fileCardExpense($employee, (int) $receipt->getKey());

        $result = $this->attach($employee, $expense, (int) $receipt->getKey());

        $this->assertSame(ToolOutcomeEnum::NOOP->value, $result['outcome']);
        $this->assertSame('already_attached', $result['status']);
        $this->assertSame(1, $expense->receipts()->count());
    }

    public function test_refuses_an_expense_someone_else_filed(): void
    {
        $owner = $this->seedTestEmployee('attach-receipt-owner');
        $expense = $this->fileCardExpense($owner);
        $colleague = $this->seedTestEmployee('attach-receipt-colleague');

        $result = $this->attach($colleague, $expense, (int) $this->createFilesystemRow()->getKey());

        $this->assertFalse($result['success']);
        $this->assertSame('not_yours_or_missing', $result['status']);
        $this->assertSame(0, $expense->receipts()->count());
    }

    public function test_refuses_a_rejected_expense(): void
    {
        $employee = $this->seedTestEmployee('attach-receipt');
        $expense = $this->fileCardExpense($employee);
        new RejectExpenseAction(expense: $expense, rejector: static::$cachedUser, reason: 'Not a business expense')
            ->execute();

        $result = $this->attach($employee, $expense->refresh(), (int) $this->createFilesystemRow()->getKey());

        $this->assertFalse($result['success']);
        $this->assertSame('expense_closed', $result['status']);
        $this->assertSame(0, $expense->receipts()->count());
    }

    /** A file id the model invented, or one from another company, must not reach the expense. */
    public function test_refuses_a_file_from_another_company(): void
    {
        $employee = $this->seedTestEmployee('attach-receipt');
        $expense = $this->fileCardExpense($employee);
        $foreign = $this->createFilesystemRow(companiesId: $this->company->getId() + 100000);

        $result = $this->attach($employee, $expense, (int) $foreign->getKey());

        $this->assertSame(ToolOutcomeEnum::NOT_FOUND->value, $result['outcome']);
        $this->assertSame(0, $expense->receipts()->count());
    }

    /** The AP agent reads inbound email: a turn the agent runs on its own must not attach anything. */
    public function test_refuses_on_an_agents_own_turn(): void
    {
        $agentUser = $this->seedTestEmployee('agent-identity');
        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['name' => 'Polly', 'user_id' => $agentUser->getId()]);
        $expense = $this->fileCardExpense($agentUser);

        $result = new AttachExpenseReceiptTool()
            ->withContext(
                $this->kanvasApp,
                $this->company,
                $agentUser,
                $agent,
            )
            ->__invoke(expense_id: $expense->getId(), filesystem_id: (int) $this->createFilesystemRow()->getKey());

        $this->assertSame('agent_caller', $result['status']);
        $this->assertSame(0, $expense->receipts()->count());
    }

    private function fileCardExpense(Users $employee, ?int $filesystemId = null): Expense
    {
        $result = new RecordCompanyCardExpenseTool()
            ->withContext($this->kanvasApp, $this->company, $employee)
            ->__invoke(
                amount: 11.00,
                description: 'Lunch on a work trip',
                expense_date: '2026-06-15',
                merchant: 'Hotel bar',
                filesystem_id: $filesystemId,
            );

        return Expense::getById($result['expense_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function attach(Users $caller, Expense $expense, int $filesystemId): array
    {
        return new AttachExpenseReceiptTool()
            ->withContext($this->kanvasApp, $this->company, $caller)
            ->__invoke(expense_id: $expense->getId(), filesystem_id: $filesystemId);
    }
}
