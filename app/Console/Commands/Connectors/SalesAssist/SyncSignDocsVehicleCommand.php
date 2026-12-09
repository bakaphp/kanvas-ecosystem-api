<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\SalesAssist;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Actions\SyncSignDocsVehicleAction;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Throwable;

final class SyncSignDocsVehicleCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:sales-assist-sync-sign-docs-vehicle
                            {--app= : App ID}
                            {--company= : Only this company}
                            {--lead= : Only this lead}
                            {--write : Save the changes; without it nothing is written}';

    protected $description = 'Rebuild the vehicle keys of prefill-sign-docs and the lead activity log from the vehicle of interest '
        . 'where their VIN differs (ext_color, body_type and cylinders are cleared: the vehicle of interest has none).';

    public function handle(): int
    {
        $appId = (int) $this->option('app');
        if ($appId < 1) {
            $this->error('--app is required.');

            return self::FAILURE;
        }

        $app = Apps::getById($appId);
        $this->overwriteAppService($app);
        $write = (bool) $this->option('write');

        $leadIds = AppsCustomFields::query()
            ->whereIn('model_name', [Lead::class, SystemModules::getLegacyNamespace(Lead::class)])
            ->where('name', LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value)
            ->where('is_deleted', 0)
            ->when(
                $this->option('company'),
                fn ($query, $companyId) => $query->where('companies_id', (int) $companyId)
            )
            ->when(
                $this->option('lead'),
                fn ($query, $leadId) => $query->where('entity_id', (int) $leadId)
            )
            ->distinct()
            ->pluck('entity_id');

        $checked = 0;
        $changed = 0;
        $failed = 0;

        foreach ($leadIds->chunk(500) as $chunk) {
            $leads = Lead::query()->fromApp($app)->notDeleted()->whereIn('id', $chunk)->get();
            $checked += $leads->count();

            foreach ($leads as $lead) {
                try {
                    $change = new SyncSignDocsVehicleAction($lead)->execute(dryRun: ! $write);
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("lead {$lead->getId()}: {$e->getMessage()}");

                    continue;
                }

                if ($change !== null) {
                    $changed++;
                    $this->line(
                        "lead {$lead->getId()} company {$lead->companies_id}: {$change['from']} -> {$change['to']}"
                        . " ({$change['activities']} activity rows)"
                    );
                }
            }
        }

        $this->info(sprintf(
            '%s %d of %d leads with %s (%d failed).',
            $write ? 'Updated' : 'Would update (dry run, pass --write to save)',
            $changed,
            $checked,
            LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value,
            $failed
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
