<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Deliveries\DataTransferObject\MeetingDelivery as MeetingDeliveryData;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Throwable;

/**
 * Delivers a meeting to its company's default target once the notes are written, as its owner would
 * have. It runs at the end of the notes job and must never fail it: the note is already saved, and a
 * retry of the job would pay for the notes again.
 */
class DeliverMeetingToDefaultTargetAction
{
    public function __construct(
        protected readonly Meeting $meeting,
    ) {
    }

    /**
     * Null when the company has no default target, or the delivery could not be started.
     */
    public function execute(): ?MeetingDelivery
    {
        try {
            $setting = Str::trimToNull((string) $this->meeting->company->get(
                MeetingSettingEnum::DEFAULT_DELIVERY_TARGET->value
            ));

            if ($setting === null) {
                return null;
            }

            return new DeliverMeetingAction(
                MeetingDeliveryData::from($this->meeting, $this->target($setting) + ['is_automatic' => true]),
            )->execute();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @return array{target: string, target_id: ?int}
     */
    protected function target(string $setting): array
    {
        if (preg_match('/^([a-z_]+)(?::(\d+))?$/', strtolower($setting), $match) !== 1) {
            throw new ValidationException(
                'Company setting ' . MeetingSettingEnum::DEFAULT_DELIVERY_TARGET->value . ' is not a delivery target: ' . $setting
            );
        }

        return ['target' => $match[1], 'target_id' => isset($match[2]) ? (int) $match[2] : null];
    }
}
