<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Throwable;

class PurgeExpiredMeetingRecordingsAction
{
    private const int CHUNK = 100;

    public function __construct(
        protected readonly AppInterface $app,
        protected readonly Companies $company,
    ) {
    }

    /**
     * Purges the audio of this company's meetings in this app that was uploaded more than the
     * company's `meeting_recording_retention_days` ago. A company that set nothing keeps everything.
     * One recording that cannot be purged is reported and does not stop the rest; it is still due
     * on the next run.
     *
     * @return int how many recordings were purged
     */
    public function execute(): int
    {
        $days = self::retentionDays($this->company);

        if ($days === null) {
            return 0;
        }

        $purged = 0;

        MeetingRecording::query()
            ->whereNull('purged_at')
            ->where('uploaded_at', '<', now()->subDays($days))
            ->whereHas(
                'meeting',
                fn (Builder $meeting) => $meeting->fromApp($this->app)->fromCompany($this->company->getId())
            )
            ->chunkById(self::CHUNK, function (Collection $recordings) use (&$purged): void {
                foreach ($recordings as $recording) {
                    try {
                        $purged += (int) new PurgeMeetingRecordingAction($recording)->execute();
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $purged;
    }

    /**
     * Null keeps the audio forever: unset, 0, negative, or not a whole number of days.
     */
    public static function retentionDays(Companies $company): ?int
    {
        $days = filter_var(
            $company->get(MeetingSettingEnum::RECORDING_RETENTION_DAYS->value),
            FILTER_VALIDATE_INT
        );

        return $days !== false && $days > 0 ? $days : null;
    }
}
