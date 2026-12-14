<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\Actions;

use Kanvas\Approvals\Actions\SaveApprovalPolicyAction;
use Kanvas\Approvals\DataTransferObject\ApprovalStep;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrderPolicy;
use Kanvas\Users\Models\Users;

/** Rewrites the purchase order approval policy: the first step stays, each approval level becomes a step asked only when the order's tier reaches it. */
class SyncPurchaseOrderApprovalStepsAction
{
    public function __construct(
        protected readonly Companies $company,
        protected readonly PurchaseOrderPolicy $policy,
        protected readonly Users $actor,
    ) {
    }

    public function execute(): ApprovalPolicy
    {
        $approvalPolicy = $this->approvalPolicy();
        $first = $approvalPolicy->approvalSteps()[0] ?? null;

        if ($first === null) {
            throw new ValidationException('The purchase order approval policy has no first step to build on.');
        }

        $steps = [$this->stepToArray($first)];

        foreach ($this->policy->approvalLevels as $index => $level) {
            $steps[] = [
                'step' => $index + 2,
                'resolver' => $level['role'] === null ? 'company_owner' : 'role',
                'config' => $level['role'] === null ? [] : ['role' => $level['role']],
                'required_approvals' => 1,
                'when' => ['field' => 'payload.approval_tier', 'operator' => '>=', 'value' => $index + 1],
            ];
        }

        return new SaveApprovalPolicyAction($approvalPolicy, ['steps' => $steps], $this->actor)->execute();
    }

    private function approvalPolicy(): ApprovalPolicy
    {
        /** @var ApprovalPolicy|null $approvalPolicy */
        $approvalPolicy = ApprovalPolicy::query()
            ->where('apps_id', app(Apps::class)->getId())
            ->where('companies_id', $this->company->getId())
            ->where('approval_type', ApprovalRequest::approvalTypeFor(SubmitPurchaseOrderForApprovalAction::TARGET_TYPE))
            ->notDeleted()
            ->first();

        return $approvalPolicy ?? throw new ValidationException(
            'This company has no approval policy for purchase orders. Seed the approval policies first.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function stepToArray(ApprovalStep $step): array
    {
        return array_filter([
            'step' => $step->step,
            'resolver' => $step->resolver,
            'config' => $step->config,
            'required_approvals' => $step->requiredApprovals,
            'when' => $step->when,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
