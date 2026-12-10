<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Actions;

use Baka\Contracts\AppInterface;
use Kanvas\Guild\Leads\Models\Lead;
use Spatie\Activitylog\Models\Activity;

/**
 * Builds the lead's linked fields and saves them on its `linkedfield` activity-log row, where the
 * frontend reads them. A value already saved stays when the lead no longer has one.
 */
class SaveLeadLinkedFieldsAction
{
    public const string LOG_NAME = 'linkedfield';

    public function __construct(
        private readonly Lead $lead,
        private readonly AppInterface $app,
    ) {
    }

    public function execute(): array
    {
        $linkedField = Activity::query()
            ->where('subject_type', Lead::class)
            ->where('subject_id', $this->lead->getId())
            ->where('log_name', self::LOG_NAME)
            ->latest()
            ->first();

        $existingData = $linkedField && $linkedField->properties->isNotEmpty()
            ? $linkedField->properties->toArray()
            : [];

        $newData = new BuildLeadLinkedFieldsAction($this->lead)->execute();

        $mergedData = $existingData;
        foreach ($newData as $key => $value) {
            if ($value !== null) {
                $mergedData[$key] = $value;
            }
        }

        if ($linkedField) {
            $linkedField->update(['properties' => $mergedData]);
        } else {
            Activity::create([
                'log_name' => self::LOG_NAME,
                'description' => 'Lead linked field data',
                'subject_type' => Lead::class,
                'subject_id' => $this->lead->getId(),
                'causer_type' => get_class($this->app),
                'causer_id' => $this->app->getId(),
                'properties' => $mergedData,
            ]);
        }

        return [
            'success' => true,
            'lead_uuid' => $this->lead->uuid,
            'company_uuid' => $this->lead->company->uuid,
            'merged_fields_count' => count($mergedData),
            'new_fields_count' => count($newData),
            'existing_fields_count' => count($existingData),
            'updated_at' => now()->toISOString(),
        ];
    }
}
