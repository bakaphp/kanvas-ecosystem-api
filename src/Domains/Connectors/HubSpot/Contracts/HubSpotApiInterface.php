<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Contracts;

interface HubSpotApiInterface
{
    /** @return array<string, mixed> */
    public function request(string $method, string $path, array $data = []): array;
}
