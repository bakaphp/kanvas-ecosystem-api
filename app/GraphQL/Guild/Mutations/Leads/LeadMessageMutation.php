<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Leads;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Actions\CreateMessageTypeAction;
use Kanvas\Social\MessagesTypes\DataTransferObject\MessageTypeInput;
use Kanvas\Social\MessagesTypes\Repositories\MessagesTypesRepository;
use Kanvas\SystemModules\Models\SystemModules;

class LeadMessageMutation
{
    public function addToDefaultChannel(mixed $root, array $request): Message
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $branch = $user->getCurrentBranch();
        $input = $request['input'];

        $lead = $user->isAppOwner()
            ? Lead::getById((int) $input['lead_id'], $app)
            : Lead::getByIdFromBranch((int) $input['lead_id'], $branch, $app);

        // No channel_id → the lead's default channel (its slug === lead uuid, see LeadObserver).
        $channel = isset($input['channel_id'])
            ? $this->resolveLeadChannel($lead, (int) $input['channel_id'], $app)
            : null;

        $verb = $input['message_verb'] ?? 'comment';

        try {
            $messageType = MessagesTypesRepository::getByVerb($verb, $app);
        } catch (ModelNotFoundException) {
            $messageType = new CreateMessageTypeAction(
                MessageTypeInput::from([
                    'apps_id' => $app->getId(),
                    'name' => $verb,
                    'verb' => $verb,
                ]),
            )->execute();
        }

        return new CreateMessageAction(
            new MessageInput(
                app: $app,
                company: $lead->company,
                user: $user,
                type: $messageType,
                message: $input['message'],
                channel_slug: $channel?->slug ?? (string) $lead->uuid,
                // The uuid, not the slug: a person's conversation slug can repeat in another company,
                // and an app-wide channel lookup does not pin the company.
                channel_uuid: $channel?->uuid,
            ),
            // The person's conversation does not name the lead, and the reply is delivered as the lead's.
            linkedEntity: $channel !== null && $this->isPersonsConversation($channel, $lead) ? $lead : null,
        )->execute();
    }

    private function resolveLeadChannel(Lead $lead, int $channelId, Apps $app): Channel
    {
        // The company id, not the model: a model under an app key with no branch widens to every
        // company, and a person reference on a channel does not prove whose company it is.
        /** @var Channel $channel */
        $channel = Channel::query()
            ->whereKey($channelId)
            ->fromApp($app)
            ->fromCompany($lead->companies_id)
            ->notDeleted()
            ->firstOrFail();

        if ((int) $channel->entity_id !== $lead->getId() && ! $this->isPersonsConversation($channel, $lead)) {
            throw new ValidationException('The channel does not belong to this lead');
        }

        return $channel;
    }

    /**
     * A conversation another of the person's leads started is handed to the person
     * (HandConversationToPersonAction), so it stays this lead's to reply on.
     */
    private function isPersonsConversation(Channel $channel, Lead $lead): bool
    {
        return $lead->people_id !== null
            && in_array(
                $channel->entity_namespace,
                [People::class, SystemModules::getLegacyNamespace(People::class)],
                true
            )
            && (int) $channel->entity_id === (int) $lead->people_id;
    }
}
