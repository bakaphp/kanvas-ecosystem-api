<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssist;

use Illuminate\Support\Facades\Notification;
use Kanvas\ActionEngine\Actions\Models\Action;
use Kanvas\ActionEngine\Actions\Models\CompanyAction;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Tasks\Models\TaskEngagementItem;
use Kanvas\ActionEngine\Tasks\Models\TaskList;
use Kanvas\ActionEngine\Tasks\Models\TaskListItem;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Services\DriverLicenseVerificationService;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Tests\Connectors\Integration\Intellicheck\Concerns\BuildsIdVerificationLead;
use Tests\TestCase;

/**
 * Regression: a main buyer's licence scanned in the showroom completed "Verify Cobuyer DL" too,
 * because the scan completed every id-verification item under the company action.
 */
final class ShowroomIdScanChecklistBuyerTest extends TestCase
{
    use BuildsIdVerificationLead;

    public function testAMainBuyerScanLeavesTheCoBuyerItemPending(): void
    {
        $lead = $this->makeScanLead();
        [$mainBuyerItem, $coBuyerItem, $plainItem] = $this->makeChecklistItems($lead);

        $this->scan($lead, $lead->people);

        $this->assertSame('completed', $this->statusOf($mainBuyerItem, $lead));
        $this->assertSame('completed', $this->statusOf($plainItem, $lead), 'an item with no steps is a main-buyer item');
        $this->assertNull($this->statusOf($coBuyerItem, $lead));
    }

    public function testACoBuyerScanLeavesTheMainBuyerItemPending(): void
    {
        $lead = $this->makeScanLead();
        [$mainBuyerItem, $coBuyerItem] = $this->makeChecklistItems($lead);

        $this->scan($lead, $this->makePerson($lead));

        $this->assertSame('completed', $this->statusOf($coBuyerItem, $lead));
        $this->assertNull($this->statusOf($mainBuyerItem, $lead));
    }

    /**
     * The scan's message goes through `ProcessMessageTaskUpdatesAction` too (the CRM note push), which
     * reads a message with no `contact_uuid` as the main buyer's.
     */
    public function testTheScanMessageNamesTheScannedPerson(): void
    {
        $lead = $this->makeScanLead();
        $coBuyer = $this->makePerson($lead);

        $engagement = $this->scan($lead, $coBuyer);

        $this->assertSame($coBuyer->uuid, $engagement->message->getMessage()['contact_uuid'] ?? null);
    }

    private function makeScanLead(): Lead
    {
        Notification::fake();

        return $this->makeLead();
    }

    private function scan(Lead $lead, People $people): Engagement
    {
        return new DriverLicenseVerificationService($lead->app, $lead->company, auth()->user())
            ->createEngagement($lead, $people);
    }

    /**
     * @return array{0: TaskListItem, 1: TaskListItem, 2: TaskListItem}
     */
    private function makeChecklistItems(Lead $lead): array
    {
        $companyAction = CompanyAction::getByAction(
            Action::getBySlug(ConfigurationEnum::ID_VERIFICATION->value, $lead->company),
            $lead->company,
            $lead->app
        );

        $taskList = TaskList::create([
            'companies_id' => $lead->companies_id,
            'apps_id' => $lead->apps_id,
            'users_id' => auth()->user()->getId(),
            'name' => 'Showroom Checklist ' . fake()->uuid(),
            'config' => [],
        ]);

        $openStep = ['data' => ['remote-only' => ['chrome']], 'type' => 'open-customer-action'];
        $configs = [
            'Verify Mainbuyer DL' => ['steps' => [$openStep]],
            'Verify Cobuyer DL' => ['steps' => [['data' => [], 'type' => 'cobuyer-picker'], $openStep]],
            'Verify Driver License' => [],
        ];

        $items = [];

        foreach ($configs as $name => $config) {
            $items[] = TaskListItem::create([
                'task_list_id' => $taskList->getId(),
                'companies_action_id' => $companyAction->getId(),
                'name' => $name,
                'config' => $config,
                'weight' => 1,
            ]);
        }

        return $items;
    }

    private function statusOf(TaskListItem $item, Lead $lead): ?string
    {
        return TaskEngagementItem::where('task_list_item_id', $item->getId())
            ->where('lead_id', $lead->getId())
            ->value('status');
    }
}
