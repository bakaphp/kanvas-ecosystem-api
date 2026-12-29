<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Support;

use Illuminate\Support\Carbon;
use Throwable;

class AzulTimestamp
{
    public const string TIMEZONE = 'America/Santo_Domingo';

    private const string FORMAT = 'YmdHis';

    public static function toUtc(string $stamped): ?Carbon
    {
        if (strlen($stamped) !== 14 || ! ctype_digit($stamped)) {
            return null;
        }

        try {
            $local = Carbon::createFromFormat(self::FORMAT, $stamped, self::TIMEZONE);
        } catch (Throwable) {
            return null;
        }

        if (! $local instanceof Carbon || $local->format(self::FORMAT) !== $stamped) {
            return null;
        }

        return $local->utc();
    }
}
