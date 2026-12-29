<?php

declare(strict_types=1);

namespace Tests\Intelligence\Leads;

use App\Console\Commands\Intelligence\Messaging\SendDelayMessageCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Workflow\StopResponseClockActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\Actions\SendFirstMessageReportAction;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessageReport;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Leads\Jobs\SendFirstMessageJob;
use Kanvas\Intelligence\Leads\Services\UnsentFirstMessageService;
use Kanvas\Notifications\Templates\Blank;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Templates\Support\TemplateSandbox;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Override;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Concerns\SeedsUnsentFirstMessages;
use Tests\TestCase;
use Tests\Workflow\Support\BuildsSyncRules;

final class FirstMessageCommandsTest extends TestCase
{
    use BuildsSyncRules;
    use DatabaseTransactions;
    use SeedsUnsentFirstMessages;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow', 'ecosystem'];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFirstMessageDealer();
        Notification::fake();
        Queue::fake([SendFirstMessageJob::class]);
    }

    public function testTheReportEmailsNobodyUnlessAsked(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead();
        $this->recipients(['--add' => ['saved@example.com']]);

        $output = $this->reportCommand();

        $this->assertMatchesRegularExpression('/\|\h*❌ not sent\h*\|\h*' . $lead->getId() . '\h*\|/', $output);
        $this->assertStringContainsString('NOT sent: 1', $output);
        $this->assertStringContainsString('❌ not sent', $output);
        $this->assertStringNotContainsString('✅', $output);
        $this->assertSame([], $this->emailed());
    }

    public function testTheReportIgnoresADealerWithoutAi(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead();
        $this->dealer->set(ConfigurationEnum::AI_ENABLE->value, 0);

        $output = $this->reportCommand(['--email' => 'typed@example.com']);

        $this->assertStringContainsString('NOT sent: 0', $output);
        $this->assertDoesNotMatchRegularExpression('/\|\s*' . $lead->getId() . '\s*\|/', $output);
        $this->assertSame([], $this->emailed());
    }

    public function testEmailAloneGoesToTheSavedRecipients(): void
    {
        $this->firstMessageAgent();
        $this->unsentLead();
        $this->recipients(['--add' => ['saved@example.com']]);

        $this->reportCommand(['--email' => null]);

        $this->assertSame(['saved@example.com'], $this->emailed());
    }

    public function testTypedAddressesReplaceTheSavedOnesAndAreNotKept(): void
    {
        $this->firstMessageAgent();
        $this->unsentLead();
        $this->recipients(['--add' => ['saved@example.com']]);

        $this->reportCommand(['--email' => 'one@example.com, two@example.com,not-an-email']);

        $this->assertSame(['one@example.com', 'two@example.com'], $this->emailed());
        $this->assertSame(['saved@example.com'], $this->savedRecipients());
    }

    public function testAClockLeftRunningIsEmailedEvenWhenEveryLeadGotItsMessage(): void
    {
        $this->createSyncRule(
            app: $this->kanvasApp,
            event: WorkflowEnum::LEAD_FIRST_ANSWERED->value,
            modelClass: Lead::class,
            activityClass: StopResponseClockActivity::class,
            company: $this->dealer,
        );
        $lead = $this->answeredVinLead();

        $output = $this->reportCommand(['--email' => 'typed@example.com']);

        $this->assertStringContainsString('stopped: 0 | NOT stopped: 1', $output);
        $this->assertStringContainsString('it never ran', $output);
        $this->assertStringContainsString('✅ sent', $output);
        $this->assertStringNotContainsString('❌ not sent', $output);
        $data = $this->emailData('typed@example.com');
        $this->assertSame([$lead->getId()], array_column($data['clocks'], 'lead_id'));

        $html = TemplateSandbox::renderHtml(
            file_get_contents(resource_path('views/emails/firstMessageReport.twig')),
            $data
        );
        $this->assertStringContainsString('1 not stopped', $html);
        $this->assertStringContainsString('&#9989; First message sent', $html);
        $this->assertStringNotContainsString('No first message from the AI', $html);
        $this->assertStringContainsString('it never ran', $html);
        $this->assertStringNotContainsString('AI on arrival', $html, 'no empty table of unsent leads');
    }

    public function testRecipientsAreAddedOnceAndRemoved(): void
    {
        $this->recipients(['--add' => ['One@example.com', 'two@example.com']]);
        $this->recipients(['--add' => ['one@example.com'], '--remove' => ['TWO@example.com']]);
        $this->assertSame(['one@example.com'], $this->savedRecipients());

        $this->assertSame(1, $this->recipients(['--add' => ['nope']]));
        $this->assertSame(['one@example.com'], $this->savedRecipients());
    }

    public function testADealersRecipientGetsOnlyTheirDealer(): void
    {
        $this->firstMessageAgent();
        $other = $this->newDealer();
        $this->firstMessageAgent(dealer: $other);
        $mine = $this->unsentLead();
        $this->unsentLead(dealer: $other);
        $this->recipients(['--add' => ['dealer@example.com']]);

        $sent = new SendFirstMessageReportAction($this->kanvasApp, $this->reportOf($this->dealer, $other))->execute();

        $this->assertContains('dealer@example.com', $sent);
        $data = $this->emailData('dealer@example.com');
        $this->assertSame([$mine->getId()], array_column($data['leads'], 'lead_id'));
        $this->assertSame([], $data['dealers']);

        $html = TemplateSandbox::renderHtml(
            file_get_contents(resource_path('views/emails/firstMessageReport.twig')),
            $data
        );
        $this->assertStringContainsString((string) $mine->getId(), $html);
        $this->assertStringContainsString(e($data['reasons'][0]['reason']), $html);
        $this->assertStringContainsString('1 to review.', $html);
        $this->assertStringContainsString('To review', $html);
        $this->assertStringContainsString('Came by: <strong>' . $data['leads'][0]['came_by'] . '</strong>', $html);
        $this->assertStringContainsString('Follow-up: <strong>' . $data['leads'][0]['follow_up'] . '</strong>', $html);
    }

    #[Group('serial')]
    public function testAnAppRecipientGetsEveryDealerInOneEmail(): void
    {
        $this->firstMessageAgent();
        $other = $this->newDealer();
        $this->firstMessageAgent(dealer: $other);
        $leads = [$this->unsentLead()->getId(), $this->unsentLead(dealer: $other)->getId()];
        $this->recipients(['--add' => ['boss@example.com']]);
        $key = ConfigurationEnum::FIRST_MESSAGE_REPORT_RECIPIENTS->value;

        try {
            $this->kanvasApp->set($key, ['boss@example.com']);
            new SendFirstMessageReportAction($this->kanvasApp, $this->reportOf($this->dealer, $other))->execute();
        } finally {
            $this->kanvasApp->del($key);
        }

        $this->assertSame(['boss@example.com'], $this->emailed(), 'on both lists, still one email');
        $data = $this->emailData('boss@example.com');
        $this->assertEqualsCanonicalizing($leads, array_column($data['leads'], 'lead_id'));
        $this->assertCount(2, $data['dealers']);
    }

    public function testSomeoneOnTwoDealersListsGetsBothDealers(): void
    {
        $this->firstMessageAgent();
        $other = $this->newDealer();
        $this->firstMessageAgent(dealer: $other);
        $this->unsentLead();
        $this->unsentLead(dealer: $other);
        $key = ConfigurationEnum::FIRST_MESSAGE_REPORT_RECIPIENTS->value;
        $this->dealer->set($key, ['group@example.com']);
        $other->set($key, ['group@example.com']);

        $sent = new SendFirstMessageReportAction(
            $this->kanvasApp,
            $this->reportOf($this->dealer, $other)
        )->execute();

        $this->assertSame(['group@example.com', 'group@example.com'], $this->emailed());
        $this->assertSame(['group@example.com'], $sent);
    }

    public function testAHeldLeadWithNoCrmIdIsNotBlamedOnASalesperson(): void
    {
        $this->firstMessageAgent();
        $this->dealer->set(CustomFieldEnum::COMPANY->value, 'test-subscription');
        $lead = $this->unsentLead([
            AgentReachOutConfigEnum::STATUS->value => AgentReachOutConfigEnum::STATUS_SCHEDULED,
        ]);
        $message = $this->createStub(Message::class);
        $message->method('preferredEntity')->willReturn($lead);
        $message->method('hasTag')->willReturn(true);
        $command = new SendDelayMessageCommand();
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        new ReflectionMethod($command, 'processMessage')->invoke($command, $this->dealer, $message, 60);

        $row = new UnsentFirstMessageService($this->kanvasApp)->report(1, $this->dealer)->rows()->sole();
        $this->assertSame(UnsentFirstMessageReasonEnum::NOT_IN_CRM->value, $row->reason);
        $this->assertTrue($row->needsReview);
    }

    public function testTheSendCommandSendsNothingWithoutSend(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead();

        $output = $this->sendCommand(['--lead_ids' => (string) $lead->getId()]);

        $this->assertStringContainsString('would send', $output);
        Queue::assertNotPushed(SendFirstMessageJob::class);
    }

    public function testTheSendCommandQueuesTheGivenLeadsThatCanGetOne(): void
    {
        $this->firstMessageAgent();
        $lead = $this->unsentLead();
        $sold = $this->unsentLead(status: 'Sold');
        $elsewhere = $this->unsentLead(dealer: $this->newDealer());

        $output = $this->sendCommand([
            '--lead_ids' => implode(',', [$lead->getId(), $sold->getId(), $elsewhere->getId()]),
            '--send' => true,
        ]);

        $this->assertStringContainsString('Not found: ' . $elsewhere->getId(), $output);
        $this->assertQueued([$lead->getId()]);
    }

    public function testAllLeavesOldLeadsOutAndSendsToTheNewestUpToTheLimit(): void
    {
        $this->firstMessageAgent();
        $newest = $this->unsentLead();
        $older = $this->unsentLead();
        Lead::query()->whereKey($older->getId())->update(['created_at' => now()->subHours(4)]);
        $old = $this->unsentLead(crmCreatedAt: now()->subDays(9));
        Lead::query()->whereKey($old->getId())->update(['created_at' => now()->subHours(2)]);

        $this->sendCommand(['--all' => true, '--limit' => 1, '--send' => true]);

        $this->assertQueued([$newest->getId()]);
    }

    public function testTheSendCommandNeedsToKnowWhichLeads(): void
    {
        $this->assertSame(1, Artisan::call('kanvas:intelligence:send-first-message', [
            'app_id' => $this->kanvasApp->getId(),
        ]));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function recipients(array $options): int
    {
        return Artisan::call('kanvas:intelligence:first-message-report-recipients', [
            'app_id' => $this->kanvasApp->getId(),
            '--company_id' => $this->dealer->getId(),
            ...$options,
        ]);
    }

    /**
     * @return list<string>
     */
    private function savedRecipients(): array
    {
        return $this->dealer->get(ConfigurationEnum::FIRST_MESSAGE_REPORT_RECIPIENTS->value);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function reportCommand(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('kanvas:intelligence:first-message-report', [
            'app_id' => $this->kanvasApp->getId(),
            '--company_id' => $this->dealer->getId(),
            ...$options,
        ]));

        return Artisan::output();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function sendCommand(array $options): string
    {
        $this->assertSame(0, Artisan::call('kanvas:intelligence:send-first-message', [
            'app_id' => $this->kanvasApp->getId(),
            '--company_id' => $this->dealer->getId(),
            ...$options,
        ]));

        return Artisan::output();
    }

    /**
     * Both dealers in one report, as a run for the whole app has them.
     */
    private function reportOf(Companies ...$dealers): UnsentFirstMessageReport
    {
        $service = new UnsentFirstMessageService($this->kanvasApp);

        return new UnsentFirstMessageReport(
            days: 1,
            unsent: collect($dealers)->flatMap(
                fn (Companies $dealer) => $service->report(1, $dealer)->unsent
            ),
            sent: [],
            notActive: [],
        );
    }

    /**
     * @return list<string>
     */
    private function emailed(): array
    {
        $emails = [];
        Notification::assertSentOnDemandTimes(Blank::class, count($this->sentBlanks()));
        foreach ($this->sentBlanks() as $sent) {
            $emails[] = $sent['notifiable']->routes['mail'];
        }

        return $emails;
    }

    /**
     * @return array<string, mixed>
     */
    private function emailData(string $email): array
    {
        foreach ($this->sentBlanks() as $sent) {
            if ($sent['notifiable']->routes['mail'] === $email) {
                return $sent['notification']->getData();
            }
        }

        $this->fail('Nothing was emailed to ' . $email);
    }

    /**
     * @return list<array{notification: Blank, notifiable: AnonymousNotifiable}>
     */
    private function sentBlanks(): array
    {
        $sent = Notification::sentNotifications()[AnonymousNotifiable::class] ?? [];

        return collect($sent)->flatMap(fn (array $byClass): array => $byClass[Blank::class] ?? [])->values()->all();
    }

    /**
     * @param list<int> $leadIds
     */
    private function assertQueued(array $leadIds): void
    {
        $this->assertSame(
            $leadIds,
            Queue::pushed(SendFirstMessageJob::class)
                ->map(fn (SendFirstMessageJob $job): int => $job->lead->getId())
                ->all()
        );
    }
}
