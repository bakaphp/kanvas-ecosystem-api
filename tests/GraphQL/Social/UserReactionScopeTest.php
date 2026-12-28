<?php

declare(strict_types=1);

namespace Tests\GraphQL\Social;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Social\Reactions\Models\Reaction;
use Kanvas\Social\Reactions\Models\UserReaction;
use Tests\TestCase;

final class UserReactionScopeTest extends TestCase
{
    private const string ENTITY_NAMESPACE = 'Tests\\ReactionScope';

    public function testUserReactionsNeedALogin(): void
    {
        Auth::forgetGuards();

        $response = $this->graphQL(/** @lang GraphQL */ '{ userReactions(first: 1) { data { id } } }');

        $response->assertGraphQLErrorMessage('Unauthenticated.');
    }

    public function testUserReactionsStayInsideTheApp(): void
    {
        $entityId = (string) Str::uuid();
        $own = $this->react($entityId, app(Apps::class)->getId());
        $this->react($entityId, app(Apps::class)->getId() + 100000);

        $response = $this->graphQL(
            /** @lang GraphQL */
            '
            query ($entity: Mixed!) {
                userReactions(first: 10, where: { column: ENTITY_ID, operator: EQ, value: $entity }) {
                    data { id user { id uuid firstname lastname displayname photo { url } } }
                }
                countUserReaction(where: { column: ENTITY_ID, operator: EQ, value: $entity })
            }',
            ['entity' => $entityId]
        )->assertGraphQLErrorFree();

        $this->assertSame([(string) $own->getId()], $response->json('data.userReactions.data.*.id'));
        $this->assertSame((string) auth()->id(), $response->json('data.userReactions.data.0.user.id'));
        $this->assertSame(1, $response->json('data.countUserReaction'));
    }

    public function testAReactionOfAnotherAppIsNotFound(): void
    {
        $foreign = $this->react((string) Str::uuid(), app(Apps::class)->getId() + 100000);

        $this->graphQL(
            /** @lang GraphQL */
            'query ($id: ID!) { reaction(id: $id) { id } }',
            ['id' => $foreign->reactions_id]
        )->assertJsonPath('data.reaction', null);
    }

    public function testTheAuthorHasNoEmail(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ '{ userReactions(first: 1) { data { user { email } } } }');

        $this->assertStringContainsString('Cannot query field "email"', (string) $response->json('errors.0.message'));
    }

    private function react(string $entityId, int $appId): UserReaction
    {
        $reaction = Reaction::create([
            'name' => 'scope-' . Str::random(8),
            'icon' => 'x',
            'apps_id' => $appId,
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
        ]);

        return UserReaction::create([
            'users_id' => auth()->id(),
            'reactions_id' => $reaction->getId(),
            'entity_id' => $entityId,
            'entity_namespace' => self::ENTITY_NAMESPACE,
        ]);
    }
}
