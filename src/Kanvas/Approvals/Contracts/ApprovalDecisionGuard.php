<?php

declare(strict_types=1);

namespace Kanvas\Approvals\Contracts;

use Kanvas\Approvals\Models\ApprovalRequest;

interface ApprovalDecisionGuard
{
    public function assertDecisionAllowed(ApprovalRequest $request, bool $approve): void;
}
