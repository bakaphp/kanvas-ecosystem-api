<?php

declare(strict_types=1);

namespace Tests\Intelligence\ConversationReview;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\AgentAnswerLimits;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationEntry;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ToolRun;
use Kanvas\Intelligence\ConversationReview\Services\ConversationRulesService;
use Kanvas\Intelligence\ConversationReview\Services\TeamPromiseService;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ConversationRulesServiceTest extends TestCase
{
    private const string PROMISE = 'Great! I\'ve passed your request for a phone call this Saturday to our sales team so they can confirm it.';

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
    }

    public function testAPromiseWithNoHandoffIsFlagged(): void
    {
        $findings = $this->findings([
            $this->customer('Yes, that would work great'),
            $promise = $this->agent(self::PROMISE),
        ]);

        $this->assertSame(['promise_not_done'], $this->problems($findings));
        $this->assertSame([$promise->id], $findings[0]->messageIds);
    }

    public function testAPromiseTheAgentKeptIsNotFlagged(): void
    {
        $this->assertSame([], $this->findings([
            $this->customer('Yes, that would work great'),
            $this->tool('handoff_lead', ['success' => true]),
            $this->agent(self::PROMISE),
        ]));
    }

    public function testAHandoffThatToldNobodyDoesNotKeepThePromise(): void
    {
        $findings = $this->findings([
            $this->customer('Yes, that would work great'),
            $this->tool('handoff_lead', ['outcome' => 'noop', 'notified' => false]),
            $this->agent(self::PROMISE),
        ]);

        $this->assertSame(['promise_not_done'], $this->problems($findings));
    }

    public function testAMessageTakenForAnEarlierRequestDoesNotCoverALaterOne(): void
    {
        $earlier = [
            $this->customer('Ask about the trade in'),
            $this->tool('take_message', ['status' => 'success']),
            $this->agent('I have passed that to our sales team.'),
        ];

        $this->assertSame([], $this->findings($earlier));
        $this->assertSame(['promise_not_done'], $this->problems($this->findings([
            ...$earlier,
            $this->customer('Can someone call me too?'),
            $this->agent(self::PROMISE),
        ])));
    }

    public function testAFirstMessageThatNamesTheTeamIsNotAPromise(): void
    {
        $this->assertSame([], $this->findings([$this->agent('Thanks for reaching out! Our team will contact you soon.')]));
    }

    public function testAFirstMessageThatDefersTheLeadsQuestionIsAPromise(): void
    {
        $first = fn (): ConversationEntry => $this->agent('Good question! I\'ll have our team get you the right answer.');

        $this->assertSame(['promise_not_done'], $this->problems($this->findings([$first()])));
        $this->assertSame([], $this->findings([$this->tool('handoff_lead', ['success' => true]), $first()]));
    }

    public function testABookingWithNoHandoffIsFlaggedUntilSomebodyHasTheLead(): void
    {
        $entries = [
            $this->customer('3 PM works'),
            $this->tool('create_calendar_event', ['status' => 'success', 'outcome' => 'ok']),
            $this->agent('You are booked for 3 PM.'),
        ];

        $this->assertSame(['booked_no_handoff'], $this->problems($this->findings($entries)));
        $this->assertSame([], $this->findings($entries, handedOff: true));
    }

    public function testAnUnansweredCustomerIsFlaggedOnlyWhenTheAgentOwesTheAnswer(): void
    {
        $question = [$this->agent('Hi!'), $this->customer('Is it still available?')];

        $this->assertSame(['customer_unanswered'], $this->problems($this->findings($question)));
        $this->assertSame([], $this->findings($question, handedOff: true));
        $this->assertSame([], $this->findings($question, aiOn: false));
        $this->assertSame([], $this->findings([$this->agent('Hi!'), $this->customer('Ok, thank you! 👍')]));
        $this->assertSame([], $this->findings([$this->agent('Hi!'), $this->customer('Still there?', now()->subMinutes(5))]));
    }

    public function testWritingAfterAnOptOutIsFlaggedOnThatChannelOnly(): void
    {
        $stop = fn (): ConversationEntry => $this->customer('STOP', now()->subHours(5));
        $confirmation = fn (): ConversationEntry => $this->agent('You will get no more messages.', now()->subHours(5));

        $this->assertSame(['wrote_after_opt_out'], $this->problems($this->findings([
            $stop(),
            $confirmation(),
            $this->agent('Still interested?'),
        ])));
        $this->assertSame([], $this->findings([
            $stop(),
            $confirmation(),
            $this->agent('Still interested?', channel: 'mailgun-email'),
        ]));
        $this->assertSame([], $this->findings([$this->customer('Can I stop by tomorrow?'), $this->agent('Yes, see you then.')]));
    }

    public function testOnlyTheFirstMessageRightAfterAnOptOutIsItsConfirmation(): void
    {
        $this->assertSame(['wrote_after_opt_out'], $this->problems($this->findings([
            $this->customer('STOP', now()->subHours(5)),
            $this->agent('You will get no more messages.', now()->subHours(5)),
            $this->agent('Still interested?', now()->subHours(5)->addMinutes(5)),
        ])));
    }

    public function testAnOptOutFromEverythingCoversEveryChannel(): void
    {
        $this->assertSame(['wrote_after_opt_out'], $this->problems($this->findings([
            $this->customer('Do not contact me on any channel ever again', now()->subHours(5)),
            $this->agent('Still interested?', channel: 'mailgun-email'),
        ])));
    }

    public function testAnEmailOptOutIsReadInTheCustomersOwnWords(): void
    {
        $followUp = fn (): ConversationEntry => $this->agent('Still interested?');
        $quoted = "\n\nOn Mon, Dec 21, 2026 Sally wrote:\n> See you soon!\n> Click here to unsubscribe";

        $this->assertSame(['wrote_after_opt_out'], $this->problems($this->findings([
            $this->customer('Unsubscribe' . $quoted, now()->subHours(5)),
            $followUp(),
        ])));
        $this->assertSame([], $this->findings([
            $this->customer('Yes, noon works' . $quoted),
            $followUp(),
        ]));
    }

    public function testTheSameTextTwiceIsFlaggedOnOneChannelOnly(): void
    {
        $this->assertSame(['repeated_message'], $this->problems($this->findings([$this->agent('Hi!'), $this->agent('Hi!')])));
        $this->assertSame([], $this->findings([$this->agent('Hi!'), $this->agent('Hi!', channel: 'mailgun-email')]));
    }

    public function testTheRepeatedMessageShownIsTheOneFromTheSpan(): void
    {
        $findings = $this->findings([
            $this->agent('Old one', now()->subDays(5)),
            $this->agent('Old one', now()->subDays(5)),
            $this->agent('New one'),
            $this->agent('New one'),
        ]);

        $this->assertStringContainsString('New one', $findings[0]->detail);
        $this->assertCount(2, $findings[0]->messageIds);
    }

    public function testAToolErrorIsFlaggedUnlessTheToolWorkedLater(): void
    {
        $failed = fn (): ConversationEntry => $this->tool('create_calendar_event', ['status' => 'error', 'message' => 'Slot taken']);

        $findings = $this->findings([$failed()]);
        $this->assertSame(['tool_error'], $this->problems($findings));
        $this->assertStringContainsString('Slot taken', $findings[0]->detail);

        $this->assertSame([], $this->findings([
            $failed(),
            $this->tool('create_calendar_event', '{"status":"success"}'),
        ], handedOff: true));
    }

    public function testAMessageThatWasNotDeliveredIsFlagged(): void
    {
        $this->assertSame(['send_failed'], $this->problems($this->findings([
            $this->agent('Hi!', deliveryError: 'Landline'),
        ])));
    }

    public function testALateAnswerIsFlaggedWithHowLongItTook(): void
    {
        $findings = $this->findings([
            $question = $this->customer('Is it still available?', now()->subMinutes(200)),
            $answer = $this->agent('Yes, it is.', now()->subMinutes(187)),
        ]);

        $this->assertSame(['slow_answer'], $this->problems($findings));
        $this->assertSame([$question->id, $answer->id], $findings[0]->messageIds);
        $this->assertStringContainsString('after 13 minutes, in open hours; the limit was 5', $findings[0]->detail);
        $this->assertSame([], $this->findings([
            $this->customer('Is it still available?', now()->subMinutes(200)),
            $this->agent('Yes, it is.', now()->subMinutes(195)->addSeconds(40)),
        ]));
    }

    public function testMessagesInARowAreOneQuestionAndANudgeIsNot(): void
    {
        $this->assertSame([], $this->findings([
            $this->customer('Is it still available?', now()->subMinutes(200)),
            $this->customer('The blue one', now()->subMinutes(196)),
            $this->agent('Yes, it is.', now()->subMinutes(192)),
        ]));
        $this->assertSame(['slow_answer'], $this->problems($this->findings([
            $this->customer('Is it still available?', now()->subMinutes(200)),
            $this->customer('Hello?', now()->subMinutes(140)),
            $this->customer('Anyone there?', now()->subMinutes(139)),
            $this->agent('Yes, it is.', now()->subMinutes(138)),
        ])));
    }

    public function testConfirmingAnOptOutIsNotALateAnswerButTheOtherChannelStillWaits(): void
    {
        $question = $this->customer('Is it still available?', now()->subMinutes(200));

        $this->assertSame([], $this->findings([
            $question,
            $this->customer('STOP', now()->subMinutes(199)),
            $this->agent('You will get no more texts.', now()->subMinutes(192)),
        ]));
        $this->assertSame(['slow_answer'], $this->problems($this->findings([
            $question,
            new ConversationEntry(
                id: 600,
                at: now()->subMinutes(199),
                sender: MessageSenderTypeEnum::CONTACT,
                text: 'STOP',
                channel: 'email',
            ),
            $this->agent('Yes, it is.', now()->subMinutes(180)),
        ])));
    }

    public function testConfirmingAnOptOutDoesNotAnswerTheOtherChannel(): void
    {
        $question = new ConversationEntry(
            id: 600,
            at: now()->subMinutes(200),
            sender: MessageSenderTypeEnum::CONTACT,
            text: 'Is it still available?',
            channel: 'email',
        );
        $answer = new ConversationEntry(
            id: 601,
            at: now()->subMinutes(180),
            sender: MessageSenderTypeEnum::AGENT,
            text: 'Yes, it is.',
            channel: 'email',
        );

        $this->assertSame(['slow_answer'], $this->problems($this->findings([
            $question,
            $this->customer('STOP', now()->subMinutes(199)),
            $this->agent('You will get no more texts.', now()->subMinutes(198)),
            $answer,
        ])));
    }

    public function testAWaitThatWasNotTheAgentsIsNotLate(): void
    {
        $question = fn (): ConversationEntry => $this->customer('Is it still available?', now()->subMinutes(200));
        $late = fn (): ConversationEntry => $this->agent('Yes, it is.', now()->subMinutes(100));
        $person = new ConversationEntry(
            id: 500,
            at: now()->subMinutes(190),
            sender: MessageSenderTypeEnum::USER,
            text: 'Let me check.',
        );

        $this->assertSame([], $this->findings([$question(), $person, $late()]), 'a person answered');
        $this->assertSame([], $this->findings([$question(), $late()], handedOff: true));
        $this->assertSame([], $this->findings([$this->customer('Thanks!', now()->subMinutes(200)), $late()]));
        $this->assertSame([], $this->findings(
            [$question(), $late()],
            answerLimits: new AgentAnswerLimits(replyOpen: null)
        ), 'the AI was off then');
        $this->assertSame([], $this->findings(
            [$question(), $late()],
            answerLimits: new AgentAnswerLimits(replyOpen: 120)
        ), 'support mode waits for a person');
    }

    public function testALateAnswerBeforeTheHandoffStillCounts(): void
    {
        $this->assertSame(['slow_answer'], $this->problems($this->findings([
            $this->customer('Is it still available?', now()->subMinutes(300)),
            $this->tool('handoff_lead', ['success' => true]),
            $this->agent('Yes, it is.', now()->subMinutes(100)),
        ], handedOff: true)));
    }

    public function testALateFirstMessageIsFlaggedOnlyWhenOneWasDue(): void
    {
        $first = fn (): ConversationEntry => $this->agent('Hi! This is Sally.', now()->subMinutes(100));
        $cameIn = now()->subMinutes(160);

        $this->assertSame([], $this->findings([$first()]));
        $findings = $this->findings([$first()], firstMessageDueFrom: $cameIn);
        $this->assertSame(['slow_first_message'], $this->problems($findings));
        $this->assertStringContainsString('60 minutes after the lead came in', $findings[0]->detail);
        $this->assertSame([], $this->findings(
            [$first()],
            firstMessageDueFrom: $cameIn,
            answerLimits: new AgentAnswerLimits(firstOpen: 65)
        ));
    }

    public function testAProblemFromBeforeTheSpanIsNotReportedAgain(): void
    {
        $this->assertSame([], $this->findings([
            $this->customer('Yes', now()->subDays(5)),
            $this->agent(self::PROMISE, now()->subDays(5)),
            $this->customer('Thanks!'),
        ]));
    }

    #[DataProvider('replies')]
    public function testWhatCountsAsAPromise(string $reply, bool $isPromise): void
    {
        $this->assertSame($isPromise, TeamPromiseService::find($reply) !== null);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function replies(): iterable
    {
        yield 'passed on' => ['I’ve passed your request to our sales team.', true];
        yield 'will follow up' => ['Our team will follow up with transport options and any costs.', true];
        yield 'have the team confirm' => ['Before you make it, I\'ll have our team confirm Saturday\'s hours.', true];
        yield 'spanish done' => ['Ya le pasé su solicitud a nuestro equipo de ventas.', true];
        yield 'spanish future' => ['Un asesor se pondrá en contacto con usted.', true];
        yield 'negated' => ['Our team will not contact you again.', false];
        yield 'spanish negated' => ['Nuestro equipo no se pondrá en contacto.', false];
        yield 'offer' => ['Would you like to speak with our sales team?', false];
        yield 'own action' => ['I can check that for you. What time works best?', false];
        yield 'two sentences' => ['I sent you the photos. Our sales team is open until 6 PM.', false];
    }

    /**
     * @param list<ConversationEntry> $entries
     * @return list<ConversationFinding>
     */
    private function findings(
        array $entries,
        bool $handedOff = false,
        bool $aiOn = true,
        AgentAnswerLimits $answerLimits = new AgentAnswerLimits(),
        ?Carbon $firstMessageDueFrom = null,
    ): array {
        return new ConversationRulesService()->findings(new LeadConversation(
            lead: new Lead(),
            entries: new Collection($entries),
            from: now()->subDay(),
            to: now(),
            handedOff: $handedOff,
            aiOn: $aiOn,
            answerLimits: $answerLimits,
            firstMessageDueFrom: $firstMessageDueFrom,
        ));
    }

    /**
     * @param list<ConversationFinding> $findings
     * @return list<string>
     */
    private function problems(array $findings): array
    {
        return array_map(fn (ConversationFinding $finding): string => $finding->problem->value, $findings);
    }

    private function customer(string $text, ?Carbon $at = null): ConversationEntry
    {
        return new ConversationEntry(
            id: $this->nextId++,
            at: $at ?? now()->subHours(3),
            sender: MessageSenderTypeEnum::CONTACT,
            text: $text,
            channel: 'twilio-sms',
        );
    }

    private function agent(
        string $text,
        ?Carbon $at = null,
        string $channel = 'twilio-sms',
        ?string $deliveryError = null,
    ): ConversationEntry {
        return new ConversationEntry(
            id: $this->nextId++,
            at: $at ?? now()->subHours(3),
            sender: MessageSenderTypeEnum::AGENT,
            text: $text,
            channel: $channel,
            agentId: 7,
            deliveryError: $deliveryError,
        );
    }

    private function tool(string $name, mixed $result): ConversationEntry
    {
        return new ConversationEntry(
            id: $this->nextId++,
            at: now()->subHours(3),
            sender: null,
            tools: [new ToolRun($name, [], $result)],
        );
    }
}
