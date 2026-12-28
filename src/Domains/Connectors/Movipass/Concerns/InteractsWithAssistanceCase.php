<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Concerns;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Connectors\Movipass\Enums\CustomFieldEnum;
use Kanvas\Connectors\Movipass\Enums\MovipassOrderStatusEnum;
use Kanvas\Connectors\Movipass\Enums\RoadsideAdditionalChargeStatusEnum;
use Kanvas\Connectors\Movipass\Notifications\RoadsideAssistanceStatusNotification;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * The assistance case is stored twice on the order metadata — at the root and under `data` — because
 * different clients read it from different places. Anything mutating a case has to keep both copies
 * in step, so the read/write pair lives here instead of in each caller.
 */
trait InteractsWithAssistanceCase
{
    protected function assistanceCaseFrom(Order $order): array
    {
        $metadata = $order->metadata ?? [];

        return $metadata['assistance_case'] ?? ($metadata['data']['assistance_case'] ?? []);
    }

    protected function assertAssignedTo(array $assistanceCase, Users $technician): void
    {
        if ((int) ($assistanceCase['mechanic']['user_id'] ?? 0) !== $technician->getId()) {
            throw new ValidationException('You are not assigned to this order');
        }
    }

    /**
     * The notified ids have been stored both as ints and as strings.
     */
    protected function wasNotified(array $assistanceCase, int $userId): bool
    {
        return in_array($userId, array_map('intval', (array) ($assistanceCase['notified_mechanic_ids'] ?? [])), true);
    }

    /**
     * Order::transitionToStatus() swallows a missing or undeclared transition, so without this check
     * the order stays where it was while the caller reports success.
     */
    protected function transitionOrFail(Order $order, UserInterface $user, MovipassOrderStatusEnum $status): void
    {
        $fromSlug = $order->orderStatus?->slug;

        $order->transitionToStatus($user, $status->slug());
        $order->refresh();

        if ($order->orderStatus?->slug !== $status->slug()) {
            throw new ValidationException(
                'Order ' . $order->getId() . ' could not transition from ' . ($fromSlug ?? 'no status')
                . ' to ' . $status->slug() . ': the transition is not configured for this order type'
            );
        }
    }

    protected function buildMechanicBlock(Users $mechanic, array $existingData = []): array
    {
        $lat = $mechanic->get(CustomFieldEnum::MECHANIC_LAT->value);
        $lng = $mechanic->get(CustomFieldEnum::MECHANIC_LNG->value);
        $profileLocation = $lat !== null && $lng !== null ? ['lat' => (float) $lat, 'lng' => (float) $lng] : null;

        $rawVehicleInfo = $mechanic->get(CustomFieldEnum::MECHANIC_VEHICLE_INFO->value);
        $vehicleInfo = is_array($rawVehicleInfo) ? $rawVehicleInfo : json_decode((string) ($rawVehicleInfo ?? ''), true);

        return [
            'user_id' => $mechanic->getId(),
            'uuid' => $mechanic->uuid,
            'name' => trim($mechanic->firstname . ' ' . $mechanic->lastname),
            'phone' => $mechanic->phone_number ?? null,
            'email' => $mechanic->email,
            'company_id' => $mechanic->default_company,
            'company_name' => $mechanic->getCurrentCompany()?->name ?? null,
            'location' => (is_array($existingData['location'] ?? null) ? $existingData['location'] : null) ?? $profileLocation,
            'vehicle_info' => (is_array($existingData['vehicle_info'] ?? null) ? $existingData['vehicle_info'] : null) ?? ($vehicleInfo ?: null),
        ];
    }

    protected function saveAssistanceCase(Order $order, array $assistanceCase): void
    {
        $metadata = $order->metadata ?? [];

        $order->metadata = [
            ...$metadata,
            'assistance_case' => $assistanceCase,
            'data' => [
                ...(is_array($metadata['data'] ?? null) ? $metadata['data'] : []),
                'assistance_case' => $assistanceCase,
            ],
        ];
        $order->saveQuietly();
    }

    /**
     * An action that pushes its own, more specific message before transitioning marks the target
     * status here; the STATUS_TRANSITION run that the transition fires then skips its generic push
     * for that status instead of sending the recipient a second one.
     */
    protected function markStatusNotified(array $assistanceCase, string $statusSlug): array
    {
        $assistanceCase['status_notified'] = $statusSlug;

        return $assistanceCase;
    }

    /**
     * The marker is cleared on read, so a later transition back into the same status (an operator
     * moving the order by hand) still notifies.
     */
    protected function consumeStatusNotified(array &$assistanceCase, string $statusSlug): bool
    {
        $notified = ($assistanceCase['status_notified'] ?? null) === $statusSlug;
        unset($assistanceCase['status_notified']);

        return $notified;
    }

    protected function isTerminalAssistanceStatus(?string $statusSlug): bool
    {
        return in_array($statusSlug, [
            MovipassOrderStatusEnum::SERVICE_COMPLETED->slug(),
            MovipassOrderStatusEnum::SERVICE_COMPLETED_NOT_RESOLVED->slug(),
            MovipassOrderStatusEnum::SERVICE_CANCELLED->slug(),
            MovipassOrderStatusEnum::SERVICE_NOT_AUTHORIZED->slug(),
        ], true);
    }

    protected function hasOutstandingAdditionalCharges(array $assistanceCase): bool
    {
        foreach ($assistanceCase['additional_charges'] ?? [] as $charge) {
            if (RoadsideAdditionalChargeStatusEnum::tryFrom((string) ($charge['status'] ?? ''))?->isOutstanding()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The state change is committed before we notify, so a push/mail outage must not fail the
     * caller or stop the other recipient from hearing about it.
     */
    protected function notifySafely(?Users $user, RoadsideAssistanceStatusNotification $notification): void
    {
        if (! $user instanceof Users) {
            return;
        }

        try {
            $user->notify($notification);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected function resolveCaseUser(mixed $userId): ?Users
    {
        $userId = (int) $userId;

        if ($userId <= 0) {
            return null;
        }

        try {
            return Users::getById($userId);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
