<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

use Baka\Support\Money;

/**
 * What runs on the factory Mac cost: their tokens as the runtime counted them and the dollars those come to at
 * the model's rate. Only the Mac's runs (design, logic, the backend reads they ask for), never a Kanvas agent's
 * turns: the factory's spend is the code it generates.
 */
final readonly class FactoryCost
{
    public function __construct(
        public int $runs = 0,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public float $usd = 0.0,
        public int $unpricedRuns = 0,
    ) {
    }

    public function plus(self $other): self
    {
        return new self(
            runs: $this->runs + $other->runs,
            inputTokens: $this->inputTokens + $other->inputTokens,
            outputTokens: $this->outputTokens + $other->outputTokens,
            cacheReadTokens: $this->cacheReadTokens + $other->cacheReadTokens,
            cacheWriteTokens: $this->cacheWriteTokens + $other->cacheWriteTokens,
            usd: $this->usd + $other->usd,
            unpricedRuns: $this->unpricedRuns + $other->unpricedRuns,
        );
    }

    public function tokens(): int
    {
        return $this->inputTokens + $this->outputTokens + $this->cacheReadTokens + $this->cacheWriteTokens;
    }

    /** "1.2M tokens · $0.41", the shape every report to the person uses. */
    public function line(): string
    {
        return self::tokensLabel($this->tokens()) . ' tokens · ' . self::usdLabel($this->usd);
    }

    public static function usdLabel(float $usd): string
    {
        return '$' . Money::format($usd);
    }

    public static function tokensLabel(int $tokens): string
    {
        return match (true) {
            $tokens >= 1_000_000 => number_format($tokens / 1_000_000, 1) . 'M',
            $tokens >= 1_000 => number_format($tokens / 1_000, 1) . 'K',
            default => (string) $tokens,
        };
    }

    /**
     * @return array<string, int|float>
     */
    public function toArray(): array
    {
        return [
            'runs' => $this->runs,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cache_read_tokens' => $this->cacheReadTokens,
            'cache_write_tokens' => $this->cacheWriteTokens,
            'tokens' => $this->tokens(),
            'usd' => round($this->usd, 4),
        ];
    }
}
