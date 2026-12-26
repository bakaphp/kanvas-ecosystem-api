<?php

declare(strict_types=1);

namespace Tests\Intelligence\ConversationReview;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Intelligence\ConversationReview\Actions\ReadConversationAction;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationEntry;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\Services\LeadConversationReader;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Laravel\Ai\Prompts\AgentPrompt;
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
        $entries = $this->read($day->toDateString(), $day->toDateString())[0]->entries;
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

    public function testAConversationTheCustomerNeverJoinedIsNotReadByTheAi(): void
    {
        StructuredRead::fake([]);
        $this->message($this->fromAgent('Hi! Thanks for reaching out.'));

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

    public function testABadDateIsRefused(): void
    {
        $this->assertSame(2, Artisan::call('kanvas:intelligence:review-conversations', [
            'app_id' => $this->kanvasApp->getId(),
            '--from' => 'last week',
        ]));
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
