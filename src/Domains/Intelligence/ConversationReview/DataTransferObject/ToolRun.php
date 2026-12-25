<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;

final readonly class ToolRun
{
    /**
     * @param array<array-key, mixed> $arguments
     */
    public function __construct(
        public string $name,
        public array $arguments,
        public mixed $result,
    ) {
    }

    /**
     * Tools report a failure in one of three ways: `status`, `success`, or the shared `outcome`.
     */
    public function failed(): bool
    {
        $result = $this->resultArray();

        return ($result['status'] ?? null) === 'error'
            || ($result['success'] ?? null) === false
            || in_array($result['outcome'] ?? null, [
                ToolOutcomeEnum::INVALID_ARGS->value,
                ToolOutcomeEnum::DENIED->value,
                ToolOutcomeEnum::TIMEOUT->value,
                ToolOutcomeEnum::PROVIDER_ERROR->value,
            ], true);
    }

    /**
     * It ran and changed something: a second handoff that notified nobody did not.
     */
    public function worked(): bool
    {
        return ! $this->failed() && ($this->resultArray()['outcome'] ?? null) !== ToolOutcomeEnum::NOOP->value;
    }

    public function error(): string
    {
        $result = $this->resultArray();

        foreach (['message', 'error', 'note'] as $key) {
            if (is_string($result[$key] ?? null) && $result[$key] !== '') {
                return $result[$key];
            }
        }

        return 'no error text';
    }

    /**
     * @return array<array-key, mixed>
     */
    private function resultArray(): array
    {
        $result = Str::jsonToArray($this->result);

        return is_array($result) ? $result : [];
    }
}
