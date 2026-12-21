<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Peoples;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Guild\Queries\PeopleAiStateQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Kanvas\Guild\Customers\Actions\UpdatePeopleAiStateAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Users\Models\Users;

class PeopleAiStateMutation
{
    use ResolvesActingContext;

    public function update(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();
        $service = new PeopleAiStateService();

        /** @var People $people */
        $people = People::getByIdFromCompanyApp((int) $request['people_id'], $ctx->company, $ctx->app);
        $input = $request['input'];

        if (! $service->isEnabled($ctx->app, $ctx->company)) {
            throw ValidationException::withMessages([
                'people_id' => 'AI settings are not kept on the customer in this company.',
            ]);
        }

        // An omitted key leaves that setting alone; an explicit null or an empty patch is a client mistake.
        if ($input === [] || in_array(null, $input, true)) {
            throw ValidationException::withMessages(['input' => 'Send ai_mode, follow_up or both, without nulls.']);
        }

        if (! $this->canEdit($ctx->user, $people)) {
            throw new AuthorizationException('You cannot change the AI settings of this customer.');
        }

        $state = new UpdatePeopleAiStateAction(
            people: $people,
            aiMode: isset($input['ai_mode']) ? IntelligenceModeEnum::from($input['ai_mode']) : null,
            followUp: $input['follow_up'] ?? null,
            actor: $ctx->user,
        )->execute();

        return new PeopleAiStateQuery()->present($people, $state);
    }

    private function canEdit(Users $user, People $people): bool
    {
        return $user->isAdmin()
            || $user->isAppOwner()
            || (int) $people->users_id === $user->getId()
            || LeadsRepository::getPeopleOwnLeads($people)->where('leads_owner_id', $user->getId())->exists();
    }
}
