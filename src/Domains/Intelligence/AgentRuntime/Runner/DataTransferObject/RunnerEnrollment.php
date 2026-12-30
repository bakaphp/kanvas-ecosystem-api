<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class RunnerEnrollment extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly MachineScopeEnum $scope,
        public readonly string $name,
        public readonly string $hostname,
        public readonly string $os,
        public readonly ?string $agentVersion = null,
    ) {
    }
}
