<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Approvals;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Approvals\Enums\ApprovalTriggerEnum;
use Kanvas\Approvals\Models\ApprovalPolicy;
use Kanvas\Approvals\Repositories\ApprovalPolicyRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;

final class CampaignApprovalPolicyService
{
    public const string APPROVAL_TYPE = 'user_campaign';
    public const int DEFAULT_EXPIRY_HOURS = 72;

    public static function existsFor(Campaign $campaign): bool
    {
        return ApprovalPolicyRepository::findByType($campaign, self::APPROVAL_TYPE) !== null;
    }

    public static function existsForCompany(AppInterface $app, CompanyInterface $company): bool
    {
        $probe = new Campaign();
        $probe->apps_id = $app->getId();
        $probe->companies_id = $company->getId();

        return self::existsFor($probe);
    }

    public static function provision(
        Apps $app,
        Companies $company,
        ?array $approverStep = null,
        ?int $expiresAfterHours = null,
    ): ApprovalPolicy {
        return ApprovalPolicy::firstOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'system_modules_id' => SystemModulesRepository::getByModelName(Campaign::class, $app)->getId(),
                'trigger' => ApprovalTriggerEnum::MANUAL->value,
                'approval_type' => self::APPROVAL_TYPE,
            ],
            [
                'steps' => [$approverStep ?? [
                    'step' => 1,
                    'resolver' => 'company_owner',
                    'config' => [],
                    'required_approvals' => 1,
                ]],
                'handler' => CampaignApprovalHandler::class,
                'reject_policy' => 'any',
                'fallback_resolver' => 'company_owner',
                'fallback_config' => [],
                'notify' => 'all',
                'expires_after_hours' => $expiresAfterHours ?? self::DEFAULT_EXPIRY_HOURS,
                'allow_authority_override' => false,
            ]
        );
    }
}
