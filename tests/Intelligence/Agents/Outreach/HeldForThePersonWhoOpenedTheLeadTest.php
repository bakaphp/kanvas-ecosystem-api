<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Outreach;

use App\Console\Commands\Intelligence\Messaging\SendDelayMessageCommand;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VoiceBridge\Jobs\LeadVoiceFollowUpJob;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Intelligence\Agents\Actions\Outreach\ReachOutToNewLeadAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Workflows\LeadAgentFirstMessageOutreachActivity;
use Kanvas\Social\Messages\Models\Message;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Intelligence\Agents\Outreach\Concerns\RunsHeldFirstMessages;
use Tests\TestCase;

/**
 * A lead a person opened from their CRM page, on a company whose AI is on autopilot.
 *
 * Serial: it sets and restores company settings, which are Redis-backed and shared by every parallel process.
 */
#[Group('serial')]
final class HeldForThePersonWhoOpenedTheLeadTest extends TestCase
{
    use DatabaseTransactions;
    use RunsHeldFirstMessages;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'ecosystem', 'event'];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /**
     * @param array{0: int, 1: int} $hour
     */
    #[DataProvider('hours')]
    public function testAutopilotWaitsAndThenSendsOnce(array $hour): void
    {
        // A Wednesday that is no holiday.
        $this->travelTo(Carbon::parse('2026-12-09', 'UTC')->setTime(...$hour));
        $lead = $this->lead(held: true);

        $result = new ReachOutToNewLeadAction($lead, $this->emailAgent($lead))->execute();

        $this->assertFalse($lead->isAiSupport(), 'the company is on autopilot');
        $this->assertSame(AgentReachOutConfigEnum::STATUS_SCHEDULED, $result['status']);
        $held = $this->message($result['message_ids_scheduled'][0]);
        $this->assertTrue($held->isLocked());

        $this->runDueMessage($lead, $held);

        $this->assertFalse($held->refresh()->isLocked(), 'the command does not pick it up again');
        $this->assertTrue($held->isPublic());
        $this->assertSame(AgentReachOutConfigEnum::STATUS_SENT, $this->reachOutStatus($lead));
    }

    public static function hours(): array
    {
        return [
            'midday' => [[17, 0]],
            'at night' => [[7, 0]],
        ];
    }

    public function testItIsDroppedWhenTheRepWritesFirst(): void
    {
        $lead = $this->lead(held: true);
        $result = new ReachOutToNewLeadAction($lead, $this->emailAgent($lead))->execute();
        $held = $this->message($result['message_ids_scheduled'][0]);
        $lead->markFirstAnswered(new FirstAnswer(messageId: 1, userId: (int) auth()->user()->getId()));

        $this->runDueMessage($lead, $held);

        $this->assertFalse($held->refresh()->isPublic(), 'the customer never got it');
        $this->assertFalse($held->isLocked());
        $this->assertSame(AgentReachOutConfigEnum::STATUS_SKIPPED, $this->reachOutStatus($lead));
    }

    public function testAnyOtherLeadOnAutopilotIsWrittenToAtOnce(): void
    {
        $lead = $this->lead(held: false);

        $result = new ReachOutToNewLeadAction($lead, $this->emailAgent($lead))->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SENT, $result['status']);
        $this->assertFalse($this->message($result['message_ids_sent'][0])->isLocked());
    }

    public function testARuleThatRunsTheReachOutItselfWaitsToo(): void
    {
        $lead = $this->lead(held: true);

        $result = new AgentReachOutAction($lead, agent: $this->emailAgent($lead))->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SCHEDULED, $result['status']);
    }

    public function testAPersonWhoSendsItByHandDoesNotWait(): void
    {
        $lead = $this->lead(held: true);

        $result = new AgentReachOutAction(
            $lead,
            deferDelivery: false,
            agent: $this->emailAgent($lead)
        )->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SENT, $result['status']);
    }

    #[DataProvider('contacts')]
    public function testAnEmailThatNeedsApprovalStillWaitsForIt(bool $hasPhone, string $status): void
    {
        $lead = $this->lead(held: true);
        if ($hasPhone) {
            $lead->people->contacts()->create([
                'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
                'value' => '+15551234567',
                'weight' => 1,
            ]);
        }
        $lead->company->set(ConfigurationEnum::AGENT_AI_MODE->value, IntelligenceModeEnum::APPROVAL->value);

        try {
            $result = new AgentReachOutAction($lead, agent: $this->emailAgent($lead))->execute();
        } finally {
            $lead->company->del(ConfigurationEnum::AGENT_AI_MODE->value);
        }

        $this->assertSame($status, $result['status'], 'only the text waits for the timer');
        $this->assertSame($hasPhone ? ['sms'] : [], $result['channels_scheduled'] ?? []);
        $this->assertCount($hasPhone ? 1 : 0, $result['message_ids_scheduled']);
        $draft = Message::fromApp($lead->app)
            ->fromCompany($lead->company)
            ->whereRelation('messageType', 'verb', 'mailgun-email')
            ->latest('id')
            ->firstOrFail();
        $this->assertTrue($draft->isLocked());

        $this->runDueMessage($lead, $draft);

        $this->assertTrue($draft->refresh()->isLocked(), 'the wait never sends what nobody approved');
    }

    public static function contacts(): array
    {
        return [
            'email only' => [false, AgentReachOutConfigEnum::STATUS_SENT],
            'phone and email' => [true, AgentReachOutConfigEnum::STATUS_SCHEDULED],
        ];
    }

    /**
     * The older route reads its companies off the interval setting, which not every company has.
     */
    public function testTheOlderRouteIsSentForACompanyWithNoIntervalSet(): void
    {
        $lead = $this->lead(held: true);
        // A reach-out another test left held would bring the whole company in.
        Message::fromApp($lead->app)
            ->fromCompany($lead->company)
            ->where('is_locked', 1)
            ->update(['is_locked' => 0]);
        $held = $this->olderFirstMessage($lead);
        $other = $this->olderFirstMessage($this->lead(held: false));
        $interval = CompanyConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value;
        $previous = $lead->company->get($interval);
        $lead->company->del($interval);

        $command = new class () extends SendDelayMessageCommand {
            /** @var list<int> */
            public array $processed = [];

            #[Override]
            protected function processMessage(Companies $company, Message $message, int $delayMinutes): void
            {
                $this->processed[] = (int) $message->getId();
            }
        };
        $command->setLaravel($this->app);

        try {
            $command->run(new ArrayInput(['app_id' => app(Apps::class)->getId()]), new NullOutput());
        } finally {
            if ($previous !== null) {
                $lead->company->set($interval, $previous);
            }
        }

        $this->assertContains((int) $held->getId(), $command->processed);
        $this->assertNotContains((int) $other->getId(), $command->processed, 'unsent before, unsent now');
    }

    public function testAResendAfterItWasSentDoesNotWaitAgain(): void
    {
        $lead = $this->lead(held: true);
        $agent = $this->emailAgent($lead);
        $result = new ReachOutToNewLeadAction($lead, $agent)->execute();
        $this->runDueMessage($lead, $this->message($result['message_ids_scheduled'][0]));

        $resent = new AgentReachOutAction($lead->fresh(), ['allow_resend' => true], agent: $agent)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SENT, $resent['status']);
    }

    public function testItLeavesAsTheAgentThatWroteIt(): void
    {
        $lead = $this->lead(held: true);
        $agent = $this->emailAgent($lead);
        $result = new ReachOutToNewLeadAction($lead, $agent)->execute();
        $older = $this->olderFirstMessage($lead);
        $older->set('agent_id', $agent->getId());
        $other = $this->lead(held: false);

        $this->assertSame(
            $agent->getId(),
            $this->senderOf($lead, $this->message($result['message_ids_scheduled'][0]))?->getId()
        );
        $this->assertSame($agent->getId(), $this->senderOf($lead, $older)?->getId());
        $this->assertNull($this->senderOf($other, $older), 'as before for any other lead');
    }

    public function testEachOlderMessageIsSentWithItsOwnText(): void
    {
        $lead = $this->lead(held: true);
        $text = $this->olderFirstMessage($lead, 'The text');
        $email = $this->olderFirstMessage($lead, 'The email');
        $lead->set(LeadConfigurationEnum::FIRST_MESSAGE->value, 'The email');

        $command = new class () extends SendDelayMessageCommand {
            /** @var list<string> */
            public array $sent = [];

            #[Override]
            protected function sendDelayedMessage(Lead $lead, Message $message, string $messageContent): void
            {
                $this->sent[] = $messageContent;
            }
        };

        $this->runDueMessage($lead, $text, $command);
        $this->runDueMessage($lead, $email, $command);

        $this->assertSame(['The text', 'The email'], $command->sent);
    }

    public function testTheVoiceCallCountsFromWhenTheMessageIsSent(): void
    {
        Queue::fake([LeadVoiceFollowUpJob::class]);
        $lead = $this->lead(held: true);
        $held = $this->olderFirstMessage($lead);

        $this->olderRoute('scheduleVoiceFollowUp', $lead, $held, 15);
        Queue::assertNothingPushed();

        $this->runCommandStep('scheduleVoiceFollowUp', $lead, $held);
        Queue::assertPushed(
            LeadVoiceFollowUpJob::class,
            fn (LeadVoiceFollowUpJob $job): bool => $job->delay->isFuture()
        );
    }

    public function testADroppedMessageGetsNoVoiceCall(): void
    {
        Queue::fake([LeadVoiceFollowUpJob::class]);
        $lead = $this->lead(held: true);
        $held = $this->olderFirstMessage($lead);
        $this->olderRoute('scheduleVoiceFollowUp', $lead, $held, 15);
        $lead->markFirstAnswered(new FirstAnswer(messageId: 1, userId: (int) auth()->user()->getId()));

        $this->runDueMessage($lead, $held);

        $this->assertFalse($held->refresh()->isLocked());
        Queue::assertNothingPushed();
    }

    public function testTheVoiceCallOfAnyOtherLeadIsScheduledAtOnce(): void
    {
        Queue::fake([LeadVoiceFollowUpJob::class]);
        $lead = $this->lead(held: false);

        $this->olderRoute('scheduleVoiceFollowUp', $lead, $this->olderFirstMessage($lead), 15);

        Queue::assertPushed(LeadVoiceFollowUpJob::class, 1);
    }

    private function senderOf(Lead $lead, Message $message): ?Agent
    {
        return $this->runCommandStep('agentHeldFor', $lead, $message);
    }

    private function olderRoute(string $method, mixed ...$arguments): mixed
    {
        $activity = new ReflectionClass(LeadAgentFirstMessageOutreachActivity::class);

        return $activity->getMethod($method)->invoke($activity->newInstanceWithoutConstructor(), ...$arguments);
    }

    private function olderFirstMessage(Lead $lead, string $text = 'Hi, thanks for your interest'): Message
    {
        /** @var Message $message */
        $message = $this->olderRoute(
            'createMessage',
            $lead,
            $text,
            'prospect@kanvas.dev',
            'mailgun-email',
            false
        );
        $message->setLock();
        $message->created_at = now()->subHours(2);
        $message->saveOrFail();

        return $message;
    }

    private function message(int $id): Message
    {
        return Message::getById($id, app(Apps::class));
    }

    private function reachOutStatus(Lead $lead): string
    {
        return (string) $lead->fresh()->get(AgentReachOutConfigEnum::STATUS->value);
    }

    private function lead(bool $held): Lead
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $company->set(ConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());

        $type = LeadType::firstOrCreate(
            ['apps_id' => $app->getId(), 'companies_id' => $company->getId(), 'name' => 'Autopilot ' . uniqid()],
            ['description' => 'Autopilot', 'is_active' => 1],
        );
        $type->config = [
            'internet_ai_mode_open_default' => IntelligenceModeEnum::FULL_ON->value,
            'internet_ai_mode_closed_default' => IntelligenceModeEnum::FULL_ON->value,
        ];
        $type->saveOrFail();

        $lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create(['leads_types_id' => $type->getId()]);
        $lead->set('ai_mode', IntelligenceModeEnum::FULL_ON->value);
        $lead->people->contacts()->delete();
        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::EMAIL->value,
            'value' => 'prospect@kanvas.dev',
            'weight' => 1,
        ]);

        if ($held) {
            $lead->set(LeadConfigurationEnum::HOLD_FIRST_MESSAGE->value, true);
        }

        return $lead;
    }
}
