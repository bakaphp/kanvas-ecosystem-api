<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ValidationException;
use Throwable;

trait ParsesFutureDate
{
    protected function futureDateOrNull(?string $value): ?Carbon
    {
        $value = Str::trimToNull($value);

        if ($value === null) {
            return null;
        }

        $timezone = $this->company->getTimezone() ?? (string) AppEnums::DEFAULT_TIMEZONE->getValue();

        try {
            $date = Carbon::parse($value, $timezone)->utc();
        } catch (Throwable) {
            throw new ValidationException('Could not understand schedule_at. Use a date-time like "2026-08-10 09:00".');
        }

        if ($date->isPast()) {
            throw new ValidationException('schedule_at must be in the future.');
        }

        return $date;
    }
}
