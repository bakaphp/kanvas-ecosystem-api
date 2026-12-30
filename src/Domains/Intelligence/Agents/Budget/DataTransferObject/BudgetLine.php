<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\DataTransferObject;

use Illuminate\Support\Number;
use Kanvas\Intelligence\Agents\Budget\Enums\BudgetLevelEnum;

/** What a company or one of its departments spent today, against its budget when it has one. */
final readonly class BudgetLine
{
    public function __construct(
        public string $name,
        public float $spent,
        public ?float $budget = null,
        public ?int $departmentId = null,
        public ?int $managerEmployeeId = null,
    ) {
    }

    public function percent(): ?float
    {
        return $this->budget !== null && $this->budget > 0 ? $this->spent / $this->budget * 100 : null;
    }

    public function level(): ?BudgetLevelEnum
    {
        return BudgetLevelEnum::forPercent($this->percent());
    }

    /**
     * @return array<string, string|null>
     */
    public function toReport(): array
    {
        $percent = $this->percent();

        return [
            'name' => $this->name,
            'spent' => (string) Number::currency($this->spent, 'USD'),
            'daily_budget' => $this->budget !== null ? (string) Number::currency($this->budget, 'USD') : null,
            'used' => $percent !== null ? (string) Number::percentage($percent) : null,
        ];
    }
}
