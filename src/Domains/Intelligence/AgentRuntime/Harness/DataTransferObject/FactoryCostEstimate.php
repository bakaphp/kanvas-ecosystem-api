<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryJobSizeEnum;

/**
 * What a ticket of one job size should cost on the Mac, read off the tickets of that size that already landed:
 * the median first run of its design step and of its logic step, and the median of what the retries and
 * send-backs after them cost, priced at the model's rate today.
 */
final readonly class FactoryCostEstimate
{
    public const string DESIGN = 'design';
    public const string BUILD = 'build';

    public function __construct(
        public FactoryJobSizeEnum $size,
        public FactoryCost $design,
        public FactoryCost $build,
        public FactoryCost $buffer,
        public int $samples,
        public bool $calibrated,
        public bool $fromOtherSizes,
        public ?string $model,
    ) {
    }

    public function total(): FactoryCost
    {
        return $this->design->plus($this->build)->plus($this->buffer);
    }

    public function line(): string
    {
        return $this->total()->line() . ($this->calibrated ? '' : ' (uncalibrated)');
    }

    /**
     * What one run of a step should cost: the step's first run, or a retry of it, which the buffer prices.
     *
     * @param array<string, mixed> $stored a ticket plan's `input.factory_cost.estimate`
     */
    public static function storedStepUsd(array $stored, string $step): float
    {
        return (float) ($stored[$step . '_usd'] ?? 0.0);
    }

    /**
     * @param array<string, mixed> $stored a ticket plan's `input.factory_cost.estimate`
     */
    public static function storedTotalUsd(array $stored): float
    {
        return self::storedStepUsd($stored, 'total');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'job_size' => $this->size->value,
            'design_usd' => round($this->design->usd, 4),
            'build_usd' => round($this->build->usd, 4),
            'buffer_usd' => round($this->buffer->usd, 4),
            'total_usd' => round($this->total()->usd, 4),
            'tokens' => $this->total()->tokens(),
            'samples' => $this->samples,
            'calibrated' => $this->calibrated,
            'from_other_sizes' => $this->fromOtherSizes,
            'model' => $this->model,
        ];
    }
}
