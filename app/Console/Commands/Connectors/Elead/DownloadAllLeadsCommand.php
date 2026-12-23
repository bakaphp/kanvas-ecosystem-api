<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Elead;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Elead\Actions\SyncLeadAction;
use Kanvas\Connectors\Elead\DataTransferObject\Lead as DataTransferObjectLead;
use Kanvas\Connectors\Elead\Entities\Lead;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Actions\SyncLeadByThirdPartyCustomFieldAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead as ModelsLead;
use Kanvas\Intelligence\Triggers\Actions\ApplyLeadClosingStatusAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class DownloadAllLeadsCommand extends Command
{
    use KanvasJobsTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'kanvas:elead-download-all-leads 
                            {app_id : The application ID}
                            {company_id : The company ID}
                            {user_id : The user ID}
                            {--from= : Start date to download leads from (default: 24 hours ago)}
                            {--force : Re-sync leads that already exist from Elead}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Download all leads from Elead for a specific company';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $appId = (int) $this->argument('app_id');
        $app = Apps::getById($appId);
        $company = Companies::getById((int) $this->argument('company_id'));
        $user = Users::getById((int) $this->argument('user_id'));

        $this->overwriteAppService($app);

        // Check if company has Elead configuration
        if (! $company->get(CustomFieldEnum::COMPANY->value)) {
            $this->error('Company does not have Elead configuration');

            return;
        }

        // Date settings
        $fromDateOption = $this->option('from');
        $fromDate = is_string($fromDateOption) ? $fromDateOption : Carbon::now('America/Los_Angeles')
            ->subMinutes(5)
            ->format('Y-m-d H:i:s');

        $this->info('Starting Elead leads download');
        $this->info("Company: {$company->name} (ID: {$company->getId()})");
        $this->info("From date: {$fromDate}");

        $page = 1;
        $successCount = 0;
        $errorCount = 0;
        $existingCount = 0;
        $skippedServiceCount = 0;
        $force = (bool) $this->option('force');

        try {
            do {
                $this->info("Processing page {$page}...");

                try {
                    $leads = Lead::searchByDelta($app, $company, $fromDate, $page);
                    $totalPages = $leads['totalPages'] ?? 1;
                    $totalItems = $leads['totalItems'] ?? 0;

                    if ($page === 1) {
                        $this->info("Total items found: {$totalItems}");
                        $this->info("Total pages: {$totalPages}");
                    }

                    /** @var array<string, mixed> $leads */
                    foreach ($leads['items'] as $item) {
                        /** @var array<string, mixed> $item */
                        try {
                            $leadId = (string) ($item['id'] ?? '');
                            $customerId = isset($item['customer']['id']) ? (string) $item['customer']['id'] : null;

                            // Use cache lock to prevent duplicate lead creation from concurrent cron jobs
                            $lockKey = "elead_lead_sync:{$company->getId()}:{$leadId}";

                            Cache::lock($lockKey, 10)->block(10, function () use ($leadId, $customerId, $item, $company, $app, $user, $force, &$successCount, &$existingCount, &$skippedServiceCount): void {
                                // Check if lead already exists
                                $existingLead = ModelsLead::getByCustomField(
                                    CustomFieldEnum::OPPORTUNITY_ID->value,
                                    $leadId,
                                    $company
                                );

                                if ($existingLead) {
                                    $existingCount++;
                                    if (! $force) {
                                        $this->line("Lead {$leadId} already exists as {$existingLead->id} - skipping");

                                        return;
                                    }

                                    $this->line("Lead {$leadId} already exists as {$existingLead->id} - re-syncing");
                                    new SyncLeadAction($existingLead, fresh: true)->execute();
                                } elseif (ConfigurationEnum::skipsCrmServiceLead($company, $item['upType'] ?? null)) {
                                    $skippedServiceCount++;
                                    $this->line("Lead {$leadId} is a service lead - skipping");
                                } else {
                                    $this->line("Creating new Lead {$leadId}");

                                    // Create new Lead entity
                                    $lead = new Lead();
                                    $lead->company = $company;
                                    $lead->app = $app;
                                    $lead->customerId = $customerId;
                                    $lead->assign($item);

                                    // Create DTO and sync
                                    $leadDto = DataTransferObjectLead::fromLeadEntity($lead, $user);
                                    $leadDto->runWorkflow = false; // Disable workflow on initial import
                                    $syncAction = new SyncLeadByThirdPartyCustomFieldAction($leadDto);
                                    $newLead = $syncAction->execute();

                                    new SyncLeadAction($newLead)->execute();
                                    $newLead->set('downloaded_from_eleads', true);
                                    $newLead->refresh();
                                    $hasEmail = $newLead->people?->getEmails()->count() > 0;
                                    $hasCellPhone = $newLead->people?->getCellPhones()->count() > 0;

                                    $agentNotificationChannel = match (true) {
                                        $hasEmail && $hasCellPhone => 'sms',
                                        $hasEmail => 'email',
                                        $hasCellPhone => 'sms',
                                        default => null,
                                    };

                                    if ($agentNotificationChannel !== null) {
                                        new ChannelPreferenceService($newLead)
                                            ->suggestMedium($agentNotificationChannel);
                                    }

                                    $newLead->enableWorkflows();
                                    $newLead->fireWorkflow(
                                        WorkflowEnum::CREATED->value,
                                        true,
                                        [
                                            'app' => $app,
                                            'company' => $lead->company,
                                            'trigger_type' => TriggersEnum::NEW_LEAD->value,
                                        ]
                                    );

                                    new ApplyLeadClosingStatusAction($newLead)->execute();
                                    $successCount++;
                                }
                            });
                        } catch (Throwable $e) {
                            $errorCount++;
                            $leadId = isset($item['id']) ? (string) $item['id'] : 'unknown';
                            $this->warn("Failed to sync lead {$leadId}: " . $e->getMessage());
                        }
                    }
                    $page++;
                } catch (Throwable $e) {
                    $this->error("Failed to fetch page {$page}: " . $e->getMessage());

                    break;
                }
            } while ($page <= ($totalPages ?? 1));

            $this->newLine(2);
            $this->info('Download completed!');
            $this->info("Successfully created: {$successCount} leads");
            $this->info(($force ? 'Re-synced' : 'Skipped') . " existing: {$existingCount} leads");
            $this->info("Skipped service leads: {$skippedServiceCount}");
            $this->info("Errors: {$errorCount} leads");
            $this->info('Total processed: ' . ($successCount + $existingCount + $skippedServiceCount + $errorCount) . ' leads');
        } catch (Throwable $e) {
            $this->error('Failed to download leads: ' . $e->getMessage());
        }
    }
}
