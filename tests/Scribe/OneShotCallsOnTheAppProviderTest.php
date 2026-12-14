<?php

declare(strict_types=1);

namespace Tests\Scribe;

use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Scribe\Banking\Services\GeminiBankStatementExtractorService;
use Kanvas\Scribe\Bills\Services\GeminiExpenseAccountSuggesterService;
use Laravel\Ai\StructuredAnonymousAgent;
use Tests\Intelligence\Concerns\AssertsPromptedOnLlm;

/**
 * Scribe's one-shot model calls take the app's provider and model, and a document is read on the document reader:
 * none of them names a provider of its own.
 */
final class OneShotCallsOnTheAppProviderTest extends ScribeTestCase
{
    use AssertsPromptedOnLlm;

    public function test_the_expense_account_is_suggested_on_the_apps_provider(): void
    {
        StructuredAnonymousAgent::fake([
            ['account_number' => '6100', 'confidence' => 0.8, 'reasoning' => 'Telecom bill.'],
        ]);

        $suggestion = new GeminiExpenseAccountSuggesterService($this->kanvasApp)->suggest(
            'Claro',
            ['Internet service, November'],
            [['account_number' => '6100', 'name' => 'Telecommunications']]
        );

        $this->assertSame('6100', $suggestion['account_number']);
        $this->assertPromptedOn(StructuredAnonymousAgent::class, AgentProviderService::llmForApp($this->kanvasApp));
    }

    public function test_a_bank_statement_is_read_on_the_document_reader(): void
    {
        StructuredRead::fake([
            [
                'account_number' => '****1234',
                'currency' => 'DOP',
                'opening_balance' => 1000,
                'closing_balance' => 900,
                'rows' => [
                    ['date' => '2026-06-03', 'description' => 'Comision', 'debit' => 100, 'credit' => 0],
                ],
            ],
        ]);

        $statement = new GeminiBankStatementExtractorService($this->kanvasApp)
            ->extract("%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj\n<<>>\nendobj\n");

        $this->assertCount(1, $statement->lines);
        $this->assertSame(-100.0, $statement->lines[0]->amount);
        $this->assertPromptedOn(StructuredRead::class, AgentProviderService::documentReadLlm($this->kanvasApp));
    }
}
