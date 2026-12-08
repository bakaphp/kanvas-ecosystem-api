<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureSummaryFilter;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureResponsibleEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;

class BuildPaymentFailureLossReportAction
{
    private const array ATTEMPT_COLUMNS = [
        'id',
        'users_id',
        'payable_type',
        'payable_id',
        'amount',
        'status',
        'created_at',
    ];

    public function __construct(
        private readonly PaymentFailureSummaryFilter $filter,
        private readonly int $recoveryHours = 24,
    ) {
    }

    public function execute(): array
    {
        $attempts = $this->attempts()->orderBy('created_at')->orderBy('id')->get(self::ATTEMPT_COLUMNS);
        $failures = $attempts->where('status', PaymentStatusEnum::FAILED->value)->values();
        $classifications = $this->classifications($failures);
        $paidByCustomer = $this->paidByCustomer();

        $lastFailureByCustomer = $failures
            ->groupBy(fn (Payments $payment) => $this->customerKey($payment))
            ->map(fn (Collection $customerFailures) => $customerFailures->last());

        $lost = $lastFailureByCustomer->reject(
            fn (Payments $failure, string $customer) => $this->recovered(
                $failure,
                $paidByCustomer->get($customer, collect())
            )
        );

        $customersTried = $attempts->map(fn (Payments $payment) => $this->customerKey($payment))->unique()->count();

        return [
            'period' => [
                'from' => $this->filter->from->toIso8601String(),
                'to' => $this->filter->to->toIso8601String(),
            ],
            'recovery_hours' => $this->recoveryHours,
            'attempts' => [
                'total' => $attempts->count(),
                'paid' => $attempts->where('status', PaymentStatusEnum::PAID->value)->count(),
                'failed' => $failures->count(),
                'failure_rate' => $this->percentage($failures->count(), $attempts->count()),
            ],
            'customers' => [
                'tried' => $customersTried,
                'with_failure' => $lastFailureByCustomer->count(),
                'recovered' => $lastFailureByCustomer->count() - $lost->count(),
                'lost' => $lost->count(),
                'lost_share_of_customers_with_failure' => $this->percentage(
                    $lost->count(),
                    $lastFailureByCustomer->count()
                ),
                'lost_share_of_customers_tried' => $this->percentage($lost->count(), $customersTried),
                'amount_lost' => round((float) $lost->sum('amount'), 2),
            ],
            'by_responsible' => $this->byResponsible($failures, $lost, $classifications, [
                'failures' => $failures->count(),
                'attempts' => $attempts->count(),
                'lost' => $lost->count(),
                'customers_tried' => $customersTried,
            ]),
        ];
    }

    private function attempts(): Builder
    {
        return $this->filter
            ->apply(Payments::query())
            ->whereIn('status', [PaymentStatusEnum::PAID->value, PaymentStatusEnum::FAILED->value]);
    }

    private function failureIds(): Builder
    {
        return $this->filter
            ->apply(Payments::query())
            ->where('status', PaymentStatusEnum::FAILED->value)
            ->select('id');
    }

    private function paidByCustomer(): Collection
    {
        return $this->filter
            ->apply(
                Payments::query(),
                until: $this->filter->to->copy()->addHours($this->recoveryHours),
                anyProcessor: true
            )
            ->where('status', PaymentStatusEnum::PAID->value)
            ->get(['id', 'users_id', 'payable_type', 'payable_id', 'created_at'])
            ->groupBy(fn (Payments $payment) => $this->customerKey($payment));
    }

    private function recovered(Payments $failure, Collection $paid): bool
    {
        $deadline = $failure->created_at->copy()->addHours($this->recoveryHours);

        return $paid->contains(
            fn (Payments $payment) => $payment->created_at->greaterThanOrEqualTo($failure->created_at)
                && $payment->created_at->lessThanOrEqualTo($deadline)
        );
    }

    private function customerKey(Payments $payment): string
    {
        return (int) $payment->users_id > 0
            ? 'user:' . $payment->users_id
            : 'guest:' . $payment->payable_type . '#' . $payment->payable_id;
    }

    private function classifications(Collection $failures): Collection
    {
        $classified = PaymentLogs::query()
            ->latestClassified()
            ->whereIn('payments_id', $this->failureIds())
            ->get(['payments_id', 'failure_source', 'failure_reason'])
            ->keyBy('payments_id');

        $lastEvents = PaymentLogs::query()
            ->latestOfPayment()
            ->whereIn('payments_id', $this->failureIds())
            ->pluck('event_type', 'payments_id');

        return $failures->mapWithKeys(fn (Payments $failure) => [
            $failure->id => $this->classification($classified->get($failure->id), $lastEvents->get($failure->id)),
        ]);
    }

    private function classification(?PaymentLogs $classified, ?string $lastEvent): PaymentFailureClassification
    {
        if ($classified === null) {
            return PaymentFailureClassification::inferredFromLastEvent($lastEvent);
        }

        return new PaymentFailureClassification(
            PaymentFailureSourceEnum::tryFrom((string) $classified->failure_source)
                ?? PaymentFailureSourceEnum::UNKNOWN,
            PaymentFailureReasonEnum::tryFrom((string) $classified->failure_reason)
                ?? PaymentFailureReasonEnum::UNCLASSIFIED,
        );
    }

    private function byResponsible(
        Collection $failures,
        Collection $lost,
        Collection $classifications,
        array $bases
    ): array {
        $responsibleOf = fn (Payments $payment): string => PaymentFailureResponsibleEnum::fromClassification(
            $classifications->get($payment->id)
        )->value;
        $lostBy = $lost->groupBy($responsibleOf);

        return $failures
            ->groupBy($responsibleOf)
            ->map(fn (Collection $own, string $responsible) => $this->responsibleRow(
                $responsible,
                $own,
                $lostBy->get($responsible, collect()),
                $classifications,
                $bases
            ))
            ->sortByDesc('failed_attempts')
            ->values()
            ->all();
    }

    private function responsibleRow(
        string $responsible,
        Collection $own,
        Collection $ownLost,
        Collection $classifications,
        array $bases
    ): array {
        return [
            'responsible' => $responsible,
            'failed_attempts' => $own->count(),
            'share_of_failures' => $this->percentage($own->count(), $bases['failures']),
            'share_of_attempts' => $this->percentage($own->count(), $bases['attempts']),
            'customers_lost' => $ownLost->count(),
            'share_of_lost_customers' => $this->percentage($ownLost->count(), $bases['lost']),
            'share_of_customers_tried' => $this->percentage($ownLost->count(), $bases['customers_tried']),
            'amount_lost' => round((float) $ownLost->sum('amount'), 2),
            'reasons' => $own
                ->countBy(fn (Payments $payment) => $classifications->get($payment->id)->reason->value)
                ->sortDesc()
                ->all(),
        ];
    }

    private function percentage(int $count, int $total): float
    {
        return $total === 0 ? 0.0 : round($count / $total * 100, 2);
    }
}
