<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\DataTransferObject;

/**
 * A model and the opencode provider that serves it.
 */
final readonly class CodingModel
{
    public function __construct(
        public string $provider,
        public string $id,
    ) {
    }

    public function reference(): string
    {
        return $this->provider . '/' . $this->id;
    }
}
