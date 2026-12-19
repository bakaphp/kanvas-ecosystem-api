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

/**
 * Every message attached to the record counts, private notes included: a note is the movement a
 * teammate asking "what moved today" means, and unlike UpdatePeopleMessageTimestampsListener this
 * is not an inbox ordering, so there is nothing to keep out.
 */
class RecordLastActivityListener implements ShouldQueue
{
    use KanvasJobsTrait;

    public const array TRACKED = [Lead::class, Deal::class, People::class, Organization::class];

    public function handle(AppModuleMessageCreatedEvent $event): void
    {
        $appModuleMessage = $event->appModuleMessage;
        $class = self::trackedClass((string) $appModuleMessage->system_modules);

        if ($class === null || (int) $appModuleMessage->entity_id <= 0) {
            return;
        }

        $this->overwriteAppService($appModuleMessage->app);

        $class::recordActivity(
            (int) $appModuleMessage->entity_id,
            (int) $appModuleMessage->apps_id,
            (int) $appModuleMessage->companies_id,
            Carbon::parse($appModuleMessage->created_at ?? Carbon::now()),
        );
    }

    /**
     * @return class-string|null
     */
    private static function trackedClass(string $systemModules): ?string
    {
        foreach (self::TRACKED as $class) {
            if (in_array($systemModules, $class::activityModuleNames(), true)) {
                return $class;
            }
        }

        return null;
    }
}
