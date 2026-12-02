<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\ChatHistory;

use Kanvas\Intelligence\Agents\ChatHistory\LeadLabel;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LeadLabelTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function copiedLabels(): array
    {
        return [
            'the reply a customer received' => [
                "[Lead: Jane Rivera Opp] Hi Jane, text the VIN right here.\n\n"
                    . "[Lead: Jane Rivera Opp] <p>I've sent that text to Jane.</p>",
                "Hi Jane, text the VIN right here.\n\n<p>I've sent that text to Jane.</p>",
            ],
            'a label copied twice' => ['[Lead: A] [Lead: A] Hi', 'Hi'],
            'a label that says which lead it is' => [
                LeadLabel::for('Jane Rivera Opp', 'earlier lead #12, Lost') . LeadLabel::for('A', 'this lead') . 'Hi',
                'Hi',
            ],
            'a stored label whose title has brackets' => ['[Lead: 2024 Civic [Used] - financing] Hi', 'Hi'],
            'a very long run of labels' => [str_repeat('[Lead: A] ', 10000) . 'Hi', 'Hi'],
            'inside the tag a formatted reply opens with' => ['<p>[Lead: A] Hi</p>', '<p>Hi</p>'],
            'indented' => ["Hi\n   [Lead: A] there", "Hi\n   there"],
            'a mention in a sentence stays' => [
                'I moved it under [Lead: A] as you asked.',
                'I moved it under [Lead: A] as you asked.',
            ],
            'no label' => ['Hi Jane.', 'Hi Jane.'],
        ];
    }

    #[DataProvider('copiedLabels')]
    public function testStripsALabelFromTheStartOfALine(string $reply, string $expected): void
    {
        $this->assertSame($expected, LeadLabel::strip($reply));
    }

    public function testALabelAlwaysStripsWhole(): void
    {
        foreach (['2024 Civic [Used]', "Two\nlines", 'Plain'] as $title) {
            $this->assertSame('Hi', LeadLabel::strip(LeadLabel::for($title) . 'Hi'), $title);
        }

        $this->assertSame('', LeadLabel::for(''));
    }

    public function testAReplyToAPersonLosesTheLabelAndAReportToAnAgentKeepsIt(): void
    {
        $report = "[Lead: Acme renewal] stage: won\n[Lead: Beta pilot] stage: lost";

        $this->assertSame('Hi Jane.', ChatHelper::extractTextFromResponse('[Lead: Jane Opp] Hi Jane.'));
        $this->assertSame(
            'Hi Jane.',
            ChatHelper::extractTextFromResponse('{"response": "[Lead: Jane Opp] Hi Jane."}'),
        );
        $this->assertSame($report, ChatHelper::extractReportFromResponse($report));
    }
}
