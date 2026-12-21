<?php

declare(strict_types=1);

namespace Kanvas\Guild\Listeners;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Social\Messages\Events\AppModuleMessageCreatedEvent;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * Every message attached to the record counts, private notes included. Older clients (Sales Assist)
 * still attach under the legacy namespace, which `AppModuleMessage::entityClass()` does not map back
 * for People, so the raw `system_modules` is matched here.
 */
class RecordLastActivityListener implements ShouldQueue
{
    use KanvasJobsTrait;

    private const array TRACKED = [Lead::class, Deal::class, People::class, Organization::class];

    public function handle(AppModuleMessageCreatedEvent $event): void
    {
        $appModuleMessage = $event->appModuleMessage;
        $class = self::trackedClass((string) $appModuleMessage->system_modules);

        if ($class === null || (int) $appModuleMessage->entity_id <= 0) {
            return;
        }

        // Matched to the message's own company: a message can name any record id of the app.
        $record = $class::query()
            ->whereKey((int) $appModuleMessage->entity_id)
            ->where('apps_id', $appModuleMessage->apps_id)
            ->where('companies_id', $appModuleMessage->companies_id)
            ->first();

        if ($record === null) {
            return;
        }

        $this->overwriteAppService($record->app);

        $record->recordActivity(Carbon::parse($appModuleMessage->created_at ?? Carbon::now()));
    }

    /**
     * @return class-string|null
     */
    private static function trackedClass(string $systemModules): ?string
    {
        foreach (self::TRACKED as $class) {
            if ($systemModules === $class || $systemModules === SystemModules::getLegacyNamespace($class)) {
                return $class;
            }
        }

        return null;
    }
}
