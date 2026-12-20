<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\VinSolution;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Appointments\VinSolutionAppointmentOutcomeProvider;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\Actions\TrackLeadAppointmentAction;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * One-time backfill: appointments mirrored before reconciliation shipped have an Event but no row.
 * Only today's and later ones: an older appointment is history, not something to follow up on.
 */
class TrackAppointmentsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:vinsolution-track-appointments {app_id} {company_id}';

    protected $description = 'Create the reconciliation rows for VinSolutions appointments already mirrored as Events';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $company = Companies::getById((int) $this->argument('company_id'));
        $this->overwriteAppService($app);

        $today = now()->setTimezone($company->getTimezone() ?? 'UTC')->startOfDay()->utc();
        $tracked = 0;

        $events = Event::getByCustomFieldBuilderTransactionSafe(CustomFieldEnum::APPOINTMENT_ID->value, null, $company)
            ->where('apps_id', $app->getId())
            ->where('is_deleted', 0);

        foreach ($events->lazyById(200) as $event) {
            $startsAt = $event->startsAt();
            $lead = $event->linkedResource(Lead::class);
            $appointmentId = (string) $event->get(CustomFieldEnum::APPOINTMENT_ID->value);

            if ($startsAt === null
                || $startsAt->lt($today)
                || $event->isCancelled()
                || ! $lead instanceof Lead
                || $appointmentId === ''
            ) {
                continue;
            }

            new TrackLeadAppointmentAction(
                lead: $lead,
                provider: VinSolutionAppointmentOutcomeProvider::KEY,
                externalId: $appointmentId,
                startsAt: $startsAt,
                event: $event,
            )->execute();

            $tracked++;
        }

        $this->info('Tracked ' . $tracked . ' appointment(s).');

        return self::SUCCESS;
    }
}
