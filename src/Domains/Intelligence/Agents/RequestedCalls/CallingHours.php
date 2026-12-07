<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Illuminate\Support\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum as CompaniesConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

/**
 * When a company's requested calls may be placed, in its timezone. In order: the company's
 * `voice-calling-hours` setting, its business hours, else Monday to Saturday 9:00 to 19:00.
 */
final class CallingHours
{
    private const array DEFAULT_HOURS = ['days' => [1, 2, 3, 4, 5, 6], 'opens' => '09:00', 'closes' => '19:00'];

    public function __construct(
        private readonly Companies $company,
    ) {
    }

    public function now(): Carbon
    {
        return now($this->timezone());
    }

    public function timezone(): string
    {
        return $this->company->getTimezone() ?? AppEnums::DEFAULT_TIMEZONE->getValue();
    }

    /**
     * Why a call can't be placed right now, in words the agent can say; null when it can.
     */
    public function refusal(): ?string
    {
        $now = $this->now();
        $hours = $this->company->get(ConfigurationEnum::VOICE_CALLING_HOURS->value);

        if (! is_array($hours) && ! empty($this->company->get(CompaniesConfigurationEnum::WORKING_HOURS->value))) {
            return $this->company->isWithinWorkingHours($now)
                ? null
                : "It's outside the company's business hours ({$this->timezone()}), so calls can't be placed now.";
        }

        $hours = is_array($hours) ? [...self::DEFAULT_HOURS, ...$hours] : self::DEFAULT_HOURS;
        $days = array_map('intval', (array) $hours['days']);
        $opens = (string) $hours['opens'];
        $closes = (string) $hours['closes'];
        $time = $now->format('H:i');

        if (in_array($now->dayOfWeekIso, $days, true) && $time >= $opens && $time < $closes) {
            return null;
        }

        return "Calls can only be placed {$this->describeDays($days)} from {$opens} to {$closes} "
            . "({$this->timezone()}); it's {$now->format('l H:i')} there now.";
    }

    /**
     * @param list<int> $days ISO weekdays
     */
    private function describeDays(array $days): string
    {
        $names = array_map(fn (int $day): string => Carbon::create(2024, 1, $day)->format('l'), $days);

        return count($names) > 1
            ? 'on ' . implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names)
            : 'on ' . ($names[0] ?? 'no day');
    }
}
