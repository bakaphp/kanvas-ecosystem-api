<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use Kanvas\Intelligence\Agents\DataTransferObject\AgentReachOutDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AgentReachOutDecisionTest extends TestCase
{
    public function testAnAnswerThatSaysSendCarriesTheMessageAndItsSubject(): void
    {
        $decision = AgentReachOutDecision::tryParse(
            '{"send": true, "subject": "Your trade-in", "response": "Hi Pat, thanks for reaching out."}'
        );

        $this->assertTrue($decision->send);
        $this->assertSame('Hi Pat, thanks for reaching out.', $decision->message);
        $this->assertSame('Your trade-in', $decision->subject);
    }

    public function testAMessageThatQuotesJsonIsSentWhole(): void
    {
        $body = 'Please reply with {"response":"YES"} to confirm.';

        $decision = AgentReachOutDecision::tryParse(json_encode(['send' => true, 'response' => $body]));

        $this->assertSame($body, $decision->message);
    }

    public function testACopiedHistoryLabelAndARepeatedBodyAreCleanedFromTheMessage(): void
    {
        $labelled = AgentReachOutDecision::tryParse(json_encode([
            'send' => true,
            'response' => '[Lead: Pat Rivera Opp] Hi Pat.',
        ]));
        $repeated = AgentReachOutDecision::tryParse(json_encode([
            'send' => true,
            'response' => "Hi Pat.\n\nSee you Thursday.\n\nHi Pat.\n\nSee you Thursday.",
        ]));

        $this->assertSame('Hi Pat.', $labelled->message);
        $this->assertSame("Hi Pat.\n\nSee you Thursday.", $repeated->message);
    }

    public function testADeclineCarriesItsReasonAndWhetherTheCustomerAskedForNoContact(): void
    {
        $decision = AgentReachOutDecision::tryParse(
            "```json\n{\"send\": false, \"reason\": \"They asked us to stop.\", "
                . "\"customer_asked_no_contact\": true}\n```"
        );

        $this->assertFalse($decision->send);
        $this->assertSame('They asked us to stop.', $decision->reason);
        $this->assertTrue($decision->customerAskedNoContact);
        $this->assertNull($decision->message);
    }

    public function testADeclineWithNoReasonStillDeclines(): void
    {
        $decision = AgentReachOutDecision::tryParse('{"send": false}');

        $this->assertFalse($decision->send);
        $this->assertFalse($decision->customerAskedNoContact);
        $this->assertNotSame('', (string) $decision->reason);
    }

    /**
     * Every one of these was, or would have been, sent to a customer as the message.
     */
    #[DataProvider('answersThatAreNotADecision')]
    public function testAnythingElseIsNotADecision(string $answer): void
    {
        $this->assertNull(AgentReachOutDecision::tryParse($answer));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function answersThatAreNotADecision(): array
    {
        return [
            'prose that explains a refusal' => ['I did not send a first reach-out SMS to Pat. They asked us to stop.'],
            'a plain message' => ['Hi Pat! Thanks for reaching out.'],
            'a message with no word on sending' => ['{"subject": "Hello", "response": "Hi Pat"}'],
            'send with no message' => ['{"send": true, "subject": "Hello"}'],
            'send with an empty message' => ['{"send": true, "response": "  "}'],
            'send that is not a yes or a no' => ['{"send": "maybe", "response": "Hi Pat"}'],
            'empty' => [''],
        ];
    }
}
