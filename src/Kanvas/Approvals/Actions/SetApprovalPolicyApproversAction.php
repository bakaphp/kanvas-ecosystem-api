<?php

declare(strict_types=1);

namespace Kanvas\Approvals\Actions;

use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Resolvers\ExplicitUsersResolver;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedCompanies;

/**
 * Sets the people a policy falls back to when its steps resolve nobody, which for the Scribe policies is everyone
 * without an approver of their own. Saved through SaveApprovalPolicyAction, so only the company's owner or an admin
 * may do it and the change is audited. Every person must belong to the policy's company: an approver from another
 * company would be asked to sign this company's documents.
 */
class SetApprovalPolicyApproversAction
{
    /**
     * @param list<int> $usersIds
     */
    public function __construct(
        protected readonly ApprovalPolicy $policy,
        protected readonly array $usersIds,
        protected readonly Users $actor,
    ) {
    }

    public function execute(): ApprovalPolicy
    {
        $ids = array_values(array_unique(array_filter($this->usersIds)));
        if ($ids === []) {
            throw new ValidationException('Name at least one approver.');
        }

        /** @var Companies $company */
        $company = $this->policy->company;
        $members = UsersAssociatedCompanies::query()
            ->where('companies_id', $company->getId())
            ->whereIn('users_id', $ids)
            ->notDeleted()
            ->distinct()
            ->pluck('users_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $outsiders = array_values(array_diff($ids, $members));
        if ($outsiders !== []) {
            throw new ValidationException(
                'These users are not in the company, so they cannot approve for it: ' . implode(', ', $outsiders) . '.'
            );
        }

        return new SaveApprovalPolicyAction(
            $this->policy,
            ['fallback_resolver' => ExplicitUsersResolver::KEY, 'fallback_config' => ['users_id' => $ids]],
            $this->actor,
        )->execute();
    }
}
