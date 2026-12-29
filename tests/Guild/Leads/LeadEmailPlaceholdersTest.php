<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Guild\Customers\Exceptions\NothingToSendException;
use Kanvas\Guild\Leads\Support\LeadEmailPlaceholders;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Communication\Fixtures\FakeLeadEmailBlocks;
use Tests\TestCase;

final class LeadEmailPlaceholdersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['communication.lead_email_blocks' => FakeLeadEmailBlocks::class]);
    }

    #[DataProvider('texts')]
    public function testAPlaceholderLeavesWithItsOwnGapAlone(string $written, string $sent): void
    {
        $this->assertSame($sent, LeadEmailPlaceholders::withoutUnfilled(Content::text($written))->text);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            'between paragraphs' => ["Hi\n\n[UNFILLED]\n\nBye", "Hi\n\nBye"],
            'two in a row' => ["Hi\n\n[UNFILLED]\n\n[FILLED]\n\nBye", "Hi\n\nBye"],
            'inside a sentence' => ['See [UNFILLED] today', 'See today'],
            'spacing elsewhere is kept' => ["VIN    STOCK\n\n\n\nA  B\n\n[UNFILLED]", "VIN    STOCK\n\n\n\nA  B"],
            'none to take out' => ['Two  spaces ', 'Two  spaces '],
        ];
    }

    #[DataProvider('emptyMessages')]
    public function testNothingButPlaceholdersIsNotAMessage(string $text): void
    {
        $this->assertTrue(LeadEmailPlaceholders::isAllThereIs($text));
        $this->expectException(NothingToSendException::class);

        LeadEmailPlaceholders::withoutUnfilled(Content::text($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emptyMessages(): array
    {
        return [
            'plain' => ['[UNFILLED]'],
            'written as HTML' => ['<p>[UNFILLED]</p>'],
        ];
    }
}
