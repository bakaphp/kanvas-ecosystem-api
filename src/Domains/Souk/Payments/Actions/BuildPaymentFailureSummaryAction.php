<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Actions;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureSummaryFilter;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;

class BuildPaymentFailureSummaryAction
{
    public function __construct(
        private readonly PaymentFailureSummaryFilter $filter,
    ) {
    }

    public function execute(): array
    {
        $failed = $this->failedPayments()->count();
        $rows = [...$this->classifiedFailureRows(), ...$this->inferredFailureRows()];

        return [
            'payments_total' => $this->payments()->count(),
            'payments_paid' => $this->paidPayments()->count(),
            'payments_failed' => $failed,
            'customers_tried' => $this->distinctCustomers($this->payments()),
            'customers_paid' => $this->distinctCustomers($this->paidPayments()),
            'by_source' => $this->bySource($rows, $failed),
            'by_step' => $this->byStep($rows, $failed),
            'by_reason' => $this->byReason($rows, $failed),
        ];
    }

    private function payments(): Builder
    {
        $query = Payments::query()
            ->fromApp($this->filter->app)
            ->fromCompany($this->filter->company)
            ->notDeleted()
            ->whereBetween('created_at', [$this->filter->from, $this->filter->to]);

        if ($this->filter->processor !== null) {
            $query->where('processor', $this->filter->processor);
        }

        if ($this->filter->orderType !== null) {
            $query->where('payable_type', Order::class)->whereIn(
                'payable_id',
                Order::query()->where('order_types_id', $this->filter->orderType->getId())->select('id')
            );
        }

        return $query;
    }

    private function failedPayments(): Builder
    {
        return $this->payments()->where('status', PaymentStatusEnum::FAILED->value);
    }

    private function paidPayments(): Builder
    {
        return $this->payments()->where('status', PaymentStatusEnum::PAID->value);
    }

    private function classifiedFailureRows(): array
    {
        return PaymentLogs::query()
            ->latestClassified()
            ->whereIn('payments_id', $this->failedPayments()->select('id'))
            ->groupBy('failure_source', 'failure_step', 'failure_reason')
            ->selectRaw('failure_source as source, failure_step as step, failure_reason as reason, COUNT(*) as total')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'source' => $row->source,
                'step' => $row->step,
                'reason' => $row->reason,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    private function inferredFailureRows(): array
    {
        $withoutClassifiedLog = $this->failedPayments()->whereDoesntHave(
            'paymentLogs',
            fn (Builder $logs) => $logs->classified()
        );

        $authorizedLast = (clone $withoutClassifiedLog)->whereIn(
            'id',
            PaymentLogs::query()
                ->latestOfPayment()
                ->where('event_type', PaymentFailureClassification::AUTHORIZED_EVENT)
                ->select('payments_id')
        )->count();
        $unknown = $withoutClassifiedLog->count() - $authorizedLast;

        return array_values(array_filter([
            $this->row(PaymentFailureClassification::postAuthorization(), $authorizedLast),
            $this->row(PaymentFailureClassification::unclassified(), $unknown),
        ], fn (array $row) => $row['total'] > 0));
    }

    private function row(PaymentFailureClassification $classification, int $total): array
    {
        return [
            'source' => $classification->source->value,
            'step' => $classification->step?->value,
            'reason' => $classification->reason->value,
            'total' => $total,
        ];
    }

    private function distinctCustomers(Builder $payments): int
    {
        $guestKey = "CONCAT(payable_type, '#', payable_id)";

        return (int) $payments->toBase()->selectRaw(
            'COUNT(DISTINCT CASE WHEN users_id > 0 THEN users_id END)'
                . " + COUNT(DISTINCT CASE WHEN users_id IS NULL OR users_id = 0 THEN {$guestKey} END) as total"
        )->value('total');
    }

    private function bySource(array $rows, int $failed): array
    {
        [$sources, $totals] = $this->tally($rows, fn (array $row) => $row['source']);

        return array_map(
            fn (string $source, int $total) => [
                'source' => $source,
                'count' => $total,
                'percentage' => $this->percentage($total, $failed),
            ],
            $sources,
            $totals
        );
    }

    private function byStep(array $rows, int $failed): array
    {
        [$steps, $totals] = $this->tally(
            array_filter($rows, fn (array $row) => $row['step'] !== null),
            fn (array $row) => $row['step']
        );

        return array_map(
            fn (string $step, int $total) => [
                'step' => $step,
                'count' => $total,
                'percentage' => $this->percentage($total, $failed),
            ],
            $steps,
            $totals
        );
    }

    private function byReason(array $rows, int $failed): array
    {
        [$keys, $totals] = $this->tally(
            $rows,
            fn (array $row) => implode('|', [$row['source'], $row['step'] ?? '', $row['reason']])
        );

        return array_map(
            function (string $key, int $total) use ($failed): array {
                [$source, $step, $reason] = explode('|', $key);

                return [
                    'source' => $source,
                    'step' => $step === '' ? null : $step,
                    'reason' => $reason,
                    'count' => $total,
                    'percentage' => $this->percentage($total, $failed),
                ];
            },
            $keys,
            $totals
        );
    }

    private function tally(array $rows, callable $key): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $group = $key($row);
            $totals[$group] = ($totals[$group] ?? 0) + $row['total'];
        }

        arsort($totals);

        return [array_keys($totals), array_values($totals)];
    }

    private function percentage(int $count, int $failed): float
    {
        return $failed === 0 ? 0.0 : round($count / $failed * 100, 2);
    }
}
