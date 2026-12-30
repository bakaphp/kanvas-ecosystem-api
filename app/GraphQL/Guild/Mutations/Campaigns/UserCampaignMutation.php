<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Campaigns;

use App\GraphQL\Concerns\ReadsUserCampaignInput;
use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\CreateUserCampaignAction;
use Kanvas\Guild\Campaigns\Actions\SendCampaignTestEmailsAction;
use Kanvas\Guild\Campaigns\Actions\UpdateUserCampaignAction;
use Kanvas\Guild\Campaigns\DataTransferObject\UserCampaign as UserCampaignData;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;

class UserCampaignMutation
{
    use ReadsUserCampaignInput;
    use ResolvesActingContext;

    /**
     * @return array<string, mixed>
     */
    public function test(mixed $rootValue, array $request): array
    {
        if ($this->actingThroughAppKeyOnly()) {
            throw new ValidationException('A test send goes to the person asking; sign in as a user to send one.');
        }

        $ctx = $this->actingContext();
        new UserCampaignGate($ctx->app)->assertMayMailAppUsers($ctx->company);

        $sent = new SendCampaignTestEmailsAction($this->campaignData($request['input']), $ctx->user)->execute();

        return [
            'sent_to' => $ctx->user->email,
            'has_unsubscribe_link' => $sent['unsubscribe_footer'],
        ];
    }

    public function create(mixed $rootValue, array $request): Campaign
    {
        $ctx = $this->actingContext();
        new UserCampaignGate($ctx->app)->assertMayCreateCampaigns($ctx->company);

        return new CreateUserCampaignAction($this->campaignData($request['input']))->execute();
    }

    public function update(mixed $rootValue, array $request): Campaign
    {
        $ctx = $this->actingContext();
        new UserCampaignGate($ctx->app)->assertMayCreateCampaigns($ctx->company);

        $campaign = Campaign::ofCompany($request['id'], $ctx->company, $ctx->app)
            ?? throw new ModelNotFoundException("No campaign {$request['id']} in this company.");

        return new UpdateUserCampaignAction($campaign, $this->userCampaignInput($request['input']))->execute();
    }

    private function campaignData(array $input): UserCampaignData
    {
        $ctx = $this->actingContext();

        return UserCampaignData::from(
            $ctx->app,
            $ctx->user,
            $ctx->company,
            $this->userCampaignInput($input)
        );
    }
}
