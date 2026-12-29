<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryTargetEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Throwable;

/**
 * Carries a claimed delivery to its target. It always ends as a status on the row: a delivery left
 * `pending` by an exception would answer every later request as a duplicate of something that never
 * arrived.
 */
class PerformMeetingDeliveryAction
{
    public function __construct(
        protected readonly MeetingDelivery $delivery,
    ) {
    }

    public function execute(): MeetingDelivery
    {
        try {
            return match ($this->delivery->target) {
                MeetingDeliveryTargetEnum::PROJECT => new DeliverMeetingToProjectAction($this->delivery)->execute(),
                MeetingDeliveryTargetEnum::AGENT => new DeliverMeetingToAgentAction($this->delivery)->execute(),
                MeetingDeliveryTargetEnum::COMPANY_KNOWLEDGE => new DeliverMeetingToCompanyKnowledgeAction($this->delivery)->execute(),
                MeetingDeliveryTargetEnum::ORCHESTRATOR => new DeliverMeetingToOrchestratorAction($this->delivery)->execute(),
            };
        } catch (ValidationException $e) {
            // Written for the person: the target is gone, the notes were removed.
            return $this->delivery->fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->delivery->fail('The delivery failed before it reached its target.');
        }
    }
}
