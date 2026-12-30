<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Movipass\Concerns\InteractsWithAssistanceCase;
use Kanvas\Connectors\Movipass\Enums\OrderTypeEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Orders\Actions\UpdateOrderAction;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;

/**
 * A technician works orders of companies they do not belong to. Who is on the case is read under the
 * same lock AcceptOrderAssignmentAction takes, so a late write cannot erase an assignment.
 */
class UpdateCaseAsTechnicianAction
{
    use InteractsWithAssistanceCase;

    private const array PROGRESS_FIELDS = [
        'complete_order',
        'complete_order_not_resolved',
        'mechanic_cancel',
        'register_incident',
        'incident_reason',
        'pin_attempt',
    ];

    public function __construct(
        private readonly int $orderId,
        private readonly Users $technician,
        private readonly Apps $app,
        private readonly array $metadata,
    ) {
    }

    /**
     * Null when the order is not a case this technician is on.
     */
    public function execute(): ?Order
    {
        return DB::connection('commerce')->transaction(function () {
            $order = Order::query()
                ->fromApp($this->app)
                ->notDeleted()
                ->lockForUpdate()
                ->find($this->orderId);

            if ($order?->orderType?->name !== OrderTypeEnum::ROADSIDE_ASSISTANCE->value) {
                return null;
            }

            $assistanceCase = $this->assistanceCaseFrom($order);
            $assignedId = (int) ($assistanceCase['mechanic']['user_id'] ?? 0);

            if ($assignedId === $this->technician->getId()) {
                $changes = $this->progress();
            } elseif ($assignedId === 0 && $this->wasNotified($assistanceCase, $this->technician->getId())) {
                $changes = $this->selfAssignment();
            } else {
                return null;
            }

            if ($changes === []) {
                throw new ValidationException('A technician can only take the case or report progress on it');
            }

            return new UpdateOrderAction(
                $order,
                [
                    'metadata' => ['assistance_case' => $changes, 'data' => ['assistance_case' => $changes]],
                    'metadata_action' => 'MERGE',
                ],
                $this->technician
            )->execute();
        });
    }

    private function progress(): array
    {
        $input = $this->submittedCase();
        $changes = array_intersect_key($input, array_flip(self::PROGRESS_FIELDS));

        if (is_array($input['mechanic']['location'] ?? null)) {
            $changes['mechanic'] = ['location' => $input['mechanic']['location']];
        }

        return $changes;
    }

    private function selfAssignment(): array
    {
        $technicianId = $this->technician->getId();

        return (int) ($this->submittedCase()['assign_mechanic_id'] ?? 0) === $technicianId
            ? ['assign_mechanic_id' => $technicianId]
            : [];
    }

    private function submittedCase(): array
    {
        return [
            ...(array) ($this->metadata['data']['assistance_case'] ?? []),
            ...(array) ($this->metadata['assistance_case'] ?? []),
        ];
    }
}
