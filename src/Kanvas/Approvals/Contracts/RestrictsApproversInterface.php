<?php

declare(strict_types=1);

namespace Kanvas\Approvals\Contracts;

use Baka\Users\Contracts\UserInterface;

/** Implemented by an approvable entity that refuses some people as approvers; ApproveAction asks it before recording a decision. */
interface RestrictsApproversInterface
{
    public function assertMayApprove(UserInterface $approver): void;
}
