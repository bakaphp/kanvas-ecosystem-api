<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use Kanvas\Intelligence\Agents\DataTransferObject\AgentSendDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class AgentSendDecisionTest extends TestCase
{
    public function testAnAnswerThatSaysSendCarriesTheMessageAndItsSubject(): void
    {
        $decision = AgentSendDecision::tryParse(
            '{"send": true, "subject": "Your trade-in", "response": "Hi Pat, thanks for reaching out."}'
        );

        $this->assertTrue($decision->send);
        $this->assertSame('Hi Pat, thanks for reaching out.', $decision->message);
        $this->assertSame('Your trade-in', $decision->subject);
    }

    public function testAMessageThatQuotesJsonIsSentWhole(): void
    {
        $body = 'Please reply with {"response":"YES"} to confirm.';

        $decision = AgentSendDecision::tryParse(json_encode(['send' => true, 'response' => $body]));

        $this->assertSame($body, $decision->message);
    }

    public function testACopiedHistoryLabelAndARepeatedBodyAreCleanedFromTheMessage(): void
    {
        $labelled = AgentSendDecision::tryParse(json_encode([
            'send' => true,
            'response' => '[Lead: Pat Rivera Opp] Hi Pat.',
        ]));
        $repeated = AgentSendDecision::tryParse(json_encode([
            'send' => true,
            'response' => "Hi Pat.\n\nSee you Thursday.\n\nHi Pat.\n\nSee you Thursday.",
        ]));

        $this->assertSame('Hi Pat.', $labelled->message);
        $this->assertSame("Hi Pat.\n\nSee you Thursday.", $repeated->message);
    }

    public function testADeclineCarriesItsReasonAndWhetherTheCustomerAskedForNoContact(): void
    {
        $decision = AgentSendDecision::tryParse(
            "```json\n{\"send\": false, \"reason\": \"They asked us to stop.\", "
                . "\"customer_asked_no_contact\": true}\n```"
        );

        $this->assertFalse($decision->send);
        $this->assertSame('They asked us to stop.', $decision->reason);
        $this->assertTrue($decision->customerAskedNoContact);
        $this->assertNull($decision->message);
    }

    /**
     * The follow-up and invoice dunning agents answer `should_respond` / `message`, and companies have
     * rewritten those agents' output instructions, so their shape is the same decision.
     */
    public function testTheFollowUpShapeIsTheSameDecision(): void
    {
        $decision = AgentSendDecision::tryParse(
            '{"should_respond": true, "advance_stage": false, "message": "Hi Pat, still interested?", '
                . '"reason": "One polite nudge."}'
        );

        $this->assertTrue($decision->send);
        $this->assertSame('Hi Pat, still interested?', $decision->message);
        $this->assertSame('One polite nudge.', $decision->reason);
        $this->assertFalse($decision->advanceStage);
    }

    public function testAStageCanAdvanceWithNothingSent(): void
    {
        $decision = AgentSendDecision::tryParse(
            '{"should_respond": false, "advance_stage": true, "reason": "The visit is confirmed."}'
        );

        $this->assertFalse($decision->send);
        $this->assertTrue($decision->advanceStage);
        $this->assertSame('The visit is confirmed.', $decision->reason);
    }

    /**
     * Cast with (bool), the text "false" is true: a declined follow-up was sent.
     */
    #[DataProvider('flagsWrittenAsText')]
    public function testAFlagWrittenAsTextIsReadAsWhatItSays(string $answer): void
    {
        $this->assertFalse(AgentSendDecision::tryParse($answer)->send);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function flagsWrittenAsText(): array
    {
        return [
            'should_respond' => ['{"should_respond": "false", "message": "Hi Pat", "reason": "Too soon."}'],
            'send' => ['{"send": "false", "reason": "Too soon."}'],
        ];
    }

    public function testADecisionAfterASentenceIsStillRead(): void
    {
        $decision = AgentSendDecision::tryParse(
            'Here is my decision: {"should_respond": true, "message": "Hi Pat, the invoice is due Friday."}'
        );

        $this->assertTrue($decision->send);
        $this->assertSame('Hi Pat, the invoice is due Friday.', $decision->message);
    }

    public function testParseNamesTheAnswerWhenItIsNotADecision(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Sorry, I can't help with that");

        AgentSendDecision::parse("Sorry, I can't help with that request right now.");
    }

    public function testADeclineWithNoReasonStillDeclines(): void
    {
        $decision = AgentSendDecision::tryParse('{"send": false}');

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
        $this->assertNull(AgentSendDecision::tryParse($answer));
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
