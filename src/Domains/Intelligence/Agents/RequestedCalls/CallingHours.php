<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Baka\Support\DateHelper;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Enums\ConfigurationEnum as CompaniesConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Enums\AppEnums;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Throwable;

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
        return $this->closed()['message'] ?? null;
    }

    /**
     * Why a call can't be placed right now and when calls next open, on the company's clock; null
     * when it can. `opens_at` ("2026-12-23 09:00") and `opens_at_spoken` ("today at 9:00 AM") are
     * null when no opening is found. Without them the agent read "outside hours" as the
     * person being unreachable and offered a voicemail.
     *
     * @return array{message: string, opens_at: string|null, opens_at_spoken: string|null}|null
     */
    public function closed(): ?array
    {
        $now = $this->now();
        $hours = $this->company->get(ConfigurationEnum::VOICE_CALLING_HOURS->value);

        $businessHours = $this->company->get(CompaniesConfigurationEnum::WORKING_HOURS->value);
        if (! is_array($hours) && ! empty($businessHours)) {
            try {
                if ($this->company->isWithinWorkingHours($now)) {
                    return null;
                }
                $schedule = new BusinessHours($this->company, (string) AppEnums::DEFAULT_TIMEZONE->getValue());
                $opensAt = Carbon::instance($schedule->nextOpenAfter($now, honourHolidays: false));

                return $this->closedUntil(
                    "It's outside the company's business hours ({$this->timezone()}), so calls can't be placed now.",
                    $opensAt->gt($now) ? $opensAt : null,
                    $now
                );
            } catch (Throwable) {
                // Business hours that can't be read fall through to the default hours.
            }
        }

        $hours = is_array($hours) ? [...self::DEFAULT_HOURS, ...$hours] : self::DEFAULT_HOURS;
        $days = array_map('intval', (array) $hours['days']);
        $opens = self::normalize($hours['opens']) ?? self::DEFAULT_HOURS['opens'];
        $closes = self::normalize($hours['closes']) ?? self::DEFAULT_HOURS['closes'];
        $time = $now->format('H:i');

        if ($opens < $closes) {
            $open = in_array($now->dayOfWeekIso, $days, true) && $time >= $opens && $time < $closes;
        } else {
            // Past midnight (22:00 to 02:00): the evening of a calling day, or the small hours after one.
            $yesterday = $now->copy()->subDay()->dayOfWeekIso;
            $open = (in_array($now->dayOfWeekIso, $days, true) && $time >= $opens)
                || (in_array($yesterday, $days, true) && $time < $closes);
        }
        if ($open) {
            return null;
        }

        return $this->closedUntil(
            "Calls can only be placed {$this->describeDays($days)} from {$opens} to {$closes} "
                . "({$this->timezone()}); it's {$now->format('l H:i')} there now.",
            self::nextStart($now, $days, $opens),
            $now
        );
    }

    /**
     * @return array{message: string, opens_at: string|null, opens_at_spoken: string|null}
     */
    private function closedUntil(string $why, ?Carbon $opensAt, Carbon $now): array
    {
        $spoken = $opensAt !== null ? self::spoken($opensAt, $now) : null;

        return [
            'message' => $why
                . ($spoken !== null ? " Calls open {$spoken}." : '')
                . ' These are the company\'s calling hours, not whether the person can take a call: say when'
                . ' calls open and that they can ask again then. Don\'t offer a voicemail or to call later'
                . ' yourself; nothing was scheduled.',
            'opens_at' => $opensAt?->format('Y-m-d H:i'),
            'opens_at_spoken' => $spoken,
        ];
    }

    /**
     * The next calling day's opening after `$now`, within a week; null when there is none. A window
     * past midnight starts at its opening too, and `$now` is already outside every window here.
     *
     * @param list<int> $days ISO weekdays
     */
    private static function nextStart(Carbon $now, array $days, string $opens): ?Carbon
    {
        [$hour, $minute] = array_map('intval', explode(':', $opens));

        for ($i = 0; $i <= 7; $i++) {
            $day = $now->copy()->startOfDay()->addDays($i);
            if (! in_array($day->dayOfWeekIso, $days, true)) {
                continue;
            }
            $start = $day->setTime($hour, $minute);
            if ($start->gt($now)) {
                return $start;
            }
        }

        return null;
    }

    /**
     * "today at 9:00 AM", "tomorrow at 9:00 AM", "Monday at 9:00 AM", or with the date past a week.
     */
    private static function spoken(Carbon $at, Carbon $now): string
    {
        $days = (int) $now->copy()->startOfDay()->diffInDays($at->copy()->startOfDay());
        $time = $at->format('g:i A');

        return match (true) {
            $days === 0 => "today at {$time}",
            $days === 1 => "tomorrow at {$time}",
            $days < 7 => "{$at->format('l')} at {$time}",
            default => "{$at->format('l, F j')} at {$time}",
        };
    }

    /**
     * "9:00" and "09:00" alike as "09:00", so times compare as text, and "24:00" for the end of the
     * day; null for anything that isn't a time.
     */
    private static function normalize(mixed $time): ?string
    {
        if (! is_string($time)) {
            return null;
        }

        return trim($time) === '24:00' ? '24:00' : DateHelper::normalizeTime(trim($time), 'H:i');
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
