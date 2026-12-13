<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Campaigns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\AddPeopleToCampaignAction;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Guild\Campaigns\Actions\LaunchCampaignAction;
use Kanvas\Guild\Campaigns\Actions\RetryCampaignAction;
use Kanvas\Guild\Campaigns\Actions\SendCampaignTestAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

class LeadCampaignMutation
{
    use ResolvesActingContext;

    /**
     * @return array<string, mixed>
     */
    public function create(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        $launch = new LaunchCampaignAction(
            CampaignDraft::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
        )->execute();

        if ($launch->campaign === null) {
            throw new ValidationException(
                'Nobody in this audience can be reached on this channel, so no campaign was created. '
                . 'Check leadCampaignAudience for who was left out and why.'
            );
        }

        return [
            'campaign' => $launch->campaign,
            'audience' => $launch->audience->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function test(mixed $rootValue, array $request): array
    {
        if ($this->actingThroughAppKeyOnly()) {
            throw new ValidationException('A test send goes to the person asking; sign in as a user to send one.');
        }

        $ctx = $this->actingContext();
        $test = new SendCampaignTestAction(
            CampaignDraft::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
            $ctx->user,
        )->execute();
        if ($test['person'] === null) {
            throw new ValidationException(
                'Nobody in this audience can be emailed, so there is nothing to test. Nothing was sent. '
                . 'Check leadCampaignAudience for who was left out and why.'
            );
        }

        return [
            'sent_to' => $ctx->user->email,
            'rendered_for' => $test['person'],
            'audience' => $test['audience']->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addPeople(mixed $rootValue, array $request): array
    {
        $campaign = $this->campaign($request['id']);

        $people = CampaignDraft::peopleFromInput($request);
        if ($people === []) {
            throw new ValidationException('Pick at least one person to add.');
        }

        $result = new AddPeopleToCampaignAction($campaign, $people)->execute();

        return [
            'campaign' => $campaign->refresh(),
            'added' => $result['added'],
            'already_in_campaign' => $result['already_in_campaign'],
            'audience' => $result['audience']->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function retry(mixed $rootValue, array $request): array
    {
        $campaign = $this->campaign($request['id']);
        $result = new RetryCampaignAction($campaign)->execute();

        return [
            'campaign' => $campaign->refresh(),
            'retried' => $result['retried'],
            'left_alone' => $result['left_alone']->map(static fn (CampaignRecipient $recipient): array => [
                'lead_id' => $recipient->leads_id,
                'people_id' => $recipient->peoples_id,
                'name' => $recipient->people?->getName(),
                'reason' => 'may_have_been_sent',
            ])->all(),
        ];
    }

    public function cancel(mixed $rootValue, array $request): Campaign
    {
        return new CancelCampaignAction($this->campaign($request['id']))->execute();
    }

    private function campaign(mixed $id): Campaign
    {
        $ctx = $this->actingContext();

        return Campaign::ofCompany($id, $ctx->company, $ctx->app)
            ?? throw new ModelNotFoundException("No campaign {$id} in this company.");
    }
}
