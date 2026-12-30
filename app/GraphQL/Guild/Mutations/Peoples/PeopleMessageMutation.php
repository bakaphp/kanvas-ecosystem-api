<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Peoples;

use App\GraphQL\Concerns\RecordsEntityNotes;
use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Actions\Communication\CreatePeopleConversationMessageAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Override;

class PeopleMessageMutation
{
    use RecordsEntityNotes;
    use ResolvesActingContext;

    /**
     * Linked to the lead being worked as well, because a CRM files notes on leads only. Never to a closed
     * one: a push to it can change its status.
     */
    public function addToNotesChannel(mixed $root, array $request): Message
    {
        $user = auth()->user();
        $input = $request['input'];
        $people = $this->peopleFor((int) $input['people_id'], $user);

        return $this->postNoteToEntityChannel(
            $people,
            $input,
            $user,
            LeadsRepository::getPeopleNewestOpenLead($people)
        );
    }

    /**
     * Idempotent provisioning for the people that predate the observer: the frontend can open a notes
     * panel on any person without having to post a note first to make the channel exist.
     */
    public function createNotesChannel(mixed $root, array $request): Channel
    {
        $user = auth()->user();

        return $this->resolveNotesChannel(
            $this->peopleFor((int) $request['people_id'], $user),
            $user
        );
    }

    /**
     * Written to the customer, not a note: posted in the person's conversation on that medium, where
     * the rule that delivers a person's reply hears it.
     */
    public function sendToContact(mixed $root, array $request): Message
    {
        $ctx = $this->actingContext();
        $input = $request['input'];
        $people = $this->peopleFor((int) $input['people_id'], $ctx->user);

        /** @var Lead|null $lead */
        $lead = isset($input['lead_id'])
            ? Lead::getByIdFromCompanyApp((int) $input['lead_id'], $people->company, $ctx->app)
            : null;

        return new CreatePeopleConversationMessageAction($people, $ctx->app, $ctx->user)->execute(
            channel: ChannelTypeEnum::tryFrom(strtolower((string) $input['channel']))
                ?? throw new ValidationException('Unknown channel ' . $input['channel']),
            contactId: (int) $input['contact_id'],
            text: (string) $input['message'],
            lead: $lead,
            subject: $input['subject'] ?? null
        );
    }

    #[Override]
    protected function noteEntityLabel(): string
    {
        return 'person';
    }

    private function peopleFor(int $id, UserInterface $user): People
    {
        return $this->getPeopleById(
            $id,
            $user,
            app(Apps::class),
            $user->getCurrentCompany()
        );
    }

    private function getPeopleById(
        int $id,
        UserInterface $user,
        AppInterface $app,
        CompanyInterface $company
    ): People {
        /** @var People $people */
        $people = $user->isAppOwner()
            ? PeoplesRepository::getById(id: $id, app: $app)
            : People::getByIdFromCompanyApp($id, $company, $app);

        return $people;
    }
}
