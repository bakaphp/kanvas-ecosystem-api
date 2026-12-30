<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Notifications\Support\MarketingSigner;

final class UserCampaignGate
{
    private readonly UserCampaignSettings $settings;

    public function __construct(
        private readonly AppInterface $app,
    ) {
        $this->settings = new UserCampaignSettings($app);
    }

    public function assertMayMailAppUsers(CompanyInterface $company): void
    {
        $allowed = $this->settings->allowedCompanyId();

        if ($allowed === null) {
            throw new ValidationException('This app has not enabled campaigns to its users.');
        }

        if ($allowed !== (int) $company->getId()) {
            throw new ValidationException('This company is not allowed to send campaigns to the app users.');
        }

        if (! MarketingSigner::isConfigured()) {
            throw new ValidationException('The campaign signing secret is not configured on the server.');
        }
    }

    public function assertMayCreateCampaigns(CompanyInterface $company): void
    {
        $this->assertMayMailAppUsers($company);
        $this->assertHasApprovalPolicy($company);
    }

    public function assertHasApprovalPolicy(CompanyInterface $company): void
    {
        if (! CampaignApprovalPolicyService::existsForCompany($this->app, $company)) {
            throw new ValidationException(
                'No approval policy is set up for campaigns to app users. '
                . 'Run kanvas:campaigns-setup-approval-policy for this app and company first.'
            );
        }
    }

    public function assertWithinSizeCap(int $eligibleCount): void
    {
        $cap = $this->settings->sizeCap();

        if ($eligibleCount > $cap) {
            throw new ValidationException(
                'The audience has ' . $eligibleCount . ' eligible users, above the ' . $cap
                . ' allowed for one campaign. Narrow the filters or ask the app owner to raise the cap.'
            );
        }
    }
}
