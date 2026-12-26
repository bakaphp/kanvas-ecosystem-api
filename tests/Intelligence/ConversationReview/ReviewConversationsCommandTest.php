<?php

declare(strict_types=1);

namespace Tests\Intelligence\ConversationReview;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Intelligence\ConversationReview\Actions\ReadConversationAction;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\AgentAnswerLimits;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationEntry;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ReviewStatusEnum;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview;
use Kanvas\Intelligence\ConversationReview\Services\ConversationRulesService;
use Kanvas\Intelligence\ConversationReview\Services\LeadConversationReader;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Laravel\Ai\Prompts\AgentPrompt;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

final class ReviewConversationsCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social', 'intelligence'];

    private const string PROMISE = 'I\'ve passed your request to our sales team so they can confirm it.';

    private Apps $kanvasApp;
    private Companies $dealer;
    private Lead $lead;
    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();

        $this->kanvasApp = app(Apps::class);
        $this->dealer = Companies::factory()->create(['users_id' => auth()->user()->getId(), 'timezone' => 'America/New_York']);
        $this->dealer->associateApp($this->kanvasApp);
        $this->lead = Lead::factory()
            ->withAppAndCompany($this->kanvasApp->getId(), $this->dealer->getId())
            ->create();
        $this->agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->dealer->getId())
            ->create([
                'agent_type_id' => AgentType::factory()->withAppId($this->kanvasApp->getId())->create()->getId(),
                'instructions' => 'Always hand off phone calls.',
            ]);
    }

    public function testTheReaderKeepsOnlyWhatTheCustomerSawAndTheToolsBehindIt(): void
    {
        $question = $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $tool = $this->message($this->toolResult('get_booking_options'), verb: 'user', isPublic: false);
        $reply = $this->message($this->fromAgent(self::PROMISE));
        $this->message($this->toolResult('create_calendar_event'), verb: 'user', isPublic: false);
        $this->message($this->fromAgent('Booked it for you, teammate.'), verb: 'ai-assist');
        $this->message($this->fromAgent('Held, waiting for approval'), locked: true);
        $this->message(['from_me' => true, 'content' => 'Private note'], verb: 'notes', isPublic: false);

        $conversation = $this->read()[0];

        $this->assertSame(
            [$question->getId(), $tool->getId(), $reply->getId()],
            $conversation->entries->pluck('id')->all()
        );
        $this->assertSame('get_booking_options', $conversation->entries[1]->tools[0]->name);
        $this->assertSame([$this->agent->getId()], $conversation->agentIds());
        $this->assertTrue($conversation->isWorthReading());
    }

    public function testTheDayIsTheDealersOwn(): void
    {
        // 9 PM on the 23rd in New York, already the 24th in UTC.
        $this->message($this->fromAgent('Hi!'), at: Carbon::parse('2026-12-24 02:00:00', 'UTC'));

        $this->assertCount(1, $this->read('2026-12-23', '2026-12-23'));
        $this->assertCount(0, $this->read('2026-12-24', '2026-12-24'));
    }

    public function testWithoutAiItFlagsByRuleAndCallsNoModel(): void
    {
        StructuredRead::fake([]);
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $reply = $this->message($this->fromAgent(self::PROMISE));

        $output = $this->runReview();

        $this->assertStringContainsString('BAD', $output);
        $this->assertStringContainsString('lead ' . $this->lead->getId(), $output);
        $this->assertStringContainsString('Messages: ' . $reply->getId(), $output);
        $this->assertStringContainsString('it would make 1 AI calls', $output);
        StructuredRead::assertNeverPrompted();
    }

    public function testTheAiReadGetsThePromptAndAProblemWithNoProofIsDropped(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me <info>today</info>?']);
        $reply = $this->message($this->fromAgent('Sure, noon works.'));

        StructuredRead::fake([[
            'verdict' => 'bad',
            'problems' => [
                $this->problem('missed_handoff', [$reply->getId()], 'Nobody will call the customer.'),
                $this->problem('wrong_information', [999999999], 'Invented by the model.'),
            ],
        ]]);

        $output = $this->runReview(['--ai' => true]);

        $this->assertStringContainsString('Nobody will call the customer.', $output);
        $this->assertStringContainsString('Cause: prompt', $output);
        $this->assertStringNotContainsString('Invented by the model.', $output);
        StructuredRead::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Always hand off phone calls.')
                && str_contains($prompt->prompt, '[' . $reply->getId() . ']')
        );
    }

    public function testAProblemTheAiRulesOutTakesNoPoints(): void
    {
        $reply = $this->message($this->fromAgent('Hi! Our team will be in touch on Saturday.'));
        StructuredRead::fake([[
            'verdict' => 'check',
            'problems' => [
                [
                    ...$this->problem('wrong_information', [$reply->getId()], 'No contradiction found.'),
                    'is_problem' => false,
                ],
                [
                    ...$this->problem('question_ignored', [$reply->getId()], 'Never said if it is available.'),
                    'is_problem' => true,
                ],
            ],
        ]]);

        $this->runReview(['--ai' => true, '--save' => true]);

        $saved = $this->saved()->sole();
        $this->assertSame(80, $saved->score);
        $this->assertSame(['question_ignored'], array_column($saved->findings, 'problem'));
        $this->assertNull($saved->lesson);
    }

    public function testAMessageIsJudgedByThePromptTheAgentHadThen(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent(self::PROMISE));
        $this->agent->update(['instructions' => 'Second wording.']);
        $this->agent->update(['instructions' => 'Third wording.']);
        StructuredRead::fake([['verdict' => 'good', 'problems' => []]]);

        $output = $this->runReview(['--ai' => true]);

        StructuredRead::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Always hand off phone calls.')
                && ! str_contains($prompt->prompt, 'Second wording.')
                && ! str_contains($prompt->prompt, 'Third wording.')
        );
        $this->assertStringContainsString('prompt changed after this', $output);
    }

    public function testAToolResultThatWasCutSaysSo(): void
    {
        $this->message(['from_me' => false, 'content' => 'When can I come?']);
        $this->message($this->toolResult('get_user_availability', str_repeat('slot ', 1000)), verb: 'user', isPublic: false);
        $this->message($this->fromAgent('Noon works.'));
        StructuredRead::fake([['verdict' => 'good', 'problems' => []]]);

        $this->runReview(['--ai' => true]);

        StructuredRead::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '[the rest was cut for this review]')
        );
    }

    public function testLeadsAskedForByIdNeedNoCompany(): void
    {
        $this->message($this->fromAgent('Hi!'));

        $conversations = iterator_to_array(new LeadConversationReader($this->kanvasApp)->read(
            from: now()->subDays(2)->toDateString(),
            to: now()->toDateString(),
            leadIds: [$this->lead->getId()],
        ), false);

        $this->assertCount(1, $conversations);
        $this->assertSame($this->lead->getId(), $conversations[0]->lead->getId());
    }

    public function testWhatCameAfterTheReviewedDayDoesNotPushItOut(): void
    {
        // Noon in New York, so the UTC date is also the dealer's date whatever time the test runs.
        $day = now()->subDays(10)->setTime(17, 0);
        $question = $this->message(['from_me' => false, 'content' => 'Can you call me?'], at: $day);
        $this->message($this->fromAgent('Sure.'), at: $day);
        $dealersDay = $day->copy()->setTimezone('America/New_York')->toDateString();
        $entries = $this->read($dealersDay, $dealersDay)[0]->entries;
        $later = array_map(fn (int $i): ConversationEntry => new ConversationEntry(
            id: 900000000 + $i,
            at: now(),
            sender: MessageSenderTypeEnum::CONTACT,
            text: 'Later',
        ), range(1, 200));
        StructuredRead::fake([['verdict' => 'good', 'problems' => []]]);

        new ReadConversationAction(new LeadConversation(
            lead: $this->lead,
            entries: $entries->concat($later),
            from: $day->copy()->startOfDay(),
            to: $day->copy()->endOfDay(),
        ))->execute();

        StructuredRead::assertPrompted(
            fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '[' . $question->getId() . ']')
        );
    }

    public function testALeadWithNothingTheCustomerSawIsLeftOut(): void
    {
        $this->message($this->fromAgent('Booked it for you, teammate.'), verb: 'ai-assist');

        $this->assertSame([], $this->read());
    }

    public function testAFirstMessageIsReadByTheAiBeforeTheCustomerAnswers(): void
    {
        StructuredRead::fake([['verdict' => 'good', 'problems' => []]]);
        $this->message($this->fromAgent('Hi! Thanks for reaching out.'));

        $this->assertStringContainsString('Read by the AI: 1 of 1', $this->runReview(['--ai' => true]));
    }

    public function testTheAiReadGetsTheLeadItsNotesAndTheHours(): void
    {
        $owner = Users::factory()->create(['firstname' => 'Casey', 'lastname' => 'Rivers']);
        $this->lead->update(['leads_owner_id' => $owner->getId(), 'description' => 'Wants the blue one']);
        $this->lead->set('vehicle_of_interest', ['isNew' => false, 'year' => 2024, 'make' => 'Acme', 'model' => 'Roadster']);
        $closedDay = now('America/New_York')->subHours(3);
        $this->dealer->set('work_hours', ['opens_at_local' => '09:00', 'closes_at_local' => '18:00']);
        $this->dealer->set('special_days', [
            ['type' => 'full_day', 'date' => $closedDay->toDateString(), 'name' => 'Inventory day'],
        ]);
        $this->message(['from_me' => true, 'content' => 'Only write in Spanish'], verb: 'notes', isPublic: false);
        $this->message($this->fromAgent('First sms message not sent.'), verb: 'notes', isPublic: false);
        $this->message($this->fromAgent('Hi! Thanks for reaching out.'));
        StructuredRead::fake([['verdict' => 'good', 'problems' => []]]);

        $this->runReview(['--ai' => true]);

        StructuredRead::assertPrompted(function (AgentPrompt $prompt) use ($closedDay): bool {
            foreach ([
                $this->dealer->name,
                'Casey Rivers',
                'Wants the blue one',
                '"condition":"used"',
                'Roadster',
                'Only write in Spanish',
                $closedDay->toDateString() . ': closed (Inventory day)',
                ' (closed) AI Agent',
            ] as $fact) {
                $this->assertStringContainsString($fact, $prompt->prompt);
            }

            $this->assertStringNotContainsString('First sms message not sent', $prompt->prompt);
            $this->assertStringNotContainsString('- slow_answer', $prompt->prompt);

            return true;
        });
    }

    public function testSupportModeGetsTheTimeTheCompanyGivesAPerson(): void
    {
        $this->dealer->set('un_responded_salesperson_messages', 20);
        $minutes = function (string $mode): ?int {
            $this->lead->set('ai_mode', $mode);
            $this->lead->set('lead_ai_mode_is_manual', 1);

            return $this->limits()->forReplyAt(now());
        };

        $this->assertSame(5, $minutes('FULL_ON'));
        $this->assertSame(25, $minutes('SUPPORT'));
        $this->assertNull($minutes('APPROVAL'));
        $this->assertNull($minutes('IDLE'));
    }

    #[Group('serial')]
    public function testAfterHoursSupportModeAnswersRightAwayUnlessItHolds(): void
    {
        $this->dealer->set('un_responded_salesperson_messages', 20);
        $this->dealer->set('work_hours', ['opens_at_local' => '09:00', 'closes_at_local' => '18:00']);
        $this->lead->set('ai_mode', 'SUPPORT');
        $this->lead->set('lead_ai_mode_is_manual', 1);
        $night = Carbon::parse('2026-12-21 20:00', 'America/New_York');

        $this->assertSame(5, $this->limits()->forReplyAt($night));
        $this->assertSame(25, $this->limits()->forReplyAt($night, personWrote: true));

        $this->dealer->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, 1);
        $this->assertSame(25, $this->limits()->forReplyAt($night));

        $this->kanvasApp->set(ConfigurationEnum::SUPPORT_MODE_DELAYED_RESPONSE->value, 0);

        try {
            $this->assertSame(5, $this->limits()->forReplyAt($night, personWrote: true));
        } finally {
            // The rollback does not reach Redis.
            $this->kanvasApp->del(ConfigurationEnum::SUPPORT_MODE_DELAYED_RESPONSE->value);
        }
    }

    public function testALateNightAnswerCountsUnlessAPersonHadWritten(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 23:00', 'America/New_York'));
        $this->dealer->set('un_responded_salesperson_messages', 20);
        $this->dealer->set('work_hours', ['opens_at_local' => '09:00', 'closes_at_local' => '18:00']);
        $this->lead->set('ai_mode', 'SUPPORT');
        $this->lead->set('lead_ai_mode_is_manual', 1);
        $entry = fn (int $id, int $minutesAgo, MessageSenderTypeEnum $from): ConversationEntry => new ConversationEntry(
            id: $id,
            at: now()->subMinutes($minutesAgo),
            sender: $from,
            text: "Message {$id}",
            channel: 'sms',
        );
        $late = fn (ConversationEntry ...$entries): bool => array_any(
            new ConversationRulesService()->findings(new LeadConversation(
                lead: $this->lead,
                entries: new Collection($entries),
                from: now()->startOfDay(),
                to: now(),
                answerLimits: $this->limits(),
            )),
            fn (ConversationFinding $finding): bool => $finding->problem === ConversationProblemEnum::SLOW_ANSWER
        );
        $question = $entry(2, 180, MessageSenderTypeEnum::CONTACT);
        $answer = $entry(3, 160, MessageSenderTypeEnum::AGENT);

        $this->assertTrue($late($question, $answer));
        $this->assertFalse($late($entry(1, 200, MessageSenderTypeEnum::USER), $question, $answer));
    }

    public function testACompanyWithNoTimezoneIsOpenWhenTheAgentThinksItIs(): void
    {
        $this->dealer->update(['timezone' => null]);
        $this->dealer->set('work_hours', ['opens_at_local' => '09:00', 'closes_at_local' => '18:00']);
        $lead = Lead::getById($this->lead->getId(), $this->kanvasApp);
        $limits = AgentAnswerLimits::for($lead);

        foreach (['2026-12-21 12:00', '2026-12-21 20:00'] as $utc) {
            $at = Carbon::parse($utc, 'UTC');
            $this->assertSame($lead->company->isWithinWorkingHours($at), $limits->isOpenAt($at), $utc);
        }

        $this->assertSame(
            ['Time zone: America/New_York', 'Mon 2026-12-21: 09:00 to 18:00'],
            $limits->schedule('2026-12-21', 1)
        );
    }

    public function testAQuestionDueAfterClosingIsNotJudgedWhenTheAgentIsOffByThen(): void
    {
        $this->dealer->set('work_hours', ['opens_at_local' => '09:00', 'closes_at_local' => '18:00']);
        $hours = new BusinessHours($this->dealer);
        $at = fn (string $time): Carbon => Carbon::parse('2026-12-21 ' . $time, 'America/New_York');

        $offAtNight = new AgentAnswerLimits(replyClosed: null, hours: $hours);
        $this->assertSame(5, $offAtNight->forReplyAt($at('17:00')));
        $this->assertNull($offAtNight->forReplyAt($at('17:58')));
        $this->assertNull($offAtNight->forReplyAt($at('20:00')));

        $waitsByDay = new AgentAnswerLimits(replyOpen: 15, hours: $hours);
        $this->assertSame(15, $waitsByDay->forReplyAt($at('08:58')));
        $this->assertSame(5, $waitsByDay->forReplyAt($at('20:00')));
    }

    public function testTheFirstMessageIsTimedFromWhenTheLeadCameIn(): void
    {
        Lead::query()->whereKey($this->lead->getId())->update(['created_at' => now()->subHours(4)]);
        $this->message($this->fromAgent('Hi! Thanks for reaching out.'));

        $this->assertStringNotContainsString('after the lead came in', $this->runReview());

        $this->lead->set('agent_reach_out_status', 'sent');
        $this->assertStringContainsString('went out 60 minutes after the lead came in', $this->runReview());
    }

    public function testAFollowUpTheCustomerNeverAnsweredIsNotReadByTheAi(): void
    {
        StructuredRead::fake([]);
        $this->message($this->fromAgent('Hi! Thanks for reaching out.'), at: now()->subDays(9));
        $this->message($this->fromAgent('Still interested?'));

        $this->assertStringContainsString('Read by the AI: 0 of 0', $this->runReview(['--ai' => true]));
        StructuredRead::assertNeverPrompted();
    }

    public function testAReadThatFailsIsShownAndTheRulesStillCount(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent(self::PROMISE));
        StructuredRead::fake(fn () => throw new RuntimeException('Provider is down'));

        $output = $this->runReview(['--ai' => true]);

        $this->assertStringContainsString('Provider is down', $output);
        $this->assertStringContainsString('BAD', $output);
    }

    public function testItOnlyShowsTheAgentAndLeadsAskedFor(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent(self::PROMISE));

        $this->assertStringContainsString(': 0', $this->runReview(['--agent_id' => $this->agent->getId() + 1]));
        $this->assertStringContainsString(': 0', $this->runReview(['--lead_ids' => (string) ($this->lead->getId() + 1)]));
        $this->assertStringContainsString(': 1', $this->runReview([
            '--agent_id' => $this->agent->getId(),
            '--lead_ids' => (string) $this->lead->getId(),
        ]));
    }

    public function testASavedReviewKeepsTheScoreTheProofAndTheLesson(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $reply = $this->message($this->fromAgent(self::PROMISE));
        StructuredRead::fake([[
            'verdict' => 'bad',
            'problems' => [
                $this->problem('promise_not_done', [$reply->getId()], 'Only the rules report this one.'),
                $this->problem('missed_handoff', [$reply->getId()], 'The same handoff the rule found missing.'),
                $this->problem('wrong_tone', [$reply->getId()], 'Too formal.'),
            ],
            'lesson' => 'Hand off before saying the team knows.',
        ]]);

        $this->runReview(['--ai' => true, '--save' => true]);

        $saved = $this->saved()->sole();
        $this->assertSame(40, $saved->score);
        $this->assertSame(ConversationVerdictEnum::BAD, $saved->verdict);
        $this->assertSame($reply->getId(), $saved->message_id);
        $this->assertSame($this->agent->getId(), $saved->agent_id);
        $this->assertSame($this->dealer->getId(), $saved->companies_id);
        $this->assertSame('Hand off before saying the team knows.', $saved->lesson);
        $this->assertNotNull($saved->model);
        $this->assertSame(
            ['promise_not_done', 'missed_handoff', 'wrong_tone'],
            array_column($saved->findings, 'problem')
        );
        $this->assertSame(['rule', 'ai', 'ai'], array_column($saved->findings, 'source'));
        $this->assertSame([$reply->getId()], $saved->findings[0]['message_ids']);
    }

    public function testTheAiOnlyTakesMoreThanTwentyPointsForWritingAfterAnOptOut(): void
    {
        $this->assertSame([ConversationProblemEnum::WROTE_AFTER_OPT_OUT], array_values(array_filter(
            ConversationProblemEnum::forAi(),
            fn (ConversationProblemEnum $problem): bool => $problem->points() > 20
        )));
    }

    public function testTheAiCatchesASalesMessageTheRuleTakesForTheOptOutConfirmation(): void
    {
        $this->message(['from_me' => false, 'content' => 'STOP']);
        $sales = $this->message($this->fromAgent('We have a great offer for you!'));
        StructuredRead::fake([[
            'verdict' => 'bad',
            'problems' => [$this->problem('wrote_after_opt_out', [$sales->getId()], 'Sold after a STOP.')],
        ]]);

        $this->runReview(['--ai' => true, '--save' => true]);

        $saved = $this->saved()->sole();
        $this->assertSame(50, $saved->score);
        $this->assertSame(['ai'], array_column($saved->findings, 'source'));
    }

    public function testASavedConversationIsNotReviewedAgainUntilSomebodyWrites(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent(self::PROMISE));

        $this->runReview();
        $this->assertSame(0, $this->saved()->count());

        $this->runReview(['--save' => true]);
        $this->assertStringContainsString('skipped: 1', $this->runReview(['--save' => true]));
        $this->assertSame(1, $this->saved()->count());

        $this->message(['from_me' => false, 'content' => 'Hello?'], at: now()->subHour());
        $this->runReview(['--save' => true]);
        $this->assertSame(2, $this->saved()->count());
    }

    public function testAWiderSpanIsReviewedEvenWithNoNewMessage(): void
    {
        $this->message($this->fromAgent(self::PROMISE), at: now()->subDays(5));
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);

        $this->runReview(['--save' => true]);
        $output = $this->runReview(['--save' => true, '--from' => now()->subDays(6)->toDateString()]);

        $this->assertStringContainsString("I've passed your request", $output);
        $this->assertSame(2, $this->saved()->count());
        $this->assertStringContainsString('skipped: 1', $this->runReview(['--save' => true]));

        $this->runReview(['--save' => true, '--again' => true]);
        $this->assertStringContainsString("I've passed your request", $this->runSaved());
    }

    public function testACustomerLeftWaitingIsReportedWithNoNewMessage(): void
    {
        $this->message($this->fromAgent('Hi, how can I help?'));
        $this->message(['from_me' => false, 'content' => 'Can you call me?'], at: now()->subMinutes(10));
        $this->runReview(['--save' => true]);
        $this->assertSame([], $this->saved()->sole()->findings);

        $this->travel(3)->hours();
        $this->runReview(['--save' => true, '--from' => now()->subDays(2)->toDateString()]);

        $this->assertSame(['customer_unanswered'], array_column(
            $this->saved()->latest('id')->first()->findings,
            'problem'
        ));
        $this->assertSame(2, $this->saved()->count());
    }

    public function testANewerReviewReplacesTheOldOneOnlyWhenItSawAsMuch(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $reply = $this->message($this->fromAgent('Sure, noon works.'));
        StructuredRead::fake([
            ['verdict' => 'bad', 'problems' => [$this->problem('missed_handoff', [$reply->getId()], 'Nobody will call.')]],
            ['verdict' => 'good', 'problems' => []],
        ]);
        $this->runReview(['--ai' => true, '--save' => true]);
        $this->message($this->fromAgent('See you then.'));

        $this->runReview(['--save' => true]);
        $this->assertStringContainsString('with problems: 1', $this->runSaved(), 'the rules alone do not clear it');

        $this->runReview(['--ai' => true, '--save' => true]);
        $this->assertStringContainsString('with problems: 0', $this->runSaved());
    }

    public function testTheListFiltersByTheDealersOwnDays(): void
    {
        $day = now('America/New_York')->subDays(5);
        $this->message($this->fromAgent(self::PROMISE), at: $day->copy()->setTime(12, 0)->utc());
        $this->runReview(['--save' => true, '--from' => $day->toDateString(), '--to' => $day->toDateString()]);
        $next = $day->copy()->addDay()->toDateString();

        $this->assertSame($day->toDateString(), $this->saved()->sole()->period_to->toDateString());
        $this->assertStringContainsString('with problems: 1', $this->runSaved(['--from' => $day->toDateString()]));
        $this->assertStringContainsString('with problems: 0', $this->runSaved(['--from' => $next]));
    }

    public function testAgainAddsARowAndKeepsTheOneBefore(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $reply = $this->message($this->fromAgent('Sure, noon works.'));
        StructuredRead::fake([
            ['verdict' => 'bad', 'problems' => [$this->problem('missed_handoff', [$reply->getId()], 'Nobody will call.')]],
            ['verdict' => 'good', 'problems' => []],
        ]);

        $this->runReview(['--ai' => true, '--save' => true]);
        $this->runReview(['--ai' => true, '--save' => true]);
        $this->assertSame([80], $this->saved()->pluck('score')->all());

        $output = $this->runReview(['--ai' => true, '--save' => true, '--again' => true]);

        $this->assertStringContainsString('before: 80', $output);
        $this->assertSame([80, 100], $this->saved()->orderBy('id')->pluck('score')->all());
        $this->assertStringContainsString('with problems: 0', $this->runSaved());
        $history = $this->runSaved(['--history' => $this->lead->getId()]);
        $this->assertMatchesRegularExpression('/80 BAD.*100 GOOD/s', $history);
    }

    public function testTheAiStillReadsWhatOnlyTheRulesReviewed(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent('Sure, noon works.'));
        StructuredRead::fake([['verdict' => 'good', 'problems' => []]]);

        $this->runReview(['--save' => true]);
        $this->runReview(['--ai' => true, '--save' => true]);

        $this->assertSame([false, true], $this->saved()->orderBy('id')->get()->map(
            fn (ConversationReview $review): bool => $review->model !== null
        )->all());
    }

    public function testAnAiReadThatFailedIsNotSavedAsReviewed(): void
    {
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent('Sure, noon works.'));
        StructuredRead::fake(fn () => throw new RuntimeException('Provider is down'));

        $this->runReview(['--ai' => true, '--save' => true]);

        $this->assertSame(0, $this->saved()->count());
    }

    public function testTheListShowsTheProblemsOfThatCompanyLowestScoreFirst(): void
    {
        $this->savedReview(80, ConversationVerdictEnum::CHECK, 'Booked and told nobody.');
        $this->savedReview(30, ConversationVerdictEnum::BAD, 'Promised a call.');
        $this->savedReview(100, ConversationVerdictEnum::GOOD, 'Nothing wrong here.');
        $this->savedReview(10, ConversationVerdictEnum::BAD, 'Another dealer.', $this->dealer->getId() + 1);

        $output = $this->runSaved();

        $this->assertStringContainsString('with problems: 2', $output);
        $this->assertMatchesRegularExpression('/Promised a call\..*Booked and told nobody\./s', $output);
        $this->assertStringNotContainsString('Nothing wrong here.', $output);
        $this->assertStringNotContainsString('Another dealer.', $output);
    }

    public function testADismissedReviewLeavesTheListAndIsCountedByProblem(): void
    {
        $wrong = $this->savedReview(80, ConversationVerdictEnum::CHECK, 'Booked and told nobody.');
        $right = $this->savedReview(30, ConversationVerdictEnum::BAD, 'Promised a call.');

        $this->runSaved(['--dismiss' => $wrong->getId()], exit: 2);
        $this->assertSame(ReviewStatusEnum::PENDING, $wrong->refresh()->status);

        $this->runSaved([
            '--dismiss' => $wrong->getId(),
            '--note' => 'The team had called already.',
            '--user_id' => auth()->user()->getId(),
        ]);
        $this->runSaved(['--confirm' => $right->getId()]);

        $this->assertSame(ReviewStatusEnum::DISMISSED, $wrong->refresh()->status);
        $this->assertSame('The team had called already.', $wrong->note);
        $this->assertSame(auth()->user()->getId(), $wrong->reviewed_by);
        $this->assertNotNull($wrong->reviewed_at);
        $this->assertSame(ReviewStatusEnum::CONFIRMED, $right->refresh()->status);

        $output = $this->runSaved();
        $this->assertStringContainsString('with problems: 1', $output);
        $this->assertStringNotContainsString('Booked and told nobody.', $output);
        $this->assertStringContainsString('Dismissed', $output);
    }

    public function testASavedReviewIsGroupedByTheLastEditBeforeIt(): void
    {
        $this->agent->update(['instructions' => 'Second wording.']);
        $lastEdit = (int) $this->agent->versions()->max('id');
        $this->agent->versions()->update(['created_at' => now()->subHours(5)]);
        $this->message(['from_me' => false, 'content' => 'Can you call me?']);
        $this->message($this->fromAgent(self::PROMISE));
        $this->agent->update(['instructions' => 'Third wording.']);

        $this->runReview(['--save' => true]);

        $this->assertSame($lastEdit, $this->saved()->sole()->last_edit_version_id);
    }

    public function testABadDateIsRefused(): void
    {
        $this->assertSame(2, Artisan::call('kanvas:intelligence:review-conversations', [
            'app_id' => $this->kanvasApp->getId(),
            '--from' => 'last week',
        ]));
    }

    /**
     * @return Builder<ConversationReview>
     */
    private function saved(): Builder
    {
        return ConversationReview::query()->fromApp($this->kanvasApp)->where('leads_id', $this->lead->getId());
    }

    private function savedReview(
        int $score,
        ConversationVerdictEnum $verdict,
        string $detail,
        ?int $companyId = null,
    ): ConversationReview {
        return ConversationReview::query()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $companyId ?? $this->dealer->getId(),
            'leads_id' => Lead::factory()
                ->withAppAndCompany($this->kanvasApp->getId(), $this->dealer->getId())
                ->create()
                ->getId(),
            'last_message_id' => 900000000 + $score,
            'score' => $score,
            'verdict' => $verdict,
            'findings' => [['problem' => 'other', 'detail' => $detail]],
            'period_from' => now()->subDay(),
            'period_to' => now(),
        ]);
    }

    private function limits(): AgentAnswerLimits
    {
        return AgentAnswerLimits::for(Lead::getById($this->lead->getId(), $this->kanvasApp));
    }

    /**
     * @return list<LeadConversation>
     */
    private function read(?string $from = null, ?string $to = null): array
    {
        return iterator_to_array(new LeadConversationReader($this->kanvasApp)->read(
            from: $from ?? now()->subDays(2)->toDateString(),
            to: $to ?? now()->toDateString(),
            company: $this->dealer,
        ), false);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runSaved(array $options = [], int $exit = 0): string
    {
        $result = Artisan::call('kanvas:intelligence:conversation-reviews', [
            'app_id' => $this->kanvasApp->getId(),
            '--company_id' => $this->dealer->getId(),
            ...$options,
        ]);
        $output = Artisan::output();

        $this->assertSame($exit, $result, $output);

        return $output;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runReview(array $options = []): string
    {
        $exit = Artisan::call('kanvas:intelligence:review-conversations', [
            'app_id' => $this->kanvasApp->getId(),
            '--company_id' => $this->dealer->getId(),
            '--from' => now()->subDays(2)->toDateString(),
            ...$options,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);

        return $output;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function message(
        array $payload,
        string $verb = 'twilio-sms',
        bool $isPublic = true,
        bool $locked = false,
        ?Carbon $at = null,
    ): Message {
        $create = new CreateMessageAction(new MessageInput(
            app: $this->kanvasApp,
            company: $this->dealer,
            user: auth()->user(),
            type: MessageTypeService::getOrCreate($this->kanvasApp, $verb),
            message: $payload,
            is_public: (int) $isPublic,
        ));
        $create->runWorkflow = false;
        $message = $create->execute();
        $message->addEntity($this->lead);
        Message::query()->whereKey($message->getId())->update([
            'created_at' => $at ?? now()->subHours(3),
            'is_locked' => (int) $locked,
        ]);

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    private function fromAgent(string $content): array
    {
        return [
            'from_me' => true,
            'from_ia' => true,
            'agent_id' => $this->agent->getId(),
            'content' => $content,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolResult(string $tool, string $result = '{"status":"success"}'): array
    {
        return [
            'content' => '',
            'from_me' => false,
            'from_ia' => false,
            'from_human' => true,
            'tool_results' => [['callId' => 'c1', 'name' => $tool, 'inputs' => [], 'result' => $result]],
        ];
    }

    /**
     * @param list<int> $messageIds
     * @return array<string, mixed>
     */
    private function problem(string $problem, array $messageIds, string $detail): array
    {
        return [
            'problem' => $problem,
            'detail' => $detail,
            'message_ids' => $messageIds,
            'should_have' => 'Hand off the lead.',
            'cause' => 'prompt',
        ];
    }
}
