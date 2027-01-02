<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Traits\HandlesSupportModeDelayedResponseTrait;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Jobs\SendUnrespondedAgentMessageJob;
use Kanvas\Intelligence\Workflows\LeadAgentFirstMessageOutreachActivity;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;
use Tests\Stubs\Intelligence\RecordingChannelReplyAction;
use Tests\TestCase;

class SupportModeDelayedResponseToggleTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence'];

    public function testDelayedResponseDispatchesWhenAppHasNoOptOut(): void
    {
        Queue::fake();

        [$app, $company, $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario();

        $result = $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());

        $this->assertIsArray($result);
        $this->assertArrayHasKey('delay_minutes', $result);
        Queue::assertPushed(SendUnrespondedAgentMessageJob::class);
    }

    public function testDelayedResponseIsSkippedWhenAppOptsOut(): void
    {
        Queue::fake();

        [$app, $company, $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario();
        $app->set(ConfigurationEnum::SUPPORT_MODE_DELAYED_RESPONSE->value, false);

        $result = $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());

        $this->assertNull($result);
        Queue::assertNotPushed(SendUnrespondedAgentMessageJob::class);

        $app->set(ConfigurationEnum::SUPPORT_MODE_DELAYED_RESPONSE->value, true);
    }

    public function testAfterHoursTheAgentAnswersAtOnceWhenNobodyHasWritten(): void
    {
        Queue::fake();

        [$app, , $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario(
            hours: null,
            withHumanMessage: false
        );

        $result = $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());

        $this->assertNull($result);
        Queue::assertNotPushed(SendUnrespondedAgentMessageJob::class);
    }

    public function testACompanyStaffedAtNightWaitsEvenWithNoSchedule(): void
    {
        Queue::fake();

        [$app, $company, $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario(
            withHumanMessage: false
        );
        $company->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, true);
        $company->del(CompanyConfigurationEnum::WORKING_HOURS->value);

        try {
            $result = $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());
        } finally {
            $company->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, false);
        }

        $this->assertArrayHasKey('delay_minutes', $result);
        Queue::assertPushed(SendUnrespondedAgentMessageJob::class);
    }

    public function testACompanyStaffedAtNightKeepsTheWaitAfterHours(): void
    {
        Queue::fake();

        [$app, $company, $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario(
            hours: null,
            withHumanMessage: false
        );
        $company->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, true);
        $company->set(CompanyConfigurationEnum::UN_RESPONDED_SALESPERSON_MESSAGES->value, 15);

        try {
            $result = $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());
        } finally {
            $company->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, false);
            $company->del(CompanyConfigurationEnum::UN_RESPONDED_SALESPERSON_MESSAGES->value);
        }

        $this->assertSame(15, $result['delay_minutes'] ?? null);
        Queue::assertPushed(SendUnrespondedAgentMessageJob::class);
    }

    #[DataProvider('legacyFirstMessages')]
    public function testTheLegacyFirstMessageKeepsTheSameWait(
        ?string $hours,
        IntelligenceModeEnum $mode,
        bool $holdsAfterHours,
        bool $sendsNow,
        bool $openedFromTheCrm = false
    ): void {
        // A Wednesday that is no holiday: on one the company is closed whatever its hours say.
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

        [, $company, $lead] = $this->setUpSupportModeScenario(hours: $hours, withHumanMessage: false);
        $lead->set('ai_mode', $mode->value);
        $lead->set(LeadConfigurationEnum::HOLD_FIRST_MESSAGE->value, $openedFromTheCrm);
        $company->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, $holdsAfterHours);

        $activity = new ReflectionClass(LeadAgentFirstMessageOutreachActivity::class);

        try {
            $result = $activity->getMethod('shouldSendFirstMessageNow')->invoke(
                $activity->newInstanceWithoutConstructor(),
                $lead
            );
        } finally {
            $company->set(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value, false);
        }

        $this->assertSame($sendsNow, $result);
    }

    public static function legacyFirstMessages(): array
    {
        $open = '00:00 - 23:59';

        return [
            'support, open' => [$open, IntelligenceModeEnum::SUPPORT, false, false],
            'support, closed' => [null, IntelligenceModeEnum::SUPPORT, false, true],
            'support, closed, night staff' => [null, IntelligenceModeEnum::SUPPORT, true, false],
            'full on, open' => [$open, IntelligenceModeEnum::FULL_ON, false, true],
            'full on, closed, night staff' => [null, IntelligenceModeEnum::FULL_ON, true, true],
            'off, closed' => [null, IntelligenceModeEnum::IDLE, false, false],
            'full on, open, opened from the CRM' => [$open, IntelligenceModeEnum::FULL_ON, false, false, true],
            'full on, closed, opened from the CRM' => [null, IntelligenceModeEnum::FULL_ON, false, false, true],
            'support, closed, opened from the CRM' => [null, IntelligenceModeEnum::SUPPORT, false, false, true],
        ];
    }

    /**
     * Two inbound messages used to queue two delayed turns that fired seconds apart, and the
     * customer got two replies — `is_un_response` only closes after the first turn's model call has
     * returned, which is long after the second one started. The later dispatch now supersedes the
     * earlier token.
     */
    public function testALaterDispatchSupersedesTheEarlierDelayedTurn(): void
    {
        Queue::fake();
        RecordingChannelReplyAction::reset();

        [$app, , $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario();
        $message->addEntity($lead);

        $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());
        $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());

        $tokens = [];
        Queue::assertPushed(
            SendUnrespondedAgentMessageJob::class,
            function (SendUnrespondedAgentMessageJob $job) use (&$tokens): bool {
                $tokens[] = $this->tokenOf($job);

                return true;
            }
        );

        $this->assertCount(2, $tokens);
        $this->assertNotSame($tokens[0], $tokens[1]);
        $this->assertSame(
            $tokens[1],
            Cache::get(SendUnrespondedAgentMessageJob::cacheKey($channel->getId())),
            'Only the newest delayed turn is current'
        );

        $this->runDelayedJob(
            $channel,
            $message,
            $agent,
            $app,
            $tokens[0]
        );
        $this->assertSame(0, RecordingChannelReplyAction::$runs, 'The superseded turn must not reply');
        $this->assertSame(
            $tokens[1],
            Cache::get(SendUnrespondedAgentMessageJob::cacheKey($channel->getId())),
            'A superseded turn must leave the channel armed for the winner'
        );

        $this->runDelayedJob(
            $channel,
            $message,
            $agent,
            $app,
            $tokens[1]
        );
        $this->assertSame(1, RecordingChannelReplyAction::$runs, 'The winning turn replies exactly once');

        // `$tries` is not 1 on this job, so a throw after the reply has shipped re-enters it.
        $this->runDelayedJob(
            $channel,
            $message,
            $agent,
            $app,
            $tokens[1]
        );
        $this->assertSame(1, RecordingChannelReplyAction::$runs, 'A replayed turn must not reply again');
    }

    public function testADelayedTurnStillAnswersWhenTheLeadLeftSupportModeWhileItWaited(): void
    {
        Queue::fake();
        RecordingChannelReplyAction::reset();

        [$app, , $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario();
        $message->addEntity($lead);
        $token = $this->dispatchAndGetToken($lead, $channel, $message, $app, $agent);

        $lead->set('ai_mode', IntelligenceModeEnum::FULL_ON->value);
        $this->runDelayedJob($channel, $message, $agent, $app, $token);

        $this->assertSame(1, RecordingChannelReplyAction::$runs, 'The customer is still waiting for an answer');
    }

    public function testADelayedTurnIsDroppedWhenTheLeadWasMutedWhileItWaited(): void
    {
        Queue::fake();
        RecordingChannelReplyAction::reset();

        [$app, , $lead, $channel, $message, $agent] = $this->setUpSupportModeScenario();
        $message->addEntity($lead);
        $token = $this->dispatchAndGetToken($lead, $channel, $message, $app, $agent);

        $lead->set('ai_mode', IntelligenceModeEnum::IDLE->value);
        $this->runDelayedJob($channel, $message, $agent, $app, $token);

        $this->assertSame(0, RecordingChannelReplyAction::$runs, 'A muted lead is not answered');
    }

    private function dispatchAndGetToken(
        Lead $lead,
        Channel $channel,
        Message $message,
        Apps $app,
        Agent $agent
    ): string {
        $this->handler()->handle($lead, $channel, $message, $app, (int) $agent->getId());

        return (string) Cache::get(SendUnrespondedAgentMessageJob::cacheKey($channel->getId()));
    }

    private function runDelayedJob(
        Channel $channel,
        Message $message,
        Agent $agent,
        Apps $app,
        string $token
    ): void {
        new SendUnrespondedAgentMessageJob(
            $channel,
            $message,
            $agent,
            $app,
            [],
            RecordingChannelReplyAction::class,
            null,
            $token
        )->handle();
    }

    private function tokenOf(SendUnrespondedAgentMessageJob $job): string
    {
        return (string) new ReflectionProperty($job, 'token')->getValue($job);
    }

    private function handler(): object
    {
        return new class () {
            use HandlesSupportModeDelayedResponseTrait;

            public function handle(
                Lead $lead,
                Channel $channel,
                Message $message,
                Apps $app,
                int $agentId
            ): ?array {
                return $this->handleSupportModeDelayedResponse(
                    $lead,
                    $channel,
                    $message,
                    $app,
                    $agentId,
                    [],
                    null,
                    [],
                    'stub-action-class'
                );
            }
        };
    }

    /**
     * @param string|null $hours every day's hours; null closes the company all week
     */
    private function setUpSupportModeScenario(
        ?string $hours = '00:00 - 23:59',
        bool $withHumanMessage = true
    ): array {
        $app = app(Apps::class);
        $user = auth()->user();
        /** @var Companies $company */
        $company = $user->getCurrentCompany();

        $company->timezone = 'UTC';
        $company->saveQuietly();
        $company->set(
            CompanyConfigurationEnum::WORKING_HOURS->value,
            array_fill_keys(
                [
                    'Monday',
                    'Tuesday',
                    'Wednesday',
                    'Thursday',
                    'Friday',
                    'Saturday',
                    'Sunday',
                ],
                $hours
            )
        );

        /** @var Lead $lead */
        $lead = Lead::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();
        $lead->set('ai_mode', IntelligenceModeEnum::SUPPORT->value);

        $channel = Channel::firstOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'slug' => 'support-mode-toggle-' . fake()->unique()->uuid(),
            ],
            [
                'name' => 'Support Mode Toggle',
                'description' => 'Support mode delayed response toggle',
                'users_id' => $user->getId(),
            ]
        );

        if ($withHumanMessage) {
            $humanMessage = Message::factory()
                ->withAppId($app->getId())
                ->withCompanyId($company->getId())
                ->create([
                    'message' => [
                        'content' => 'Let me check that for you',
                        'from_human' => true,
                    ],
                ]);
            $channel->addMessage($humanMessage);
        }

        $inbound = Message::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create([
                'message' => [
                    'content' => 'Any update?',
                    'from_me' => false,
                ],
            ]);
        $channel->addMessage($inbound);

        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['name' => 'Support Toggle Agent']);

        return [$app, $company, $lead->refresh(), $channel, $inbound, $agent];
    }
}
