<?php

declare(strict_types=1);

namespace Tests\ActionEngine\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Engagements\Actions\CreateEngagementAction;
use Kanvas\ActionEngine\Engagements\DataTransferObject\Engagement as EngagementData;
use Kanvas\ActionEngine\Engagements\Events\EngagementStatusChangedEvent;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Engagements\Notifications\EngagementStatusChangedNotification;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\ActionEngine\Support\Setup;
use Kanvas\Apps\Actions\SyncEmailTemplateAction;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Notifications\Channels\KanvasDatabase;
use Kanvas\Notifications\Events\RealtimeNotificationEvent;
use Kanvas\Notifications\Models\Notifications;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Serial: Setup writes the global `companies_id = 0` actions row every process shares.
 */
#[Group('serial')]
final class EngagementRealtimeNotificationTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'action_engine', 'crm', 'social'];

    private Apps $currentApp;
    private Companies $company;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();

        Queue::fake();

        $this->lead = Lead::factory()
            ->withAppAndCompany($this->currentApp->getId(), $this->company->getId())
            ->create();
        $this->lead->companies_branches_id = $this->company->defaultBranch()->firstOrFail()->getId();
        $this->lead->saveOrFail();

        new Setup($this->currentApp, auth()->user(), $this->company)->run();
        // The stored notification renders a template only a synced app has; a fresh database has none.
        new SyncEmailTemplateAction($this->currentApp, auth()->user())->execute(overWrite: false);
    }

    public function testSubmittedImportReadyActionGoesToTheCompanyAndLeadChannels(): void
    {
        $engagement = $this->engagement(ActionStatusEnum::SUBMITTED, [3 => ['front' => 'license.jpg']]);

        $events = $this->deliver($engagement, ActionStatusEnum::SUBMITTED);

        $user = auth()->user();
        $companyChannel = 'total-notification-counter-' . $user->getId()
            . '-company-' . $this->lead->companies_branches_id;
        $this->assertSame(
            [$companyChannel, $companyChannel . '-lead-' . $this->lead->getId()],
            array_map(fn (RealtimeNotificationEvent $event) => $event->channelName, $events)
        );

        $stored = Notifications::query()
            ->where('users_id', $user->getId())
            ->where('entity_id', $engagement->getId())
            ->latest('id')
            ->firstOrFail();

        $payload = $events[1]->payload;
        $this->assertSame('newNotification', $events[1]->broadcastAs());
        $this->assertSame($events[0]->payload, $payload);
        $this->assertSame(ActionEnum::GET_DOCS->value, $payload['action']);
        $this->assertSame($stored->getId(), $payload['id']);
        $this->assertSame('Get docs submitted', $payload['content']);
        $this->assertSame('Submitted - Get-docs', $payload['title']);
        $this->assertSame(trim((string) $this->lead->people->name), $payload['lead']);
        $this->assertSame($user->fullName(), $payload['user']);
        $this->assertSame(
            (int) $user->getAppProfile($this->currentApp)->unread_notifications_count,
            $payload['total']
        );
        $this->assertGreaterThan(0, $payload['total']);
    }

    public function testGetDocsWithoutADriversLicenseOnlyGoesToTheCompanyChannel(): void
    {
        $engagement = $this->engagement(ActionStatusEnum::SUBMITTED, [1 => ['front' => 'insurance.jpg']]);

        $this->assertCount(1, $this->deliver($engagement, ActionStatusEnum::SUBMITTED));
    }

    public function testOpenedNotificationNeverRaisesTheLeadBannerEvenOnceTheMessageIsSubmitted(): void
    {
        $engagement = $this->engagement(ActionStatusEnum::SUBMITTED, [3 => ['front' => 'license.jpg']]);

        $events = $this->deliver($engagement, ActionStatusEnum::OPEN);

        $this->assertCount(1, $events);
        $this->assertStringNotContainsString('-lead-', $events[0]->channelName);
    }

    public function testWithoutLeadBannerStillPushesTheCompanyCounter(): void
    {
        $engagement = $this->engagement(ActionStatusEnum::SUBMITTED, [3 => ['front' => 'license.jpg']]);
        $before = Notifications::query()->where('entity_id', $engagement->getId())->count();

        $events = $this->deliver($engagement, ActionStatusEnum::SUBMITTED, leadBanner: false);

        $this->assertCount(1, $events);
        $this->assertStringNotContainsString('-lead-', $events[0]->channelName);
        $this->assertSame($before + 1, Notifications::query()->where('entity_id', $engagement->getId())->count());
    }

    public function testIsReadyToImport(): void
    {
        $submitted = ActionStatusEnum::SUBMITTED->value;
        $opened = ActionStatusEnum::OPEN->value;

        $this->assertTrue(ActionEnum::isReadyToImport(['verb' => 'co-signer', 'status' => $submitted]));
        $this->assertTrue(ActionEnum::isReadyToImport(['verb' => 'credit-app', 'status' => $submitted]));
        $getDocs = ['verb' => 'get-docs', 'status' => $submitted];
        $this->assertTrue(ActionEnum::isReadyToImport([...$getDocs, 'data' => [3 => []]]));
        $this->assertFalse(ActionEnum::isReadyToImport([...$getDocs, 'data' => [1 => []]]));
        $this->assertFalse(ActionEnum::isReadyToImport(['verb' => 'co-signer', 'status' => $opened]));
        $this->assertFalse(ActionEnum::isReadyToImport(['verb' => 'trade-walk', 'status' => $submitted]));
    }

    /**
     * Regression: this path called Lead::getFullName(), which does not exist, so an app listing the
     * verb in `notification-import-types` threw out of the engagement observer.
     */
    public function testReadyToImportNotificationIsSent(): void
    {
        Notification::fake();
        $engagement = $this->engagement(ActionStatusEnum::SUBMITTED, [3 => ['front' => 'license.jpg']]);
        $this->currentApp->set('notification-import-types', [ActionEnum::GET_DOCS->value]);

        try {
            new EngagementStatusChangedEvent($engagement);
        } finally {
            $this->currentApp->del('notification-import-types');
        }

        $readyToImport = null;
        Notification::assertSentTo(
            $this->lead->owner,
            EngagementStatusChangedNotification::class,
            function (EngagementStatusChangedNotification $notification) use (&$readyToImport) {
                if (str_starts_with($notification->getData()['subject'], 'Reader to Import')) {
                    $readyToImport = $notification;
                }

                return true;
            }
        );

        $this->assertNotNull($readyToImport);
        $this->assertStringStartsWith(
            $this->lead->people->getDisplayName() . ' ',
            $readyToImport->getData()['messageText']
        );
    }

    private function engagement(ActionStatusEnum $status, array $data): Engagement
    {
        return new CreateEngagementAction(
            EngagementData::from(
                $this->currentApp,
                $this->company,
                auth()->user(),
                $this->lead,
                [
                    'action' => ActionEnum::GET_DOCS->value,
                    'request_id' => Str::uuid()->toString(),
                    'source' => 'test',
                    'status' => $status->value,
                    'data' => $data,
                ]
            )
        )->execute();
    }

    /**
     * @return list<RealtimeNotificationEvent>
     */
    private function deliver(Engagement $engagement, ActionStatusEnum $status, bool $leadBanner = true): array
    {
        Event::fake([RealtimeNotificationEvent::class]);

        $label = $status === ActionStatusEnum::OPEN ? 'Opened' : 'Submitted';
        $notification = new EngagementStatusChangedNotification(
            $engagement,
            [
                'messageText' => 'Get docs ' . $status->value,
                'action' => 'get-docs',
                'status' => $status->value,
                'subject' => $label . ' - ' . ucfirst('get-docs'),
            ]
        );

        if (! $leadBanner) {
            $notification->withoutLeadBanner();
        }

        new KanvasDatabase()->send(auth()->user(), $notification);

        return Event::dispatched(RealtimeNotificationEvent::class)
            ->map(fn (array $arguments) => $arguments[0])
            ->values()
            ->all();
    }
}
