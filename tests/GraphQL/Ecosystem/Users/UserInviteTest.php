<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Users;

use Illuminate\Support\Facades\Notification;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersInvite;
use Tests\TestCase;

class UserInviteTest extends TestCase
{
    public function testInviteNewUser(): void
    {
        Notification::fake();

        $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        )
        ->assertSuccessful()
        ->assertGraphQLErrorFree()
        ->assertJsonStructure(['data' => ['inviteUser' => ['id']]])
        ->assertJsonPath('data.inviteUser.invite_hash', null);
    }

    public function testInviteNewUserWithoutLastName(): void
    {
        Notification::fake();

        $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'custom_fields' => [],
                ],
            ]
        )
        ->assertSuccessful()
        ->assertSeeText('invite_hash');
    }

    public function testProcessInvite(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteUser');

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation processInvite($data: CompleteInviteInput!) {
                processInvite(input: $data)
                {
                   id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'password' => fake()->password(8),
                    'invite_hash' => UsersInvite::getById($invite['id'])->invite_hash,
                    'phone_number' => fake()->phoneNumber(),
                ],
            ]
        )->assertSuccessful()
        ->assertSeeText('id');

        $this->assertArrayHasKey('id', $response->json('data.processInvite'));
        $userId = $response->json('data.processInvite.id');
        $user = Users::getById($userId);
        $this->assertEquals($user->email, $invite['email']);
    }

    public function testProcessInviteWithoutLastName(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteUser');

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation processInvite($data: CompleteInviteInput!) {
                processInvite(input: $data)
                {
                   id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'password' => fake()->password(8),
                    'invite_hash' => UsersInvite::getById($invite['id'])->invite_hash,
                    'phone_number' => fake()->phoneNumber(),
                ],
            ]
        )->assertSuccessful()
        ->assertSeeText('id');

        $this->assertArrayHasKey('id', $response->json('data.processInvite'));
        $userId = $response->json('data.processInvite.id');
        $user = Users::getById($userId);
        $this->assertEquals($user->email, $invite['email']);
    }

    public function testDeleteInvite(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteUser');

        $this->graphQL( /** @lang GraphQL */
            '
            mutation deleteInvite($id: Int!) {
                deleteInvite(id: $id)
            }',
            [
                'id' => $invite['id'],
            ]
        )->assertSuccessful();
    }

    public function testGetInviteDeprecated(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteUser');

        $response = $this->graphQL( /** @lang GraphQL */
            '
                mutation getInvite($hash: String!) {
                    getInvite(hash: $hash)
                    {
                        email,
                        invite_hash,
                    }
                }',
            [
                    'hash' => UsersInvite::getById($invite['id'])->invite_hash,
            ]
        )
        ->assertSuccessful()
        ->assertSeeText('email')
        ->assertSeeText('invite_hash');

        $this->assertEquals($response->json('data.getInvite.email'), $invite['email']);
    }

    public function testGetInvite(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteUser');

        $response = $this->graphQL( /** @lang GraphQL */
            '
                query getInvite($hash: String!) {
                    getInvite(hash: $hash)
                    {
                        email,
                        invite_hash,
                    }
                }',
            [
                    'hash' => UsersInvite::getById($invite['id'])->invite_hash,
            ]
        )
        ->assertSuccessful()
        ->assertSeeText('email')
        ->assertSeeText('invite_hash');

        $this->assertEquals($response->json('data.getInvite.email'), $invite['email']);
    }

    public function testListInvites(): void
    {
        Notification::fake();

        $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteUser($data: InviteInput!) {
                inviteUser(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'role_id' => RolesRepository::getByNameFromCompany('Users')->id,
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $this->graphQL( /** @lang GraphQL */
            '
                query usersInvites {
                    usersInvites(first: 10) {
                        data {
                            email,
                            id,
                            invite_hash
                        }
                    }
                }',
            [
            ]
        )
        ->assertSuccessful()
        ->assertSeeText('email')
        ->assertJsonStructure(['data' => ['usersInvites' => ['data' => [['id']]]]])
        ->assertJsonPath('data.usersInvites.data.0.invite_hash', null);
    }
}
