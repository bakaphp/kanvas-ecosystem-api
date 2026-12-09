<?php

/*
 * Rebuilds the vehicle keys of `prefill-sign-docs` (and the lead's activity rows) from the vehicle of
 * interest wherever their VIN differs. Every other prefill key is left as it is.
 *
 *   php artisan tinker scripts/tinker/sync-sign-docs-vehicle.php
 *
 * Dry run unless $write = true.
 */

use Baka\Traits\KanvasJobsTrait;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Actions\SyncSignDocsVehicleAction;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;

$write = false;
$appId = 0;          // required
$companyId = null;   // e.g. 11176
$leadId = null;      // e.g. 829574

$app = Apps::getById($appId);
new class () {
    use KanvasJobsTrait;
}->overwriteAppService($app);

$leadIds = AppsCustomFields::query()
    ->whereIn('model_name', [Lead::class, SystemModules::getLegacyNamespace(Lead::class)])
    ->where('name', LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value)
    ->where('is_deleted', 0)
    ->when($companyId, fn ($query) => $query->where('companies_id', $companyId))
    ->when($leadId, fn ($query) => $query->where('entity_id', $leadId))
    ->distinct()
    ->pluck('entity_id');

$checked = 0;
$changed = 0;

foreach ($leadIds->chunk(500) as $chunk) {
    foreach (Lead::query()->fromApp($app)->notDeleted()->whereIn('id', $chunk)->get() as $lead) {
        $checked++;

        try {
            $change = new SyncSignDocsVehicleAction($lead)->execute(dryRun: ! $write);
        } catch (Throwable $e) {
            echo "lead {$lead->getId()}: FAILED {$e->getMessage()}\n";

            continue;
        }

        if ($change !== null) {
            $changed++;
            echo "lead {$lead->getId()} company {$lead->companies_id}: {$change['from']} -> {$change['to']}"
                . " ({$change['activities']} activity rows)\n";
        }
    }
}

echo ($write ? 'Updated' : 'Would update (dry run, set $write = true to save)') . " {$changed} of {$checked} leads\n";
