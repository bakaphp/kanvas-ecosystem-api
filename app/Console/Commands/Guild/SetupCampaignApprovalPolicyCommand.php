<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use App\Console\Commands\Concerns\ResolvesAppOption;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Approvals\Services\ApproverResolverRegistryService;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;

class SetupCampaignApprovalPolicyCommand extends Command
{
    use KanvasJobsTrait;
    use ResolvesAppOption;

    protected $signature = 'kanvas:campaigns-setup-approval-policy
        {--app= : App id}
        {--company= : Sending company id}
        {--resolver=company_owner : Approver resolver key}
        {--role= : Role name, for the role resolver}
        {--approvals=1 : How many approvers must sign}
        {--expires-hours= : Hours before an unanswered request cancels the campaign}';

    protected $description = 'Create the approval policy that gates user campaigns for a company.';

    public function handle(): int
    {
        $app = $this->resolveApp();
        $company = Companies::query()->where('id', (int) $this->option('company'))->first();

        if ($app === null || $company === null) {
            $this->error('Pass --app and --company with valid ids.');

            return self::FAILURE;
        }

        $resolver = (string) $this->option('resolver');

        if (! ApproverResolverRegistryService::has($resolver)) {
            $this->error('Unknown resolver "' . $resolver . '".');

            return self::FAILURE;
        }

        if ($resolver === 'role' && $this->option('role') === null) {
            $this->error('The role resolver needs --role.');

            return self::FAILURE;
        }

        $this->overwriteAppService($app);

        $policy = CampaignApprovalPolicyService::provision(
            app: $app,
            company: $company,
            approverStep: [
                'step' => 1,
                'resolver' => $resolver,
                'config' => $this->option('role') !== null ? ['role' => (string) $this->option('role')] : [],
                'required_approvals' => (int) $this->option('approvals'),
            ],
            expiresAfterHours: $this->option('expires-hours') !== null
                ? (int) $this->option('expires-hours')
                : null,
        );

        $this->info('Campaign approval policy #' . $policy->getId() . ' ready for company ' . $company->getId() . '.');

        if (! $policy->wasRecentlyCreated) {
            $this->warn('It already existed and was left as it is; edit it through the approval policy mutations.');
        }

        return self::SUCCESS;
    }
}
