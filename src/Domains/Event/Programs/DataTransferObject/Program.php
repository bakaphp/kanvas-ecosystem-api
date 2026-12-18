<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Programs\Models\Program as ProgramModel;
use Kanvas\Exceptions\ValidationException;
use Spatie\LaravelData\Data;

class Program extends Data
{
    /**
     * @param array<int, Event>|null $events in display order; null leaves the program's events as they are
     */
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly UserInterface $user,
        public readonly string $name,
        public readonly ?string $color = null,
        public readonly bool $isActive = true,
        public readonly ?int $requiredCount = null,
        public readonly ?float $price = null,
        public readonly ?Currencies $currency = null,
        public readonly ?string $startDate = null,
        public readonly ?string $endDate = null,
        public readonly ?array $events = null,
    ) {
    }

    public static function fromMultiple(
        AppInterface $app,
        UserInterface $user,
        CompanyInterface $company,
        array $data
    ): self {
        $events = self::resolveEvents($app, $company, $data['event_ids'] ?? []);
        $requiredCount = isset($data['required_count']) ? (int) $data['required_count'] : null;

        self::assertRequiredCount($requiredCount, count($events));

        return new self(
            app: $app,
            company: $company,
            user: $user,
            name: (string) $data['name'],
            color: $data['color'] ?? null,
            isActive: (bool) ($data['is_active'] ?? true),
            requiredCount: $requiredCount,
            price: isset($data['price']) ? (float) $data['price'] : null,
            currency: self::resolveCurrency($data['currency_id'] ?? null),
            startDate: self::dateOnly($data['start_date'] ?? null),
            endDate: self::dateOnly($data['end_date'] ?? null),
            events: $events,
        );
    }

    /**
     * Input overlaid on the program: a key that is absent keeps its value, a key sent as null
     * clears it (that is how `required_count` goes back to "all of them").
     */
    public static function forUpdate(ProgramModel $program, array $data): self
    {
        $has = fn (string $key): bool => array_key_exists($key, $data);

        $events = isset($data['event_ids'])
            ? self::resolveEvents($program->app, $program->company, $data['event_ids'])
            : null;
        $requiredCount = $has('required_count')
            ? ($data['required_count'] === null ? null : (int) $data['required_count'])
            : $program->required_count;

        // Only what this update changes: a stored count above a program that has since lost an
        // event is clamped by the model, and must not block renaming it.
        if ($has('required_count') || $events !== null) {
            self::assertRequiredCount(
                $requiredCount,
                $events === null ? $program->events()->count() : count($events)
            );
        }

        return new self(
            app: $program->app,
            company: $program->company,
            user: $program->user,
            name: (string) ($data['name'] ?? $program->name),
            color: $has('color') ? $data['color'] : $program->color,
            isActive: (bool) ($data['is_active'] ?? $program->is_active),
            requiredCount: $requiredCount,
            price: $has('price')
                ? ($data['price'] === null ? null : (float) $data['price'])
                : $program->price,
            currency: $has('currency_id') ? self::resolveCurrency($data['currency_id']) : $program->currency,
            startDate: $has('start_date')
                ? self::dateOnly($data['start_date'])
                : $program->start_date?->toDateString(),
            endDate: $has('end_date') ? self::dateOnly($data['end_date']) : $program->end_date?->toDateString(),
            events: $events,
        );
    }

    /**
     * @param array<int, int|string> $eventIds
     *
     * @return array<int, Event> in the order given
     */
    protected static function resolveEvents(AppInterface $app, CompanyInterface $company, array $eventIds): array
    {
        $eventIds = array_values(array_unique(array_map(intval(...), $eventIds)));

        // By id: given the company model, the scope widens to every company under an app key.
        $events = Event::query()
            ->fromApp($app->getId())
            ->fromCompany($company->getId())
            ->whereIn('id', $eventIds)
            ->get()
            ->keyBy('id');

        $missing = array_diff($eventIds, $events->keys()->all());

        if ($missing !== []) {
            throw new ValidationException('Events not found: ' . implode(', ', $missing));
        }

        return array_map(fn (int $id): Event => $events->get($id), $eventIds);
    }

    protected static function resolveCurrency(mixed $currencyId): ?Currencies
    {
        return $currencyId === null ? null : Currencies::getById((int) $currencyId);
    }

    protected static function assertRequiredCount(?int $requiredCount, int $totalEvents): void
    {
        if ($requiredCount === null) {
            return;
        }

        if ($requiredCount < 1 || $requiredCount > $totalEvents) {
            throw new ValidationException(
                "required_count must be between 1 and the program's {$totalEvents} events"
            );
        }
    }

    protected static function dateOnly(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toDateString();
    }
}
