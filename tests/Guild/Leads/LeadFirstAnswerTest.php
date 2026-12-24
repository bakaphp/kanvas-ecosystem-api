<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Bouncer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Activities\NotifyManagersOfFirstAnswerActivity;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Notifications\Templates\EngagementNotification;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\TestCase;

final class LeadFirstAnswerTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'intelligence', 'workflow', 'social'];

    /** @var array<string, mixed> company settings live in Redis, which no transaction rolls back */
    private array $settingsBefore = [];

    protected function tearDown(): void
    {
        $company = auth()->user()->getCurrentCompany();

        foreach ($this->settingsBefore as $name => $value) {
            $value === null ? $company->del($name) : $company->set($name, $value);
        }

        // The role cache outlives the transaction too.
        Bouncer::retract(NotifyLeadStakeholdersService::MANAGER_ROLE)->from(auth()->user());
        Bouncer::refreshFor(auth()->user());
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testOnlyTheFirstAnswerCounts(): void
    {
        $lead = $this->lead();

        $this->assertTrue($lead->markFirstAnswered(new FirstAnswer(messageId: 1, agentId: 5)));
        $this->assertFalse($lead->markFirstAnswered(new FirstAnswer(messageId: 2, userId: 6)));
    }

    public function testItIsNamedAfterWhoWroteIt(): void
    {
        $lead = $this->lead();
        $agent = $this->agent((int) $lead->apps_id, $lead);

        $this->assertSame($agent->firstName(), new FirstAnswer(1, agentId: (int) $agent->getId())->answeredBy($lead));
        $this->assertSame(
            auth()->user()->firstname,
            new FirstAnswer(1, userId: (int) auth()->user()->getId())->answeredBy($lead)
        );
    }

    public function testAnAgentDeletedSinceIsStillNamed(): void
    {
        $lead = $this->lead();
        $agent = $this->agent((int) $lead->apps_id, $lead);
        $name = $agent->firstName();
        $agent->delete();

        $this->assertSame($name, new FirstAnswer(1, agentId: (int) $agent->getId())->answeredBy($lead));
    }

    public function testAnUnknownAgentIsNamedAfterTheUserTheCompanysAiWritesAs(): void
    {
        $lead = $this->lead();
        $otherApps = $this->agent((int) $lead->apps_id + 1, $lead);
        $this->companySetting(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());

        $this->assertSame(auth()->user()->firstname, new FirstAnswer(1)->answeredBy($lead));
        $this->assertSame(
            auth()->user()->firstname,
            new FirstAnswer(1, agentId: (int) $otherApps->getId())->answeredBy($lead)
        );
    }

    public function testWithNobodyToNameTheDealerIsNamed(): void
    {
        $lead = $this->lead();
        $this->companySetting(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, PHP_INT_MAX);

        $this->assertSame($lead->company->name, new FirstAnswer(1)->answeredBy($lead));
        $this->assertSame($lead->company->name, new FirstAnswer(1, userId: PHP_INT_MAX)->answeredBy($lead));
    }

    public function testTheManagersAreNotToldOfAPersonsAnswer(): void
    {
        Notification::fake();

        $result = $this->notifyManagers($this->lead(), ['message_id' => 1, 'user_id' => auth()->user()->getId()]);

        $this->assertTrue($result['skipped']);
        $this->assertStringContainsString('answered_by_a_person', $result['message']);
        Notification::assertNothingSent();
    }

    public function testTheManagersAreNotToldUnlessTheCompanyAskedForIt(): void
    {
        Notification::fake();

        $result = $this->notifyManagers($this->lead(), ['message_id' => 1, 'agent_id' => 1]);

        $this->assertTrue($result['skipped']);
        $this->assertStringContainsString(NotifyLeadStakeholdersService::NOTIFY_ON_FIRST_ANSWER, $result['message']);
        Notification::assertNothingSent();
    }

    public function testTheManagersAreToldTheAiAnsweredFirstInWorkHoursOnly(): void
    {
        $lead = $this->lead();
        $this->companySetting(NotifyLeadStakeholdersService::NOTIFY_ON_FIRST_ANSWER, 1);
        $this->companySetting('ai_stop_clock_notification_only_mail', 1);
        $this->companySetting(ConfigurationEnum::WORKING_HOURS->value, array_fill_keys(
            ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            '09:00 - 18:00'
        ));
        $manager = auth()->user();
        Bouncer::assign(NotifyLeadStakeholdersService::MANAGER_ROLE)->to($manager);
        Bouncer::refreshFor($manager);
        $agent = $this->agent((int) $lead->apps_id, $lead);
        $message = Message::factory()->create([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
        ]);
        $answer = new FirstAnswer((int) $message->getId(), agentId: (int) $agent->getId());
        $service = new NotifyLeadStakeholdersService($lead);
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-06-10 22:00:00', $lead->company->getTimezone()));
        $this->assertSame(['skipped' => 'outside_work_hours'], $service->onFirstAnswer($answer));
        Notification::assertNothingSent();

        Carbon::setTestNow(Carbon::parse('2026-06-10 12:00:00', $lead->company->getTimezone()));
        $result = $service->onFirstAnswer($answer);

        $this->assertContains($manager->getId(), $result['manager_ids']);
        Notification::assertSentTo(
            $manager,
            EngagementNotification::class,
            fn (EngagementNotification $sent): bool => $sent->channels === ['mail']
                && str_starts_with((string) $sent->getSubject(), $agent->firstName() . ' stopped the clock')
        );
    }

    public function testEveryAppGetsTheManagersRule(): void
    {
        $rule = array_find(
            config('workflows.app_default_rules'),
            fn (array $rule): bool => $rule['activity'] === NotifyManagersOfFirstAnswerActivity::class
        );

        $this->assertSame(WorkflowEnum::LEAD_FIRST_ANSWERED->value, $rule['trigger']);
        $this->assertSame(Lead::class, $rule['model']);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function notifyManagers(Lead $lead, array $params): array
    {
        return new NotifyManagersOfFirstAnswerActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        )->execute($lead, app(Apps::class), $params);
    }

    private function companySetting(string $name, mixed $value): void
    {
        $company = auth()->user()->getCurrentCompany();
        $this->settingsBefore[$name] = $company->get($name);
        $company->set($name, $value);
    }

    private function agent(int $appId, Lead $lead): Agent
    {
        return Agent::factory()
            ->withAppId($appId)
            ->withCompanyId($lead->companies_id)
            ->create();
    }

    private function lead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create();
    }
}
