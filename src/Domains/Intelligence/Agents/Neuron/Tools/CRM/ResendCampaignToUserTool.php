<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\ResendCampaignToUserAction;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTransportUnavailable;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ResolvesCampaignForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Resend Campaign To User', category: 'crm')]
class ResendCampaignToUserTool extends Tool implements RequiresPersonPresent, RequiresSystemAgent
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use ResolvesCampaignForTool;
    use TrackByInputs;

    private const array SENT_STATUSES = [
        CampaignRecipientStatusEnum::SENT->value,
        CampaignRecipientStatusEnum::DELIVERED->value,
        CampaignRecipientStatusEnum::OPENED->value,
    ];

    protected string $name = 'resend_campaign_to_user';

    protected ?string $description = 'Send an app-user campaign again to ONE registered user of the app who is already a '
        . 'recipient of that campaign, for example because their email was not confirmed or they ask for it again. '
        . 'Name the user by user_id or by the email they were mailed at; anyone who is not a recipient of that '
        . 'campaign is refused. Not for CRM contacts, leads or staff, and never a way to add someone new to a '
        . 'campaign. The campaign must already be approved and started; the user is checked again (muted marketing, '
        . 'bounced, do-not-contact) and the exact approved content is sent. Admin-only, and only when a person asks.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'campaign_id',
                type: PropertyType::INTEGER,
                description: 'The campaign id.',
                required: true,
            ),
            new ToolProperty(
                name: 'user_id',
                type: PropertyType::INTEGER,
                description: 'The user id as listed in the campaign results. Give this or email.',
                required: false,
            ),
            new ToolProperty(
                name: 'email',
                type: PropertyType::STRING,
                description: 'The address the user was mailed at in that campaign. Give this or user_id.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        ?int $campaign_id = null,
        ?int $user_id = null,
        ?string $email = null
    ): array {
        if ($denied = $this->requireRequestingAdminOrError()) {
            return $this->denied($denied['message']);
        }

        $caller = $this->humanCallerOrDenial(
            'resend a campaign email',
            'Say plainly that NOTHING was sent. Only a person can ask for this, from their own chat.'
        );

        if (is_array($caller)) {
            return $caller;
        }

        $email = Str::trimToNull($email);

        if ($campaign_id === null || $campaign_id <= 0 || ($user_id === null && $email === null)) {
            return $this->invalidArgs('campaign_id and one of user_id or email are required.');
        }

        $campaign = $this->resolveCampaignOrError($campaign_id);

        if (is_array($campaign)) {
            return $campaign;
        }

        $user = $this->recipientUser($campaign, $user_id, $email);

        if ($user === null) {
            return $this->notFound(
                ['campaign_id' => $campaign_id],
                'That user is not a recipient of this campaign, so nothing was sent. Only people already in the '
                . 'campaign can be sent it again.'
            );
        }

        try {
            return $this->resend($campaign, $user, $caller);
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'Something went wrong while resending, so it is not known whether the email left.',
                ['campaign_id' => $campaign_id],
                guidance: 'Do not resend blindly: check the campaign results for this user first.'
            );
        }
    }

    private function resend(Campaign $campaign, Users $user, Users $requestedBy): array
    {
        try {
            $row = new ResendCampaignToUserAction($campaign, $user, $requestedBy)->execute();
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), guidance: 'Say plainly that NOTHING was sent.');
        } catch (CampaignTransportUnavailable) {
            return $this->failed(
                'The mail service was unavailable, so it is not known whether the email left.',
                ['status' => CampaignRecipientStatusEnum::UNCONFIRMED->value],
                guidance: 'The row is unconfirmed. Do not resend blindly: check the campaign results first.'
            );
        }

        $payload = [
            'campaign_id' => $campaign->getId(),
            'user_id' => $user->getId(),
            'status' => $row->status,
            'reason' => $row->reason,
            'attempt' => $row->attempt,
        ];

        return in_array($row->status, self::SENT_STATUSES, true)
            ? $this->ok($payload, 'The email was sent again to that user.')
            : $this->denied(
                'The email was not sent: ' . ($row->reason ?? $row->status) . '.',
                $payload,
                guidance: 'Say plainly that it was NOT sent and why.'
            );
    }

    private function recipientUser(Campaign $campaign, ?int $userId, ?string $email): ?Users
    {
        $row = $campaign->recipients()
            ->where('is_deleted', 0)
            ->where('recipient_type', RecipientTypeEnum::USER->value)
            ->when(
                $userId !== null,
                fn (Builder $query) => $query->where('recipient_id', $userId)
            )
            ->when(
                $email !== null,
                fn (Builder $query) => $query->whereRaw('LOWER(destination) = ?', [Str::lowerTrim($email)])
            )
            ->orderByDesc('attempt')
            ->first();

        return $row === null ? null : Users::query()->find($row->recipient_id);
    }
}
